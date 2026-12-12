<?php
/**
 * RCB AI — Telegram Notifier v1.0
 *
 * Отправка уведомлений менеджеру о новых лидах через Telegram Bot API.
 *
 * Назначение:
 *  - sendMessage через https://api.telegram.org/bot{TOKEN}/sendMessage
 *  - HTML-форматирование с экранированием пользовательского ввода
 *  - Таймауты: 10s connect / 15s total — защита от зависаний cron
 *  - Безопасность: токен никогда не попадает в логи и в сообщения об ошибках
 *
 * Использование:
 *   $notifier = new TelegramNotifier(TG_BOT_TOKEN, TG_CHAT_ID);
 *   $result = $notifier->sendLeadNotification($leadData);
 *   // $result = ['ok'=>bool, 'message_id'=>int|null, 'error'=>string|null, 'error_code'=>int|null]
 */

require_once __DIR__ . '/config.php';

class TelegramNotifier
{
    /** @var string Bot token (никогда не логировать) */
    private string $botToken;

    /** @var string chat_id получателя (менеджер) */
    private string $chatId;

    /** @var int Connect timeout (seconds) */
    private int $connectTimeout = 10;

    /** @var int Total request timeout (seconds) */
    private int $requestTimeout = 15;

    /** @var int Telegram message length limit */
    private int $maxMessageLength = 4000;

    /** @var string Telegram API base URL */
    private string $apiBaseUrl = 'https://api.telegram.org';

    /**
     * Конструктор.
     *
     * @param string $botToken Telegram Bot API token
     * @param string $chatId   ID чата получателя (например, 123456789)
     */
    public function __construct(string $botToken, string $chatId)
    {
        $this->botToken = $botToken;
        $this->chatId = $chatId;
    }

    /**
     * Отправить произвольное сообщение через Telegram Bot API.
     *
     * @param string $message   Текст сообщения
     * @param string $parseMode 'HTML' | 'Markdown' | 'MarkdownV2' | ''
     * @return array ['ok'=>bool, 'message_id'=>int|null, 'error'=>string|null, 'error_code'=>int|null]
     */
    public function send(string $message, string $parseMode = 'HTML'): array
    {
        if (!$this->isConfigured()) {
            return $this->errorResult(null, 'Telegram bot token or chat_id is not configured');
        }
        if (!$this->validateChatId($this->chatId)) {
            return $this->errorResult(null, 'Invalid chat_id format');
        }
        if ($message === '') {
            return $this->errorResult(null, 'Empty message');
        }

        // Усекаем сообщение под лимит Telegram (4096 — с запасом 4000)
        if (mb_strlen($message) > $this->maxMessageLength) {
            $message = mb_substr($message, 0, $this->maxMessageLength - 3) . '...';
        }

        $url = $this->apiBaseUrl . '/bot' . $this->botToken . '/sendMessage';
        $payload = [
            'chat_id'                  => $this->chatId,
            'text'                     => $message,
            'parse_mode'               => $parseMode,
            'disable_web_page_preview' => true,
        ];

        return $this->httpPost($url, $payload);
    }

    /**
     * Отправить уведомление о новом лиде.
     *
     * @param array $leadData Данные лида
     * @return array Результат send()
     */
    public function sendLeadNotification(array $leadData): array
    {
        $message = self::formatLeadMessage($leadData);
        return $this->send($message, 'HTML');
    }

    /**
     * Тестовое сообщение — проверка подключения.
     *
     * @return array
     */
    public function testConnection(): array
    {
        $testMsg = '<b>RCB AI</b> — тестовое сообщение'
            . "\n\n"
            . 'Telegram-уведомления настроены корректно.'
            . "\n"
            . 'Время: ' . htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $this->send($testMsg, 'HTML');
    }

