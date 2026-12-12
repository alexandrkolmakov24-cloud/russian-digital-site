<?php
/**
 * RCB Admin — Дашборд.
 *
 * Статистика: всего лидов, новых лидов, ожидающих и проваленных уведомлений.
 * Быстрые ссылки + таблица последних 5 лидов.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../rcb-ai/lead_manager.php';
require_once __DIR__ . '/../rcb-ai/notification_queue.php';

admin_require_auth();

// Лиды
$lm = new LeadManager('');
$allLeads = $lm->getAllLeads();
$totalLeads = count($allLeads);
$newLeads = 0;
foreach ($allLeads as $l) {
    if (($l['status'] ?? '') === 'new') {
        $newLeads++;
    }
}
$recent = array_slice($allLeads, 0, 5);

// Уведомления
$queue = new NotificationQueue();
$notifStats = $queue->getStats();
$pendingNotifs = (int) ($notifStats['pending'] + $notifStats['retry']);
$failedNotifs = (int) $notifStats['failed'];

admin_render_header('Дашборд', 'index');
?>
<section class="stats-grid">
    <a class="stat-card stat-blue" href="leads.php?status=new">
        <div class="stat-value"><?php echo (int) $newLeads; ?></div>
        <div class="stat-label">Новых лидов</div>
    </a>
    <a class="stat-card stat-gray" href="leads.php">
        <div class="stat-value"><?php echo (int) $totalLeads; ?></div>
        <div class="stat-label">Всего лидов</div>
    </a>
    <a class="stat-card stat-yellow" href="leads.php">
        <div class="stat-value"><?php echo (int) $pendingNotifs; ?></div>
        <div class="stat-label">Уведомлений в очереди</div>
    </a>
    <a class="stat-card stat-red" href="leads.php">
        <div class="stat-value"><?php echo (int) $failedNotifs; ?></div>
        <div class="stat-label">Ошибок уведомлений</div>
    </a>
</section>

<section class="quick-links">
    <a href="crm.php" class="ql">CRM — Единая база</a>
    <a href="leads.php" class="ql">Лиды (старые)</a>
    <a href="conversations.php" class="ql">Диалоги</a>
    <a href="export.php" class="ql">Экспорт CSV</a>
    <a href="logout.php" class="ql ql-danger">Выйти</a>
</section>

<section class="card">
    <div class="card-head">
        <h2>Последние лиды</h2>
        <a href="leads.php" class="link-more">Все лиды &rarr;</a>
    </div>
    <?php if (empty($recent)): ?>
        <div class="empty">Лидов пока нет.</div>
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
                        <th class="col-actions">Действия</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($recent as $lead): ?>
                    <tr>
                        <td class="td-date"><?php echo admin_e($lead['created_at'] ?? '—'); ?></td>
                        <td><?php echo admin_e($lead['name'] ?: '—'); ?></td>
                        <td class="copyable" data-copy="<?php echo admin_e($lead['phone'] ?? ''); ?>"><?php echo admin_e($lead['phone'] ?: '—'); ?></td>
                        <td><?php echo admin_e($lead['company'] ?: '—'); ?></td>
                        <td><?php echo admin_e($lead['industry'] ?: '—'); ?></td>
                        <td><?php echo admin_status_badge((string) ($lead['status'] ?? '')); ?></td>
                        <td class="col-actions">
                            <a href="lead.php?id=<?php echo admin_e((string) ($lead['id'] ?? '')); ?>" class="btn btn-sm">Открыть</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php
admin_render_footer();
