<?php
/**
 * RCB AI — Карточка клиента v1.0
 *
 * Структурированный профиль клиента, который обновляется в ходе диалога.
 *
 * Каждое поле имеет 3 состояния:
 *   - known                — значение подтверждено клиентом
 *   - unknown              — значение ещё не определено (по умолчанию)
 *   - needs_clarification  — значение предложено AI, требует подтверждения
 *
 * Хранение: JSON в CONVERSATIONS_DIR/client_card_{conversation_id}.json
 * Запись атомарная (temp file + rename), как в conversation.php
 */

require_once __DIR__ . '/config.php';

class ClientCard {

    /** Все поля карточки клиента (порядок = логический порядок) */
    public const FIELDS = [
        // Контекст клиента
        'name',
        'company',
        'industry',
        'geography',
        'scale',
        // Ситуация и потребность (SPIN)
        'current_situation',
        'need',
        'problem',
        'implications',
        'desired_result',
        // Критерии выбора
        'tools_used',
        'budget',
        'selection_criteria',
        // Возражения и решение
        'objections',
        'decision_maker',
        'sales_stage',
        'next_step',
        'contact',
        // Новые поля v5.0
        'audience_type',        // entrepreneur | customer | unknown
        'preferred_tariff',     // lite | promo | pro_plus | corporate
        'industry_scenario',    // cafe | salon | shop | restaurant | services | pharmacy | ecommerce | other
    ];

    /** Допустимые статусы поля */
    public const STATUSES = ['known', 'unknown', 'needs_clarification'];

    /** Человекочитаемые подписи полей (для сводки в AI-контекст) */
    private const LABELS = [
        'name'                => 'Имя клиента',
        'company'             => 'Компания',
        'industry'            => 'Ниша / отрасль',
        'geography'           => 'География',
        'scale'               => 'Масштаб бизнеса',
        'current_situation'   => 'Текущая ситуация',
        'need'                => 'Потребность',
        'problem'             => 'Проблема',
        'implications'        => 'Последствия проблемы',
        'desired_result'      => 'Желаемый результат',
        'tools_used'          => 'Используемые инструменты',
        'budget'              => 'Бюджет',
        'selection_criteria'  => 'Критерии выбора',
        'objections'          => 'Возражения',
        'decision_maker'      => 'ЛПР',
        'sales_stage'         => 'Этап сделки',
        'next_step'           => 'Следующий шаг',
        'contact'             => 'Контакт',
        'audience_type'       => 'Тип аудитории',
        'preferred_tariff'    => 'Предпочтительный тариф',
        'industry_scenario'   => 'Отраслевой сценарий',
    ];

    private string $conversationId;
    private array $fields = [];
    private int $createdAt;
    private int $updatedAt;

    public function __construct(string $conversationId) {
        $this->conversationId = $conversationId;
        $this->createdAt = time();
        $this->updatedAt = time();

        // Инициализация — все поля unknown
        foreach (self::FIELDS as $field) {
            $this->fields[$field] = [
                'status' => 'unknown',
                'value'  => null,
            ];
        }

        $this->load();
    }

    // ─────────────────────────────────────────────────────────────
    // Публичные методы
    // ─────────────────────────────────────────────────────────────

    /**
     * Получить одно поле со статусом.
     * @return array {status: string, value: mixed}
     */
    public function getField(string $field): array {
        if (!$this->isValidField($field)) {
            return ['status' => 'unknown', 'value' => null];
        }
        return $this->fields[$field];
    }

