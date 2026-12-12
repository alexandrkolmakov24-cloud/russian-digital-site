<?php
/**
 * RCB Admin — выход: уничтожение сессии и редирект на login.php.
 */

require_once __DIR__ . '/auth.php';

// Независимо от состояния авторизации — уничтожаем сессию.
admin_destroy_session();

header('Location: login.php');
exit;
