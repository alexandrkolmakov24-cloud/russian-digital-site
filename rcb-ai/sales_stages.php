<?php
/**
 * RCB AI — Управление этапами продажи v1.0
 *
 * Воронка из 12 этапов. Каждый переход валидируется по правилам:
 * нельзя «перепрыгивать» ключевые этапы (например, сразу в lead_transferred
 * без next_step_agreed).
 *
 * Хранение: JSON в CONVERSATIONS_DIR/sales_stage_{conversation_id}.json
 */

require_once __DIR__ . '/config.php';

class SalesStages {

    /** 12 этапов консультации (унифицировано с knowledge/06_sales/consultation_flow.md) */
    public const STAGES = [
        'new_contact',           // 1. первичное обращение
        'contact_established',   // 2. первичный запрос понят
        'audience_identified',   // 3. аудитория определена (business/customer)
        'situation_studied',     // 4. текущая ситуация изучена
        'problem_identified',    // 5. конкретная проблема выявлена
        'implications_defined',  // 6. последствия определены
        'need_formed',           // 7. потребность в результате сформирована
        'solution_presented',    // 8. решение предложено
        'objections_handled',    // 9. возражения отработаны
        'next_step_agreed',      // 10. следующий шаг согласован
        'lead_transferred',      // 11. лид передан
        'deferred_interest',     // 12. отложенный интерес (было: not_relevant)
    ];

    /** Описания этапов (для AI-контекста) */
    private const DESCRIPTIONS = [
        'new_contact' => 'Первичный контакт. Клиент только написал в чат. Цель: понять суть обращения за 1-2 вопроса.',
        'contact_established' => 'Контакт установлен. Первичный запрос понят. Цель: определить аудиторию (предприниматель/покупатель).',
        'audience_identified' => 'Аудитория определена. Цель: для business — изучить ситуацию; для customer — помочь с RC PAY.',
        'situation_studied' => 'Ситуация изучена. Понятно, как клиент работает сейчас. Цель: выявить конкретную трудность.',
        'problem_identified' => 'Проблема выявлена. Клиент подтвердил конкретную сложность. Цель: понять последствия.',
        'implications_defined' => 'Последствия определены. Цель: сформулировать потребность в результате. Внимание: спросить оценку клиента, не называть цифры самим.',
        'need_formed' => 'Потребность сформирована. Клиент озвучил желаемый результат. Цель: предложить решение RC CITY под потребность.',
        'solution_presented' => 'Решение предложено. Цель: отработать возможные сомнения и вопросы.',
        'objections_handled' => 'Возражения отработаны. Цель: договориться о конкретном следующем шаге (звонок, встреча, заявка).',
        'next_step_agreed' => 'Следующий шаг согласован. Цель: получить контакт и согласие на передачу менеджеру.',
        'lead_transferred' => 'Лид передан. Диалог завершён. Кратко поблагодари и проинформируй о сроках обратной связи.',
        'deferred_interest' => 'Отложенный интерес. Клиент пока не готов. Аккуратно уточни, что мешает, и предложи вернуться позже.',
    ];

    /** Рекомендуемые действия для текущего этапа */
    private const NEXT_ACTIONS = [
        'new_contact' => [
            'Коротко поздороваться и представиться (если ещё не поздоровался).',
            'Уточнить суть обращения одним открытым вопросом.',
            'НЕ задавать сразу 3-4 вопроса.',
        ],
        'contact_established' => [
            'Определить аудиторию: предприниматель или покупатель RC PAY.',
            'Если неясно — задать уточняющий вопрос.',
            'Подтвердить понимание запроса одной фразой.',
        ],
        'audience_identified' => [
            'Для предпринимателя: уточнить нишу, город, масштаб.',
            'Для покупателя: помочь с RC PAY (баланс, QR, партнёры).',
            'Подтвердить понимание запроса.',
        ],
        'situation_studied' => [
            'Спросить, как сейчас устроен процесс (лояльность, привлечение клиентов).',
            'Уточнить, что работает, а что нет.',
            'Подвести к конкретной трудности.',
        ],
        'problem_identified' => [
            'Резюмировать проблему своими словами.',
            'Спросить, как именно она проявляется.',
            'НЕ предлагать решение до понимания последствий.',
        ],
        'implications_defined' => [
            'Спросить, как клиент оценивает последствия проблемы (его оценку, не свои расчёты).',
            'Уточнить влияние на повторные продажи и клиентскую базу.',
            'Подвести клиента к формулировке желаемого результата.',
            'НЕ называть конкретные цифры потерь — только оценка клиента.',
        ],
        'need_formed' => [
            'Сформулировать потребность в виде результата.',
            'Получить подтверждение клиента.',
            'Связать результат с возможностями RC CITY.',
        ],
        'solution_presented' => [
            'Кратко объяснить выгоду (1-2 предложения): кэшбэк возвращается в бизнес.',
            'Назвать цену и сроки.',
            'Предложить тестовый период.',
        ],
        'objections_handled' => [
            'Снять сомнения по цене, срокам, сложности.',
            'Привести пример похожего клиента.',
            'Перейти к конкретному следующему шагу.',
        ],
        'next_step_agreed' => [
            'Зафиксировать договорённость (звонок, встреча, заявка).',
            'Запросить контакт (телефон или почту).',
            'Подтвердить сроки обратной связи.',
        ],
        'lead_transferred' => [
            'Поблагодарить за доверие.',
            'Сообщить, когда менеджер свяжется.',
            'Завершить диалог мягко.',
        ],
        'deferred_interest' => [
            'Уточнить, что мешает решить вопрос сейчас.',
            'Предложить вернуться через месяц.',
            'Оставить контакты для самостоятельного обращения.',
        ],
    ];

