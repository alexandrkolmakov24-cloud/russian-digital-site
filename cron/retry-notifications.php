#!/usr/bin/env php
<?php
/**
 * RCB AI — Cron: обработка очереди уведомлений
 *
 * Запускать каждую минуту:
 *   * * * * * php /path/to/site/cron/retry-notifications.php
 *
 * Что делает:
 *   - Читает pending/retry уведомления из очереди (NotificationQueue::dequeue)
 *   - Загружает данные лида из LEADS_DIR
 *   - Отправляет через TelegramNotifier::sendLeadNotification
 *   - Помечает результат markSent / markFailed (с retry по backoff)
 *   - Лимит 10 уведомлений за запуск — защита от таймаута cron
 *
 * CLI-only. Безопасно запускать параллельно (state-переходы под flock).
 */

// CLI guard — скрипт нельзя вызывать через веб
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../rcb-ai/config.php';
require_once __DIR__ . '/../rcb-ai/storage.php';
require_once __DIR__ . '/../rcb-ai/notification_queue.php';
require_once __DIR__ . '/../rcb-ai/telegram_notifier.php';
require_once __DIR__ . '/../rcb-ai/lead_manager.php';

// Проверка конфигурации Telegram
if (!defined('TG_BOT_TOKEN') || TG_BOT_TOKEN === ''
    || !defined('TG_CHAT_ID') || TG_CHAT_ID === '') {
    echo date('Y-m-d H:i:s') . " Telegram not configured. "
        . "Set TG_BOT_TOKEN and TG_CHAT_ID in rcb-ai/config.php\n";
    exit(0);
}

$queue = new NotificationQueue();
$notifier = new TelegramNotifier(TG_BOT_TOKEN, TG_CHAT_ID);

// Для загрузки данных лида — нужен менеджер (conversationId не важен для cron)
$leadManager = new LeadManager('');

$processed = 0;
$sent = 0;
$failed = 0;
$maxPerRun = 10;

while ($processed < $maxPerRun) {
    $notif = $queue->dequeue();
    if ($notif === null) {
        break; // очередь пуста
    }
    $processed++;

    $leadId = $notif['lead_id'] ?? '';
    $leadData = $leadManager->getLead($leadId);
    if ($leadData === null) {
        // Файл лида удалён/не найден — отмечаем failed, чтобы не висело
        $queue->markFailed(
            $notif['id'],
            'lead_not_found',
            'Lead file missing: ' . $leadId
        );
        $failed++;
        continue;
    }

    $result = $notifier->sendLeadNotification($leadData);
    if (!empty($result['ok'])) {
        $queue->markSent($notif['id']);
        $sent++;
        $msg = sprintf(
            "[%s] SENT notif=%s lead=%s tg_msg_id=%s\n",
            date('Y-m-d H:i:s'),
            $notif['id'],
            $leadId,
            $result['message_id'] ?? '-'
        );
    } else {
        $queue->markFailed(
            $notif['id'],
            (string) ($result['error_code'] ?? 'unknown'),
            (string) ($result['error'] ?? 'Unknown error')
        );
        $failed++;
        $msg = sprintf(
            "[%s] FAILED notif=%s lead=%s code=%s err=%s\n",
            date('Y-m-d H:i:s'),
            $notif['id'],
            $leadId,
            $result['error_code'] ?? '-',
            $result['error'] ?? '-'
        );
    }

    // Пишем в лог уведомлений (для админки/мониторинга)
    $logFile = LOGS_DIR . '/notifications.log';
    if (is_dir(LOGS_DIR)) {
        @file_put_contents($logFile, $msg, FILE_APPEND | LOCK_EX);
    }
    echo $msg;
}

// Статистика в stdout для cron-логов
$summary = sprintf(
    "[%s] Processed: %d, Sent: %d, Failed: %d\n",
    date('Y-m-d H:i:s'),
    $processed,
    $sent,
    $failed
);
echo $summary;

exit(0);
