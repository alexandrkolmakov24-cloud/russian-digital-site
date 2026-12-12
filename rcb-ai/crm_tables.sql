-- ═══════════════════════════════════════════════════════════════
-- RCB CRM — SQL для ручного создания таблиц в MySQL (SpaceWeb)
-- ═══════════════════════════════════════════════════════════════
--
-- ВНИМАНИЕ: Обычно этот файл НЕ НУЖЕН — таблицы создаются автоматически
-- при первом запуске CRM (метод initSchema() в crm_db.php).
--
-- Используйте этот файл ТОЛЬКО если авто-создание не сработало
-- (например, если у пользователя MySQL нет прав CREATE TABLE).
--
-- ИНСТРУКЦИЯ:
--   1. Панель SpaceWeb → Базы данных → phpMyAdmin
--   2. Выберите базу infokontu2 (слева в списке)
--   3. Вкладка «SQL»
--   4. Вставьте весь этот текст
--   5. Нажмите «Выполнить»
--

-- Таблица лидов (единая база для сайта, парсера, userbot)
CREATE TABLE IF NOT EXISTS leads (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Таблица касаний (звонки, письма, встречи)
CREATE TABLE IF NOT EXISTS lead_touches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    lead_id VARCHAR(80) NOT NULL,
    touch_type VARCHAR(30),
    touch_date VARCHAR(30),
    result VARCHAR(500),
    notes TEXT,
    INDEX idx_lead_id (lead_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Проверка: покажет список таблиц после создания
SHOW TABLES;
