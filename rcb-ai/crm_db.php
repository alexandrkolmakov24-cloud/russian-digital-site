<?php
/**
 * RCB AI — Локальная CRM база v2.0 (MySQL)
 *
 * Хранение лидов в MySQL на сервере РФ (SpaceWeb).
 * Соответствует 152-ФЗ — персональные данные не покидают территорию РФ.
 *
 * Единая база для всех источников:
 *   - Сайт (AI-консультант Александр) — через LeadManager
 *   - Парсер ТСП — через CRM API endpoint
 *   - Userbot Telegram — через CRM API endpoint
 *
 * Таблицы создаются АВТОМАТИЧЕСКИ при первом подключении.
 * Вручную создавать таблицы не нужно — только базу данных в панели SpaceWeb.
 */

class CrmDb {

    private PDO $pdo;

    public function __construct() {
        // SpaceWeb: socket приоритетнее TCP для локального подключения
        if (defined('CRM_DB_SOCKET') && CRM_DB_SOCKET !== '' && file_exists(CRM_DB_SOCKET)) {
            $dsn = sprintf(
                'mysql:unix_socket=%s;dbname=%s;charset=%s',
                CRM_DB_SOCKET,
                CRM_DB_NAME,
                CRM_DB_CHARSET
            );
        } else {
            // Fallback на TCP (порт 3308 для SpaceWeb MySQL 8.4)
            $port = defined('CRM_DB_PORT') ? CRM_DB_PORT : 3306;
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                CRM_DB_HOST,
                $port,
                CRM_DB_NAME,
                CRM_DB_CHARSET
            );
        }

        $this->pdo = new PDO($dsn, CRM_DB_USER, CRM_DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        // Таблицы создаются автоматически при первом запуске
        $this->initSchema();
    }

