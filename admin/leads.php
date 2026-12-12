<?php
/**
 * RCB Admin — Список лидов.
 *
 * GET: фильтры (search, status, date_from, date_to, industry), пагинация 20/стр, сортировка по дате desc.
 * POST: смена статуса лида, ручной retry уведомления (оба с CSRF).
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../rcb-ai/lead_manager.php';
require_once __DIR__ . '/../rcb-ai/notification_queue.php';

admin_require_auth();

$lm    = new LeadManager('');
$queue = new NotificationQueue();

// ─────────────────────────────────────────────────────────────
// Обработка POST-действий (PRG: после действия — редирект с flash)
// ─────────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    admin_require_post_csrf();

    $action  = $_POST['action'] ?? '';
    $leadId  = $_POST['lead_id'] ?? '';
    // Валидация lead_id — как в LeadManager::getLead
    if (!is_string($leadId) || !preg_match('/^[A-Za-z0-9_-]+$/', $leadId)) {
        $leadId = '';
    }

    $flash = ['type' => 'error', 'message' => 'Неизвестное действие.'];

    if ($leadId !== '') {
        if ($action === 'change_status') {
            $newStatus = $_POST['status'] ?? '';
            $allowed = array_keys(admin_lead_statuses());
            if (in_array($newStatus, $allowed, true)) {
                $lead = $lm->getLead($leadId);
                if ($lead !== null) {
                    $lead['status'] = $newStatus;
                    $lead['status_changed_at'] = date('Y-m-d H:i:s');
                    if (admin_save_lead($lead)) {
                        $flash = ['type' => 'success', 'message' => 'Статус лида обновлён: ' . admin_status_label($newStatus)];
                    } else {
                        $flash = ['type' => 'error', 'message' => 'Не удалось сохранить лид (ошибка записи).'];
                    }
                } else {
                    $flash = ['type' => 'error', 'message' => 'Лид не найден.'];
                }
            } else {
                $flash = ['type' => 'error', 'message' => 'Недопустимый статус.'];
            }
        } elseif ($action === 'retry_notification') {
            $notif = $queue->getByLead($leadId);
            if ($notif !== null) {
                if (in_array($notif['status'] ?? '', ['failed', 'sent', 'pending', 'retry', 'sending'], true)) {
                    if ($queue->retry($notif['id'])) {
                        $flash = ['type' => 'success', 'message' => 'Уведомление поставлено в очередь на повторную отправку.'];
                    } else {
                        $flash = ['type' => 'error', 'message' => 'Не удалось сбросить уведомление.'];
                    }
                } else {
                    $flash = ['type' => 'warning', 'message' => 'Уведомление не требует повторной отправки.'];
                }
            } else {
                $flash = ['type' => 'warning', 'message' => 'Уведомление для этого лида не найдено (возможно, Telegram не настроен).'];
            }
        }
    }

    $_SESSION['admin_flash'] = $flash;
    // Возврат к тому же набору фильтров.
    header('Location: leads.php' . admin_build_return_query());
    exit;
}

// Flash из сессии (после PRG)
$flash = null;
if (!empty($_SESSION['admin_flash'])) {
    $flash = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
}

// ─────────────────────────────────────────────────────────────
// Фильтры (GET)
// ─────────────────────────────────────────────────────────────
$search    = admin_trim_get('search');
$status    = admin_trim_get('status');
$dateFrom  = admin_trim_get('date_from');
$dateTo    = admin_trim_get('date_to');
$industry  = admin_trim_get('industry');

$statuses = admin_lead_statuses();

$allLeads = $lm->getAllLeads();

// Список ниш для фильтра
$industries = [];
foreach ($allLeads as $l) {
    $ind = trim((string) ($l['industry'] ?? ''));
    if ($ind !== '') {
        $industries[$ind] = true;
    }
}
ksort($industries);

// Применяем фильтры
$filtered = [];
$dfStart = ($dateFrom !== '') ? $dateFrom . ' 00:00:00' : '';
$dfEnd   = ($dateTo   !== '') ? $dateTo   . ' 23:59:59' : '';
$searchLower = mb_strtolower($search);

foreach ($allLeads as $l) {
    if ($status !== '' && ($l['status'] ?? '') !== $status) continue;
    if ($industry !== '' && ($l['industry'] ?? '') !== $industry) continue;
    $created = (string) ($l['created_at'] ?? '');
    if ($dfStart !== '' && strcmp($created, $dfStart) < 0) continue;
    if ($dfEnd !== '' && strcmp($created, $dfEnd) > 0) continue;
    if ($searchLower !== '') {
        $hay = mb_strtolower(
            ($l['name'] ?? '') . ' ' . ($l['phone'] ?? '') . ' ' . ($l['company'] ?? '')
            . ' ' . ($l['email'] ?? '')
        );
        if (mb_strpos($hay, $searchLower) === false) continue;
    }
    $filtered[] = $l;
}

// Пагинация — 20 на страницу
$perPage = 20;
$totalFiltered = count($filtered);
$page = isset($_GET['p']) ? (int) $_GET['p'] : 1;
if ($page < 1) $page = 1;
$totalPages = (int) ceil($totalFiltered / $perPage);
if ($totalPages < 1) $totalPages = 1;
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;
$pageLeads = array_slice($filtered, $offset, $perPage);

// Карта уведомлений для текущей страницы (lead_id => notif)
$notifMap = [];
foreach ($pageLeads as $l) {
    $lid = (string) ($l['id'] ?? '');
    if ($lid === '') continue;
    $notif = $queue->getByLead($lid);
    if ($notif !== null) {
        $notifMap[$lid] = $notif;
    }
}

admin_render_header('Лиды', 'leads');

if ($flash !== null) {
    admin_render_alert($flash['type'], $flash['message']);
}
?>

<section class="card">
    <form method="get" action="leads.php" class="filters">
        <div class="filters-row">
            <label class="field field-grow">
                <span class="field-label">Поиск</span>
                <input type="text" name="search" value="<?php echo admin_e($search); ?>"
                       placeholder="Имя, телефон, компания, email" maxlength="200">
            </label>
            <label class="field">
                <span class="field-label">Статус</span>
                <select name="status">
                    <option value="">Все</option>
                    <?php foreach ($statuses as $key => $info): ?>
                        <option value="<?php echo admin_e($key); ?>"<?php echo $status === $key ? ' selected' : ''; ?>>
                            <?php echo admin_e($info['label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="field">
                <span class="field-label">Ниша</span>
                <select name="industry">
                    <option value="">Все</option>
                    <?php foreach (array_keys($industries) as $ind): ?>
                        <option value="<?php echo admin_e($ind); ?>"<?php echo $industry === $ind ? ' selected' : ''; ?>>
                            <?php echo admin_e($ind); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <div class="filters-row">
            <label class="field">
                <span class="field-label">Дата с</span>
                <input type="date" name="date_from" value="<?php echo admin_e($dateFrom); ?>" max="2999-12-31">
            </label>
            <label class="field">
                <span class="field-label">Дата по</span>
                <input type="date" name="date_to" value="<?php echo admin_e($dateTo); ?>" max="2999-12-31">
            </label>
            <div class="filter-actions">
                <button type="submit" class="btn btn-secondary">Применить</button>
                <a href="leads.php" class="btn btn-ghost">Сбросить</a>
            </div>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-head">
        <h2>Лиды <span class="count">(<?php echo (int) $totalFiltered; ?>)</span></h2>
        <a href="export.php" class="link-more">Экспорт в CSV &rarr;</a>
    </div>

    <?php if (empty($pageLeads)): ?>
        <div class="empty">Лиды не найдены.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Дата</th>
                        <th>Имя</th>
                        <th>Телефон</th>
                        <th>Компания</th>
                        <th>Ниша</th>
                        <th>Статус</th>
                        <th>Этап</th>
                        <th>Уведомление</th>
                        <th class="col-actions">Действия</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($pageLeads as $lead):
                    $lid = (string) ($lead['id'] ?? '');
                    $notif = $notifMap[$lid] ?? null;
                ?>
                    <tr>
                        <td class="td-date"><?php echo admin_e($lead['created_at'] ?? '—'); ?></td>
                        <td><a href="lead.php?id=<?php echo admin_e($lid); ?>" class="lead-link"><?php echo admin_e($lead['name'] ?: '—'); ?></a></td>
                        <td class="copyable" data-copy="<?php echo admin_e($lead['phone'] ?? ''); ?>"><?php echo admin_e($lead['phone'] ?: '—'); ?></td>
                        <td><?php echo admin_e($lead['company'] ?: '—'); ?></td>
                        <td><?php echo admin_e($lead['industry'] ?: '—'); ?></td>
                        <td><?php echo admin_status_badge((string) ($lead['status'] ?? '')); ?></td>
                        <td><?php echo admin_e($lead['stage'] ?: '—'); ?></td>
                        <td>
                            <?php if ($notif !== null): ?>
                                <?php echo admin_notif_badge((string) ($notif['status'] ?? '')); ?>
                                <?php if (($notif['status'] ?? '') === 'failed'): ?>
                                    <div class="mini-error"><?php echo admin_e(mb_substr((string) ($notif['last_error'] ?? ''), 0, 60)); ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="col-actions">
                            <a href="lead.php?id=<?php echo admin_e($lid); ?>" class="btn btn-sm">Открыть</a>
                            <form method="post" action="leads.php" class="inline-form" data-confirm="Сменить статус лида?">
                                <?php echo admin_csrf_field(); ?>
                                <input type="hidden" name="action" value="change_status">
                                <input type="hidden" name="lead_id" value="<?php echo admin_e($lid); ?>">
                                <select name="status" class="select-sm" data-autosubmit="1">
                                    <option value="" disabled selected>Статус…</option>
                                    <?php foreach ($statuses as $key => $info): ?>
                                        <option value="<?php echo admin_e($key); ?>"<?php echo ($lead['status'] ?? '') === $key ? ' disabled' : ''; ?>>
                                            <?php echo admin_e($info['label']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                            <?php if ($notif !== null && in_array($notif['status'] ?? '', ['failed', 'sent'], true)): ?>
                                <form method="post" action="leads.php" class="inline-form" data-confirm="Отправить уведомление повторно?">
                                    <?php echo admin_csrf_field(); ?>
                                    <input type="hidden" name="action" value="retry_notification">
                                    <input type="hidden" name="lead_id" value="<?php echo admin_e($lid); ?>">
                                    <button type="submit" class="btn btn-sm btn-warn">Retry</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="pagination">
                <?php echo admin_pagination($page, $totalPages, $_GET); ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php
admin_render_footer();


// ─────────────────────────────────────────────────────────────
// Локальные вспомогательные функции (только для этой страницы)
// ─────────────────────────────────────────────────────────────

/** Безопасно прочитать строковый GET-параметр. */
function admin_trim_get(string $key): string
{
    $v = $_GET[$key] ?? '';
    if (!is_string($v)) return '';
    $v = trim($v);
    if (mb_strlen($v) > 200) {
        $v = mb_substr($v, 0, 200);
    }
    return $v;
}

