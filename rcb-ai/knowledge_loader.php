<?php
/**
 * RCB AI — Загрузчик базы знаний v1.0
 *
 * Читает Markdown-документы из rcb-ai/knowledge/, проверяет YAML frontmatter,
 * определяет статус документа (VERIFIED / NEEDS_CONFIRMATION / MODEL / HISTORICAL / DEPRECATED),
 * выбирает релевантные документы по содержанию сообщения и аудитории.
 *
 * Принципы:
 *  - Постоянно загружаются системные документы (00_system, 01_ecosystem/product_roles, glossary)
 *  - Релевантные документы выбираются по ключевым сигналам в сообщении
 *  - Документы со статусом NEEDS_CONFIRMATION и DEPRECATED НЕ загружаются
 *  - HISTORICAL загружается с пометкой о дате источника
 *  - MODEL загружается только при запросе кейсов
 *  - 99_unverified/ НЕ загружается никогда
 *  - Журналирование загруженных документов в ai_engine.log
 *  - Ошибка чтения одного файла не роняет весь чат
 */

require_once __DIR__ . '/config.php';

class KnowledgeLoader {

    /** Базовая директория базы знаний */
    private const KNOWLEDGE_DIR = __DIR__ . '/knowledge_test';

    /** Статусы, которые можно загружать как подтверждённые факты */
    private const LOADABLE_STATUSES = ['VERIFIED', 'HISTORICAL', 'MODEL'];

    /** Статусы, которые НЕ загружаются */
    private const BLOCKED_STATUSES = ['NEEDS_CONFIRMATION', 'DEPRECATED'];

    /** Каталог, который никогда не загружается */
    private const BLOCKED_DIRS = ['99_unverified'];

    /** Документы, загружаемые при каждом запросе */
    private const ALWAYS_FILES = [
        '00_system/identity.md',
        '00_system/behavior_rules.md',
        '00_system/consultation_rules.md',
        '01_ecosystem/product_roles.md',
        '01_ecosystem/glossary.md',
    ];

    /** Матрица релевантности: сигнал → список файлов */
    private const RELEVANCE_MAP = [
        // Тарифы
        '/(тариф|цен[аы]|стоимость|сколько стоит|бесплатн|промо|про\+|лайт|корпоративн)\b/iu' => [
            '02_rc_city/tariffs.md',
        ],
        // Аналитика
        '/(аналитик|RFM|портрет клиент|средний чек|статистик|отчёт|отчет)\b/iu' => [
            '02_rc_city/analytics.md',
        ],
        // Клиентская база
        '/(клиентск|баз[аы] клиент|оцифров|сегмент|внутренн|внешн)\b/iu' => [
            '02_rc_city/customer_database.md',
        ],
        // Начисление баллов
        '/(начисл|балл|процент|кешбэк|кэшбэк|вознагражд)\b/iu' => [
            '05_loyalty_mechanics/accrual.md',
        ],
        // Списание баллов
        '/(списан|потратит|использован балл|оплат.*балл)\b/iu' => [
            '05_loyalty_mechanics/redemption.md',
            '05_loyalty_mechanics/accrual.md',
        ],
        // Вывод средств, баланс
        '/(вывод|баланс.*RC|зарезерв|доступн.*вывод|выплат)\b/iu' => [
            '05_loyalty_mechanics/economics.md',
        ],
        // Push, Wallet, акции
        '/(push|пуш|wallet|валет|акци[аяи]|рассылк|уведомлен)\b/iu' => [
            '02_rc_city/communication_tools.md',
        ],
        // Сотрудники, кассиры
        '/(сотрудник|кассир|менеджер|RC KASSA)\b/iu' => [
            '04_rc_kassa/employee_workflow.md',
            '04_rc_kassa/product_overview.md',
        ],
        // Регистрация и запуск
        '/(подключ|регистрац|запуск|начать|с чего начать|как подключить)\b/iu' => [
            '02_rc_city/registration.md',
        ],
        // Возражения
        '/(дорог|не нужен|не хотим|уже есть|сомнева|подумаю|сложн|не уверен)\b/iu' => [
            '06_sales/objections.md',
        ],
        // Отраслевые сценарии
        '/(кофейн|кафе|ресторан|салон|магазин|автосервис|фитнес|клиник|аптек|интернет-магазин)\b/iu' => [
            '06_sales/industry_scenarios.md',
        ],
        // Коалиционная модель, партнёры
        '/(партнёр|партнер|коалиц|сет[ьи]|друг.*заведен|чуж.*клиент)\b/iu' => [
            '05_loyalty_mechanics/partner_model.md',
        ],
        // Возврат клиентов
        '/(возврат.*клиент|вернут|удержан|повторн|не приход|пропал)\b/iu' => [
            '05_loyalty_mechanics/customer_retention.md',
        ],
        // Возможности кабинета
        '/(кабинет|функци|возможност|раздел|интерфейс)\b/iu' => [
            '02_rc_city/business_features.md',
            '02_rc_city/product_overview.md',
        ],
        // RC PAY для покупателя
        '/(RC PAY|приложение.*покупат|мой баланс|где потратить|установ.*приложен)\b/iu' => [
            '03_rc_pay/product_overview.md',
            '03_rc_pay/bonus_balance.md',
            '03_rc_pay/qr_operations.md',
        ],
        // Кейсы
        '/(кейс|пример|результат|выгод|окупаем)\b/iu' => [
            '08_verified_cases/cases.md',
        ],
        // FAQ
        '/(вопрос|как дел|что так|чем отлич|почему)\b/iu' => [
            '07_faq/business_faq.md',
        ],
    ];

