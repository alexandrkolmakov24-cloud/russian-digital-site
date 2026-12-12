<?php
/**
 * RCB AI — Storage: унифицированный безопасный слой хранения (v1.0)
 *
 * Назначение:
 *  - Атомарная запись JSON (temp file + rename) — защита от partial writes
 *  - Безопасное чтение с валидацией структуры
 *  - Защита от path traversal через validatePath()
 *  - Утилиты: ensureDir, deleteFile, fileAge, backup, listFiles, cleanupOld
 *
 * Безопасность:
 *  - Все операции безопасны для concurrent-доступа (LOCK_EX / atomic rename)
 *  - Никогда не выбрасывает исключения с путями в сообщениях
 *  - Возвращает null/false при ошибках — caller сам решает, как реагировать
 *  - validatePath() — утилита для проверки, что путь в разрешённой директории
 *
 * Использование:
 *   $data = Storage::readJson('/path/to/file.json');
 *   Storage::writeJson('/path/to/file.json', ['key' => 'value']);
 *   if (!Storage::validatePath($userInput, ALLOWED_DIR)) { throw new RuntimeException('Invalid path'); }
 */

class Storage
{
    /**
     * Безопасно читает JSON-файл с валидацией структуры.
     *
     * @param string $path Абсолютный путь к файлу
     * @return array|null Разобранный массив или null при ошибке/отсутствии файла
     */
    public static function readJson(string $path): ?array
    {
        // Проверка существования и что это файл (не директория/ссылка)
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }

