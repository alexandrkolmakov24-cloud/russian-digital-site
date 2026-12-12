<?php
/**
 * RCB Admin — страница входа.
 *
 * POST: проверка CSRF, brute-force, password_verify() против ADMIN_PASSWORD_HASH.
 * Успех: session_regenerate_id(true), флаг авторизации, новый CSRF-токен,
 *        сброс счётчика попыток, редирект на index.php (или ?next=...).
 * Провал: инкремент счётчика попыток, показ ошибки.
 */

require_once __DIR__ . '/auth.php';

// Если уже авторизован — сразу на дашборд.
if (admin_is_logged_in()) {
    header('Location: index.php');
    exit;
}

$ip      = admin_ip();
$blocked = admin_is_blocked($ip);
$error   = '';
$warn    = '';

// Валидация параметра ?next= (защита от open redirect — только локальные пути).
$nextRaw = $_GET['next'] ?? '';
$nextPath = '';
if (is_string($nextRaw) && $nextRaw !== '') {
    // Допускаем только пути, начинающиеся с /admin/ или单纯的 имя *.php внутри /admin/.
    if (preg_match('#^/admin/[A-Za-z0-9_\-./]*$#', $nextRaw) && strpos($nextRaw, '..') === false) {
        $nextPath = $nextRaw;
    } elseif (preg_match('/^[A-Za-z0-9_\-]+\.php(\?.*)?$/', $nextRaw)) {
        $nextPath = $nextRaw;
    }
}
$nextQuery = $nextPath !== '' ? '?next=' . urlencode($nextPath) : '';

// Обработка формы входа.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Сначала CSRF (даже если IP заблокирован — не раскрываем это через форму без CSRF).
    if (!admin_verify_csrf()) {
        $error = 'Сессия истекла или отправлена некорректная форма. Обновите страницу.';
    } elseif ($blocked['blocked']) {
        // Не даём новых попыток во время блокировки.
        $mins = (int) ceil($blocked['retry_after'] / 60);
        $error = 'Слишком много неудачных попыток. Вход заблокирован на '
            . $mins . ' ' . ($mins === 1 ? 'минуту' : 'минут') . '.';
    } else {
        $password = $_POST['password'] ?? '';
        if (!is_string($password)) {
            $password = '';
        }

        // password_verify принимает $2y$, $2b$, $2a$ — наш хеш совместим.
        $ok = (ADMIN_PASSWORD_HASH !== '')
            && password_verify($password, ADMIN_PASSWORD_HASH);

        if ($ok) {
            // Защита от session fixation: регенерируем ID, удаляем старый.
            session_regenerate_id(true);

            $_SESSION['admin_logged_in']       = true;
            $_SESSION['admin_last_activity']   = time();
            $_SESSION['admin_login_at']        = time();
            $_SESSION['admin_csrf_token']      = bin2hex(random_bytes(32));
            $_SESSION['admin_ip']              = $ip;

            // Сброс счётчика неудач.
            admin_clear_attempts($ip);

            // Редирект на целевую страницу или на дашборд.
            $dest = $nextPath !== '' ? $nextPath : 'index.php';
            header('Location: ' . $dest);
            exit;
        } else {
            admin_record_failure($ip);
            $attempts = admin_is_blocked($ip);
            $left = max(0, ADMIN_MAX_ATTEMPTS - $attempts['attempts']);

            if ($attempts['blocked']) {
                $mins = (int) ceil($attempts['retry_after'] / 60);
                $error = 'Неверный пароль. Достигнут лимит попыток — вход заблокирован на '
                    . $mins . ' ' . ($mins === 1 ? 'минуту' : 'минут') . '.';
            } elseif ($left > 0) {
                $error = 'Неверный пароль. Осталось попыток: ' . $left . '.';
            } else {
                $error = 'Неверный пароль. Попытки исчерпаны — вход временно заблокирован.';
            }
        }
    }
}

// Пере-проверка блокировки для отображения (после возможной записи).
$blockedNow = admin_is_blocked($ip);
if ($blockedNow['blocked']) {
    $mins = (int) ceil($blockedNow['retry_after'] / 60);
    $warn = 'Вход с вашего IP временно заблокирован. Осталось: ' . $mins . ' '
        . ($mins === 1 ? 'минута' : 'минут') . '.';
}
$csrf = admin_csrf_token();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Вход — RCB Admin</title>
<link rel="stylesheet" href="assets/admin.css">
</head>
<body class="login-body">
<div class="login-card">
    <div class="login-brand">RCB Admin</div>
    <div class="login-subtitle">Панель управления чат-ботом</div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-error"><?php echo admin_e($error); ?></div>
    <?php endif; ?>
    <?php if ($warn !== ''): ?>
        <div class="alert alert-warning"><?php echo admin_e($warn); ?></div>
    <?php endif; ?>

    <form method="post" action="login.php<?php echo $nextQuery !== '' ? admin_e($nextQuery) : ''; ?>" autocomplete="off" class="login-form">
        <input type="hidden" name="csrf_token" value="<?php echo admin_e($csrf); ?>">

        <label class="field">
            <span class="field-label">Пароль</span>
            <input type="password" name="password" id="password"
                   autocomplete="current-password"
                   required autofocus
                   maxlength="256"
                   inputmode="text">
        </label>

        <button type="submit" class="btn btn-primary btn-block"<?php echo $blockedNow['blocked'] ? ' disabled' : ''; ?>>
            Войти
        </button>
    </form>

    <div class="login-hint">
        Доступ только для администраторов. Все попытки входа логируются.
    </div>
</div>
</body>
</html>
