<?php
/**
 * RCB Admin — общий загрузчик и слой безопасности.
 *
 * Подключается в начале КАЖДОЙ страницы админ-панели.
 * Гарантирует:
 *   - безопасные параметры cookie сессии (httponly, samesite=Strict, secure на HTTPS);
 *   - строгий режим сессий (use_strict_mode);
 *   - проверку авторизации и idle-таймаута;
 *   - CSRF-токен в сессии и его верификацию на POST;
 *   - защиту от brute-force по IP (блок на ADMIN_BLOCK_DURATION после ADMIN_MAX_ATTEMPTS);
 *   - вспомогательные функции рендера шапки/подвала.
 *
 * ВАЖНО: сюда НЕ входят lead_manager / notification_queue — их подключают
 * страницы, которым они нужны, чтобы login.php не тянул лишний код.
 */

if (defined('ADMIN_AUTH_BOOTSTRAP')) {
    return;
}
define('ADMIN_AUTH_BOOTSTRAP', true);

require_once __DIR__ . '/../rcb-ai/config.php';
require_once __DIR__ . '/../rcb-ai/storage.php';

// ─────────────────────────────────────────────────────────────
// Безопасный старт сессии
// ─────────────────────────────────────────────────────────────
$adminSecure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') === 443);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,                  // cookie до закрытия браузера; idle-таймаут контролируем сами
        'path'     => '/',
        'httponly' => true,
        'secure'   => $adminSecure,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

// ─────────────────────────────────────────────────────────────
// IP клиента (REMOTE_ADDR — единственный надёжный источник без доверенного прокси)
// ─────────────────────────────────────────────────────────────
function admin_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    // базовая нормализация — только для хранения/логирования
    $ip = trim((string) $ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return '0.0.0.0';
    }
    return $ip;
}

// ─────────────────────────────────────────────────────────────
// Авторизация
// ─────────────────────────────────────────────────────────────
function admin_is_logged_in(): bool
{
    if (empty($_SESSION['admin_logged_in'])) {
        return false;
    }
    $last = $_SESSION['admin_last_activity'] ?? 0;
    if (time() - $last > ADMIN_SESSION_LIFETIME) {
        return false;
    }
    return true;
}

/**
 * Требовать авторизацию. Если не авторизован — редирект на login.php.
 * Вызывается в начале каждой защищённой страницы.
 */
function admin_require_auth(): void
{
    if (admin_is_logged_in()) {
        // продлеваем idle-таймаут при активности
        $_SESSION['admin_last_activity'] = time();
        return;
    }
    // чистим протухшую сессию
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    $here = $_SERVER['REQUEST_URI'] ?? '/admin/';
    // обрезаем query, чтобы не подмешивать старый next=
    $path = parse_url($here, PHP_URL_PATH);
    if ($path === false || $path === null) {
        $path = '/admin/';
    }
    header('Location: login.php?next=' . urlencode($path));
    exit;
}

/**
 * Полное уничтожение сессии (logout).
 */
function admin_destroy_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'],
            ]
        );
        session_destroy();
    }
}

// ─────────────────────────────────────────────────────────────
// CSRF
// ─────────────────────────────────────────────────────────────
function admin_csrf_token(): string
{
    if (empty($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf_token'];
}

/** HTML hidden-input с CSRF-токеном. */
function admin_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(admin_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/** Проверка CSRF-токена из POST (timing-safe). */
function admin_verify_csrf(): bool
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || $token === '') {
        return false;
    }
    $expected = $_SESSION['admin_csrf_token'] ?? '';
    if ($expected === '') {
        return false;
    }
    return hash_equals($expected, $token);
}

/**
 * Требовать POST + CSRF. При ошибке — короткий ответ 403 + выход.
 */
function admin_require_post_csrf(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo 'Метод не разрешён.';
        exit;
    }
    if (!admin_verify_csrf()) {
        http_response_code(403);
        echo 'Неверный CSRF-токен. Обновите страницу и повторите.';
        exit;
    }
}

// ─────────────────────────────────────────────────────────────
// Защита от brute-force (логи/admin_attempts.json)
// ─────────────────────────────────────────────────────────────
function admin_attempts_load(): array
{
    if (!is_file(ADMIN_ATTEMPTS_FILE)) {
        return [];
    }
    $data = Storage::readJson(ADMIN_ATTEMPTS_FILE);
    return is_array($data) ? $data : [];
}

