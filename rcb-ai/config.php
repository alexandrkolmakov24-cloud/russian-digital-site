<?php
/**
 * RCB AI — Конфигурация (v2.3 — продакшн SpaceWeb + локальный хостинг)
 * Единый файл настроек для всех компонентов
 *
 * Изменения v2.3:
 * - Пути к папкам данных вынесены за пределы public_html (в ../rcb-ai-data)
 *   или настроены относительно корня проекта безопасно для продакшена
 * - Совместимость .htaccess с Apache 2.4+ (Require all denied)
 */

// ═══════════════════════════════════════════════════════════════
// CLOUDFLARE WORKER (прокси к Gemini — обходит блокировку РФ)
// ═══════════════════════════════════════════════════════════════
const WORKER_URL = 'https://api.konturbiz.online';
const WORKER_SECRET = 'OIzFzxh1nNWzwd2VLu/U+8U+Ja7G6qLJ1c6PG00lT1w=';
const WORKER_TIMEOUT_CONNECT = 10;
const WORKER_TIMEOUT_REQUEST = 30;

// ═══════════════════════════════════════════════════════════════
// GEMINI
// ═══════════════════════════════════════════════════════════════
const GEMINI_MODEL = 'gemini-3.5-flash-lite';
const GEMINI_TEMPERATURE = 0.7;
const GEMINI_MAX_TOKENS = 400;
const GEMINI_TOP_P = 0.9;

// ═══════════════════════════════════════════════════════════════
// TELEGRAM BOT (уведомления менеджера о новых лидах)
// ═══════════════════════════════════════════════════════════════
const TG_BOT_TOKEN = '';  // вставить при настройке webhook
const TG_WEBHOOK_SECRET = '';
const TG_CHAT_ID = '';  // ID чата менеджера в Telegram (напишите @userinfobot, чтобы получить свой ID)

// ═══════════════════════════════════════════════════════════════
// ПУТИ — относительно расположения config.php (public_html/rcb-ai)
// ═══════════════════════════════════════════════════════════════
const BASE_DIR = __DIR__;
const PUBLIC_ROOT_DIR = __DIR__ . '/..';
const DATA_DIR = __DIR__ . '/../rcb-ai-data';
const CONVERSATIONS_DIR = __DIR__ . '/conversations';
const LEADS_DIR = __DIR__ . '/leads';
const LOGS_DIR = __DIR__ . '/logs';
const NOTIFICATIONS_DIR = __DIR__ . '/../rcb-ai-data/notifications';

// ═══════════════════════════════════════════════════════════════
// ОЧЕРЕДЬ УВЕДОМЛЕНИЙ
// ═══════════════════════════════════════════════════════════════
const NOTIFICATION_MAX_ATTEMPTS = 5;
const NOTIFICATION_BACKOFF = [30, 60, 120, 300, 600]; // seconds
const NOTIFICATION_RETENTION = 2592000; // 30 days

// ═══════════════════════════════════════════════════════════════
// ЛИМИТЫ
// ═══════════════════════════════════════════════════════════════
const RATE_LIMIT_PER_HOUR = 1000;      // практически без ограничений
const RATE_LIMIT_PER_DAY = 10000;      // практически без ограничений
const CONVERSATION_TTL = 604800;       // TTL диалога — 7 дней
const MAX_HISTORY_MESSAGES = 16;       // сколько сообщений хранить в контексте Gemini
const TYPING_DELAY_MIN = 2000;         // минимальная пауза перед показом ответа (мс)
const TYPING_DELAY_MAX = 5000;         // максимальная пауза перед показом ответа (мс)

// ═══════════════════════════════════════════════════════════════
// КОНТАКТЫ
// ═══════════════════════════════════════════════════════════════
const PARTNER_NAME = 'Александр';
const PARTNER_EMAIL = 'rcbiz@konturbiz.ru';
const PARTNER_PHONE = '+7 950 970-09-16';
const SITE_URL = 'https://русскийцифровой.рф';

// ═══════════════════════════════════════════════════════════════
// ЛОКАЛЬНАЯ CRM — MySQL на сервере РФ (152-ФЗ)
// SpaceWeb: MySQL 8.4, порт 3308, socket
// ═══════════════════════════════════════════════════════════════
const CRM_DB_HOST = '127.0.0.1';
const CRM_DB_PORT = 3308;                 // SpaceWeb MySQL 8.4 — нестандартный порт
const CRM_DB_SOCKET = '/var/run/mysql8-container/mysqld.sock';
const CRM_DB_NAME = 'infokontu2';         // имя базы данных SpaceWeb
const CRM_DB_USER = 'infokontu2';         // логин базы = логин аккаунта
const CRM_DB_PASS = 'EZNY2R6ND@DgDTZ4';   // ПАРОЛЬ базы данных
const CRM_DB_CHARSET = 'utf8mb4';
const CRM_API_SECRET = '';                // секрет для внешних источников (парсер, userbot)

// ═══════════════════════════════════════════════════════════════
// БЕЗОПАСНОСТЬ — CORS
// На локалхосте разрешаем http://localhost и http://127.0.0.1
// ═══════════════════════════════════════════════════════════════
const ALLOWED_ORIGINS = [
    // Продакшн
    'https://русскийцифровой.рф',
    'https://xn--b1aladcb5ablegayu2a.xn--p1ai',
    'https://www.русскийцифровой.рф',
    // Локальный хостинг (OpenServer / XAMPP)
    'http://localhost',
    'http://127.0.0.1',
    'http://localhost:80',
    'http://localhost:8080',
    'http://127.0.0.1:8080',
    'http://russkiy-tsifrovoy',
];

// ═══════════════════════════════════════════════════════════════
// АДМИН-ПАНЕЛЬ — /admin/
// ВНИМАНИЕ: пароль по умолчанию "rcb-admin-2025" необходимо сменить
// после первого входа (перезаписать ADMIN_PASSWORD_HASH через
// password_hash('новый_пароль', PASSWORD_BCRYPT)).
// ═══════════════════════════════════════════════════════════════
const ADMIN_PASSWORD_HASH = '$2y$10$RdoOOcblqqJCzAghkLIfHuYJULcvwZqSYftkgtCyU5mxsFzbGqRO6';
const ADMIN_SESSION_LIFETIME = 3600;   // 1 час
const ADMIN_MAX_ATTEMPTS = 5;          // максимум неудачных попыток входа с одного IP
const ADMIN_BLOCK_DURATION = 900;      // 15 минут блокировки
const ADMIN_ATTEMPTS_FILE = LOGS_DIR . '/admin_attempts.json';

// Создаём папки если их нет
foreach ([CONVERSATIONS_DIR, LEADS_DIR, LOGS_DIR, NOTIFICATIONS_DIR] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
        // Защита от прямого доступа к JSON-файлам (Apache 2.2 и 2.4+)
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            $rules = "<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Deny from all
</IfModule>
";
            @file_put_contents($htaccess, $rules);
        }
    }
}