    /**
     * Установить поле с указанным статусом.
     */
    public function setField(string $field, $value, string $status = 'known'): bool {
        if (!$this->isValidField($field)) {
            return false;
        }
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }
        // Защита от переполнения
        if (is_string($value) && mb_strlen($value) > 2000) {
            $value = mb_substr($value, 0, 2000);
        }
        $this->fields[$field] = [
            'status' => $status,
            'value'  => $value,
        ];
        $this->updatedAt = time();
        return true;
    }

    /**
     * Установить поле ТОЛЬКО если оно сейчас unknown.
     * Используется, когда AI предполагает значение (needs_clarification),
     * но не должен перезаписывать уже подтверждённые данные.
     */
    public function setFieldIfEmpty(string $field, $value, string $status = 'needs_clarification'): bool {
        if (!$this->isValidField($field)) {
            return false;
        }
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }
        if ($this->fields[$field]['status'] !== 'unknown') {
            return false;
        }
        return $this->setField($field, $value, $status);
    }

    /**
     * Все поля со статусами (для отладки / админки).
     */
    public function getAll(): array {
        return $this->fields;
    }

    /**
     * Только подтверждённые поля (status = known).
     */
    public function getKnownFields(): array {
        $known = [];
        foreach ($this->fields as $field => $data) {
            if ($data['status'] === 'known' && $data['value'] !== null && $data['value'] !== '') {
                $known[$field] = $data['value'];
            }
        }
        return $known;
    }

    /**
     * Человекочитаемая сводка для AI-контекста.
     * Включает известные и требующие уточнения поля.
     */
    public function getSummary(): string {
        $known = [];
        $needsClarify = [];

        foreach ($this->fields as $field => $data) {
            $label = self::LABELS[$field] ?? $field;
            if ($data['status'] === 'known' && $data['value'] !== null && $data['value'] !== '') {
                $known[] = sprintf('%s: %s', $label, $this->formatValue($data['value']));
            } elseif ($data['status'] === 'needs_clarification' && $data['value'] !== null && $data['value'] !== '') {
                $needsClarify[] = sprintf('%s (под вопросом): %s', $label, $this->formatValue($data['value']));
            }
        }

        $parts = [];
        if (!empty($known)) {
            $parts[] = 'ИЗВЕСТНО: ' . implode('; ', $known);
        }
        if (!empty($needsClarify)) {
            $parts[] = 'ПОД ВОПРОСОМ: ' . implode('; ', $needsClarify);
        }
        if (empty($parts)) {
            return 'Карточка клиента пуста — данные пока не собраны.';
        }
        return implode(' | ', $parts);
    }

    /**
     * Сохранить карточку (атомарно).
     */
    public function save(): bool {
        if (!is_dir(CONVERSATIONS_DIR)) {
            @mkdir(CONVERSATIONS_DIR, 0750, true);
        }

        $data = [
            'conversation_id' => $this->conversationId,
            'fields'          => $this->fields,
            'created_at'      => $this->createdAt,
            'updated_at'      => $this->updatedAt,
            'version'         => 1,
        ];

        $file = CONVERSATIONS_DIR . '/client_card_' . $this->conversationId . '.json';
        $tmp  = $file . '.tmp';

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }

        $written = file_put_contents($tmp, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json)) {
            @unlink($tmp);
            return false;
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    /**
     * Удалить карточку.
     */
    public function delete(): bool {
        $file = CONVERSATIONS_DIR . '/client_card_' . $this->conversationId . '.json';
        if (is_file($file)) {
            return @unlink($file);
        }
        return true;
    }

    /**
     * Очистка старых карточек (старше CONVERSATION_TTL).
     * Вызывать периодически из chat.php.
     */
    public static function cleanup(): void {
        if (!is_dir(CONVERSATIONS_DIR)) {
            return;
        }
        $cutoff = time() - CONVERSATION_TTL;
        $count = 0;
        foreach (glob(CONVERSATIONS_DIR . '/client_card_*.json') as $file) {
            if (!is_file($file)) continue;
            $mtime = @filemtime($file);
            if ($mtime && $mtime < $cutoff) {
                @unlink($file);
                $count++;
            }
            if ($count >= 50) break; // не блокируем чат
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние методы
    // ─────────────────────────────────────────────────────────────

    private function isValidField(string $field): bool {
        return in_array($field, self::FIELDS, true);
    }

    private function formatValue($value): string {
        if (is_array($value)) {
            return implode(', ', array_map('strval', $value));
        }
        if (is_bool($value)) {
            return $value ? 'да' : 'нет';
        }
        return (string)$value;
    }

    /**
     * Загрузка карточки из файла.
     */
    private function load(): void {
        $file = CONVERSATIONS_DIR . '/client_card_' . $this->conversationId . '.json';
        if (!is_file($file)) {
            return; // остаётся дефолтная инициализация
        }

        // TTL: удаляем старые карточки
        $mtime = @filemtime($file);
        if ($mtime === false || (time() - $mtime) > CONVERSATION_TTL) {
            @unlink($file);
            return;
        }

        $raw = file_get_contents($file);
        if ($raw === false) {
            return;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['fields']) || !is_array($data['fields'])) {
            // Битый файл — удаляем
            @unlink($file);
            return;
        }

        // Мерж: только валидные поля из сохранённых данных
        foreach (self::FIELDS as $field) {
            if (isset($data['fields'][$field]) && is_array($data['fields'][$field])) {
                $savedStatus = $data['fields'][$field]['status'] ?? 'unknown';
                $savedValue  = $data['fields'][$field]['value']  ?? null;
                if (in_array($savedStatus, self::STATUSES, true)) {
                    $this->fields[$field] = [
                        'status' => $savedStatus,
                        'value'  => $savedValue,
                    ];
                }
            }
        }

        if (isset($data['created_at'])) {
            $this->createdAt = (int)$data['created_at'];
        }
        if (isset($data['updated_at'])) {
            $this->updatedAt = (int)$data['updated_at'];
        }
    }
}

// Периодическая очистка (с вероятностью 1/100)
if (function_exists('mt_rand') && mt_rand(1, 100) === 1) {
    ClientCard::cleanup();
}
