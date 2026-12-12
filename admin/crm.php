<?php
/**
 * RCB AI — CRM админ-панель v1.0
 *
 * Единый интерфейс для просмотра лидов со всех источников:
 *   - Сайт (AI-консультант)
 *   - Парсер ТСП
 *   - Userbot Telegram
 *
 * Доступ: через админ-авторизацию (/admin/auth.php)
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../rcb-ai/config.php';
require_once __DIR__ . '/../rcb-ai/crm_db.php';

admin_require_auth();

// Обработка действий
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_require_post_csrf();
    $action = $_POST['action'] ?? '';
    $leadId = $_POST['lead_id'] ?? '';

    if ($action === 'update_status' && $leadId !== '') {
        try {
            $db = new CrmDb();
            $db->updateStatus($leadId, $_POST['status'] ?? 'new');
            header('Location: crm.php?updated=1');
            exit;
        } catch (Throwable $e) {
            $error = 'Ошибка обновления: ' . $e->getMessage();
        }
    }

    if ($action === 'add_touch' && $leadId !== '') {
        try {
            $db = new CrmDb();
            $db->addTouch($leadId, $_POST['touch_type'] ?? 'call', $_POST['result'] ?? '', $_POST['notes'] ?? '');
            header('Location: crm.php?lead=' . urlencode($leadId) . '&touch=1');
            exit;
        } catch (Throwable $e) {
            $error = 'Ошибка добавления касания: ' . $e->getMessage();
        }
    }
}

// Фильтры
$filters = [
    'source'   => $_GET['source'] ?? '',
    'status'   => $_GET['status'] ?? '',
    'priority' => $_GET['priority'] ?? '',
    'search'   => $_GET['search'] ?? '',
];
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;

try {
    $db = new CrmDb();
    $leads = $db->getLeads($filters, $perPage, $offset);
    $stats = $db->getStats();

    // Детальный просмотр одного лида
    $detailLead = null;
    $detailTouches = [];
    if (isset($_GET['lead'])) {
        $detailLead = $db->getLead($_GET['lead']);
    }
} catch (Throwable $e) {
    $error = 'Ошибка CRM: ' . $e->getMessage();
    $leads = [];
    $stats = ['total' => 0, 'today' => 0, 'by_source' => [], 'by_status' => []];
}

$statusLabels = [
    'new' => 'Новый',
    'called' => 'Звонили',
    'contacted' => 'Контакт',
    'demo_scheduled' => 'Демо назначено',
    'demo_done' => 'Демо проведено',
    'lite_registered' => 'Лайт зарегистрирован',
    'activation' => 'Активация',
    'promo_paid' => 'Оплата Промо',
    'rejected' => 'Отказ',
    'no_answer_3x' => 'Нет ответа 3x',
    'wrong_contact' => 'Неверный контакт',
];

$sourceLabels = [
    'website_chat' => 'Сайт (Александр)',
    'parser' => 'Парсер',
    'userbot' => 'Userbot',
    'manual' => 'Вручную',
];

$priorityLabels = [
    'high' => 'Высокий',
    'medium' => 'Средний',
    'low' => 'Низкий',
];
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>CRM — Лиды | Русский Цифровой</title>
<style>
  :root {
    --bg: #f5f7f6; --surface: #fff; --primary: #0F2A22; --accent: #00B36A;
    --text: #1A2622; --muted: #5A6F66; --border: #C5D8D0; --warning: #C6A000;
    --danger: #A04040; --success: #4CAF50; --shadow: 0 2px 8px rgba(15,42,34,0.08);
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
         background: var(--bg); color: var(--text); font-size: 14px; line-height: 1.5; }
  header { background: var(--primary); color: white; padding: 12px 20px; display: flex;
           align-items: center; justify-content: space-between; box-shadow: var(--shadow); position: sticky; top: 0; z-index: 100; }
  header h1 { font-size: 18px; font-weight: 600; display: flex; align-items: center; gap: 10px; }
  header h1::before { content: ''; width: 8px; height: 24px; background: var(--accent); border-radius: 2px; }
  .header-actions { display: flex; gap: 12px; align-items: center; }
  .header-actions a { color: #a0c4b8; text-decoration: none; font-size: 13px; }
  .header-actions a:hover { color: white; }
  .container { max-width: 1400px; margin: 0 auto; padding: 20px; }

  /* Статистика */
  .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 20px; }
  .stat-card { background: var(--surface); border-radius: 8px; padding: 16px; box-shadow: var(--shadow); }
  .stat-card .label { color: var(--muted); font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; }
  .stat-card .value { font-size: 28px; font-weight: 700; color: var(--primary); margin-top: 4px; }
  .stat-card .detail { font-size: 12px; color: var(--muted); margin-top: 4px; }

  /* Фильтры */
  .filters { background: var(--surface); border-radius: 8px; padding: 16px; margin-bottom: 16px; box-shadow: var(--shadow); display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
  .filters select, .filters input { padding: 8px 12px; border: 1px solid var(--border); border-radius: 6px; font-size: 13px; }
  .filters button { padding: 8px 16px; background: var(--primary); color: white; border: none; border-radius: 6px; cursor: pointer; font-size: 13px; }
  .filters button:hover { background: var(--accent); }

  /* Таблица */
  .leads-table { background: var(--surface); border-radius: 8px; overflow: hidden; box-shadow: var(--shadow); }
  table { width: 100%; border-collapse: collapse; }
  th { background: var(--primary); color: white; padding: 10px 12px; text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: 0.3px; }
  td { padding: 10px 12px; border-bottom: 1px solid var(--border); }
  tr:hover { background: #f0f5f3; }
  .badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; }
  .badge-source-website_chat { background: #e3f2fd; color: #1565c0; }
  .badge-source-parser { background: #fff3e0; color: #e65100; }
  .badge-source-userbot { background: #f3e5f5; color: #7b1fa2; }
  .badge-status-new { background: #e8f5e9; color: #2e7d32; }
  .badge-status-contacted { background: #e3f2fd; color: #1565c0; }
  .badge-status-promo_paid { background: #4CAF50; color: white; }
  .badge-status-rejected { background: #ffebee; color: #c62828; }
  .badge-priority-high { background: #ffebee; color: #c62828; }
  .badge-priority-medium { background: #fff8e1; color: #f57f17; }
  .badge-priority-low { background: #e0f2f1; color: #00695c; }

  .notes-preview { color: var(--muted); font-size: 12px; max-width: 250px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

  /* Детальный просмотр */
  .detail-modal { background: var(--surface); border-radius: 8px; padding: 20px; margin-bottom: 20px; box-shadow: var(--shadow); }
  .detail-modal h2 { font-size: 18px; margin-bottom: 12px; color: var(--primary); }
  .detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 12px; margin-bottom: 16px; }
  .detail-field { }
  .detail-field .label { font-size: 11px; color: var(--muted); text-transform: uppercase; }
  .detail-field .value { font-size: 14px; font-weight: 500; }

  .alert { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; }
  .alert-success { background: #e8f5e9; color: #2e7d32; }
  .alert-error { background: #ffebee; color: #c62828; }

  .pagination { display: flex; gap: 8px; justify-content: center; margin-top: 16px; }
  .pagination a { padding: 8px 12px; background: var(--surface); border: 1px solid var(--border); border-radius: 6px; text-decoration: none; color: var(--text); }
  .pagination a.active { background: var(--primary); color: white; }
</style>
</head>
<body>
<header>
  <h1>CRM — Лиды</h1>
  <div class="header-actions">
    <a href="index.php">← Назад</a>
    <a href="leads.php">Старые лиды</a>
    <a href="logout.php">Выйти</a>
  </div>
</header>

<div class="container">
  <?php if (isset($_GET['updated'])): ?>
    <div class="alert alert-success">Статус обновлён</div>
  <?php endif; ?>
  <?php if (isset($_GET['touch'])): ?>
    <div class="alert alert-success">Касание добавлено</div>
  <?php endif; ?>
  <?php if (!empty($error)): ?>
    <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <!-- Статистика -->
  <div class="stats-grid">
    <div class="stat-card">
      <div class="label">Всего лидов</div>
      <div class="value"><?= $stats['total'] ?></div>
    </div>
    <div class="stat-card">
      <div class="label">Сегодня</div>
      <div class="value"><?= $stats['today'] ?></div>
    </div>
    <?php foreach ($stats['by_source'] as $src): ?>
      <?php if (!empty($src['source'])): ?>
        <div class="stat-card">
          <div class="label"><?= $sourceLabels[$src['source']] ?? $src['source'] ?></div>
          <div class="value"><?= $src['cnt'] ?></div>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>

  <?php if ($detailLead): ?>
    <!-- Детальный просмотр -->
    <div class="detail-modal">
      <h2><?= htmlspecialchars($detailLead['company'] ?: $detailLead['name'] ?: 'Лид') ?></h2>
      <div class="detail-grid">
        <div class="detail-field"><div class="label">Контакт</div><div class="value"><?= htmlspecialchars($detailLead['name'] ?: '—') ?></div></div>
        <div class="detail-field"><div class="label">Телефон</div><div class="value"><?= htmlspecialchars($detailLead['phone'] ?: '—') ?></div></div>
        <div class="detail-field"><div class="label">Email</div><div class="value"><?= htmlspecialchars($detailLead['email'] ?: '—') ?></div></div>
        <div class="detail-field"><div class="label">Город</div><div class="value"><?= htmlspecialchars($detailLead['geography'] ?: '—') ?></div></div>
        <div class="detail-field"><div class="label">Ниша</div><div class="value"><?= htmlspecialchars($detailLead['industry'] ?: '—') ?></div></div>
        <div class="detail-field"><div class="label">Источник</div><div class="value"><?= $sourceLabels[$detailLead['source']] ?? $detailLead['source'] ?></div></div>
        <div class="detail-field"><div class="label">Статус</div><div class="value"><?= $statusLabels[$detailLead['status']] ?? $detailLead['status'] ?></div></div>
        <div class="detail-field"><div class="label">Приоритет</div><div class="value"><?= $priorityLabels[$detailLead['priority']] ?? $detailLead['priority'] ?></div></div>
        <div class="detail-field"><div class="label">Создан</div><div class="value"><?= $detailLead['created_at'] ?></div></div>
        <div class="detail-field"><div class="label">Этап</div><div class="value"><?= htmlspecialchars($detailLead['stage'] ?: '—') ?></div></div>
      </div>

      <?php if ($detailLead['notes']): ?>
        <div class="detail-field" style="margin-bottom: 16px;">
          <div class="label">Заметки</div>
          <div class="value" style="white-space: pre-wrap; background: #f9fbfa; padding: 12px; border-radius: 6px; font-size: 13px;"><?= htmlspecialchars($detailLead['notes']) ?></div>
        </div>
      <?php endif; ?>

      <!-- Форма изменения статуса -->
      <form method="post" style="margin-bottom: 12px;">
        <input type="hidden" name="csrf_token" value="<?= admin_csrf_token() ?>">
        <input type="hidden" name="action" value="update_status">
        <input type="hidden" name="lead_id" value="<?= htmlspecialchars($detailLead['id']) ?>">
        <select name="status">
          <?php foreach ($statusLabels as $key => $label): ?>
            <option value="<?= $key ?>" <?= $detailLead['status'] === $key ? 'selected' : '' ?>><?= $label ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit">Обновить статус</button>
      </form>

      <!-- Форма добавления касания -->
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= admin_csrf_token() ?>">
        <input type="hidden" name="action" value="add_touch">
        <input type="hidden" name="lead_id" value="<?= htmlspecialchars($detailLead['id']) ?>">
        <select name="touch_type">
          <option value="call">Звонок</option>
          <option value="telegram">Telegram</option>
          <option value="email">Email</option>
          <option value="meeting">Встреча</option>
          <option value="other">Другое</option>
        </select>
        <input type="text" name="result" placeholder="Результат (кратко)" style="width: 200px;">
        <input type="text" name="notes" placeholder="Заметки" style="width: 300px;">
        <button type="submit">Добавить касание</button>
      </form>
    </div>
  <?php endif; ?>

  <!-- Фильтры -->
  <div class="filters">
    <form method="get" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: center;">
      <select name="source">
        <option value="">Все источники</option>
        <?php foreach ($sourceLabels as $key => $label): ?>
          <option value="<?= $key ?>" <?= $filters['source'] === $key ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status">
        <option value="">Все статусы</option>
        <?php foreach ($statusLabels as $key => $label): ?>
          <option value="<?= $key ?>" <?= $filters['status'] === $key ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
      <select name="priority">
        <option value="">Любой приоритет</option>
        <?php foreach ($priorityLabels as $key => $label): ?>
          <option value="<?= $key ?>" <?= $filters['priority'] === $key ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
      <input type="text" name="search" placeholder="Поиск..." value="<?= htmlspecialchars($filters['search']) ?>">
      <button type="submit">Фильтр</button>
    </form>
  </div>

  <!-- Таблица лидов -->
  <div class="leads-table">
    <table>
      <thead>
        <tr>
          <th>Дата</th>
          <th>Контакт</th>
          <th>Телефон</th>
          <th>Email</th>
          <th>Город</th>
          <th>Ниша</th>
          <th>Источник</th>
          <th>Статус</th>
          <th>Приоритет</th>
          <th>Заметки</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($leads)): ?>
          <tr><td colspan="10" style="text-align: center; padding: 40px; color: var(--muted);">Лидов нет</td></tr>
        <?php else: ?>
          <?php foreach ($leads as $lead): ?>
            <tr onclick="window.location='?lead=<?= urlencode($lead['id']) ?>'">
              <td><?= date('d.m.Y H:i', strtotime($lead['created_at'])) ?></td>
              <td><?= htmlspecialchars($lead['name'] ?: $lead['company'] ?: '—') ?></td>
              <td><?= htmlspecialchars($lead['phone'] ?: '—') ?></td>
              <td><?= htmlspecialchars($lead['email'] ?: '—') ?></td>
              <td><?= htmlspecialchars($lead['geography'] ?: '—') ?></td>
              <td><?= htmlspecialchars($lead['industry'] ?: '—') ?></td>
              <td><span class="badge badge-source-<?= $lead['source'] ?>"><?= $sourceLabels[$lead['source']] ?? $lead['source'] ?></span></td>
              <td><span class="badge badge-status-<?= $lead['status'] ?>"><?= $statusLabels[$lead['status']] ?? $lead['status'] ?></span></td>
              <td><span class="badge badge-priority-<?= $lead['priority'] ?>"><?= $priorityLabels[$lead['priority']] ?? $lead['priority'] ?></span></td>
              <td><div class="notes-preview"><?= htmlspecialchars($lead['notes'] ?: '—') ?></div></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if (count($leads) === $perPage): ?>
    <div class="pagination">
      <?php if ($page > 1): ?>
        <a href="?<?= http_build_query(array_merge($filters, ['page' => $page - 1])) ?>">← Назад</a>
      <?php endif; ?>
      <a class="active"><?= $page ?></a>
      <a href="?<?= http_build_query(array_merge($filters, ['page' => $page + 1])) ?>">Вперёд →</a>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
