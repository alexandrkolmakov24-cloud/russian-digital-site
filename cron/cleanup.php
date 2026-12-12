#!/usr/bin/env php
<?php
/**
 * RCB AI — Cron: ежедневная очистка старых данных
 *
 * Запускать ежедневно в 3:00 ночи:
 *   0 3 * * * php /path/to/site/cron/cleanup.php
 *
 * Что чистит:
 *   - Диалоги старше CONVERSATION_TTL (по умолч. 7 дней)
 *   - Карточки клиентов старше CONVERSATION_TTL
 *   - Уведомления sent/failed старше NOTIFICATION_RETENTION (30 дней)
 *   - Логи старше 30 дней
 *   - Кеш идемпотентности (req_*) старше 1 часа
 *   - Резервные копии лидов (*.bak) старше 30 дней
 *
 * CLI-only.
 */

// CLI guard
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../rcb-ai/config.php';
require_once __DIR__ . '/../rcb-ai/storage.php';
require_once __DIR__ . '/../rcb-ai/notification_queue.php';

$cleaned = 0;
$sections = [];

// 1) Диалоги старше CONVERSATION_TTL
$ttl = defined('CONVERSATION_TTL') ? (int) CONVERSATION_TTL : 604800;
$n = Storage::cleanupOld(CONVERSATIONS_DIR, $ttl);
$sections[] = "conversations (ttl={$ttl}s): {$n}";
$cleaned += $n;

// 2) Карточки клиентов старше CONVERSATION_TTL
$n = Storage::cleanupOld(CONVERSATIONS_DIR, $ttl, 'client_card_*');
$sections[] = "client_cards: {$n}";
$cleaned += $n;

// 3) Уведомления sent/failed старше NOTIFICATION_RETENTION
$retention = defined('NOTIFICATION_RETENTION') ? (int) NOTIFICATION_RETENTION : 2592000;
$queue = new NotificationQueue();
$n = $queue->cleanup($retention);
$sections[] = "notifications (retention={$retention}s): {$n}";
$cleaned += $n;

// 4) Логи старше 30 дней
$n = Storage::cleanupOld(LOGS_DIR, 2592000);
$sections[] = "logs (30d): {$n}";
$cleaned += $n;

// 5) Кеш идемпотентности (req_*) старше 1 часа
$n = Storage::cleanupOld(LOGS_DIR, 3600, 'req_*');
$sections[] = "idempotency_cache (1h): {$n}";
$cleaned += $n;

// 6) Резервные копии лидов (*.bak) старше 30 дней
$n = Storage::cleanupOld(LEADS_DIR, 2592000, '*.bak');
$sections[] = "lead_backups (30d): {$n}";
$cleaned += $n;

// 7) Старые CSV-экспорты (leads_export_*) старше 30 дней
$n = Storage::cleanupOld(LEADS_DIR, 2592000, 'leads_export_*');
$sections[] = "csv_exports (30d): {$n}";
$cleaned += $n;

$line = sprintf(
    "[%s] Cleaned %d files: %s\n",
    date('Y-m-d H:i:s'),
    $cleaned,
    implode(', ', $sections)
);
echo $line;

// Пишем в лог очистки
if (is_dir(LOGS_DIR)) {
    @file_put_contents(LOGS_DIR . '/cleanup.log', $line, FILE_APPEND | LOCK_EX);
}

exit(0);
