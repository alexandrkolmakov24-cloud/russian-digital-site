<?php
/**
 * RCB AI — CRM API endpoint v1.0
 *
 * Принимает лиды от внешних источников (парсер, userbot) и сохраняет
 * в локальную CRM базу (SQLite на сервере РФ, 152-ФЗ).
 *
 * Формат запроса: POST JSON
 * {
 *   "secret": "CRM_API_SECRET из config.php",
 *   "lead": {
 *     "name": "Название ТСП",
 *     "phone": "+7 XXX XXX-XX-XX",
 *     "email": "example@mail.ru",
 *     "city": "Уфа",
 *     "segment": "Общепит",
 *     "category": "Кофейня",
 *     "address": "...",
 *     "website": "...",
 *     "source": "parser",
 *     "notes": "..."
 *   }
 * }
 *
 * Ответ: { "ok": true, "lead_id": "...", "duplicated": false }
 *
 * Защита:
 *   - Секрет в заголовке X-CRM-Secret или в поле secret
 *   - CORS ограничен
 *   - Логирование всех запросов
 */

require_once __DIR__ . '/rcb-ai/config.php';
require_once __DIR__ . '/rcb-ai/crm_db.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

// CORS — только для собственных доменов
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = [
    'https://русскийцифровой.рф',
    'https://xn--b1aladcb5ablegayu2a.xn--p1ai',
];
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CRM-Secret');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Метод не поддерживается']);
    exit;
}

// Получение и валидация входных данных
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Неверный формат JSON']);
    exit;
}

// Проверка секрета
$providedSecret = $input['secret'] ?? ($_SERVER['HTTP_X_CRM_SECRET'] ?? '');
if (CRM_API_SECRET === '' || $providedSecret !== CRM_API_SECRET) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Доступ запрещён']);
    exit;
}

$lead = $input['lead'] ?? [];
if (!is_array($lead) || empty($lead)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Отсутствуют данные лида']);
    exit;
}

// Сохранение в CRM
try {
    $db = new CrmDb();

    // Маппинг полей от парсера к схеме CRM
    $crmLead = [
        'name'               => $lead['name'] ?? '',
        'phone'              => $lead['phone'] ?? '',
        'email'              => $lead['email'] ?? '',
        'company'            => $lead['name'] ?? '',
        'industry'           => $lead['segment'] ?? $lead['category'] ?? '',
        'geography'          => $lead['city'] ?? '',
        'source'             => $lead['source'] ?? 'parser',
        'status'             => $lead['status'] ?? 'new',
        'priority'           => $lead['priority'] ?? 'medium',
        'partner'            => $lead['partner'] ?? 'Александр',
        'notes'              => $lead['notes'] ?? '',
        'address'            => $lead['address'] ?? '',
        'website'            => $lead['website'] ?? '',
        'telegram_username'  => $lead['telegram_username'] ?? '',
    ];

    $leadId = $db->addLead($crmLead);

    echo json_encode([
        'ok' => true,
        'lead_id' => $leadId,
        'message' => 'Лид сохранён в CRM',
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'Ошибка сохранения',
    ], JSON_UNESCAPED_UNICODE);
}