function admin_attempts_save(array $data): bool
{
    return Storage::writeJsonLocked(ADMIN_ATTEMPTS_FILE, $data);
}

/**
 * Проверяет, заблокирован ли IP.
 * Возвращает ['blocked'=>bool, 'retry_after'=>int, 'attempts'=>int].
 */
function admin_is_blocked(string $ip): array
{
    if ($ip === '' || $ip === '0.0.0.0') {
        return ['blocked' => false, 'retry_after' => 0, 'attempts' => 0];
    }
    $all = admin_attempts_load();
    $rec = $all[$ip] ?? null;
    if (!is_array($rec)) {
        return ['blocked' => false, 'retry_after' => 0, 'attempts' => 0];
    }
    $failures = (int) ($rec['failures'] ?? 0);
    $blockedUntil = (int) ($rec['blocked_until'] ?? 0);

    if ($failures >= ADMIN_MAX_ATTEMPTS && $blockedUntil > time()) {
        return ['blocked' => true, 'retry_after' => $blockedUntil - time(), 'attempts' => $failures];
    }
    // блок истёк — сбрасываем
    if ($blockedUntil > 0 && $blockedUntil <= time()) {
        unset($all[$ip]);
        admin_attempts_save($all);
        return ['blocked' => false, 'retry_after' => 0, 'attempts' => 0];
    }
    return ['blocked' => false, 'retry_after' => 0, 'attempts' => $failures];
}

/** Увеличить счётчик неудачных попыток для IP. */
function admin_record_failure(string $ip): void
{
    if ($ip === '' || $ip === '0.0.0.0') {
        return;
    }
    Storage::atomicUpdate(ADMIN_ATTEMPTS_FILE, function ($old) use ($ip) {
        if (!is_array($old)) {
            $old = [];
        }
        $rec = $old[$ip] ?? ['failures' => 0, 'last_failure' => 0, 'blocked_until' => 0];
        $rec['failures']     = (int) ($rec['failures'] ?? 0) + 1;
        $rec['last_failure'] = time();
        if ($rec['failures'] >= ADMIN_MAX_ATTEMPTS) {
            $rec['blocked_until'] = time() + ADMIN_BLOCK_DURATION;
        }
        $old[$ip] = $rec;
        return $old;
    });
}

/** Сбросить счётчик попыток (после успешного входа). */
function admin_clear_attempts(string $ip): void
{
    if ($ip === '' || $ip === '0.0.0.0') {
        return;
    }
    Storage::atomicUpdate(ADMIN_ATTEMPTS_FILE, function ($old) use ($ip) {
        if (!is_array($old)) {
            $old = [];
        }
        unset($old[$ip]);
        return $old;
    });
}

// ─────────────────────────────────────────────────────────────
// HTML-хелперы
// ─────────────────────────────────────────────────────────────
function admin_e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Допустимые статусы лида. */
function admin_lead_statuses(): array
{
    return [
        'new'             => ['label' => 'Новый',              'cls' => 'st-new'],
        'in_progress'     => ['label' => 'В работе',           'cls' => 'st-progress'],
        'waiting_client'  => ['label' => 'Ожидает клиента',    'cls' => 'st-waiting'],
        'qualified'       => ['label' => 'Квалифицирован',     'cls' => 'st-qualified'],
        'transferred'     => ['label' => 'Передан',            'cls' => 'st-transferred'],
        'won'             => ['label' => 'Выигран',            'cls' => 'st-won'],
        'lost'            => ['label' => 'Проигран',           'cls' => 'st-lost'],
        'spam'            => ['label' => 'Спам',               'cls' => 'st-spam'],
    ];
}

function admin_status_badge(string $status): string
{
    $map = admin_lead_statuses();
    $info = $map[$status] ?? ['label' => $status ?: '—', 'cls' => 'st-default'];
    return '<span class="badge ' . $info['cls'] . '">' . admin_e($info['label']) . '</span>';
}

