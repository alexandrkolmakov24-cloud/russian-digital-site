<?php
/**
 * RCB AI — Хранение лидов v2.2
 *
 * Ключевые изменения v2.2:
 * 1. Валидация обязательных полей
 * 2. Защита от дублей (по телефону или email в течение 1 часа)
 * 3. Атомарная запись через temp file
 * 4. Сохранение в локальную CRM базу (SQLite на сервере РФ)
 */

require_once __DIR__ . '/config.php';

class Leads {

    /**
     * Создать лид.
     * @param array $data ['name', 'phone', 'email', 'business', 'city', 'segment', 'notes', 'source', 'conversation_id', 'ip']
     * @return array ['lead' => [...]]
     */
    public static function create(array $data): array {
        if (!is_dir(LEADS_DIR)) {
            @mkdir(LEADS_DIR, 0750, true);
        }

        // Очистка и нормализация
        $name = self::cleanString($data['name'] ?? '', 200);
        $phone = self::normalizePhone($data['phone'] ?? '');
        $email = self::cleanEmail($data['email'] ?? '');
        $business = self::cleanString($data['business'] ?? '', 200);
        $city = self::cleanString($data['city'] ?? '', 100);
        $segment = self::cleanString($data['segment'] ?? '', 100);
        $notes = self::cleanString($data['notes'] ?? '', 2000);
        $source = self::cleanString($data['source'] ?? 'website_chat', 50);
        $convId = self::cleanString($data['conversation_id'] ?? '', 64);
        $ip = self::cleanString($data['ip'] ?? '', 64);

        // Минимальная валидация
        if ($name === '' && $phone === '' && $email === '') {
            throw new InvalidArgumentException('Required: name OR phone OR email');
        }

        // Проверка дублей — в течение 1 часа
        if (self::isDuplicate($phone, $email)) {
            throw new RuntimeException('Duplicate lead within 1 hour');
        }

        $leadId = 'lead_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $lead = [
            'id' => $leadId,
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'business' => $business,
            'city' => $city,
            'segment' => $segment,
            'notes' => $notes,
            'source' => $source,
            'conversation_id' => $convId,
            'ip' => $ip,
            'status' => 'new',
            'created_at' => date('Y-m-d H:i:s'),
            'created_at_unix' => time(),
        ];

        // Атомарная запись в JSON
        $file = LEADS_DIR . '/' . $leadId . '.json';
        $tmp = $file . '.tmp';
        $json = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        file_put_contents($tmp, $json, LOCK_EX);
        @rename($tmp, $file);

        // Также дописываем в CSV (для удобства экспорта)
        $csvFile = LEADS_DIR . '/leads.csv';
        $csvExists = is_file($csvFile);
        $fp = fopen($csvFile, 'a');
        if ($fp) {
            // BOM для корректного открытия в Excel
            if (!$csvExists) {
                fwrite($fp, "\xEF\xBB\xBF");
                fputcsv($fp, ['ID', 'Имя', 'Телефон', 'Email', 'Бизнес', 'Город', 'Сегмент', 'Заметки', 'Источник', 'Дата', 'Статус'], ';');
            }
            fputcsv($fp, [
                $lead['id'], $lead['name'], $lead['phone'], $lead['email'],
                $lead['business'], $lead['city'], $lead['segment'],
                $lead['notes'], $lead['source'], $lead['created_at'], $lead['status'],
            ], ';');
            fclose($fp);
        }

        // Сохранение в локальную CRM базу (сервер РФ, 152-ФЗ)
        if (defined('CRM_DB_HOST') && CRM_DB_HOST !== '') {
            if (!class_exists('CrmDb', false)) {
                require_once __DIR__ . '/crm_db.php';
            }
            try {
                $db = new CrmDb();
                $db->addLead($lead);
            } catch (Throwable $e) {
                // Ошибка CRM не блокирует сохранение лида
            }
        }

        return ['lead' => $lead];
    }

    /**
     * Проверка дублей за последний час.
     */
    private static function isDuplicate(string $phone, string $email): bool {
        if ($phone === '' && $email === '') {
            return false;
        }
        $cutoff = time() - 3600;
        foreach (glob(LEADS_DIR . '/lead_*.json') as $file) {
            if (!is_file($file)) continue;
            $mtime = @filemtime($file);
            if (!$mtime || $mtime < $cutoff) continue;
            $raw = file_get_contents($file);
            if ($raw === false) continue;
            $existing = json_decode($raw, true);
            if (!is_array($existing)) continue;
            if ($phone !== '' && $phone === ($existing['phone'] ?? '')) {
                return true;
            }
            if ($email !== '' && mb_strtolower($email) === mb_strtolower($existing['email'] ?? '')) {
                return true;
            }
        }
        return false;
    }

    private static function cleanString($value, int $maxLen): string {
        if (!is_string($value)) return '';
        $v = trim(strip_tags($value));
        if (mb_strlen($v) > $maxLen) {
            $v = mb_substr($v, 0, $maxLen);
        }
        return $v;
    }

    private static function cleanEmail($value): string {
        $v = self::cleanString($value, 254);
        if ($v === '') return '';
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) return '';
        return $v;
    }

    /**
     * Нормализация телефона к формату +7XXXXXXXXXX.
     */
    private static function normalizePhone($value): string {
        if (!is_string($value)) return '';
        $v = preg_replace('/[^\d+]/', '', $value);
        // 8XXXXXXXXXX → +7XXXXXXXXXX
        if (preg_match('/^8(\d{10})$/', $v, $m)) {
            return '+7' . $m[1];
        }
        // 7XXXXXXXXXX → +7XXXXXXXXXX
        if (preg_match('/^7(\d{10})$/', $v, $m)) {
            return '+7' . $m[1];
        }
        // Уже +7XXXXXXXXXX
        if (preg_match('/^\+7\d{10}$/', $v)) {
            return $v;
        }
        // Если что-то другое с + и 11+ цифрами — оставляем как есть
        if (mb_strlen($v) >= 6 && mb_strlen($v) <= 20) {
            return $v;
        }
        return '';
    }

}
