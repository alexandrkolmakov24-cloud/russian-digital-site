<?php
/**
 * RCB Admin — Просмотр диалогов.
 *
 * Список файлов CONVERSATIONS_DIR/*.json (исключая client_card_* и sales_stage_*).
 * Поиск по conversation_id, раскрытие полной истории inline.
 */

require_once __DIR__ . '/auth.php';

admin_require_auth();

// Поиск
$search = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
if (mb_strlen($search) > 64) {
    $search = mb_substr($search, 0, 64);
}
$searchLower = mb_strtolower($search);

// Сбор диалогов
$convs = [];
if (is_dir(CONVERSATIONS_DIR)) {
    foreach (glob(CONVERSATIONS_DIR . '/*.json') as $file) {
        if (!is_file($file)) continue;
        $base = basename($file);
        // исключаем карточки клиентов и этапы продажи — они лежат в той же папке
        if (strpos($base, 'client_card_') === 0) continue;
        if (strpos($base, 'sales_stage_') === 0) continue;

        $data = Storage::readJson($file);
        if (!is_array($data) || empty($data['id'])) continue;
        if (!is_array($data['messages'] ?? null)) continue;

        $convs[] = $data;
    }
}

// Сортировка по updated_at desc
usort($convs, function ($a, $b) {
    $ta = (int) ($a['updated_at'] ?? 0);
    $tb = (int) ($b['updated_at'] ?? 0);
    return $tb <=> $ta;
});

// Фильтр по поиску
if ($searchLower !== '') {
    $convs = array_values(array_filter($convs, function ($c) use ($searchLower) {
        $id = mb_strtolower((string) ($c['id'] ?? ''));
        return mb_strpos($id, $searchLower) !== false;
    }));
}

// Пагинация — 25 на страницу
$perPage = 25;
$total = count($convs);
$page = isset($_GET['p']) ? (int) $_GET['p'] : 1;
if ($page < 1) $page = 1;
$totalPages = (int) ceil($total / $perPage);
if ($totalPages < 1) $totalPages = 1;
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;
$pageConvs = array_slice($convs, $offset, $perPage);

admin_render_header('Диалоги', 'conversations');
?>

<section class="card">
    <form method="get" action="conversations.php" class="filters filters-single">
        <label class="field field-grow">
            <span class="field-label">Поиск по ID диалога</span>
            <input type="text" name="q" value="<?php echo admin_e($search); ?>" placeholder="например, a1b2c3…" maxlength="64">
        </label>
        <div class="filter-actions">
            <button type="submit" class="btn btn-secondary">Найти</button>
            <a href="conversations.php" class="btn btn-ghost">Сбросить</a>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-head">
        <h2>Диалоги <span class="count">(<?php echo (int) $total; ?>)</span></h2>
    </div>

    <?php if (empty($pageConvs)): ?>
        <div class="empty">Диалоги не найдены.</div>
    <?php else: ?>
        <div class="conv-list">
            <?php foreach ($pageConvs as $conv):
                $cid = (string) ($conv['id'] ?? '');
                $messages = $conv['messages'] ?? [];
                $msgCount = count($messages);
                $firstMsg = $msgCount > 0 ? $messages[0] : null;
                $lastMsg  = $msgCount > 0 ? $messages[$msgCount - 1] : null;
                $lastTs = (int) ($lastMsg['timestamp'] ?? 0);
                $lastTime = $lastTs > 0 ? date('Y-m-d H:i:s', $lastTs) : '—';
                $preview = $firstMsg !== null ? trim((string) ($firstMsg['text'] ?? '')) : '';
                if (mb_strlen($preview) > 120) {
                    $preview = mb_substr($preview, 0, 120) . '…';
                }
            ?>
                <div class="conv-row">
                    <div class="conv-head" data-toggle="conv-<?php echo admin_e($cid); ?>" role="button" tabindex="0" aria-expanded="false">
                        <div class="conv-head-main">
                            <div class="conv-id mono"><?php echo admin_e($cid); ?></div>
                            <div class="conv-preview muted"><?php echo admin_e($preview ?: '(пустой диалог)'); ?></div>
                        </div>
                        <div class="conv-head-meta">
                            <span class="badge st-default"><?php echo (int) $msgCount; ?> сообщ.</span>
                            <span class="conv-time"><?php echo admin_e($lastTime); ?></span>
                            <span class="conv-chevron" aria-hidden="true">&rsaquo;</span>
                        </div>
                    </div>
                    <div class="conv-body" id="conv-<?php echo admin_e($cid); ?>" hidden>
                        <?php if ($msgCount === 0): ?>
                            <div class="empty-mini">Сообщений нет.</div>
                        <?php else: ?>
                            <?php foreach ($messages as $msg):
                                $role = $msg['role'] ?? 'user';
                                $text = (string) ($msg['text'] ?? '');
                                $ts   = (int) ($msg['timestamp'] ?? 0);
                                $timeStr = $ts > 0 ? date('Y-m-d H:i:s', $ts) : '—';
                            ?>
                                <div class="msg msg-<?php echo $role === 'user' ? 'user' : 'assistant'; ?>">
                                    <div class="msg-meta">
                                        <span class="msg-role"><?php echo $role === 'user' ? 'Клиент' : 'Бот'; ?></span>
                                        <span class="msg-time"><?php echo admin_e($timeStr); ?></span>
                                    </div>
                                    <div class="msg-text"><?php echo nl2br(admin_e($text)); ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="pagination">
                <?php echo admin_conv_pagination($page, $totalPages, $search); ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php
admin_render_footer();

// Локальная пагинация с сохранением поиска
function admin_conv_pagination(int $page, int $totalPages, string $search): string
{
    $base = $search !== '' ? '&q=' . urlencode($search) : '';
    $html = '';
    $prev = max(1, $page - 1);
    $next = min($totalPages, $page + 1);
    $html .= '<a class="pg' . ($page === 1 ? ' disabled' : '') . '" href="?p=' . $prev . $base . '">&laquo;</a>';
    $start = max(1, min($page - 2, $totalPages - 4));
    $end = min($totalPages, $start + 4);
    if ($start > 1) {
        $html .= '<a class="pg" href="?p=1' . $base . '">1</a>';
        if ($start > 2) $html .= '<span class="pg-ellipsis">…</span>';
    }
    for ($i = $start; $i <= $end; $i++) {
        $html .= '<a class="pg' . ($i === $page ? ' active' : '') . '" href="?p=' . $i . $base . '">' . $i . '</a>';
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<span class="pg-ellipsis">…</span>';
        $html .= '<a class="pg" href="?p=' . $totalPages . $base . '">' . $totalPages . '</a>';
    }
    $html .= '<a class="pg' . ($page === $totalPages ? ' disabled' : '') . '" href="?p=' . $next . $base . '">&raquo;</a>';
    return $html;
}
