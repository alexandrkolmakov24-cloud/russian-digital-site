<?php
/**
 * RCB AI — Менеджер лидов v1.0
 *
 * Передача квалифицированных лидов менеджеру.
 * Создаёт структурированный лид из карточки клиента + этапа продажи,
 * сохраняет в LEADS_DIR, экспортирует в CSV, отправляет уведомление.
 *
 * Хранение: JSON в LEADS_DIR/lead_{id}.json
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/client_card.php';
require_once __DIR__ . '/sales_stages.php';
require_once __DIR__ . '/notification_queue.php';
require_once __DIR__ . '/telegram_notifier.php';

class LeadManager {

    private string $conversationId;

    public function __construct(string $conversationId) {
        $this->conversationId = $conversationId;
    }

    /**
     * Создать структурированный лид из карточки клиента и этапа продажи.
     *
     * @param ClientCard  $card
     * @param SalesStages $stages
     * @param array       $extra  Доп. данные от клиента: name, phone, email
     * @return array Данные лида (не сохранённые)
     */
    public function createLeadFromCard(ClientCard $card, SalesStages $stages, array $extra = []): array {
        $known = $card->getKnownFields();

        // Контакт: приоритет — то, что клиент ввёл явно в форме
        $name  = $this->cleanString($extra['name']  ?? ($known['name']    ?? ''), 200);
        $phone = $this->normalizePhone($extra['phone'] ?? ($known['contact'] ?? ''));
        $email = $this->cleanEmail($extra['email'] ?? '');

        // Если email не указан явно — пробуем найти в known.contact
        if ($email === '') {
            $contactField = $card->getField('contact');
            if ($contactField['status'] === 'known' && is_string($contactField['value'])) {
                if (filter_var($contactField['value'], FILTER_VALIDATE_EMAIL)) {
                    $email = $this->cleanEmail($contactField['value']);
                } elseif ($phone === '') {
                    $phone = $this->normalizePhone($contactField['value']);
                }
            }
        }

        // Сводка для менеджера — из карточки
        $summaryParts = [];
        if (!empty($known['industry']))           $summaryParts[] = 'Ниша: ' . $known['industry'];
        if (!empty($known['geography']))          $summaryParts[] = 'Город: ' . $known['geography'];
        if (!empty($known['scale']))              $summaryParts[] = 'Масштаб: ' . $known['scale'];
        if (!empty($known['current_situation']))  $summaryParts[] = 'Сейчас: ' . $known['current_situation'];
        if (!empty($known['problem']))            $summaryParts[] = 'Проблема: ' . $known['problem'];
        if (!empty($known['need']))               $summaryParts[] = 'Потребность: ' . $known['need'];
        if (!empty($known['desired_result']))     $summaryParts[] = 'Цель: ' . $known['desired_result'];
        if (!empty($known['budget']))             $summaryParts[] = 'Бюджет: ' . $known['budget'];
        if (!empty($known['objections']))         $summaryParts[] = 'Возражения: ' . $known['objections'];
        if (!empty($known['next_step']))          $summaryParts[] = 'Договорённость: ' . $known['next_step'];
        $summary = implode('; ', $summaryParts);

        $leadId = 'lead_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));

        return [
            'id'               => $leadId,
            'conversation_id'  => $this->conversationId,
            'name'             => $name,
            'phone'            => $phone,
            'email'            => $email,
            'company'          => $this->cleanString($known['company'] ?? '', 200),
            'industry'         => $this->cleanString($known['industry'] ?? '', 200),
            'geography'        => $this->cleanString($known['geography'] ?? '', 200),
            'scale'            => $this->cleanString($known['scale'] ?? '', 200),
            'problem'          => $this->cleanString($known['problem'] ?? '', 1000),
            'need'             => $this->cleanString($known['need'] ?? '', 1000),
            'desired_result'   => $this->cleanString($known['desired_result'] ?? '', 1000),
            'budget'           => $this->cleanString($known['budget'] ?? '', 200),
            'tools_used'       => $this->cleanString($known['tools_used'] ?? '', 500),
            'selection_criteria' => $this->cleanString($known['selection_criteria'] ?? '', 500),
            'objections'       => $this->cleanString($known['objections'] ?? '', 1000),
            'decision_maker'   => $this->cleanString($known['decision_maker'] ?? '', 200),
            'next_step'        => $this->cleanString($known['next_step'] ?? '', 500),
            'stage'            => $stages->getStage(),
            'stage_history'    => $stages->getStageHistory(),
            'summary'          => $this->cleanString($summary, 2000),
            'source'           => 'website_chat',
            'status'           => 'new',
            'transferred'      => false,
            'created_at'       => date('Y-m-d H:i:s'),
            'created_at_unix'  => time(),
        ];
    }

    /**
     * Сохранить лид в LEADS_DIR. Возвращает lead_id.
     */
    public function saveLead(array $leadData): string {
        if (!is_dir(LEADS_DIR)) {
            @mkdir(LEADS_DIR, 0750, true);
        }

        $leadId = $leadData['id'] ?? ('lead_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)));
        $leadData['id'] = $leadId;

        $file = LEADS_DIR . '/' . $leadId . '.json';
        $tmp  = $file . '.tmp';
        $json = json_encode($leadData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return '';
        }
        $written = file_put_contents($tmp, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json)) {
            @unlink($tmp);
            return '';
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return '';
        }

        // Также дописываем в CSV (для удобной выгрузки менеджеру)
        $this->appendCsv($leadData);

        // Сохранение в локальную CRM базу (сервер РФ, 152-ФЗ)
        $this->saveToCrmDb($leadData);

        // Постановка уведомления в очередь (асинхронная отправка через cron)
        $this->enqueueNotification($leadId, $leadData);

        return $leadId;
    }

    /**
     * Сохранение лида в локальную CRM базу (SQLite на сервере РФ).
     * Соответствует 152-ФЗ — данные не покидают территорию РФ.
     */
    private function saveToCrmDb(array $leadData): void {
        if (!defined('CRM_DB_HOST') || CRM_DB_HOST === '') {
            return;
        }
        if (!class_exists('CrmDb', false)) {
            require_once __DIR__ . '/crm_db.php';
        }
        try {
            $db = new CrmDb();
            $db->addLead($leadData);
        } catch (Throwable $e) {
            logError('CRM DB save error: ' . $e->getMessage());
        }
    }

    /**
     * Поставить уведомление менеджеру в очередь.
     * Если TG_CHAT_ID пустой — уведомление не ставится (логируем факт).
     *
     * @param string $leadId
     * @param array  $leadData
     * @return void
     */
    private function enqueueNotification(string $leadId, array $leadData): void {
        $chatId = defined('TG_CHAT_ID') ? TG_CHAT_ID : '';
        if ($chatId === '') {
            // Telegram не настроен — пишем в лог, чтобы не терять факт создания лида
            $logLine = sprintf(
                "[%s] [LEAD NO TG] id=%s — TG_CHAT_ID not configured, notification skipped\n",
                date('Y-m-d H:i:s'),
                $leadId
            );
            @file_put_contents(LOGS_DIR . '/leads_notifications.log', $logLine, FILE_APPEND | LOCK_EX);
            return;
        }

        try {
            $queue = new NotificationQueue();
            $queue->enqueue($leadId, 'telegram', $chatId, $leadData);
        } catch (Throwable $e) {
            // Не роняем сохранение лида из-за сбоя очереди
            $logLine = sprintf(
                "[%s] [NOTIF ENQUEUE ERROR] lead=%s err=%s\n",
                date('Y-m-d H:i:s'),
                $leadId,
                $e->getMessage()
            );
            @file_put_contents(LOGS_DIR . '/leads_notifications.log', $logLine, FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * Отметить лид как переданный менеджеру.
     */
    public function markTransferred(string $leadId): bool {
        $lead = $this->getLead($leadId);
        if ($lead === null) {
            return false;
        }
        $lead['transferred'] = true;
        $lead['status'] = 'transferred';
        $lead['transferred_at'] = date('Y-m-d H:i:s');
        $lead['transferred_at_unix'] = time();

        $file = LEADS_DIR . '/' . $leadId . '.json';
        $tmp  = $file . '.tmp';
        $json = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }
        $written = file_put_contents($tmp, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json)) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * Получить лид по ID.
     */
    public function getLead(string $leadId): ?array {
        // Валидация ID — защита от path traversal
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $leadId)) {
            return null;
        }
        $file = LEADS_DIR . '/' . $leadId . '.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        return $data;
    }

    /**
     * Все лиды (свежие первыми).
     */
    public function getAllLeads(): array {
        if (!is_dir(LEADS_DIR)) {
            return [];
        }
        $leads = [];
        foreach (glob(LEADS_DIR . '/lead_*.json') as $file) {
            if (!is_file($file)) continue;
            $raw = file_get_contents($file);
            if ($raw === false) continue;
            $data = json_decode($raw, true);
            if (is_array($data)) {
                $leads[] = $data;
            }
        }
        // Сортировка по убыванию времени создания
        usort($leads, function ($a, $b) {
            $ta = $a['created_at_unix'] ?? 0;
            $tb = $b['created_at_unix'] ?? 0;
            return $tb <=> $ta;
        });
        return $leads;
    }

    /**
     * Лиды, ожидающие передачи (transferred=false).
     */
    public function getPendingLeads(): array {
        $all = $this->getAllLeads();
        return array_values(array_filter($all, function ($l) {
            return empty($l['transferred']);
        }));
    }

    /**
     * Экспорт всех лидов в CSV (для менеджера).
     * Возвращает путь к CSV-файлу.
     */
    public function exportToCsv(): string {
        if (!is_dir(LEADS_DIR)) {
            @mkdir(LEADS_DIR, 0750, true);
        }
        $csvFile = LEADS_DIR . '/leads_export_' . date('Ymd_His') . '.csv';
        $fp = fopen($csvFile, 'w');
        if ($fp === false) {
            return '';
        }
        // BOM для корректного открытия в Excel
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, [
            'ID', 'Дата', 'Имя', 'Телефон', 'Email', 'Компания',
            'Ниша', 'Город', 'Масштаб', 'Проблема', 'Потребность',
            'Желаемый результат', 'Бюджет', 'Этап', 'Сводка',
            'Статус', 'Передан', 'Источник',
        ], ';');

        foreach ($this->getAllLeads() as $lead) {
            fputcsv($fp, [
                $lead['id'] ?? '',
                $lead['created_at'] ?? '',
                $lead['name'] ?? '',
                $lead['phone'] ?? '',
                $lead['email'] ?? '',
                $lead['company'] ?? '',
                $lead['industry'] ?? '',
                $lead['geography'] ?? '',
                $lead['scale'] ?? '',
                $lead['problem'] ?? '',
                $lead['need'] ?? '',
                $lead['desired_result'] ?? '',
                $lead['budget'] ?? '',
                $lead['stage'] ?? '',
                $lead['summary'] ?? '',
                $lead['status'] ?? '',
                !empty($lead['transferred']) ? 'да' : 'нет',
                $lead['source'] ?? '',
            ], ';');
        }
        fclose($fp);
        return $csvFile;
    }

    /**
     * Уведомление менеджера о новом лиде.
     *
     * Начиная с v2.0 фактическая отправка делегирована в NotificationQueue:
     * уведомление ставится в очередь в saveLead() и обрабатывается
     * cron-скриптом cron/retry-notifications.php. Этот метод сохранён для
     * обратной совместимости со старым API и всегда возвращает true.
     *
     * @param array $leadData
     * @return bool
     */
    public function sendNotification(array $leadData): bool {
        // Уведомление уже поставлено в очередь в saveLead() — здесь ничего не делаем.
        return true;
    }

    /**
     * Обработать очередь уведомлений: отправить все pending/retry через Telegram.
     *
     * Лимит на один запуск — 10 уведомлений (чтобы избежать таймаута).
     *
     * @param int $limit Максимум уведомлений за запуск (по умолч. 10)
     * @return array ['processed'=>int, 'sent'=>int, 'failed'=>int, 'skipped'=>int]
     */
    public function processNotificationQueue(int $limit = 10): array {
        $stats = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        $botToken = defined('TG_BOT_TOKEN') ? TG_BOT_TOKEN : '';
        $chatId   = defined('TG_CHAT_ID')   ? TG_CHAT_ID   : '';
        if ($botToken === '' || $chatId === '') {
            // Telegram не настроен — ничего не делаем (записи остаются pending до настройки)
            $stats['skipped'] = 1;
            return $stats;
        }

        $queue = new NotificationQueue();
        $notifier = new TelegramNotifier($botToken, $chatId);

        while ($stats['processed'] < $limit) {
            $notif = $queue->dequeue();
            if ($notif === null) {
                break;
            }
            $stats['processed']++;

            $leadId = $notif['lead_id'] ?? '';
            $leadData = $this->getLead($leadId);
            if ($leadData === null) {
                // Лид не найден (удалён?) — отмечаем failed, чтобы не зависало в очереди
                $queue->markFailed(
                    $notif['id'],
                    'lead_not_found',
                    'Lead file missing: ' . $leadId
                );
                $stats['failed']++;
                continue;
            }

            $result = $notifier->sendLeadNotification($leadData);
            if (!empty($result['ok'])) {
                $queue->markSent($notif['id']);
                $stats['sent']++;
            } else {
                $queue->markFailed(
                    $notif['id'],
                    (string) ($result['error_code'] ?? 'unknown'),
                    (string) ($result['error'] ?? 'Unknown error')
                );
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * Очистка старых лидов (по умолчанию старше 30 дней).
     */
    public static function cleanup(): void {
        if (!is_dir(LEADS_DIR)) {
            return;
        }
        $ttl = 30 * 86400; // 30 дней
        $cutoff = time() - $ttl;
        $count = 0;
        foreach (glob(LEADS_DIR . '/lead_*.json') as $file) {
            if (!is_file($file)) continue;
            $mtime = @filemtime($file);
            if ($mtime && $mtime < $cutoff) {
                @unlink($file);
                $count++;
            }
            if ($count >= 100) break;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние методы
    // ─────────────────────────────────────────────────────────────

    private function appendCsv(array $lead): void {
        $csvFile = LEADS_DIR . '/leads.csv';
        $csvExists = is_file($csvFile);
        $fp = fopen($csvFile, 'a');
        if ($fp === false) {
            return;
        }
        if (!$csvExists) {
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, [
                'ID', 'Дата', 'Имя', 'Телефон', 'Email', 'Компания',
                'Ниша', 'Город', 'Этап', 'Сводка', 'Статус', 'Источник',
            ], ';');
        }
        fputcsv($fp, [
            $lead['id'] ?? '',
            $lead['created_at'] ?? '',
            $lead['name'] ?? '',
            $lead['phone'] ?? '',
            $lead['email'] ?? '',
            $lead['company'] ?? '',
            $lead['industry'] ?? '',
            $lead['geography'] ?? '',
            $lead['stage'] ?? '',
            $lead['summary'] ?? '',
            $lead['status'] ?? '',
            $lead['source'] ?? '',
        ], ';');
        fclose($fp);
    }

    private function cleanString($value, int $maxLen): string {
        if (!is_string($value)) return '';
        $v = trim(strip_tags($value));
        if (mb_strlen($v) > $maxLen) {
            $v = mb_substr($v, 0, $maxLen);
        }
        return $v;
    }

    private function cleanEmail($value): string {
        $v = $this->cleanString($value, 254);
        if ($v === '') return '';
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) return '';
        return mb_strtolower($v);
    }

    private function normalizePhone($value): string {
        if (!is_string($value)) return '';
        $v = preg_replace('/[^\d+]/', '', $value);
        if (preg_match('/^8(\d{10})$/', $v, $m)) {
            return '+7' . $m[1];
        }
        if (preg_match('/^7(\d{10})$/', $v, $m)) {
            return '+7' . $m[1];
        }
        if (preg_match('/^\+7\d{10}$/', $v)) {
            return $v;
        }
        if (mb_strlen($v) >= 6 && mb_strlen($v) <= 20) {
            return $v;
        }
        return '';
    }
}

// Периодическая очистка
if (function_exists('mt_rand') && mt_rand(1, 200) === 1) {
    LeadManager::cleanup();
}