    /**
     * Автоматическое создание таблиц при первом запуске.
     * Если таблицы уже существуют — ничего не происходит (CREATE TABLE IF NOT EXISTS).
     */
    private function initSchema(): void {
        // Таблица лидов
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS leads (
            id VARCHAR(80) PRIMARY KEY,
            conversation_id VARCHAR(80),
            name VARCHAR(200),
            phone VARCHAR(30),
            email VARCHAR(200),
            company VARCHAR(200),
            industry VARCHAR(200),
            geography VARCHAR(200),
            scale VARCHAR(100),
            audience_type VARCHAR(30),
            current_situation TEXT,
            need TEXT,
            problem TEXT,
            implications TEXT,
            desired_result TEXT,
            budget VARCHAR(200),
            objections TEXT,
            next_step TEXT,
            preferred_tariff VARCHAR(50),
            industry_scenario VARCHAR(50),
            summary TEXT,
            source VARCHAR(50) DEFAULT 'website_chat',
            status VARCHAR(50) DEFAULT 'new',
            priority VARCHAR(20) DEFAULT 'medium',
            partner VARCHAR(100) DEFAULT 'Александр',
            stage VARCHAR(50),
            stage_history TEXT,
            notes TEXT,
            created_at VARCHAR(30),
            created_at_unix INT,
            updated_at VARCHAR(30),
            INDEX idx_phone (phone),
            INDEX idx_email (email),
            INDEX idx_source (source),
            INDEX idx_status (status),
            INDEX idx_created (created_at_unix)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Таблица касаний (звонки, письма, встречи)
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS lead_touches (
            id INT AUTO_INCREMENT PRIMARY KEY,
            lead_id VARCHAR(80) NOT NULL,
            touch_type VARCHAR(30),
            touch_date VARCHAR(30),
            result VARCHAR(500),
            notes TEXT,
            INDEX idx_lead_id (lead_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    /**
     * Добавить или обновить лид.
     * Дедупликация по телефону или email.
     */
    public function addLead(array $leadData): string {
        $leadId = $leadData['id'] ?? ('lead_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)));
        $now = date('Y-m-d H:i:s');
        $nowUnix = time();

        $phone = $this->normalizePhone($leadData['phone'] ?? '');
        $email = mb_strtolower(trim($leadData['email'] ?? ''));

        // Проверка дубликата
        $existing = $this->findDuplicate($phone, $email);

        if ($existing !== null) {
            $this->updateLead($existing['id'], $leadData, $now);
            return $existing['id'];
        }

        // Новый лид
        $stmt = $this->pdo->prepare("
            INSERT INTO leads (
                id, conversation_id, name, phone, email, company, industry,
                geography, scale, audience_type, current_situation, need,
                problem, implications, desired_result, budget, objections,
                next_step, preferred_tariff, industry_scenario, summary,
                source, status, priority, partner, stage, stage_history,
                notes, created_at, created_at_unix, updated_at
            ) VALUES (
                :id, :conversation_id, :name, :phone, :email, :company, :industry,
                :geography, :scale, :audience_type, :current_situation, :need,
                :problem, :implications, :desired_result, :budget, :objections,
                :next_step, :preferred_tariff, :industry_scenario, :summary,
                :source, :status, :priority, :partner, :stage, :stage_history,
                :notes, :created_at, :created_at_unix, :updated_at
            )
        ");

        $stmt->execute([
            ':id'                 => $leadId,
            ':conversation_id'    => $leadData['conversation_id'] ?? '',
            ':name'               => mb_substr($leadData['name'] ?? '', 0, 200),
            ':phone'              => mb_substr($phone, 0, 30),
            ':email'              => mb_substr($email, 0, 200),
            ':company'            => mb_substr($leadData['company'] ?? '', 0, 200),
            ':industry'           => mb_substr($leadData['industry'] ?? '', 0, 200),
            ':geography'          => mb_substr($leadData['geography'] ?? '', 0, 200),
            ':scale'              => mb_substr($leadData['scale'] ?? '', 0, 100),
            ':audience_type'      => mb_substr($leadData['audience_type'] ?? '', 0, 30),
            ':current_situation'  => $leadData['current_situation'] ?? '',
            ':need'               => $leadData['need'] ?? '',
            ':problem'            => $leadData['problem'] ?? '',
            ':implications'       => $leadData['implications'] ?? '',
            ':desired_result'     => $leadData['desired_result'] ?? '',
            ':budget'             => mb_substr($leadData['budget'] ?? '', 0, 200),
            ':objections'         => $leadData['objections'] ?? '',
            ':next_step'          => $leadData['next_step'] ?? '',
            ':preferred_tariff'   => mb_substr($leadData['preferred_tariff'] ?? '', 0, 50),
            ':industry_scenario'  => mb_substr($leadData['industry_scenario'] ?? '', 0, 50),
            ':summary'            => $leadData['summary'] ?? '',
            ':source'             => mb_substr($leadData['source'] ?? 'website_chat', 0, 50),
            ':status'             => mb_substr($leadData['status'] ?? 'new', 0, 50),
            ':priority'           => mb_substr($leadData['priority'] ?? 'medium', 0, 20),
            ':partner'            => mb_substr($leadData['partner'] ?? 'Александр', 0, 100),
            ':stage'              => mb_substr($leadData['stage'] ?? '', 0, 50),
            ':stage_history'      => json_encode($leadData['stage_history'] ?? [], JSON_UNESCAPED_UNICODE),
            ':notes'              => $this->buildNotes($leadData),
            ':created_at'         => $now,
            ':created_at_unix'    => $nowUnix,
            ':updated_at'         => $now,
        ]);

        return $leadId;
    }

    /**
     * Обновить существующий лид (при дубликате).
     */
    private function updateLead(string $leadId, array $leadData, string $now): void {
        $newNotes = $this->buildNotes($leadData);
        $existingNotes = $this->getField($leadId, 'notes');
        $combinedNotes = $existingNotes . "\n--- " . $now . " ---\n" . $newNotes;

        $fields = ['name', 'phone', 'email', 'company', 'industry', 'geography',
                   'problem', 'need', 'desired_result', 'objections', 'next_step',
                   'stage', 'source'];
        $setParts = ["notes = :notes", "updated_at = :updated_at"];
        $params = [':notes' => $combinedNotes, ':updated_at' => $now, ':id' => $leadId];

        foreach ($fields as $field) {
            if (!empty($leadData[$field])) {
                $setParts[] = "$field = :$field";
                $params[":$field"] = mb_substr($leadData[$field], 0, 200);
            }
        }

        $setClause = implode(', ', $setParts);
        $stmt = $this->pdo->prepare("UPDATE leads SET $setClause WHERE id = :id");
        $stmt->execute($params);
    }

    /**
     * Найти дубликат по телефону или email.
     */
    private function findDuplicate(string $phone, string $email): ?array {
        if ($phone === '' && $email === '') {
            return null;
        }

        $conditions = [];
        $params = [];

        if ($phone !== '') {
            $conditions[] = 'phone = :phone';
            $params[':phone'] = $phone;
        }
        if ($email !== '') {
            $conditions[] = 'email = :email';
            $params[':email'] = $email;
        }

        $sql = "SELECT * FROM leads WHERE " . implode(' OR ', $conditions) . " LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    private function getField(string $leadId, string $field): string {
        $stmt = $this->pdo->prepare("SELECT $field FROM leads WHERE id = :id");
        $stmt->execute([':id' => $leadId]);
        $result = $stmt->fetch();
        return $result[$field] ?? '';
    }

    /**
     * Получить все лиды с фильтрами.
     */
    public function getLeads(array $filters = [], int $limit = 100, int $offset = 0): array {
        $conditions = [];
        $params = [];

        if (!empty($filters['source'])) {
            $conditions[] = 'source = :source';
            $params[':source'] = $filters['source'];
        }
        if (!empty($filters['status'])) {
            $conditions[] = 'status = :status';
            $params[':status'] = $filters['status'];
        }
        if (!empty($filters['priority'])) {
            $conditions[] = 'priority = :priority';
            $params[':priority'] = $filters['priority'];
        }
        if (!empty($filters['search'])) {
            $conditions[] = '(name LIKE :search OR phone LIKE :search OR email LIKE :search OR company LIKE :search OR industry LIKE :search)';
            $params[':search'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['date_from'])) {
            $conditions[] = 'created_at_unix >= :date_from';
            $params[':date_from'] = strtotime($filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $conditions[] = 'created_at_unix <= :date_to';
            $params[':date_to'] = strtotime($filters['date_to']) + 86400;
        }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $sql = "SELECT * FROM leads $where ORDER BY created_at_unix DESC LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Получить статистику CRM.
     */
    public function getStats(): array {
        $total = $this->pdo->query("SELECT COUNT(*) as cnt FROM leads")->fetch()['cnt'];

        $bySource = $this->pdo->query("
            SELECT source, COUNT(*) as cnt FROM leads GROUP BY source
        ")->fetchAll();

        $byStatus = $this->pdo->query("
            SELECT status, COUNT(*) as cnt FROM leads GROUP BY status
        ")->fetchAll();

        $today = strtotime('today');
        $stmt = $this->pdo->prepare("SELECT COUNT(*) as cnt FROM leads WHERE created_at_unix >= :today");
        $stmt->execute([':today' => $today]);
        $todayLeads = $stmt->fetch()['cnt'];

        return [
            'total' => $total,
            'today' => $todayLeads,
            'by_source' => $bySource,
            'by_status' => $byStatus,
        ];
    }

    /**
     * Обновить статус лида.
     */
    public function updateStatus(string $leadId, string $status): bool {
        $stmt = $this->pdo->prepare("UPDATE leads SET status = :status, updated_at = :now WHERE id = :id");
        return $stmt->execute([
            ':status' => $status,
            ':now' => date('Y-m-d H:i:s'),
            ':id' => $leadId,
        ]);
    }

    /**
     * Добавить касание к лиду.
     */
    public function addTouch(string $leadId, string $type, string $result, string $notes = ''): bool {
        $stmt = $this->pdo->prepare("
            INSERT INTO lead_touches (lead_id, touch_type, touch_date, result, notes)
            VALUES (:lead_id, :type, :date, :result, :notes)
        ");
        return $stmt->execute([
            ':lead_id' => $leadId,
            ':type' => $type,
            ':date' => date('Y-m-d H:i:s'),
            ':result' => mb_substr($result, 0, 500),
            ':notes' => $notes,
        ]);
    }

    /**
     * Получить один лид по ID.
     */
    public function getLead(string $leadId): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM leads WHERE id = :id");
        $stmt->execute([':id' => $leadId]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * Получить касания лида.
     */
    public function getTouches(string $leadId): array {
        $stmt = $this->pdo->prepare("SELECT * FROM lead_touches WHERE lead_id = :id ORDER BY id DESC");
        $stmt->execute([':id' => $leadId]);
        return $stmt->fetchAll();
    }

    /**
     * Нормализация телефона.
     */
    private function normalizePhone(string $phone): string {
        $phone = preg_replace('/[^\d+]/', '', $phone);
        if (strpos($phone, '+7') === 0) {
            return $phone;
        }
        if (strpos($phone, '8') === 0 && strlen($phone) === 11) {
            return '+7' . substr($phone, 1);
        }
        if (strlen($phone) === 10) {
            return '+7' . $phone;
        }
        return $phone;
    }

    /**
     * Сборка поля notes.
     */
    private function buildNotes(array $leadData): string {
        $parts = [];
        if (!empty($leadData['name'])) $parts[] = 'Контакт: ' . $leadData['name'];
        if (!empty($leadData['summary'])) $parts[] = 'Резюме: ' . $leadData['summary'];
        if (!empty($leadData['problem'])) $parts[] = 'Проблема: ' . $leadData['problem'];
        if (!empty($leadData['need'])) $parts[] = 'Потребность: ' . $leadData['need'];
        if (!empty($leadData['objections'])) $parts[] = 'Возражения: ' . $leadData['objections'];
        if (!empty($leadData['audience_type'])) $parts[] = 'Аудитория: ' . $leadData['audience_type'];
        if (!empty($leadData['conversation_id'])) $parts[] = 'Диалог: ' . $leadData['conversation_id'];
        return implode("\n", $parts);
    }
}