        return $data;
    }

    /**
     * Атомарная запись JSON через temp file + rename.
     * Подходит для "last writer wins" — полной замены файла.
     *
     * @param string $path Целевой путь
     * @param array  $data Данные для записи
     * @return bool true при успехе
     */
    public static function writeJson(string $path, array $data): bool
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        // Убедимся, что директория существует
        $dir = dirname($path);
        if (!is_dir($dir)) {
            if (!self::ensureDir($dir)) {
                return false;
            }
        }

        // Уникальное имя temp-файла в той же директории (для atomic rename на той же ФС)
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));

        // LOCK_EX на temp — на случай concurrent попыток записи того же temp
        // (в нашем случае temp уникален, но защита не лишняя)
        $written = @file_put_contents($tmp, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json)) {
            @unlink($tmp);
            return false;
        }

        // Atomic rename — на одной ФС атомарно
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    /**
     * Запись JSON с flock на целевом файле (для сериализации concurrent writes).
     * Подходит для обновляемых файлов вроде счётчиков rate limit.
     *
     * @param string $path Целевой путь
     * @param array  $data Данные для записи
     * @return bool true при успехе
     */
    public static function writeJsonLocked(string $path, array $data): bool
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            if (!self::ensureDir($dir)) {
                return false;
            }
        }

        // 'c+' — создать если нет, открыть для чтения+записи, не truncate
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return false;
        }

        $acquired = false;
        $maxTries = 5;
        for ($i = 0; $i < $maxTries; $i++) {
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                $acquired = true;
                break;
            }
            // Ждём 50ms перед повтором
            usleep(50000);
        }
        if (!$acquired) {
            // Last try — blocking
            if (!@flock($fp, LOCK_EX)) {
                @fclose($fp);
                return false;
            }
        }

        try {
            // Truncate + write
            @ftruncate($fp, 0);
            @rewind($fp);
            $bytesWritten = @fwrite($fp, $json);
            @fflush($fp);
            return ($bytesWritten !== false && $bytesWritten === strlen($json));
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * Проверка, что путь находится в разрешённой директории (защита от path traversal).
     *
     * Поддерживает как существующие, так и несуществующие пути:
     *  - Для существующих — проверяется realpath файла
     *  - Для несуществующих — проверяется realpath родительской директории +
     *    валидация basename (только безопасные символы)
     *
     * @param string $path        Путь для проверки
     * @param string $allowedDir  Абсолютный путь к разрешённой директории
     * @return bool true если путь безопасен
     */
    public static function validatePath(string $path, string $allowedDir): bool
    {
        if ($path === '' || $allowedDir === '') {
            return false;
        }

        $allowedReal = realpath($allowedDir);
        if ($allowedReal === false) {
            // Разрешённая директория не существует — отказ
            return false;
        }

        // Нормализуем разделители
        $sep = DIRECTORY_SEPARATOR;
        $allowedReal = rtrim($allowedReal, $sep);

        // Случай 1: путь существует — сравниваем realpath напрямую
        $pathReal = realpath($path);
        if ($pathReal !== false) {
            // Путь должен быть либо самим allowedReal, либо внутри него
            return $pathReal === $allowedReal
                || strpos($pathReal, $allowedReal . $sep) === 0;
        }

        // Случай 2: путь не существует — проверяем родительскую директорию
        $parentReal = realpath(dirname($path));
        if ($parentReal === false) {
            return false;
        }
        $parentOk = $parentReal === $allowedReal
            || strpos($parentReal, $allowedReal . $sep) === 0;
        if (!$parentOk) {
            return false;
        }

        // Дополнительно валидируем basename (защита от ../../../etc/passwd и спецсимволов)
        $basename = basename($path);
        if ($basename === '' || $basename === '.' || $basename === '..') {
            return false;
        }
        // Только безопасные символы: буквы, цифры, дефис, подчёркивание, точка
        if (!preg_match('/^[A-Za-z0-9_\-.]+$/', $basename)) {
            return false;
        }

        return true;
    }

    /**
     * Рекурсивно создаёт директорию с указанными правами.
     *
     * @param string $dir    Путь к директории
     * @param int    $perms  Права (по умолч. 0750)
     * @return bool true если директория существует/создана
     */
    public static function ensureDir(string $dir, int $perms = 0750): bool
    {
        if ($dir === '') {
            return false;
        }
        if (is_dir($dir)) {
            return true;
        }
        return @mkdir($dir, $perms, true);
    }

    /**
     * Безопасно удаляет файл.
     *
     * @param string $path Путь к файлу
     * @return bool true если файл удалён или уже отсутствует
     */
    public static function deleteFile(string $path): bool
    {
        if (!is_file($path)) {
            // Уже отсутствует — считаем успехом
            return true;
        }
        return @unlink($path);
    }

    /**
     * Возвращает возраст файла в секундах (от mtime).
     *
     * @param string $path Путь к файлу
     * @return int Секунды с последней модификации, или -1 если файл не существует/ошибка
     */
    public static function fileAge(string $path): int
    {
        if (!is_file($path)) {
            return -1;
        }
        $mtime = @filemtime($path);
        if ($mtime === false) {
            return -1;
        }
        return max(0, time() - $mtime);
    }

    /**
     * Создаёт резервную копию файла (.bak) и возвращает путь к ней.
     *
     * @param string $path Путь к исходному файлу
     * @return string|null Путь к .bak или null при ошибке
     */
    public static function backup(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $backup = $path . '.bak';
        if (!@copy($path, $backup)) {
            return null;
        }
        return $backup;
    }

    /**
     * Возвращает список файлов в директории по glob-паттерну.
     *
     * @param string $dir     Директория
     * @param string $pattern Glob-паттерн (по умолч. '*' — все файлы)
     * @return array Массив абсолютных путей (только файлов, без поддиректорий)
     */
    public static function listFiles(string $dir, string $pattern = '*'): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        // Экранируем специальные символы в пути директории
        $safeDir = str_replace(['[', ']'], ['\[', '\]'], $dir);
        $files = glob($safeDir . DIRECTORY_SEPARATOR . $pattern);
        if ($files === false) {
            return [];
        }
        $result = [];
        foreach ($files as $f) {
            if (is_file($f)) {
                $result[] = $f;
            }
        }
        return $result;
    }

    /**
     * Удаляет все файлы старше maxAge в указанной директории.
     * Полезно для cleanup кешей идемпотентности, логов и т.д.
     *
     * @param string $dir     Директория
     * @param int    $maxAge  Максимум возраста в секундах
     * @param string $pattern Optional glob-паттерн (например 'req_*' или 'client_card_*').
     *                        Если передан — он используется вместо '*.json'.
     *                        Это позволяет выборочно чистить файлы определённого типа.
     * @return int Количество удалённых файлов
     */
    public static function cleanupOld(string $dir, int $maxAge, string $pattern = ''): int
    {
        if (!is_dir($dir) || $maxAge <= 0) {
            return 0;
        }
        $globPattern = ($pattern !== '') ? $pattern : '*.json';
        $files = self::listFiles($dir, $globPattern);
        if (empty($files)) {
            return 0;
        }
        $cutoff = time() - $maxAge;
        $count = 0;
        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false) {
                continue;
            }
            if ($mtime < $cutoff) {
                if (@unlink($file)) {
                    $count++;
                }
            }
        }
        return $count;
    }

    /**
     * Атомарное read-modify-write JSON с flock.
     * Caller передаёт функцию-обновлятор, которая принимает старые данные
     * и возвращает новые. Все операции под замком.
     *
     * @param string   $path     Путь к файлу
     * @param callable $updater  fn(array $old): array
     * @return bool true при успехе
     */
    public static function atomicUpdate(string $path, callable $updater): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            if (!self::ensureDir($dir)) {
                return false;
            }
        }

        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return false;
        }

        if (!@flock($fp, LOCK_EX)) {
            @fclose($fp);
            return false;
        }

        try {
            // Читаем текущее содержимое
            $contents = '';
            @rewind($fp);
            while (!feof($fp)) {
                $chunk = @fread($fp, 8192);
                if ($chunk === false) {
                    break;
                }
                $contents .= $chunk;
            }
            $old = ($contents !== '') ? json_decode($contents, true) : [];
            if (!is_array($old)) {
                $old = [];
            }

            // Применяем обновление
            $new = $updater($old);
            if (!is_array($new)) {
                return false;
            }
            $json = json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return false;
            }

            // Truncate + write
            @ftruncate($fp, 0);
            @rewind($fp);
            $bytesWritten = @fwrite($fp, $json);
            @fflush($fp);
            return ($bytesWritten !== false && $bytesWritten === strlen($json));
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }
}