/** Сбор query-строки для возврата после POST (только фильтры, без p). */
function admin_build_return_query(): string
{
    $params = [];
    foreach (['search', 'status', 'date_from', 'date_to', 'industry'] as $k) {
        $v = admin_trim_get($k);
        if ($v !== '') {
            $params[$k] = $v;
        }
    }
    if (empty($params)) return '';
    return '?' . http_build_query($params);
}

/** Пагинация с сохранением текущих GET-фильтров. */
function admin_pagination(int $page, int $totalPages, array $get): string
{
    // сохраняем всё кроме 'p'
    unset($get['p']);
    $base = http_build_query($get);

    $html = '';
    $prev = max(1, $page - 1);
    $next = min($totalPages, $page + 1);

    $html .= '<a class="pg' . ($page === 1 ? ' disabled' : '') . '" href="?p=' . $prev . ($base !== '' ? '&' . $base : '') . '">&laquo;</a>';

    // компактный диапазон
    $start = max(1, min($page - 2, $totalPages - 4));
    $end = min($totalPages, $start + 4);
    if ($start > 1) {
        $html .= '<a class="pg" href="?p=1' . ($base !== '' ? '&' . $base : '') . '">1</a>';
        if ($start > 2) $html .= '<span class="pg-ellipsis">…</span>';
    }
    for ($i = $start; $i <= $end; $i++) {
        $html .= '<a class="pg' . ($i === $page ? ' active' : '') . '" href="?p=' . $i . ($base !== '' ? '&' . $base : '') . '">' . $i . '</a>';
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<span class="pg-ellipsis">…</span>';
        $html .= '<a class="pg" href="?p=' . $totalPages . ($base !== '' ? '&' . $base : '') . '">' . $totalPages . '</a>';
    }
    $html .= '<a class="pg' . ($page === $totalPages ? ' disabled' : '') . '" href="?p=' . $next . ($base !== '' ? '&' . $base : '') . '">&raquo;</a>';
    return $html;
}
