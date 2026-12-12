<?php
/**
 * RCB Admin — детальная карточка лида.
 *
 * Показывает все поля лида, историю диалога, карточку клиента,
 * заметки менеджера (внутренние — не уходят в Gemini/клиенту),
 * формы смены статуса и ручного retry уведомления.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../rcb-ai/lead_manager.php';
require_once __DIR__ . '/../rcb-ai/notification_queue.php';

admin_require_auth();

$lm    = new LeadManager('');
$queue = new NotificationQueue();

// ─────────────────────────────────────────────────────────────
// Определение и загрузка лида
// ─────────────────────────────────────────────────────────────
$leadId = isset($_GET['id']) ? (string) $_GET['id'] : '';
if (!preg_match('/^[A-Za-z0-9_-]+$/', $leadId)) {
    $leadId = '';
}

$lead = ($leadId !== '') ? $lm->getLead($leadId) : null;

// Если POST — обязательно нужен валидный лид.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    admin_require_post_csrf();

    $action  = $_POST['action'] ?? '';
    $postLeadId = $_POST['lead_id'] ?? '';
    if (!is_string($postLeadId) || !preg_match('/^[A-Za-z0-9_-]+$/', $postLeadId)) {
        $postLeadId = '';
    }

    $flash = ['type' => 'error', 'message' => 'Некорректный запрос.'];

    if ($postLeadId !== '' && $postLeadId === $leadId && $lead !== null) {

        // 1) Смена статуса
        if ($action === 'change_status') {
            $newStatus = $_POST['status'] ?? '';
            if (in_array($newStatus, array_keys(admin_lead_statuses()), true)) {
                $lead['status'] = $newStatus;
                $lead['status_changed_at'] = date('Y-m-d H:i:s');
                if (admin_save_lead($lead)) {
                    $flash = ['type' => 'success', 'message' => 'Статус обновлён: ' . admin_status_label($newStatus)];
                } else {
                    $flash = ['type' => 'error', 'message' => 'Ошибка записи файла лида.'];
                }
            } else {
                $flash = ['type' => 'error', 'message' => 'Недопустимый статус.'];
            }
        }

        // 2) Заметка менеджера (внутренняя)
        elseif ($action === 'add_note') {
            $noteText = trim((string) ($_POST['note'] ?? ''));
            // лимит длины
            if (mb_strlen($noteText) > 2000) {
                $noteText = mb_substr($noteText, 0, 2000);
            }
            if ($noteText !== '') {
                $notes = isset($lead['manager_notes']) && is_array($lead['manager_notes'])
                    ? $lead['manager_notes'] : [];
                $notes[] = [
                    'text'       => $noteText,
                    'created_at' => date('Y-m-d H:i:s'),
                    'created_at_unix' => time(),
                    'ip'         => admin_ip(),
                ];
                $lead['manager_notes'] = $notes;
                if (admin_save_lead($lead)) {
                    $flash = ['type' => 'success', 'message' => 'Заметка добавлена.'];
                } else {
                    $flash = ['type' => 'error', 'message' => 'Ошибка записи файла лида.'];
                }
            } else {
                $flash = ['type' => 'warning', 'message' => 'Пустая заметка не сохранена.'];
            }
        }

        // 3) Удаление заметки
        elseif ($action === 'delete_note') {
            $idx = isset($_POST['note_index']) ? (int) $_POST['note_index'] : -1;
            $notes = isset($lead['manager_notes']) && is_array($lead['manager_notes'])
                ? $lead['manager_notes'] : [];
            if ($idx >= 0 && $idx < count($notes)) {
                array_splice($notes, $idx, 1);
                $lead['manager_notes'] = array_values($notes);
                if (admin_save_lead($lead)) {
                    $flash = ['type' => 'success', 'message' => 'Заметка удалена.'];
                } else {
                    $flash = ['type' => 'error', 'message' => 'Ошибка записи файла лида.'];
                }
            } else {
                $flash = ['type' => 'error', 'message' => 'Заметка не найдена.'];
            }
        }

        // 4) Retry уведомления
        elseif ($action === 'retry_notification') {
            $notif = $queue->getByLead($leadId);
            if ($notif !== null) {
                if ($queue->retry($notif['id'])) {
                    $flash = ['type' => 'success', 'message' => 'Уведомление поставлено в очередь повторно.'];
                } else {
                    $flash = ['type' => 'error', 'message' => 'Не удалось сбросить уведомление.'];
                }
            } else {
                $flash = ['type' => 'warning', 'message' => 'Уведомление не найдено (Telegram не настроен?).'];
            }
        }
    }

    $_SESSION['admin_flash'] = $flash;
    // PRG — на ту же карточку
    header('Location: lead.php?id=' . urlencode($leadId));
    exit;
}

// Flash из сессии
$flash = null;
if (!empty($_SESSION['admin_flash'])) {
    $flash = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
}

// Если лид не найден — страница-заглушка.
if ($lead === null) {
    admin_render_header('Лид не найден', 'leads');
    if ($flash !== null) admin_render_alert($flash['type'], $flash['message']);
    echo '<div class="empty">Лид не найден или был удалён.</div>';
    echo '<p><a href="leads.php" class="btn">&larr; К списку лидов</a></p>';
    admin_render_footer();
    exit;
}

// Связанные данные
$convId     = (string) ($lead['conversation_id'] ?? '');
$conv       = admin_read_conversation($convId);
$clientCard = admin_read_client_card($convId);
$notif      = $queue->getByLead($leadId);

$notes = isset($lead['manager_notes']) && is_array($lead['manager_notes'])
    ? $lead['manager_notes'] : [];

admin_render_header('Лид: ' . (($lead['name'] ?? '') ?: $leadId), 'leads');

if ($flash !== null) admin_render_alert($flash['type'], $flash['message']);
?>

<div class="lead-actions-top">
    <a href="leads.php" class="btn btn-ghost">&larr; Все лиды</a>
</div>

<section class="lead-grid">
    <div class="lead-main">

        <!-- Контакт -->
        <section class="card">
            <h2 class="card-title">Контакт</h2>
            <dl class="kv">
                <?php foreach ([
                    'Имя'      => 'name',
                    'Телефон'  => 'phone',
                    'Email'    => 'email',
                ] as $label => $field): ?>
                    <div class="kv-row">
                        <dt><?php echo admin_e($label); ?></dt>
                        <dd>
                            <?php $val = (string) ($lead[$field] ?? ''); ?>
                            <?php if ($val !== ''): ?>
                                <span class="copyable" data-copy="<?php echo admin_e($val); ?>"><?php echo admin_e($val); ?></span>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>

        <!-- Бизнес -->
        <section class="card">
            <h2 class="card-title">Бизнес</h2>
            <dl class="kv">
                <?php foreach ([
                    'Компания' => 'company',
                    'Ниша'     => 'industry',
                    'Город'    => 'geography',
                    'Масштаб'  => 'scale',
                ] as $label => $field): ?>
                    <div class="kv-row">
                        <dt><?php echo admin_e($label); ?></dt>
                        <dd><?php echo admin_e(($lead[$field] ?? '') ?: '—'); ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>

        <!-- Запрос -->
        <section class="card">
            <h2 class="card-title">Запрос</h2>
            <dl class="kv">
                <?php foreach ([
                    'Проблема'          => 'problem',
                    'Потребность'       => 'need',
                    'Желаемый результат'=> 'desired_result',
                    'Продукт/инструменты'=> 'tools_used',
                    'Критерии выбора'   => 'selection_criteria',
                    'Бюджет'            => 'budget',
                ] as $label => $field): ?>
                    <div class="kv-row kv-row-block">
                        <dt><?php echo admin_e($label); ?></dt>
                        <dd class="dd-block"><?php echo nl2br(admin_e(($lead[$field] ?? '') ?: '—')); ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </section>

        <!-- Продажи -->
        <section class="card">
            <h2 class="card-title">Продажи</h2>
            <dl class="kv">
                <div class="kv-row"><dt>Этап сделки</dt><dd><?php echo admin_e(($lead['stage'] ?? '') ?: '—'); ?></dd></div>
                <div class="kv-row"><dt>Следующий шаг</dt><dd><?php echo nl2br(admin_e(($lead['next_step'] ?? '') ?: '—')); ?></dd></div>
                <div class="kv-row kv-row-block"><dt>Возражения</dt><dd class="dd-block"><?php echo nl2br(admin_e(($lead['objections'] ?? '') ?: '—')); ?></dd></div>
                <div class="kv-row"><dt>ЛПР</dt><dd><?php echo admin_e(($lead['decision_maker'] ?? '') ?: '—'); ?></dd></div>
            </dl>
        </section>

        <!-- Заметки менеджера -->
        <section class="card">
            <h2 class="card-title">Заметки менеджера <span class="muted-small">(внутренние, не уходят клиенту/AI)</span></h2>

            <?php if (!empty($notes)): ?>
                <ul class="notes-list">
                    <?php foreach ($notes as $idx => $n): ?>
                        <li class="note-item">
                            <div class="note-meta"><?php echo admin_e($n['created_at'] ?? ''); ?> · IP <?php echo admin_e($n['ip'] ?? ''); ?></div>
                            <div class="note-text"><?php echo nl2br(admin_e((string) ($n['text'] ?? ''))); ?></div>
                            <form method="post" action="lead.php?id=<?php echo admin_e($leadId); ?>" class="inline-form" data-confirm="Удалить заметку?">
                                <?php echo admin_csrf_field(); ?>
                                <input type="hidden" name="action" value="delete_note">
                                <input type="hidden" name="lead_id" value="<?php echo admin_e($leadId); ?>">
                                <input type="hidden" name="note_index" value="<?php echo (int) $idx; ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Удалить</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <div class="empty-mini">Заметок пока нет.</div>
            <?php endif; ?>

            <form method="post" action="lead.php?id=<?php echo admin_e($leadId); ?>" class="note-form">
                <?php echo admin_csrf_field(); ?>
                <input type="hidden" name="action" value="add_note">
                <input type="hidden" name="lead_id" value="<?php echo admin_e($leadId); ?>">
                <label class="field">
                    <span class="field-label">Новая заметка</span>
                    <textarea name="note" rows="3" maxlength="2000" placeholder="Внутренний комментарий менеджера…"></textarea>
                </label>
                <button type="submit" class="btn btn-primary">Добавить заметку</button>
            </form>
        </section>
    </div>

    <aside class="lead-side">

        <!-- Статус и действия -->
        <section class="card card-sticky">
            <h2 class="card-title">Статус и уведомления</h2>
            <div class="kv">
                <div class="kv-row"><dt>Статус</dt><dd><?php echo admin_status_badge((string) ($lead['status'] ?? '')); ?></dd></div>
                <div class="kv-row"><dt>Создан</dt><dd><?php echo admin_e($lead['created_at'] ?? '—'); ?></dd></div>
                <div class="kv-row"><dt>Источник</dt><dd><?php echo admin_e($lead['source'] ?? '—'); ?></dd></div>
                <div class="kv-row"><dt>Согласие</dt><dd><?php echo admin_e(($lead['consent'] ?? '') ?: 'не зафиксировано'); ?></dd></div>
            </div>

            <form method="post" action="lead.php?id=<?php echo admin_e($leadId); ?>" class="inline-form vertical" data-confirm="Сменить статус лида?">
                <?php echo admin_csrf_field(); ?>
                <input type="hidden" name="action" value="change_status">
                <input type="hidden" name="lead_id" value="<?php echo admin_e($leadId); ?>">
                <label class="field">
                    <span class="field-label">Сменить статус</span>
                    <select name="status">
                        <?php foreach (admin_lead_statuses() as $key => $info): ?>
                            <option value="<?php echo admin_e($key); ?>"<?php echo ($lead['status'] ?? '') === $key ? ' selected' : ''; ?>>
                                <?php echo admin_e($info['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit" class="btn btn-primary btn-block">Сохранить статус</button>
            </form>

            <div class="notif-block">
                <h3 class="sub-title">Уведомление менеджеру</h3>
                <?php if ($notif !== null): ?>
                    <div class="kv">
                        <div class="kv-row"><dt>Статус</dt><dd><?php echo admin_notif_badge((string) ($notif['status'] ?? '')); ?></dd></div>
                        <div class="kv-row"><dt>Попыток</dt><dd><?php echo (int) ($notif['attempts'] ?? 0); ?> / <?php echo (int) ($notif['max_attempts'] ?? 0); ?></dd></div>
                        <?php if (!empty($notif['sent_at'])): ?>
                            <div class="kv-row"><dt>Отправлено</dt><dd><?php echo admin_e($notif['sent_at']); ?></dd></div>
                        <?php endif; ?>
                        <?php if (!empty($notif['last_error'])): ?>
                            <div class="kv-row kv-row-block"><dt>Ошибка</dt><dd class="dd-block mini-error"><?php echo admin_e($notif['last_error']); ?></dd></div>
                        <?php endif; ?>
                    </div>
                    <?php if (in_array($notif['status'] ?? '', ['failed', 'sent'], true)): ?>
                        <form method="post" action="lead.php?id=<?php echo admin_e($leadId); ?>" class="inline-form" data-confirm="Отправить уведомление повторно?">
                            <?php echo admin_csrf_field(); ?>
                            <input type="hidden" name="action" value="retry_notification">
                            <input type="hidden" name="lead_id" value="<?php echo admin_e($leadId); ?>">
                            <button type="submit" class="btn btn-warn btn-block">Повторить отправку</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="empty-mini">Уведомление не создавалось (Telegram не настроен).</div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Мета -->
        <section class="card">
            <h2 class="card-title">Метаданные</h2>
            <div class="kv">
                <div class="kv-row"><dt>ID лида</dt><dd class="mono"><?php echo admin_e($leadId); ?></dd></div>
                <div class="kv-row"><dt>ID диалога</dt><dd class="mono"><?php echo $convId !== '' ? admin_e($convId) : '—'; ?></dd></div>
                <div class="kv-row"><dt>Передан</dt><dd><?php echo !empty($lead['transferred']) ? 'да' : 'нет'; ?></dd></div>
                <?php if (!empty($lead['transferred_at'])): ?>
                    <div class="kv-row"><dt>Передан (время)</dt><dd><?php echo admin_e($lead['transferred_at']); ?></dd></div>
                <?php endif; ?>
            </div>
        </section>
    </aside>
</div>

<!-- История диалога -->
<section class="card">
    <div class="card-head">
        <h2>История диалога<?php if ($convId !== ''): ?> <span class="muted-small">(<?php echo admin_e($convId); ?>)</span><?php endif; ?></h2>
    </div>
    <?php if ($conv === null || empty($conv['messages'])): ?>
        <div class="empty">Диалог не найден (истёк TTL или не создавался).</div>
    <?php else: ?>
        <div class="conv-toggle">
            <button type="button" class="btn btn-ghost btn-sm" id="conv-toggle-btn" aria-expanded="false">
                <span id="conv-toggle-label">Показать</span> сообщения (<?php echo count($conv['messages']); ?>)
            </button>
        </div>
        <div class="conv-messages" id="conv-messages">
            <?php foreach ($conv['messages'] as $msg): ?>
                <?php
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
        </div>
    <?php endif; ?>
</section>

<!-- Карточка клиента -->
<section class="card">
    <div class="card-head">
        <h2>Карточка клиента</h2>
    </div>
    <?php if ($clientCard === null): ?>
        <div class="empty">Карточка клиента не найдена (истёк TTL или не создавалась).</div>
    <?php else: ?>
        <?php $fields = $clientCard['fields'] ?? []; ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Поле</th>
                        <th>Статус</th>
                        <th>Значение</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $labels = [
                    'name' => 'Имя', 'company' => 'Компания', 'industry' => 'Ниша',
                    'geography' => 'География', 'scale' => 'Масштаб',
                    'current_situation' => 'Текущая ситуация', 'need' => 'Потребность',
                    'problem' => 'Проблема', 'implications' => 'Последствия',
                    'desired_result' => 'Желаемый результат', 'tools_used' => 'Инструменты',
                    'budget' => 'Бюджет', 'selection_criteria' => 'Критерии выбора',
                    'objections' => 'Возражения', 'decision_maker' => 'ЛПР',
                    'sales_stage' => 'Этап сделки', 'next_step' => 'Следующий шаг',
                    'contact' => 'Контакт',
                ];
                foreach ($fields as $field => $data):
                    $status = $data['status'] ?? 'unknown';
                    $value  = $data['value'] ?? null;
                ?>
                    <tr>
                        <td><?php echo admin_e($labels[$field] ?? $field); ?></td>
                        <td>
                            <?php
                            $statusMap = [
                                'known'               => ['label' => 'известно',  'cls' => 'st-transferred'],
                                'unknown'             => ['label' => 'неизвестно','cls' => 'st-spam'],
                                'needs_clarification' => ['label' => 'уточнить',  'cls' => 'st-waiting'],
                            ];
                            $si = $statusMap[$status] ?? ['label' => $status, 'cls' => 'st-default'];
                            ?>
                            <span class="badge <?php echo admin_e($si['cls']); ?>"><?php echo admin_e($si['label']); ?></span>
                        </td>
                        <td>
                            <?php
                            if ($value === null || $value === '') {
                                echo '<span class="muted">—</span>';
                            } elseif (is_array($value)) {
                                echo admin_e(implode(', ', array_map('strval', $value)));
                            } elseif (is_bool($value)) {
                                echo $value ? 'да' : 'нет';
                            } else {
                                echo nl2br(admin_e((string) $value));
                            }
                            ?>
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
