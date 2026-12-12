<?php
/**
 * Тестовый скрипт диагностики v2.2
 * Запустите: http://localhost/test-chat.php
 * Проверяет: PHP-версию, расширения, папки, конфиг, воркер, систему знаний.
 */

require_once __DIR__ . '/rcb-ai/config.php';
require_once __DIR__ . '/rcb-ai/ai-engine.php';
require_once __DIR__ . '/rcb-ai/knowledge.php';
require_once __DIR__ . '/rcb-ai/conversation.php';

header('Content-Type: text/html; charset=utf-8');

$tests = [];
$okCount = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $tests, $okCount;
    $tests[] = [
        'name' => $name,
        'status' => $ok ? 'OK' : 'FAIL',
        'detail' => $detail,
    ];
    if ($ok) $okCount++;
}

// 1. PHP версия
check(
    'PHP версия',
    PHP_VERSION_ID >= 80100,
    'PHP ' . PHP_VERSION . ' (требуется 8.1+)'
);

// 2. Расширения
$exts = ['curl', 'json', 'mbstring'];
foreach ($exts as $ext) {
    check("Расширение $ext", extension_loaded($ext), phpversion($ext) ?: 'loaded');
}

// 3. Константы
check('WORKER_URL задан', defined('WORKER_URL') && WORKER_URL !== '', WORKER_URL ?: 'пусто');
check('WORKER_SECRET задан', defined('WORKER_SECRET') && WORKER_SECRET !== '', strlen(WORKER_SECRET) . ' символов');
check('GEMINI_MODEL', GEMINI_MODEL === 'gemini-2.5-flash-lite', GEMINI_MODEL);

// 4. Папки
$dirs = [CONVERSATIONS_DIR, LEADS_DIR, LOGS_DIR];
foreach ($dirs as $dir) {
    $name = basename($dir);
    $writable = is_dir($dir) && is_writable($dir);
    check("Папка $name", $writable, $writable ? 'доступна для записи' : 'недоступна');
}

// 5. Системный промпт
$prompt = Knowledge::getSystemPrompt();
check('Системный промпт', mb_strlen($prompt) > 500, mb_strlen($prompt) . ' символов');

// Проверка ключевых правил в промпте
check('Запрет повторного приветствия', strpos($prompt, 'НЕ повторяй приветствие') !== false);
check('Запрет markdown', strpos($prompt, 'Без markdown-разметки') !== false);
check('Контекст RC CITY', strpos($prompt, 'RC CITY') !== false);

// 6. Быстрый ответ
$qa = Knowledge::findQuickAnswer('привет', []);
check('Быстрый ответ на «привет»', $qa !== null, mb_substr($qa ?? '', 0, 60));

// Не должен срабатывать когда есть контекст бизнеса
$qa2 = Knowledge::findQuickAnswer('как подключить', [['role' => 'user', 'text' => 'у меня кофейня']]);
check('Не срабатывает при контексте бизнеса', $qa2 === null, $qa2 === null ? 'правильно (вернёт Gemini)' : 'сработал — ошибка');

// 7. Воркер — пинг
$ai = new AIEngine();
$history = [
    ['role' => 'user', 'text' => 'Скажи просто слово «тест»'],
];
$result = $ai->generate($history, 'local test');
check(
    'Cloudflare Worker / Gemini',
    $result['ok'] === true,
    $result['ok'] ? ('ответ: ' . mb_substr($result['text'], 0, 80)) : ($result['error'] ?? 'неизвестная ошибка')
);

// 8. Сохранение диалога
$conv = new Conversation(null);
$conv->addMessage('user', 'тест сообщение');
$conv->addMessage('assistant', 'тест ответ');
$id = $conv->getId();
check('Создание диалога', strlen($id) === 32, 'ID: ' . $id);

// Загрузим обратно
$conv2 = new Conversation($id);
check('Загрузка диалога', $conv2->count() === 2, $conv2->count() . ' сообщений');

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>RCB Chat — Диагностика v2.2</title>
    <style>
        body { font: 14px/1.6 'Segoe UI', system-ui, sans-serif; max-width: 800px; margin: 40px auto; padding: 0 20px; color: #333; }
        h1 { color: #d32f2f; border-bottom: 2px solid #d32f2f; padding-bottom: 10px; }
        .summary { padding: 15px; border-radius: 8px; margin: 20px 0; }
        .summary.ok { background: #e8f5e9; border: 1px solid #4caf50; }
        .summary.fail { background: #ffebee; border: 1px solid #f44336; }
        .test { padding: 10px 15px; border-radius: 6px; margin: 6px 0; display: flex; justify-content: space-between; align-items: center; gap: 10px; background: #f5f5f5; }
        .test .status { font-weight: 700; padding: 2px 10px; border-radius: 4px; color: #fff; white-space: nowrap; }
        .test .status.OK { background: #4caf50; }
        .test .status.FAIL { background: #f44336; }
        .test .name { font-weight: 500; }
        .test .detail { color: #666; font-size: 12px; }
        .nav { margin-top: 20px; }
        .nav a { display: inline-block; padding: 10px 20px; background: #d32f2f; color: #fff; text-decoration: none; border-radius: 6px; margin-right: 10px; }
        .nav a:hover { background: #b71c1c; }
    </style>
</head>
<body>
    <h1>RCB Chat — Диагностика v2.2</h1>

    <div class="summary <?= $okCount === count($tests) ? 'ok' : 'fail' ?>">
        Пройдено тестов: <strong><?= $okCount ?> / <?= count($tests) ?></strong>
        <?= $okCount === count($tests) ? '✓ Всё OK, можно открывать чат!' : '✗ Есть ошибки — см. детали ниже' ?>
    </div>

    <?php foreach ($tests as $t): ?>
        <div class="test">
            <div>
                <div class="name"><?= htmlspecialchars($t['name']) ?></div>
                <?php if ($t['detail']): ?>
                    <div class="detail"><?= htmlspecialchars($t['detail']) ?></div>
                <?php endif; ?>
            </div>
            <span class="status <?= $t['status'] ?>"><?= $t['status'] ?></span>
        </div>
    <?php endforeach; ?>

    <div class="nav">
        <a href="/">← На главную сайта</a>
        <a href="/index-chat.html">Открыть тест чата →</a>
    </div>
</body>
</html>
