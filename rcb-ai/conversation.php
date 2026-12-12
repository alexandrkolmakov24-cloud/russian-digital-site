<?php
/**
 * RCB AI — Хранение диалогов v2.4
 *
 * Ключевые изменения v2.2:
 * 1. JSON-валидация при загрузке (если файл битый — создаём новый диалог)
 * 2. Атомарная запись через temp file + rename
 * 3. TTL вычисляется один раз от CONVERSATION_TTL (без *24 рассинхрона)
 * 4. Валидация структуры: required fields role, text, timestamp
 * 5. Генерация безопасного conversation_id (32 hex символа)
 * 6. Ограничение длины текста (защита от переполнения)
 */

require_once __DIR__ . '/config.php';

class Conversation {

    private string $id;
    private array $messages = [];
    private int $createdAt;
    private int $updatedAt;

    public function __construct(?string $id = null) {
        $this->createdAt = time();
        $this->updatedAt = time();

        if ($id !== null && $this->load($id)) {
            return;
        }
        // Новый диалог
        $this->id = $this->generateId();
    }

    /**
     * Безопасная генерация ID — 32 hex символа.
     */
    private function generateId(): string {
        return bin2hex(random_bytes(16));
    }

    public function getId(): string {
        return $this->id;
    }

    /**
     * Загрузка диалога из файла с валидацией.
     */
    private function load(string $id): bool {
        // Двойная проверка формата — defence in depth
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id)) {
            return false;
        }

        $file = CONVERSATIONS_DIR . '/' . $id . '.json';
        if (!is_file($file)) {
            return false;
        }

        // TTL: удаляем старые диалоги
        $mtime = filemtime($file);
        if ($mtime === false || (time() - $mtime) > CONVERSATION_TTL) {
            @unlink($file);
            return false;
        }

        $raw = file_get_contents($file);
        if ($raw === false) {
            return false;
        }

        $data = json_decode($raw, true);
        // Строгая валидация структуры
        if (!is_array($data)
            || !isset($data['id'], $data['messages'], $data['created_at'], $data['updated_at'])
            || !is_array($data['messages'])
        ) {
            // Битый файл — удаляем, начнём новый
            @unlink($file);
            return false;
        }

        // Дополнительная проверка каждого сообщения
        $cleanMessages = [];
        foreach ($data['messages'] as $msg) {
            if (!is_array($msg)) continue;
            if (!isset($msg['role'], $msg['text'], $msg['timestamp'])) continue;
            if (!in_array($msg['role'], ['user', 'assistant'], true)) continue;
            if (!is_string($msg['text'])) continue;
            // Усекаем过长ные тексты (защита от мусора)
            if (mb_strlen($msg['text']) > 5000) {
                $msg['text'] = mb_substr($msg['text'], 0, 5000);
            }
            $cleanMessages[] = [
                'role' => $msg['role'],
                'text' => $msg['text'],
                'timestamp' => (int)$msg['timestamp'],
            ];
        }

        $this->id = $data['id'];
        $this->messages = $cleanMessages;
        $this->createdAt = (int)$data['created_at'];
        $this->updatedAt = (int)$data['updated_at'];
        return true;
    }

    /**
     * Атомарное сохранение диалога в JSON.
     */
    private function save(): bool {
        if (!is_dir(CONVERSATIONS_DIR)) {
            @mkdir(CONVERSATIONS_DIR, 0750, true);
        }

        $data = [
            'id' => $this->id,
            'messages' => array_slice($this->messages, -MAX_HISTORY_MESSAGES * 2),
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'version' => 2,
        ];

        $file = CONVERSATIONS_DIR . '/' . $this->id . '.json';
        $tmp = $file . '.tmp';

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }

        // Пишем во временный файл с эксклюзивной блокировкой
        $written = file_put_contents($tmp, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json)) {
            @unlink($tmp);
            return false;
        }

        // Атомарный rename — на одной файловой системе это атомарно
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    /**
     * Добавить сообщение в диалог.
     */
    public function addMessage(string $role, string $text): void {
        if (!in_array($role, ['user', 'assistant'], true)) {
            return;
        }
        $text = trim($text);
        if ($text === '') {
            return;
        }
        // Защита от переполнения
        if (mb_strlen($text) > 5000) {
            $text = mb_substr($text, 0, 5000);
        }
        $this->messages[] = [
            'role' => $role,
            'text' => $text,
            'timestamp' => time(),
        ];
        $this->updatedAt = time();
        $this->save();
    }

    /**
     * Получить историю сообщений.
     * @param int $limit Максимум сообщений (по умолч. MAX_HISTORY_MESSAGES)
     * @return array
     */
    public function getHistory(int $limit = MAX_HISTORY_MESSAGES): array {
        if ($limit <= 0) {
            $limit = MAX_HISTORY_MESSAGES;
        }
        return array_slice($this->messages, -$limit);
    }

    /**
     * Количество сообщений в диалоге.
     */
    public function count(): int {
        return count($this->messages);
    }

    /**
     * Очистка старых диалогов (старше CONVERSATION_TTL).
     * Вызывать периодически (можно из chat.php с вероятностью 1/100).
     */
    public static function cleanup(): void {
        if (!is_dir(CONVERSATIONS_DIR)) {
            return;
        }
        $cutoff = time() - CONVERSATION_TTL; // 1 час
        $count = 0;
        foreach (glob(CONVERSATIONS_DIR . '/*.json') as $file) {
            if (!is_file($file)) continue;
            $mtime = @filemtime($file);
            if ($mtime && $mtime < $cutoff) {
                @unlink($file);
                $count++;
            }
            // Не больше 50 файлов за раз — не блокируем чат
            if ($count >= 50) break;
        }
    }
}

// С вероятностью 1/50 запускаем cleanup
// (не на каждый запрос — берём ресурсы сервера)
if (function_exists('mt_rand') && mt_rand(1, 50) === 1) {
    Conversation::cleanup();
}
