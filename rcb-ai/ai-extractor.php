<?php
/**
 * RCB AI — Экстрактор структурированных данных из ответа Gemini v1.0
 *
 * Заменяет эвристику парсинга INTERNAL-тега: вместо текстового тега
 * [INTERNAL: card=X, stage=Y] Gemini возвращает структурированный JSON
 * с полями answer, client_update, stage_suggestion, next_step_suggestion.
 *
 * JSON-схема ответа Gemini:
 * {
 *   "answer": "Текст ответа для клиента",
 *   "client_update": {
 *     "industry": {"value": "кофейня", "status": "known", "confidence": 0.96},
 *     "problem": {"value": "нет повторных продаж", "status": "known", "confidence": 0.88}
 *   },
 *   "stage_suggestion": {
 *     "stage": "situation_studied",
 *     "reason": "Клиент сообщил нишу и формат бизнеса"
 *   },
 *   "next_step_suggestion": null
 * }
 *
 * Фолбэк-стратегия:
 *  1. JSON валиден → используем структуру
 *  2. JSON обёрнут в ```json ... ``` → вычищаем и парсим
 *  3. Текст содержит [INTERNAL: card=X, stage=Y] → извлекаем legacy-тег
 *  4. Чистый текст → answer=текст, обновлений нет
 *
 * Безопасность:
 *  - contact и consent поля NEVER не обновляются AI (только через форму заявки / чекбокс)
 *  - known поля не перезаписываются needs_clarification / unknown
 *  - confidence ограничен 0.0-1.0
 *  - stage_suggestion валидируется по карте переходов SalesStages::TRANSITIONS
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/client_card.php';
require_once __DIR__ . '/sales_stages.php';
require_once __DIR__ . '/disc_adapter.php';

class AiExtractor {

    /**
     * Поля карточки, которые AI МОЖЕТ обновлять (17 из 18 ClientCard-полей).
     * contact исключён — требует явного действия пользователя (форма заявки).
     * consent концептуально тоже запрещён, но не входит в ClientCard::FIELDS
     * (отслеживается отдельно в LeadManager) — см. FORBIDDEN_FIELDS.
     */
    public const UPDATABLE_FIELDS = [
        'name', 'company', 'industry', 'geography', 'scale',
        'current_situation', 'need', 'problem', 'implications', 'desired_result',
        'tools_used', 'budget', 'selection_criteria',
        'objections', 'decision_maker', 'sales_stage', 'next_step',
    ];

    /**
     * Поля, которые AI НЕ МОЖЕТ обновлять никогда.
     * Требуют явного действия пользователя (форма заявки / чекбокс согласия).
     */
    public const FORBIDDEN_FIELDS = [
        'contact',   // телефон / email — только из формы заявки (chat.php action=lead)
        'consent',   // согласие на обработку данных — только из чекбокса в форме заявки
    ];

    /**
     * Допустимые статусы поля в AI-ответе.
     * Расширенный набор: ClientCard нативно поддерживает первые 3,
     * остальные 2 ('conflicting', 'not_applicable') AI может предлагать,
     * но они маппятся на 'needs_clarification' / 'unknown' при записи в карточку.
     */
    public const VALID_STATUSES = [
        'known',                // значение подтверждено клиентом
        'unknown',              // значение не определено
        'needs_clarification',  // предложено AI, требует подтверждения
        'conflicting',          // противоречит ранее известному — переспросить
        'not_applicable',       // не применимо к данному клиенту
    ];

    // ─────────────────────────────────────────────────────────────
    // Публичные API
    // ─────────────────────────────────────────────────────────────

    /**
     * Распарсить «сырой» ответ Gemini в структурированный массив.
     *
     * Алгоритм:
     *  1. Если JSON валиден → нормализуем и возвращаем структуру
     *  2. Если JSON обёрнут в ```json ... ``` → вычищаем и парсим
     *  3. Если в тексте есть [INTERNAL: card=X, stage=Y] → извлекаем legacy
     *  4. Иначе — чистый текстовый фолбэк
     *
     * @param string $rawResponse Сырой текст ответа Gemini (после stripMarkdown)
     * @return array {
     *   answer:               string,   — текст для клиента (без INTERNAL-тега)
     *   client_update:        array,    — map[field => {value, status, confidence}]
     *   stage_suggestion:     array|null, — {stage, reason} или null
     *   next_step_suggestion: string|null,
     *   source:               string    — 'json' | 'plain' | 'internal_tag'
     * }
     */
    public static function parseResponse(string $rawResponse): array {
        $rawResponse = trim($rawResponse);
        if ($rawResponse === '') {
            return [
                'answer'               => '',
                'client_update'        => [],
                'stage_suggestion'     => null,
                'next_step_suggestion' => null,
                'source'               => 'plain',
            ];
        }

        // ── 1. Попытка декодировать JSON (после очистки code-fence) ──
        $cleaned = self::stripJsonCodeFence($rawResponse);
        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return self::normalizeJsonResponse($decoded);
        }

        // ── 2. Фолбэк: пытаемся вытащить JSON-блок из текста ─────────
        // Gemini иногда добавляет пояснения вокруг JSON
        if (preg_match('/\{[\s\S]*\}/u', $cleaned, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return self::normalizeJsonResponse($decoded);
            }
        }

        // ── 3. Фолбэк: INTERNAL-тег (обратная совместимость) ─────────
        if (preg_match('/\[INTERNAL:\s*([^\]]+)\]/iu', $rawResponse, $m)) {
            $body       = $m[1];
            $cardField  = null;
            $stage      = null;
            if (preg_match('/card\s*=\s*([a-z_]+)/i', $body, $cm)) {
                $cardField = $cm[1];
            }
            if (preg_match('/stage\s*=\s*([a-z_]+)/i', $body, $sm)) {
                $stage = $sm[1];
            }
            // Удаляем INTERNAL-тег из ответа, который увидит клиент
            $answer = trim(preg_replace('/\s*\[INTERNAL:\s*[^\]]+\]\s*/iu', ' ', $rawResponse));

            $clientUpdate = [];
            if ($cardField !== null && $cardField !== 'none') {
                // В legacy-теге значение не передаётся — помечаем как needs_clarification,
                // реальное значение chat.php извлечёт эвристически из сообщения
                $clientUpdate[$cardField] = [
                    'value'      => null,
                    'status'     => 'needs_clarification',
                    'confidence' => 0.5,
                ];
            }

            $stageSuggestion = null;
            if ($stage !== null && $stage !== 'none') {
                $stageSuggestion = [
                    'stage'  => $stage,
                    'reason' => 'Извлечено из INTERNAL-тега (legacy fallback)',
                ];
            }

            return [
                'answer'               => $answer,
                'client_update'        => $clientUpdate,
                'stage_suggestion'     => $stageSuggestion,
                'next_step_suggestion' => null,
                'source'               => 'internal_tag',
            ];
        }

        // ── 4. Чистый текст без структуры ───────────────────────────
        return [
            'answer'               => $rawResponse,
            'client_update'        => [],
            'stage_suggestion'     => null,
            'next_step_suggestion' => null,
            'source'               => 'plain',
        ];
    }

    /**
     * Валидировать client_update из ответа AI против текущей карточки.
     *
     * Правила:
     *  1. Поле должно быть в списке 18 полей ClientCard::FIELDS.
     *  2. Поле НЕ должно быть contact/consent (FORBIDDEN_FIELDS).
     *  3. Статус должен быть из VALID_STATUSES.
     *  4. confidence должен быть числом 0.0-1.0 (или дефолт 0.5).
     *  5. НЕ перезаписывать поле со статусом 'known' статусом 'needs_clarification'.
     *  6. НЕ перезаписывать поле со статусом 'known' статусом 'unknown'.
     *  7. Если value пустое — пропускаем (кроме статусов unknown/not_applicable).
     *
     * @param array $update AI client_update: [field => {value, status, confidence}]
     * @param ClientCard $card Текущая карточка клиента
     * @return array Только валидированные обновления в том же формате
     */
    public static function validateClientUpdate(array $update, ClientCard $card): array {
        $validated = [];

        foreach ($update as $field => $entry) {
            // Поле должно быть строкой-ключом
            if (!is_string($field)) {
                continue;
            }
            $field = strtolower($field);

            // 1. Поле должно быть в списке 18 полей ClientCard
            if (!in_array($field, ClientCard::FIELDS, true)) {
                continue;
            }

            // 2. Запрещённые поля — contact и consent никогда не обновляем AI
            if (in_array($field, self::FORBIDDEN_FIELDS, true)) {
                continue;
            }

            // Структура entry должна быть массивом
            if (!is_array($entry)) {
                continue;
            }

            $value      = $entry['value']      ?? null;
            $status     = $entry['status']     ?? null;
            $confidence = $entry['confidence'] ?? null;

            // 3. Статус должен быть валидным
            if (!is_string($status) || !in_array($status, self::VALID_STATUSES, true)) {
                continue;
            }

            // 4. confidence 0.0-1.0
            if (!is_numeric($confidence)) {
                $confidence = 0.5;
            }
            $confidence = (float)$confidence;
            if ($confidence < 0.0) {
                $confidence = 0.0;
            }
            if ($confidence > 1.0) {
                $confidence = 1.0;
            }
            // Округление до 2 знаков для чистоты
            $confidence = round($confidence, 2);

            // 7. Пустое значение допустимо только для unknown / not_applicable
            $isEmptyValue = ($value === null
                || $value === ''
                || (is_array($value) && empty($value)));
            if ($isEmptyValue && !in_array($status, ['unknown', 'not_applicable'], true)) {
                continue;
            }

            // Ограничение длины значения (защита от переполнения)
            if (is_string($value) && mb_strlen($value) > 2000) {
                $value = mb_substr($value, 0, 2000);
            }

            // 5-6. Защита существующих 'known' полей
            $currentField = $card->getField($field);
            $currentStatus = $currentField['status'] ?? 'unknown';
            if ($currentStatus === 'known') {
                // Не перезаписываем known → needs_clarification
                if ($status === 'needs_clarification') {
                    continue;
                }
                // Не перезаписываем known → unknown
                if ($status === 'unknown') {
                    continue;
                }
                // not_applicable для known поля — тоже не понижаем
                if ($status === 'not_applicable') {
                    continue;
                }
                // conflicting для known поля — допустимо (клиент явно противоречит)
                // known → known с тем же значением — ок (обновляем confidence)
            }

            $validated[$field] = [
                'value'      => $value,
                'status'     => $status,
                'confidence' => $confidence,
            ];
        }

        return $validated;
    }

    /**
     * Валидировать stage_suggestion из ответа AI.
     *
     * Правила:
     *  1. Если suggestion === null → возвращаем null (это валидный ответ).
     *  2. Этап должен быть в списке 12 SalesStages::STAGES.
     *  3. Переход с текущего этапа должен быть допустим (canTransitionTo).
     *  4. reason обрезается до 500 символов.
     *
     * @param array|null $suggestion {stage: string, reason: string} или null
     * @param SalesStages $stages Объект этапов (знает текущий этап)
     * @return array|null Валидированное {stage, reason} или null если невалидно
     */
    public static function validateStageSuggestion(?array $suggestion, SalesStages $stages): ?array {
        if ($suggestion === null) {
            return null;
        }
        if (!is_array($suggestion)) {
            return null;
        }

        $stage = $suggestion['stage'] ?? null;
        if (!is_string($stage) || !in_array($stage, SalesStages::STAGES, true)) {
            return null;
        }

        // Переход должен быть допустим с текущего этапа
        if (!$stages->canTransitionTo($stage)) {
            return null;
        }

        $reason = $suggestion['reason'] ?? '';
        if (!is_string($reason)) {
            $reason = '';
        }
        $reason = mb_substr(trim($reason), 0, 500);

        return [
            'stage'  => $stage,
            'reason' => $reason,
        ];
    }

    /**
     * Собрать суффикс системного промпта для запроса структурированного JSON.
     *
     * Этот суффикс добавляется в systemInstruction когда AIEngine::generate()
     * вызывается с $requestStructured = true. Содержит:
     *  - Текущее состояние карточки клиента (сводка)
     *  - Текущий этап продажи
     *  - DISC-стиль клиента
     *  - Инструкцию вернуть JSON с 4 полями
     *  - Список разрешённых полей (18) и запрещённых (contact, consent)
     *  - Список разрешённых этапов (12)
     *  - Список разрешённых статусов
     *
     * @param ClientCard $card
     * @param SalesStages $stages
     * @param DiscAdapter $disc
     * @return string Суффикс для конкатенации с системным промптом
     */
    public static function buildPromptSuffix(ClientCard $card, SalesStages $stages, DiscAdapter $disc): string {
        // Карточка клиента
        $cardSummary = 'Карточка недоступна';
        try {
            $summary = $card->getSummary();
            if (is_string($summary) && $summary !== '') {
                $cardSummary = $summary;
            }
        } catch (Throwable $e) {
            // Оставляем дефолт
        }

        // Текущий этап продажи
        $stageDesc = 'Этап недоступен';
        try {
            $desc = $stages->getStageDescription();
            if (is_string($desc) && $desc !== '') {
                $stageDesc = $desc;
            }
        } catch (Throwable $e) {
            // Оставляем дефолт
        }

        // DISC-стиль
        $discStyle = 'Стиль: unknown';
        try {
            $style = $disc->getStyleGuidelines();
            if (is_string($style) && $style !== '') {
                $discStyle = $style;
            }
        } catch (Throwable $e) {
            // Оставляем дефолт
        }

        $fields     = implode(', ', ClientCard::FIELDS);
        $forbidden  = implode(', ', self::FORBIDDEN_FIELDS);
        $stagesList = implode(', ', SalesStages::STAGES);
        $statuses   = implode(', ', self::VALID_STATUSES);

        return <<<SUFFIX

═════════ СТРУКТУРИРОВАННЫЙ ОТВЕТ (ОБЯЗАТЕЛЬНО) ═════════
Верни ответ строго в формате JSON. Без markdown, без пояснений, без текста вокруг JSON.
Формат:
{
  "answer": "текст ответа для клиента (обычный текст, без markdown)",
  "client_update": {
    "field_name": {"value": "...", "status": "known", "confidence": 0.9}
  },
  "stage_suggestion": {"stage": "stage_name", "reason": "почему переход"} или null,
  "next_step_suggestion": "краткая рекомендация менеджеру" или null
}

ПРАВИЛА ДЛЯ client_update:
- Включай ТОЛЬКО поля, которые клиент реально упомянул в текущем сообщении.
- Запрещено обновлять: {$forbidden} — эти данные собираются через форму заявки / чекбокс.
- Не перезаписывай поля со статусом 'known' догадками — только если клиент сам уточнил.
- Используй 'needs_clarification' если не уверен в значении поля.
- Используй 'conflicting' если клиент сказал что-то, противоречащее известному.
- Используй 'not_applicable' если поле не имеет смысла для данного клиента.
- confidence: число 0.0-1.0 — насколько чётко клиент озвучил поле в этом сообщении.
- Если в этом сообщении нет новых данных по карточке — верни пустой объект: {}

РАЗРЕШЁННЫЕ ПОЛЯ (18): {$fields}
РАЗРЕШЁННЫЕ СТАТУСЫ: {$statuses}

ПРАВИЛА ДЛЯ stage_suggestion:
- Предлагай переход ТОЛЬКО если есть чёткие свидетельства в сообщении клиента.
- Не навязывай строгую последовательность: если клиент сразу дал полную информацию — предложи соответствующий этап.
- В reason кратко объясни, почему переход уместен (одно предложение).
- Если переход не нужен — верни null.

РАЗРЕШЁННЫЕ ЭТАПЫ (12): {$stagesList}

═════════ ТЕКУЩИЙ КОНТЕКСТ СЕССИИ ═════════
КАРТОЧКА КЛИЕНТА:
{$cardSummary}

{$stageDesc}

{$discStyle}

═════════ ВАЖНО ═════════
Верни ТОЛЬКО валидный JSON. Никакого другого текста до или после JSON.
SUFFIX;
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние методы
    // ─────────────────────────────────────────────────────────────

    /**
     * Нормализовать распарсенный JSON-ответ в единый формат.
     *
     * Покрывает альтернативные имена полей, которые Gemini может использовать:
     *  - answer | text | response
     *  - client_update | card_update | updates
     *  - stage_suggestion | stage_transition | {stage, stage_reason}
     *  - next_step_suggestion | next_step
     */
    private static function normalizeJsonResponse(array $decoded): array {
        // ── answer ────────────────────────────────────────────────
        $answer = '';
        if (isset($decoded['answer']) && is_string($decoded['answer'])) {
            $answer = trim($decoded['answer']);
        } elseif (isset($decoded['text']) && is_string($decoded['text'])) {
            $answer = trim($decoded['text']);
        } elseif (isset($decoded['response']) && is_string($decoded['response'])) {
            $answer = trim($decoded['response']);
        } elseif (isset($decoded['message']) && is_string($decoded['message'])) {
            $answer = trim($decoded['message']);
        }

        // ── client_update ─────────────────────────────────────────
        $clientUpdate = [];
        if (isset($decoded['client_update']) && is_array($decoded['client_update'])) {
            $clientUpdate = $decoded['client_update'];
        } elseif (isset($decoded['card_update']) && is_array($decoded['card_update'])) {
            $clientUpdate = $decoded['card_update'];
        } elseif (isset($decoded['updates']) && is_array($decoded['updates'])) {
            $clientUpdate = $decoded['updates'];
        }

        // ── stage_suggestion ──────────────────────────────────────
        $stageSuggestion = null;
        if (isset($decoded['stage_suggestion']) && is_array($decoded['stage_suggestion'])) {
            $stageSuggestion = $decoded['stage_suggestion'];
        } elseif (isset($decoded['stage_transition']) && is_array($decoded['stage_transition'])) {
            $stageSuggestion = $decoded['stage_transition'];
        } elseif (isset($decoded['stage']) && is_string($decoded['stage'])) {
            // Плоский формат: stage на верхнем уровне
            $stageSuggestion = [
                'stage'  => $decoded['stage'],
                'reason' => $decoded['stage_reason'] ?? $decoded['reason'] ?? '',
            ];
        }

        // ── next_step_suggestion ──────────────────────────────────
        $nextStep = null;
        if (isset($decoded['next_step_suggestion'])) {
            $val = $decoded['next_step_suggestion'];
            if (is_string($val)) {
                $nextStep = trim($val);
            } elseif (is_array($val) && isset($val['text']) && is_string($val['text'])) {
                $nextStep = trim($val['text']);
            } elseif (is_array($val) && isset($val['value']) && is_string($val['value'])) {
                $nextStep = trim($val['value']);
            }
        } elseif (isset($decoded['next_step']) && is_string($decoded['next_step'])) {
            $nextStep = trim($decoded['next_step']);
        }

        return [
            'answer'               => $answer,
            'client_update'        => $clientUpdate,
            'stage_suggestion'     => $stageSuggestion,
            'next_step_suggestion' => $nextStep,
            'source'               => 'json',
        ];
    }

    /**
     * Удалить markdown-обёртку ```json ... ``` вокруг JSON-ответа.
     *
     * Gemini иногда игнорирует инструкцию «без markdown» и оборачивает JSON:
     *   ```json\n{...}\n```
     * Эта функция вычищает обёртку, оставляя чистый JSON.
     */
    private static function stripJsonCodeFence(string $text): string {
        $text = trim($text);

        // Случай 1: всё обёрнуто в ```json ... ```
        if (preg_match('/^```(?:json|JSON)?\s*\n([\s\S]+?)\n```\s*$/u', $text, $m)) {
            return trim($m[1]);
        }

        // Случай 2: открывающий ```json в начале, закрывающий ``` в конце
        if (preg_match('/^```(?:json|JSON)?\s*/u', $text)) {
            $text = preg_replace('/^```(?:json|JSON)?\s*/u', '', $text);
            $text = preg_replace('/\s*```\s*$/u', '', $text);
            return trim($text);
        }

        return $text;
    }
}