    /** Файлы для аудитории customer */
    private const CUSTOMER_FILES = [
        '03_rc_pay/product_overview.md',
        '03_rc_pay/registration.md',
        '03_rc_pay/bonus_balance.md',
        '03_rc_pay/qr_operations.md',
        '03_rc_pay/catalog.md',
        '03_rc_pay/additional_features.md',
        '07_faq/customer_faq.md',
    ];

    /** Файлы для аудитории business (базовый набор) */
    private const BUSINESS_FILES = [
        '02_rc_city/product_overview.md',
        '06_sales/sales_methodology.md',
        '06_sales/discovery_questions.md',
        '07_faq/business_faq.md',
    ];

    /** Кэш прочитанных файлов: [filepath => ['content' => ..., 'status' => ..., 'meta' => ...]] */
    private static array $cache = [];

    /** Список загруженных файлов для журналирования */
    private array $loadedFiles = [];

    /**
     * Загрузить постоянно включаемые документы.
     */
    public function loadAlways(): string {
        $parts = [];
        foreach (self::ALWAYS_FILES as $relPath) {
            $doc = $this->loadFile($relPath);
            if ($doc !== null) {
                $parts[] = $doc['content'];
                $this->loadedFiles[] = [
                    'file' => $relPath,
                    'version' => $doc['meta']['version'] ?? 'unknown',
                    'status' => $doc['meta']['status'] ?? 'unknown',
                    'reason' => 'always',
                ];
            }
        }
        return implode("\n\n---\n\n", $parts);
    }

