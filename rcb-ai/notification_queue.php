<?php
/**
 * RCB AI — Очередь уведомлений v1.0
 *
 * Надёжная доставка уведомлений менеджеру о новых лидах через Telegram.
 *
 * Назначение:
 *  - Декаплинг: лид создаётся мгновенно, уведомление уходит асинхронно.
 *  - Retry с экспоненциальной задержкой: 30s → 60s → 120s → 300s → 600s.
 *  - Dedup: на один lead_id — максимум одна pending/retry запись в очереди.
 *  - Атомарные state-переходы через Storage::writeJsonLocked (flock на файле).
 *
 * Хранение: JSON в NOTIFICATIONS_DIR/notif_<hex>.json
 *
 * Status machine:
 *   pending → sending → sent           (успех)
 *           ↘ failed                    (max attempts исчерпаны)
 *   sending → retry → sending → ...    (временная ошибка)
 *   failed  → pending                  (manual retry из админки)
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';

class NotificationQueue
{
    /** @var string Директория хранения файлов очереди */
    private string $dir;

    /** @var int Максимум попыток отправки */
    private int $maxAttempts;

    /** @var int[] Массив задержек в секундах для retry (индекс = attempts-1) */
    private array $backoff;

    /**
     * Конструктор.
     * Если NOTIFICATIONS_DIR не существует — пробуем fallback на rcb-ai/notifications.
     */
    public function __construct()
    {
        $configured = defined('NOTIFICATIONS_DIR') ? NOTIFICATIONS_DIR : __DIR__ . '/../rcb-ai-data/notifications';

        // Fallback: если внешняя папка недоступна — используем локальную внутри rcb-ai
        if (!is_dir($configured)) {
            $fallback = __DIR__ . '/notifications';
            if (!is_dir($fallback)) {
                @Storage::ensureDir($configured);
            }
            $this->dir = is_dir($configured) ? $configured : $fallback;
        } else {
            $this->dir = $configured;
        }

        if (!is_dir($this->dir)) {
            Storage::ensureDir($this->dir);
        }

        $this->maxAttempts = defined('NOTIFICATION_MAX_ATTEMPTS') ? (int) NOTIFICATION_MAX_ATTEMPTS : 5;
        $this->backoff = defined('NOTIFICATION_BACKOFF') && is_array(NOTIFICATION_BACKOFF)
            ? array_map('intval', NOTIFICATION_BACKOFF)
            : [30, 60, 120, 300, 600];
    }

    /**
     * Поставить уведомление в очередь.
     *
     * @param string $leadId    ID лида (lead_xxx)
     * @param string $channel   Канал доставки ('telegram')
     * @param string $recipient Получатель (chat_id или @username)
     * @param array  $leadData  Данные лида (для payload_summary и логирования)
     * @return string ID уведомления (notif_xxx) или '' при ошибке
     */
    public function enqueue(string $leadId, string $channel, string $recipient, array $leadData): string
    {
        if ($leadId === '' || $recipient === '') {
            return '';
        }

        // Dedup: если для этого lead_id уже есть pending/retry/sending — не создаём новое
        $existing = $this->getByLead($leadId);
        if ($existing !== null) {
            $activeStates = ['pending', 'retry', 'sending'];
            if (in_array($existing['status'] ?? '', $activeStates, true)) {
                return $existing['id'];
            }
        }

        $notifId = 'notif_' . bin2hex(random_bytes(8));
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');

        $summary = $this->buildPayloadSummary($leadData);

        $record = [
            'id'              => $notifId,
            'lead_id'         => $leadId,
            'created_at'      => $nowIso,
            'attempts'        => 0,
            'max_attempts'    => $this->maxAttempts,
            'next_attempt_at' => $nowIso, // готово к немедленной отправке
            'last_error'      => null,
            'last_error_code' => null,
            'sent_at'         => null,
            'status'          => 'pending',
            'channel'         => $channel,
            'recipient'       => $recipient,
            'payload_summary' => $summary,
        ];

        $path = $this->pathFor($notifId);
        if (!Storage::writeJson($path, $record)) {
            return '';
        }

        return $notifId;
    }

    /**
     * Взять следующее уведомление для отправки.
     * Подбирает pending или retry с next_attempt_at <= now.
     * Атомарно переводит в 'sending' через Storage::writeJsonLocked.
     *
     * @return array|null Запись уведомления или null если очередь пуста
     */
    public function dequeue(): ?array
    {
        $now = time();
        $candidates = $this->listAll();

        // Сортируем по created_at — раньше создано, раньше отправлено
        usort($candidates, function ($a, $b) {
            return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
        });

        foreach ($candidates as $record) {
            $status = $record['status'] ?? '';
            if (!in_array($status, ['pending', 'retry'], true)) {
                continue;
            }

            $nextTs = $this->parseIsoTimestamp($record['next_attempt_at'] ?? '');
            if ($nextTs === null || $nextTs > $now) {
                continue;
            }

            // Атомарный state-переход pending/retry → sending
            $record['status'] = 'sending';
            $path = $this->pathFor($record['id']);
            if (Storage::writeJsonLocked($path, $record)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Отметить уведомление как успешно отправленное.
     *
     * @param string $notifId ID уведомления
     * @return bool true при успехе
     */
    public function markSent(string $notifId): bool
    {
        if (!$this->isValidNotifId($notifId)) {
            return false;
        }
        $path = $this->pathFor($notifId);
        $record = Storage::readJson($path);
        if ($record === null) {
            return false;
        }
        $record['status']  = 'sent';
        $record['sent_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $record['last_error'] = null;
        $record['last_error_code'] = null;
        return Storage::writeJsonLocked($path, $record);
    }

    /**
     * Отметить уведомление как неудачное (с retry если попытки остались).
     *
     * @param string $notifId    ID уведомления
     * @param string $errorCode  Код ошибки (HTTP status / Telegram error_code)
     * @param string $errorMsg   Человекочитаемое сообщение
     * @return bool true при успехе
     */
    public function markFailed(string $notifId, string $errorCode, string $errorMsg): bool
    {
        if (!$this->isValidNotifId($notifId)) {
            return false;
        }
        $path = $this->pathFor($notifId);
        $record = Storage::readJson($path);
        if ($record === null) {
            return false;
        }

        $attempts = (int) ($record['attempts'] ?? 0) + 1;
        $record['attempts']        = $attempts;
        // Ограничиваем длину ошибок — защита от раздувания файла
        $record['last_error']      = mb_substr($errorMsg, 0, 500);
        $record['last_error_code'] = mb_substr((string) $errorCode, 0, 50);

        if ($attempts < $this->maxAttempts) {
            $record['status'] = 'retry';
            $record['next_attempt_at'] = $this->computeNextAttempt($attempts);
        } else {
            $record['status'] = 'failed';
        }

        return Storage::writeJsonLocked($path, $record);
    }

    /**
     * Список активных уведомлений (pending + retry).
     *
     * @return array
     */
    public function getPending(): array
    {
        $all = $this->listAll();
        return array_values(array_filter($all, function ($r) {
            return in_array($r['status'] ?? '', ['pending', 'retry'], true);
        }));
    }

    /**
     * Найти уведомление по lead_id.
     *
     * @param string $leadId
     * @return array|null
     */
    public function getByLead(string $leadId): ?array
    {
        $all = $this->listAll();
        foreach ($all as $r) {
            if (($r['lead_id'] ?? '') === $leadId) {
                return $r;
            }
        }
        return null;
    }

    /**
     * Найти уведомление по ID.
     *
     * @param string $notifId
     * @return array|null
     */
    public function get(string $notifId): ?array
    {
        if (!$this->isValidNotifId($notifId)) {
            return null;
        }
        return Storage::readJson($this->pathFor($notifId));
    }

    /**
     * Ручной retry из админки — сброс в pending.
     * Обнуляет last_error, не обнуляет attempts (чтобы не зациклить навечно).
     *
     * @param string $notifId
     * @return bool
     */
    public function retry(string $notifId): bool
    {
        if (!$this->isValidNotifId($notifId)) {
            return false;
        }
        $path = $this->pathFor($notifId);
        $record = Storage::readJson($path);
        if ($record === null) {
            return false;
        }
        $record['status']          = 'pending';
        $record['next_attempt_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $record['last_error']      = null;
        $record['last_error_code'] = null;
        return Storage::writeJsonLocked($path, $record);
    }

    /**
     * Статистика по статусам.
     *
     * @return array ['pending'=>int, 'sending'=>int, 'sent'=>int, 'failed'=>int, 'retry'=>int, 'total'=>int]
     */
    public function getStats(): array
    {
        $stats = [
            'pending' => 0,
            'sending' => 0,
            'sent'    => 0,
            'failed'  => 0,
            'retry'   => 0,
            'total'   => 0,
        ];
        foreach ($this->listAll() as $r) {
            $status = $r['status'] ?? 'pending';
            if (!isset($stats[$status])) {
                $stats[$status] = 0;
            }
            $stats[$status]++;
            $stats['total']++;
        }
        return $stats;
    }

    /**
     * Удалить старые sent/failed записи.
     *
     * @param int $maxAge Максимум возраста в секундах (по умолч. 30 дней)
     * @return int Количество удалённых файлов
     */
    public function cleanup(int $maxAge = 2592000): int
    {
        if (!is_dir($this->dir) || $maxAge <= 0) {
            return 0;
        }
        $cutoff = time() - $maxAge;
        $count = 0;
        foreach (Storage::listFiles($this->dir, 'notif_*.json') as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }
            // Удаляем только sent/failed — активные не трогаем
            $record = Storage::readJson($file);
            if ($record === null) {
                // Некорректный файл — тоже удаляем
                if (@unlink($file)) {
                    $count++;
                }
                continue;
            }
            $status = $record['status'] ?? '';
            if (in_array($status, ['sent', 'failed'], true)) {
                if (@unlink($file)) {
                    $count++;
                }
            }
        }
        return $count;
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние методы
    // ─────────────────────────────────────────────────────────────

    /**
     * Список всех записей очереди.
     *
     * @return array
     */
    private function listAll(): array
    {
        $files = Storage::listFiles($this->dir, 'notif_*.json');
        $records = [];
        foreach ($files as $file) {
            $r = Storage::readJson($file);
            if (is_array($r) && isset($r['id'])) {
                $records[] = $r;
            }
        }
        return $records;
    }

    /**
     * Путь к файлу уведомления.
     *
     * @param string $notifId
     * @return string
     */
    private function pathFor(string $notifId): string
    {
        return $this->dir . '/' . $notifId . '.json';
    }

    /**
     * Валидация ID уведомления (защита от path traversal).
     *
     * @param string $notifId
     * @return bool
     */
    private function isValidNotifId(string $notifId): bool
    {
        return $notifId !== '' && preg_match('/^[A-Za-z0-9_\-]+$/', $notifId) === 1;
    }

    /**
     * Вычислить next_attempt_at для retry на основе attempts.
     * Backoff: 30s, 60s, 120s, 300s, 600s (индекс 0 = первая retry-попытка).
     *
     * @param int $attempts Текущее количество попыток (после инкремента)
     * @return string ISO-8601 UTC timestamp
     */
    private function computeNextAttempt(int $attempts): string
    {
        // Индекс в backoff-массиве: attempts-1 (так как attempts уже инкрементирован)
        // attempts=1 → backoff[0]=30s, attempts=2 → backoff[1]=60s, и т.д.
        $idx = max(0, $attempts - 1);
        if ($idx >= count($this->backoff)) {
            $idx = count($this->backoff) - 1;
        }
        $delay = (int) $this->backoff[$idx];
        return gmdate('Y-m-d\TH:i:s\Z', time() + $delay);
    }

    /**
     * Разбор ISO-8601 timestamp в Unix epoch.
     *
     * @param string $iso
     * @return int|null Unix timestamp или null при ошибке
     */
    private function parseIsoTimestamp(string $iso): ?int
    {
        if ($iso === '') {
            return null;
        }
        $ts = strtotime($iso);
        return ($ts === false) ? null : (int) $ts;
    }

    /**
     * Краткая сводка по лиду для логирования (без чувствительных данных в открытом виде).
     *
     * @param array $leadData
     * @return string
     */
    private function buildPayloadSummary(array $leadData): string
    {
        $parts = [];
        if (!empty($leadData['id']))       $parts[] = 'lead=' . $leadData['id'];
        if (!empty($leadData['name']))     $parts[] = 'name=' . $leadData['name'];
        if (!empty($leadData['stage']))    $parts[] = 'stage=' . $leadData['stage'];
        if (!empty($leadData['industry'])) $parts[] = 'industry=' . $leadData['industry'];
        if (!empty($leadData['city']))     $parts[] = 'city=' . $leadData['city'];
        $summary = implode('; ', $parts);
        if (mb_strlen($summary) > 300) {
            $summary = mb_substr($summary, 0, 300);
        }
        return $summary;
    }
}