function admin_notif_badge(string $status): string
{
    $map = [
        'pending' => ['label' => 'В очереди',       'cls' => 'st-waiting'],
        'sending' => ['label' => 'Отправляется',    'cls' => 'st-progress'],
        'sent'    => ['label' => 'Отправлено',      'cls' => 'st-transferred'],
        'failed'  => ['label' => 'Ошибка',          'cls' => 'st-lost'],
        'retry'   => ['label' => 'Повтор',          'cls' => 'st-progress'],
    ];
    $info = $map[$status] ?? ['label' => $status ?: '—', 'cls' => 'st-default'];
    return '<span class="badge ' . $info['cls'] . '">' . admin_e($info['label']) . '</span>';
}

/**
 * Рендерит шапку админ-страницы: DOCTYPE, sidebar, начало content.
 * $active — ключ активного пункта меню (index|leads|conversations|export).
 */
function admin_render_header(string $title, string $active = ''): void
{
    $t = admin_e($title);
    $nav = [
        'index'         => ['index.php',          'Дашборд',     'dashboard'],
        'leads'         => ['leads.php',          'Лиды',        'leads'],
        'conversations' => ['conversations.php',  'Диалоги',     'conversations'],
        'export'        => ['export.php',         'Экспорт CSV', 'export'],
    ];
    $navHtml = '';
    foreach ($nav as $key => [$href, $label, $icon]) {
        $cls = ($active === $key) ? ' class="active"' : '';
        $navHtml .= '<a href="' . admin_e($href) . '"' . $cls . ' data-icon="' . $icon . '">'
            . admin_e($label) . '</a>';
    }
    $ip = admin_e(admin_ip());

    echo '<!DOCTYPE html>';
    echo '<html lang="ru">';
    echo '<head>';
    echo '<meta charset="UTF-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex, nofollow">';
    echo '<meta name="referrer" content="no-referrer">';
    echo '<title>' . $t . ' — RCB Admin</title>';
    echo '<link rel="stylesheet" href="assets/admin.css">';
    echo '</head>';
    echo '<body>';
    echo '<div class="layout">';
    echo '<aside class="sidebar">';
    echo '<div class="brand">RCB&nbsp;Admin</div>';
    echo '<nav class="main-nav">' . $navHtml . '</nav>';
    echo '<div class="sidebar-footer">';
    echo '<div class="ip">IP: ' . $ip . '</div>';
    echo '<a href="logout.php" class="logout">Выйти</a>';
    echo '</div>';
    echo '</aside>';
    echo '<main class="content">';
    echo '<header class="topbar"><h1>' . $t . '</h1></header>';
    echo '<div class="page">';
}

function admin_render_footer(): void
{
    echo '</div><!-- /.page -->';
    echo '</main><!-- /.content -->';
    echo '</div><!-- /.layout -->';
    echo '<script src="assets/admin.js"></script>';
    echo '</body>';
    echo '</html>';
}

/**
 * Рендерит небольшую "flash"-плашку (успех/ошибка) вверху страницы.
 */
function admin_render_alert(string $type, string $message): void
{
    // $type: success | error | warning
    echo '<div class="alert alert-' . admin_e($type) . '">' . admin_e($message) . '</div>';
}

// ─────────────────────────────────────────────────────────────
// Сохранение лида (атомарно, без правки LeadManager)
// ─────────────────────────────────────────────────────────────
function admin_save_lead(array $lead): bool
{
    $id = (string) ($lead['id'] ?? '');
    if ($id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
        return false;
    }
    $path = LEADS_DIR . '/' . $id . '.json';
    return Storage::writeJsonLocked($path, $lead);
}

/** Человекочитаемый лейбл статуса лида. */
function admin_status_label(string $status): string
{
    $map = admin_lead_statuses();
    return $map[$status]['label'] ?? ($status !== '' ? $status : '—');
}

/**
 * Безопасно прочитать conversation-файл по conversation_id.
 * Возвращает массив или null. Защита от path traversal через валидацию ID.
 */
function admin_read_conversation(?string $convId): ?array
{
    if ($convId === null || $convId === '') return null;
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $convId)) return null;
    $path = CONVERSATIONS_DIR . '/' . $convId . '.json';
    if (!is_file($path)) return null;
    return Storage::readJson($path);
}

/**
 * Безопасно прочитать файл карточки клиента по conversation_id.
 */
function admin_read_client_card(?string $convId): ?array
{
    if ($convId === null || $convId === '') return null;
    if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $convId)) return null;
    $path = CONVERSATIONS_DIR . '/client_card_' . $convId . '.json';
    if (!is_file($path)) return null;
    return Storage::readJson($path);
}