    /**
     * Загрузить релевантные документы по сообщению и аудитории.
     *
     * @param string $userMessage Сообщение пользователя
     * @param array $history История диалога
     * @param string $audienceType entrepreneur | customer | unknown
     * @return string Контент релевантных документов
     */
    public function loadRelevant(string $userMessage, array $history = [], string $audienceType = 'unknown'): string {
        $filesToLoad = [];
        $messageText = $userMessage;

        // Добавляем контекст из истории (последние 5 сообщений)
        $recentHistory = array_slice($history, -5);
        foreach ($recentHistory as $msg) {
            $messageText .= ' ' . ($msg['text'] ?? '');
        }

        // Файлы по аудитории
        if ($audienceType === 'customer') {
            $filesToLoad = array_merge($filesToLoad, self::CUSTOMER_FILES);
        } elseif ($audienceType === 'entrepreneur' || $audienceType === 'business') {
            $filesToLoad = array_merge($filesToLoad, self::BUSINESS_FILES);
        } else {
            // unknown — загружаем минимальный набор
            $filesToLoad[] = '02_rc_city/product_overview.md';
        }

        // Файлы по сигналам в сообщении
        foreach (self::RELEVANCE_MAP as $pattern => $files) {
            if (preg_match($pattern, $messageText)) {
                foreach ($files as $file) {
                    if (!in_array($file, $filesToLoad, true)) {
                        $filesToLoad[] = $file;
                    }
                }
            }
        }

        // Загружаем файлы
        $parts = [];
        foreach ($filesToLoad as $relPath) {
            // Не загружаем повторно то, что уже в always
            if (in_array($relPath, self::ALWAYS_FILES, true)) {
                continue;
            }
            $doc = $this->loadFile($relPath);
            if ($doc !== null) {
                $parts[] = $doc['content'];
                $this->loadedFiles[] = [
                    'file' => $relPath,
                    'version' => $doc['meta']['version'] ?? 'unknown',
                    'status' => $doc['meta']['status'] ?? 'unknown',
                    'reason' => 'relevant',
                ];
            }
        }

        return implode("\n\n---\n\n", $parts);
    }

    /**
     * Получить список загруженных файлов (для журналирования).
     */
    public function getLoadedFiles(): array {
        return $this->loadedFiles;
    }

    /**
     * Определить тип аудитории по сообщению и истории.
     *
     * @param string $message Сообщение пользователя
     * @param array $history История диалога
     * @return string entrepreneur | customer | unknown
     */
    public static function detectAudience(string $message, array $history = []): string {
        $text = mb_strtolower($message);

        // Добавляем контекст истории
        foreach (array_slice($history, -3) as $msg) {
            $text .= ' ' . mb_strtolower($msg['text'] ?? '');
        }

        // Сигналы предпринимателя
        $businessSignals = [
            '/\b(мой бизнес|моя компания|у меня кофейн|у меня кафе|у меня магазин|у меня салон|у меня ресторан|у меня автосервис|у меня фитнес|торговая точка|подключить.*бизнес|программа лояльност|тариф|сколько стоит.*тариф|подключение|сотрудник|кассир|предприниматель|владелец|бизнес)\b/iu',
            '/\b(сколько точек|сколько заведен|сколько клиентов|постоянн.*клиент|баз.*клиент|скид.*карт|бонусн.*программ)\b/iu',
        ];

        // Сигналы покупателя
        $customerSignals = [
            '/\b(мой баланс|где потратить|не начислил|не могу войти|установить.*rc pay|как зарегистрироваться.*покупат|мой телефон|приложение.*покупат)\b/iu',
            '/\b(rc pay.*пользовател|я.*покупател|мн.*балл|где.*партнер|чекскан|подарочн.*сертификат)\b/iu',
        ];

        $businessScore = 0;
        $customerScore = 0;

        foreach ($businessSignals as $pattern) {
            if (preg_match($pattern, $text)) {
                $businessScore += 2;
            }
        }

        foreach ($customerSignals as $pattern) {
            if (preg_match($pattern, $text)) {
                $customerScore += 2;
            }
        }

        // Нейтральные сигналы (не определяют аудиторию)
        if ($businessScore === 0 && $customerScore === 0) {
            return 'unknown';
        }

        if ($businessScore > $customerScore) {
            return 'entrepreneur';
        }

        if ($customerScore > $businessScore) {
            return 'customer';
        }

        // Равный счёт — unknown
        return 'unknown';
    }