    /** Карта допустимых переходов (откуда → куда можно перейти напрямую) */
    private const TRANSITIONS = [
        'new_contact'           => ['contact_established', 'deferred_interest'],
        'contact_established'   => ['audience_identified', 'situation_studied', 'deferred_interest'],
        'audience_identified'   => ['situation_studied', 'problem_identified', 'deferred_interest'],
        'situation_studied'     => ['problem_identified', 'need_formed', 'deferred_interest'],
        'problem_identified'    => ['implications_defined', 'need_formed', 'deferred_interest'],
        'implications_defined'  => ['need_formed', 'solution_presented', 'deferred_interest'],
        'need_formed'           => ['solution_presented', 'deferred_interest'],
        'solution_presented'    => ['objections_handled', 'next_step_agreed', 'deferred_interest'],
        'objections_handled'    => ['next_step_agreed', 'solution_presented', 'deferred_interest'],
        'next_step_agreed'      => ['lead_transferred', 'objections_handled', 'deferred_interest'],
        'lead_transferred'      => [], // терминальный
        'deferred_interest'     => ['new_contact', 'contact_established'],
    ];

    private string $conversationId;
    private string $stage;
    private array $history = [];
    private int $createdAt;
    private int $updatedAt;

    public function __construct(string $conversationId) {
        $this->conversationId = $conversationId;
        $this->stage = 'new_contact';
        $this->createdAt = time();
        $this->updatedAt = time();
        $this->load();
    }

    // ─────────────────────────────────────────────────────────────
    // Публичные методы
    // ─────────────────────────────────────────────────────────────

    public function getStage(): string {
        return $this->stage;
    }

    /**
     * Установить этап с валидацией (без проверки перехода).
     * Используется для инициализации или восстановления.
     */
    public function setStage(string $stage): bool {
        if (!in_array($stage, self::STAGES, true)) {
            return false;
        }
        if ($stage === $this->stage) {
            return true; // ничего не делаем
        }
        $this->stage = $stage;
        $this->updatedAt = time();
        return true;
    }

    /**
     * Можно ли перейти из текущего этапа в указанный?
     */
    public function canTransitionTo(string $newStage): bool {
        if (!in_array($newStage, self::STAGES, true)) {
            return false;
        }
        if ($newStage === $this->stage) {
            return true;
        }
        $allowed = self::TRANSITIONS[$this->stage] ?? [];
        return in_array($newStage, $allowed, true);
    }

    /**
     * Перейти на новый этап с проверкой правил.
     * @return bool true если переход выполнен (или уже на этом этапе)
     */
    public function transitionTo(string $newStage): bool {
        if (!$this->canTransitionTo($newStage)) {
            return false;
        }
        if ($newStage === $this->stage) {
            return true;
        }
        $oldStage = $this->stage;
        $this->stage = $newStage;
        $this->updatedAt = time();
        $this->history[] = [
            'from'      => $oldStage,
            'to'        => $newStage,
            'timestamp' => time(),
        ];
        return true;
    }

    /**
     * История переходов (для аналитики и отладки).
     */
    public function getStageHistory(): array {
        return $this->history;
    }

    /**
     * Описание текущего этапа для AI-контекста.
     */
    public function getStageDescription(): string {
        $desc = self::DESCRIPTIONS[$this->stage] ?? '';
        return sprintf('ЭТАП: %s — %s', $this->stage, $desc);
    }

    /**
     * Рекомендуемые действия для текущего этапа.
     */
    public function getNextActions(): array {
        return self::NEXT_ACTIONS[$this->stage] ?? [];
    }