    /**
     * Сформировать HTML-сообщение о лиде из данных.
     * Экранирует все пользовательские значения.
     *
     * @param array $lead
     * @return string HTML-сообщение
     */
    public static function formatLeadMessage(array $lead): string
    {
        $lines = [];

        $lines[] = '<b>Новый лид</b>';

        // Идентификация
        $name = self::esc($lead['name'] ?? '');
        $phone = self::esc($lead['phone'] ?? '');
        $email = self::esc($lead['email'] ?? '');
        if ($name !== '')  $lines[] = self::kv('Имя', $name);
        if ($phone !== '') $lines[] = self::kv('Телефон', self::phoneLink($phone));
        if ($email !== '') $lines[] = self::kv('Email', self::emailLink($email));

        // Бизнес-контекст
        $company  = self::esc($lead['company']  ?? '');
        $industry = self::esc($lead['industry'] ?? '');
        $city     = self::esc($lead['geography'] ?? $lead['city'] ?? '');
        $scale    = self::esc($lead['scale']    ?? '');
        if ($company !== '')  $lines[] = self::kv('Компания', $company);
        if ($industry !== '') $lines[] = self::kv('Ниша', $industry);
        if ($city !== '')     $lines[] = self::kv('Город', $city);
        if ($scale !== '')    $lines[] = self::kv('Масштаб', $scale);

        $lines[] = ''; // пустая строка-разделитель

        // Суть обращения
        $problem        = self::esc($lead['problem']        ?? '');
        $need           = self::esc($lead['need']           ?? '');
        $desiredResult  = self::esc($lead['desired_result'] ?? '');
        if ($problem !== '')       $lines[] = self::kv('Проблема', $problem);
        if ($need !== '')          $lines[] = self::kv('Потребность', $need);
        if ($desiredResult !== '') $lines[] = self::kv('Цель', $desiredResult);

        // Бюджет — только если указан
        $budget = self::esc($lead['budget'] ?? '');
        if ($budget !== '') $lines[] = self::kv('Бюджет', $budget);

        // Возражения — только если есть
        $objections = self::esc($lead['objections'] ?? '');
        if ($objections !== '') $lines[] = self::kv('Возражения', $objections);

        $lines[] = '';

        // Этап продажи
        $stage = self::esc($lead['stage'] ?? '');
        if ($stage !== '') $lines[] = self::kv('Этап', $stage);

        $nextStep = self::esc($lead['next_step'] ?? '');
        if ($nextStep !== '') $lines[] = self::kv('Следующий шаг', $nextStep);

        $lines[] = '';

        // Системные данные
        $leadId = self::esc($lead['id'] ?? '');
        $createdAt = self::esc($lead['created_at'] ?? '');
        $convId = self::esc($lead['conversation_id'] ?? '');
        if ($leadId !== '')    $lines[] = self::kv('Lead ID', $leadId);
        if ($createdAt !== '') $lines[] = self::kv('Создан', $createdAt);
        if ($convId !== '')    $lines[] = self::kv('Диалог', $convId);

        return implode("\n", $lines);
    }

    /**
     * Проверка, что и токен, и chat_id заданы.
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return $this->botToken !== '' && $this->chatId !== '';
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние методы
    // ─────────────────────────────────────────────────────────────

    /**
     * POST-запрос к Telegram API через cURL.
     *
     * @param string $url     URL endpoints
     * @param array  $payload Тело запроса (form-data)
     * @return array Стандартизованный результат
     */
    private function httpPost(string $url, array $payload): array
    {
        if (!function_exists('curl_init')) {
            return $this->errorResult(null, 'cURL extension not available');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return $this->errorResult(null, 'Failed to init cURL');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT        => $this->requestTimeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'RCB-AI-Notifier/1.0',
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        $curlErrNo = (int) curl_errno($ch);
        curl_close($ch);

        if ($response === false) {
            // cURL-ошибка (timeout, DNS, и т.д.) — НЕ раскрываем токен в сообщении
            return $this->errorResult($curlErrNo, 'Network error: ' . $curlErr);
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            return $this->errorResult($httpCode, 'Invalid JSON response from Telegram API');
        }

        $ok = !empty($data['ok']);
        if (!$ok) {
            $errCode = isset($data['error_code']) ? (int) $data['error_code'] : $httpCode;
            $errMsg  = isset($data['description']) ? (string) $data['description'] : 'Telegram API returned error';
            return $this->errorResult($errCode, $errMsg);
        }

        $messageId = null;
        if (isset($data['result']['message_id'])) {
            $messageId = (int) $data['result']['message_id'];
        }

        return [
            'ok'         => true,
            'message_id' => $messageId,
            'error'      => null,
            'error_code' => null,
        ];
    }

    /**
     * Стандартизованный результат ошибки.
     *
     * @param int|null    $code
     * @param string|null $msg
     * @return array
     */
    private function errorResult(?int $code, ?string $msg): array
    {
        return [
            'ok'         => false,
            'message_id' => null,
            'error'      => $msg,
            'error_code' => $code,
        ];
    }

    /**
     * Валидация формата chat_id.
     * Допускаются:
     *  - положительные целые (user/chat id: 123456789)
     *  - отрицательные целые (group chats: -100123456789)
     *  - @username (public channels/users)
     *
     * @param string $chatId
     * @return bool
     */
    private function validateChatId(string $chatId): bool
    {
        if ($chatId === '') {
            return false;
        }
        // @username (5-32 символа)
        if (preg_match('/^@[A-Za-z0-9_]{5,32}$/', $chatId)) {
            return true;
        }
        // Числовой chat_id (может быть отрицательным для групп)
        if (preg_match('/^-?\d{1,20}$/', $chatId)) {
            return true;
        }
        return false;
    }

    /**
     * Экранирование HTML-символов (защита от injection в Telegram HTML-mode).
     *
     * @param mixed $value
     * @return string
     */
    private static function esc($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Форматирование "ключ: значение" жирным ключом.
     *
     * @param string $key
     * @param string $value
     * @return string
     */
    private static function kv(string $key, string $value): string
    {
        return '<b>' . self::esc($key) . ':</b> ' . $value;
    }

    /**
     * Кликабельный tel:-линк для телефона.
     *
     * @param string $phone
     * @return string
     */
    private static function phoneLink(string $phone): string
    {
        $digits = preg_replace('/[^\d+]/', '', $phone);
        return '<a href="tel:' . self::esc($digits) . '">' . self::esc($phone) . '</a>';
    }

    /**
     * Кликабельный mailto:-линк для email.
     *
     * @param string $email
     * @return string
     */
    private static function emailLink(string $email): string
    {
        return '<a href="mailto:' . self::esc($email) . '">' . self::esc($email) . '</a>';
    }
}