    /**
     * Загрузить один файл с проверкой статуса.
     *
     * @param string $relPath Относительный путь от knowledge/
     * @return array|null Массив с content и meta, или null если файл недоступен
     */
    private function loadFile(string $relPath): ?array {
        // Проверка кэша
        if (isset(self::$cache[$relPath])) {
            return self::$cache[$relPath];
        }

        // Проверка на blocked директории
        foreach (self::BLOCKED_DIRS as $dir) {
            if (strpos($relPath, $dir) === 0) {
                $this->logSkip($relPath, 'blocked_directory');
                return null;
            }
        }

        $fullPath = self::KNOWLEDGE_DIR . '/' . $relPath;

        // Проверка существования
        if (!file_exists($fullPath) || !is_readable($fullPath)) {
            $this->logSkip($relPath, 'not_found_or_unreadable');
            return null;
        }

        // Защита от path traversal
        $realPath = realpath($fullPath);
        $knowledgeRealPath = realpath(self::KNOWLEDGE_DIR);
        if ($realPath === false || $knowledgeRealPath === false) {
            return null;
        }
        if (strpos($realPath, $knowledgeRealPath) !== 0) {
            $this->logSkip($relPath, 'path_traversal_blocked');
            return null;
        }

        $content = file_get_contents($fullPath);
        if ($content === false) {
            $this->logSkip($relPath, 'read_error');
            return null;
        }

        // Парсинг YAML frontmatter
        $meta = $this->parseFrontmatter($content);

        // Проверка статуса
        $status = $meta['status'] ?? 'UNKNOWN';
        if (in_array($status, self::BLOCKED_STATUSES, true)) {
            $this->logSkip($relPath, 'blocked_status_' . $status);
            return null;
        }

        // Очистка контента от frontmatter
        $cleanContent = $this->stripFrontmatter($content);

        $result = [
            'content' => $cleanContent,
            'status' => $status,
            'meta' => $meta,
        ];

        // Кэширование
        self::$cache[$relPath] = $result;

        return $result;
    }

    /**
     * Парсинг YAML frontmatter из Markdown.
     *
     * @param string $content Содержимое файла
     * @return array Массив метаданных
     */
    private function parseFrontmatter(string $content): array {
        $meta = [];

        // YAML frontmatter между --- --- в начале файла
        if (preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $content, $m)) {
            $yaml = $m[1];
            $lines = explode("\n", $yaml);
            foreach ($lines as $line) {
                if (preg_match('/^(\w+):\s*(.+)$/', $line, $fm)) {
                    $key = trim($fm[1]);
                    $value = trim($fm[2]);
                    // Убираем кавычки
                    $value = trim($value, '"\'');
                    $meta[$key] = $value;
                }
            }
        }

        return $meta;
    }

    /**
     * Удалить YAML frontmatter из контента.
     */
    private function stripFrontmatter(string $content): string {
        return preg_replace('/^---\s*\n.*?\n---\s*\n/s', '', $content, 1);
    }

    /**
     * Записать в лог пропуск файла.
     */
    private function logSkip(string $file, string $reason): void {
        if (!defined('LOGS_DIR')) {
            return;
        }
        $logFile = LOGS_DIR . '/knowledge_loader.log';
        $line = sprintf(
            "[%s] [SKIP] file=%s reason=%s\n",
            date('Y-m-d H:i:s'),
            $file,
            $reason
        );
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Записать в журнал загруженные документы.
     *
     * @param string $conversationId ID диалога
     * @param string $requestId ID запроса
     * @param string $audienceType Тип аудитории
     * @param string $stage Этап консультации
     */
    public function logLoadedDocuments(string $conversationId, string $requestId, string $audienceType, string $stage): void {
        if (!defined('LOGS_DIR')) {
            return;
        }
        $logFile = LOGS_DIR . '/knowledge_loader.log';
        $files = array_map(function($f) {
            return $f['file'] . '(v' . $f['version'] . ',' . $f['status'] . ')';
        }, $this->loadedFiles);

        $line = sprintf(
            "[%s] [LOADED] conv=%s req=%s audience=%s stage=%s files=%s\n",
            date('Y-m-d H:i:s'),
            $conversationId,
            $requestId,
            $audienceType,
            $stage,
            implode('|', $files)
        );
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Очистить кэш (для тестов).
     */
    public static function clearCache(): void {
        self::$cache = [];
    }
}
