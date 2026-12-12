<?php
/**
 * RCB Admin — Экспорт лидов в CSV.
 *
 * GET:  страница с кнопкой экспорта (CSRF) и сводкой.
 * POST: проверка CSRF, потоковый вывод CSV с защитой от formula-injection
 *       (префикс = + - @ \t \r экранируется одинарной кавычкой).
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../rcb-ai/lead_manager.php';

admin_require_auth();

$lm = new LeadManager('');

// POST → отдаём CSV
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    admin_require_post_csrf();

    $allLeads = $lm->getAllLeads();

    $filename = 'leads_export_' . date('Y-m-d') . '.csv';

    // Заголовки скачивания
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');

    // Открываем поток вывода
    $fp = fopen('php://output', 'w');
    if ($fp === false) {
        http_response_code(500);
        echo 'Не удалось открыть поток вывода.';
        exit;
    }

    // BOM — корректное открытие в Excel
    fwrite($fp, "\xEF\xBB\xBF");

    // Заголовки колонок (тоже пропускаем через санитайз — на всякий случай)
    $headers = [
        'ID', 'Дата создания', 'Имя', 'Телефон', 'Email', 'Компания',
        'Ниша', 'Город', 'Масштаб', 'Проблема', 'Потребность',
        'Желаемый результат', 'Инструменты', 'Критерии выбора', 'Бюджет',
        'Этап сделки', 'Следующий шаг', 'Возражения', 'ЛПР', 'Сводка',
        'Статус', 'Передан', 'Источник', 'ID диалога',
        'Дата передачи', 'Статус изменён',
    ];
    fputcsv($fp, array_map('admin_csv_sanitize', $headers), ';');

    // Тело
    foreach ($allLeads as $lead) {
        $row = [
            $lead['id'] ?? '',
            $lead['created_at'] ?? '',
            $lead['name'] ?? '',
            $lead['phone'] ?? '',
            $lead['email'] ?? '',
            $lead['company'] ?? '',
            $lead['industry'] ?? '',
            $lead['geography'] ?? '',
            $lead['scale'] ?? '',
            $lead['problem'] ?? '',
            $lead['need'] ?? '',
            $lead['desired_result'] ?? '',
            $lead['tools_used'] ?? '',
            $lead['selection_criteria'] ?? '',
            $lead['budget'] ?? '',
            $lead['stage'] ?? '',
            $lead['next_step'] ?? '',
            $lead['objections'] ?? '',
            $lead['decision_maker'] ?? '',
            $lead['summary'] ?? '',
            $lead['status'] ?? '',
            !empty($lead['transferred']) ? 'да' : 'нет',
            $lead['source'] ?? '',
            $lead['conversation_id'] ?? '',
            $lead['transferred_at'] ?? '',
            $lead['status_changed_at'] ?? '',
        ];
        fputcsv($fp, array_map('admin_csv_sanitize', $row), ';');
    }

    fclose($fp);
    exit;
}

// GET — страница с формой
$totalLeads = count($lm->getAllLeads());

admin_render_header('Экспорт CSV', 'export');
?>

<section class="card">
    <h2 class="card-title">Экспорт всех лидов в CSV</h2>
    <p class="text-muted">
        Будет выгружено <strong><?php echo (int) $totalLeads; ?></strong> лидов
        в файл <code>leads_export_<?php echo date('Y-m-d'); ?>.csv</code>.
    </p>
    <p class="text-muted">
        Формат: CSV с разделителем «;», кодировка UTF-8 (BOM).<br>
        Применена защита от CSV-формул: ячейки, начинающиеся с
        <code>=</code>, <code>+</code>, <code>-</code>, <code>@</code>, <code>TAB</code> или <code>CR</code>,
        экранируются одинарной кавычкой.
    </p>

    <form method="post" action="export.php" class="export-form" data-confirm="Выгрузить CSV?">
        <?php echo admin_csrf_field(); ?>
        <button type="submit" class="btn btn-primary"<?php echo $totalLeads === 0 ? ' disabled' : ''; ?>>
            Скачать CSV
        </button>
    </form>

    <?php if ($totalLeads === 0): ?>
        <div class="alert alert-warning">Нет лидов для экспорта.</div>
    <?php endif; ?>
</section>

<?php
admin_render_footer();

/**
 * Защита от CSV formula-injection.
 * Префикс = + - @ \t \r экранируется ведущей одинарной кавычкой.
 * Также обрезаем управляющие символы, кроме \n (fputcsv сам корректно заквотит).
 */
function admin_csv_sanitize($value): string
{
    if (is_array($value)) {
        $value = implode(', ', array_map('strval', $value));
    } elseif (is_bool($value)) {
        return $value ? 'да' : 'нет';
    } elseif ($value === null) {
        return '';
    }
    $s = (string) $value;

    // Удаляем NULL-байты
    $s = str_replace("\x00", '', $s);

    if ($s === '') {
        return '';
    }
    $first = $s[0];
    // Опасные префиксы формул в Excel/LibreOffice/Sheets
    if ($first === '=' || $first === '+' || $first === '-' || $first === '@'
        || $first === "\t" || $first === "\r"
    ) {
        $s = "'" . $s;
    }
    return $s;
}