    /**
     * Эвристический анализ сообщения клиента и ответа AI
     * для автоматического перехода на следующий этап.
     *
     * @param string $userMessage Сообщение клиента
     * @param string $aiResponse  Ответ AI (для анализа, упомянул ли продукт)
     * @param ClientCard $card    Карточка клиента (для проверки заполненности)
     * @return string|null Новый этап, если переход выполнен; null — без изменений
     */
    public function analyzeAndTransition(string $userMessage, string $aiResponse, $card = null): ?string {
        $lowerUser = mb_strtolower($userMessage);
        $lowerAi   = mb_strtolower($aiResponse);

        // Клиент отказался / нет интереса — переводим в deferred_interest
        if (preg_match('/(не интересно|не надо|отстань|отвалите|до свидания|мимо|нет спасибо)\b/iu', $lowerUser)) {
            if ($this->transitionTo('deferred_interest')) {
                return 'deferred_interest';
            }
        }

        // Клиент просит отложить
        if (preg_match('/(позже|потом|через месяц|не сейчас|подумаю|вернёмся|вернемся)\b/iu', $lowerUser)) {
            if ($this->canTransitionTo('deferred_interest') && $this->transitionTo('deferred_interest')) {
                return 'deferred_interest';
            }
        }

        // Клиент даёт контакт → можно сразу к next_step_agreed / lead_transferred
        if (preg_match('/(\+7|8\s?\(?\d{3}|телефон|мой телефон|email|почта|@|связаться со мной|перезвоните|наберите)\b/iu', $lowerUser)) {
            if ($this->canTransitionTo('next_step_agreed') && $this->transitionTo('next_step_agreed')) {
                return 'next_step_agreed';
            }
        }

        // AI упомянул конкретный продукт / решение → solution_presented
        if (preg_match('/(rc city|рц сити|программа лояльности|тариф промо|18 000|18000|rc pay|rc kassa|rc processing)\b/iu', $lowerAi)) {
            if ($this->canTransitionTo('solution_presented') && $this->transitionTo('solution_presented')) {
                return 'solution_presented';
            }
        }

        // Карточка достаточно заполнена → продвигаемся по SPIN
        if ($card !== null && method_exists($card, 'getKnownFields')) {
            $known = $card->getKnownFields();
            // Если знаем проблему и последствия → need_formed
            if (isset($known['problem'], $known['implications']) && !isset($known['desired_result'])) {
                if ($this->canTransitionTo('need_formed') && $this->transitionTo('need_formed')) {
                    return 'need_formed';
                }
            }
            // Если знаем текущую ситуацию → problem_identified
            if (isset($known['current_situation']) && !isset($known['problem'])) {
                if ($this->canTransitionTo('problem_identified') && $this->transitionTo('problem_identified')) {
                    return 'problem_identified';
                }
            }
            // Если знаем industry → situation_studied
            if (isset($known['industry']) && $this->stage === 'contact_established') {
                if ($this->transitionTo('situation_studied')) {
                    return 'situation_studied';
                }
            }
        }

        return null;
    }

    public function save(): bool {
        if (!is_dir(CONVERSATIONS_DIR)) {
            @mkdir(CONVERSATIONS_DIR, 0750, true);
        }
        $data = [
            'conversation_id' => $this->conversationId,
            'stage'           => $this->stage,
            'history'         => $this->history,
            'created_at'      => $this->createdAt,
            'updated_at'      => $this->updatedAt,
            'version'         => 1,
        ];
        $file = CONVERSATIONS_DIR . '/sales_stage_' . $this->conversationId . '.json';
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

    public function delete(): bool {
        $file = CONVERSATIONS_DIR . '/sales_stage_' . $this->conversationId . '.json';
        if (is_file($file)) {
            return @unlink($file);
        }
        return true;
    }

    public static function cleanup(): void {
        if (!is_dir(CONVERSATIONS_DIR)) {
            return;
        }
        $cutoff = time() - CONVERSATION_TTL;
        $count = 0;
        foreach (glob(CONVERSATIONS_DIR . '/sales_stage_*.json') as $file) {
            if (!is_file($file)) continue;
            $mtime = @filemtime($file);
            if ($mtime && $mtime < $cutoff) {
                @unlink($file);
                $count++;
            }
            if ($count >= 50) break;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Загрузка
    // ─────────────────────────────────────────────────────────────

    private function load(): void {
        $file = CONVERSATIONS_DIR . '/sales_stage_' . $this->conversationId . '.json';
        if (!is_file($file)) {
            return;
        }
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
        if (!is_array($data) || !isset($data['stage'])) {
            @unlink($file);
            return;
        }
        if (in_array($data['stage'], self::STAGES, true)) {
            $this->stage = $data['stage'];
        }
        if (isset($data['history']) && is_array($data['history'])) {
            $this->history = $data['history'];
        }
        if (isset($data['created_at'])) {
            $this->createdAt = (int)$data['created_at'];
        }
        if (isset($data['updated_at'])) {
            $this->updatedAt = (int)$data['updated_at'];
        }
    }
}

// Периодическая очистка
if (function_exists('mt_rand') && mt_rand(1, 100) === 1) {
    SalesStages::cleanup();
}
