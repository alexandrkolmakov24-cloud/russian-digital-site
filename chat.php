<?php
/**
 * RCB AI — API эндпоинт для чат-виджета (v3.0 — security hardening)
 *
 * Критические изменения v3.0:
 * 1. УДАЛЕНЫ admin-действия 'get_card' и 'list_leads' (вынесены в /admin/)
 * 2. УДАЛЕН хардкод-пароль 'rcb-debug-2025'
 * 3. Добавлена сессионная защита (HttpOnly+SameSite=Strict, secure на HTTPS)
 *    — conversation_id привязан к сессии, чужие диалоги недоступны
 * 4. Добавлена идемпотентность по request_id (UUID v4): повторный запрос
 *    в течение 60 сек возвращает кешированный ответ без повторной обработки
 * 5. Усиленная обработка ошибок: клиенту никогда не возвращаются пути,
 *    секреты, технические детали
 * 6. Логирование request_id, action, duration_ms, error_code — без чувствительных данных
 *
 * Сохранены: chat, history, lead, CORS, rate limit, contents[], валидация ID.
 */

require_once __DIR__ . '/rcb-ai/config.php';
require_once __DIR__ . '/rcb-ai/storage.php';
require_once __DIR__ . '/rcb-ai/ai-engine.php';
require_once __DIR__ . '/rcb-ai/ai-extractor.php';
require_once __DIR__ . '/rcb-ai/knowledge.php';
require_once __DIR__ . '/rcb-ai/knowledge_loader.php';
require_once __DIR__ . '/rcb-ai/conversation.php';
require_once __DIR__ . '/rcb-ai/leads.php';
require_once __DIR__ . '/rcb-ai/client_card.php';
require_once __DIR__ . '/rcb-ai/sales_stages.php';
require_once __DIR__ . '/rcb-ai/disc_adapter.php';
require_once __DIR__ . '/rcb-ai/lead_manager.php';

// ═══════════════════════════════════════════════════════════════
// Старт сессии — ДО любого вывода
// HttpOnly + SameSite=Strict; Secure только на HTTPS
// ═══════════════════════════════════════════════════════════════
$startSessionAt = microtime(true);

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') == 443)
    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
    || (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], '"scheme":"https"') !== false);

$sessionOptions = [
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'use_strict_mode' => true,
    'cookie_lifetime' => 604800, // 7 дней — соответствует TTL диалога
    'use_cookies'     => true,
    'use_only_cookies' => true,
];
if ($isHttps) {
    $sessionOptions['cookie_secure'] = true;
}

// Если заголовки уже ушли — сессию не стартуем (запретим в крайнем случае)
if (!headers_sent()) {
    @session_start($sessionOptions);
}

// Генерируем session_id (внутренний, НЕ PHPSESSID) если ещё нет
if (empty($_SESSION['session_id'])) {
    $_SESSION['session_id'] = bin2hex(random_bytes(16));
}

// ═══════════════════════════════════════════════════════════════
// CORS — проверяем origin ОДИН раз
// ═══════════════════════════════════════════════════════════════
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowed = in_array($origin, ALLOWED_ORIGINS, true);

if ($allowed) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Метод не поддерживается', 'error_code' => 'method_not_allowed']);
    exit;
}

// ═══════════════════════════════════════════════════════════════
// Получение и базовая валидация входных данных
// ═══════════════════════════════════════════════════════════════
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = is_string($input['action'] ?? null) ? $input['action'] : 'chat';
$message = is_string($input['message'] ?? null) ? trim($input['message']) : '';
$conversationId = $input['conversation_id'] ?? null;
$pageUrl = is_string($input['page_url'] ?? null) ? $input['page_url'] : '';
$userAgent = is_string($input['user_agent'] ?? null) ? $input['user_agent'] : ($_SERVER['HTTP_USER_AGENT'] ?? '');

// request_id: UUID v4 для идемпотентности
$requestId = is_string($input['request_id'] ?? null) ? $input['request_id'] : '';
if ($requestId === '' || !isValidRequestId($requestId)) {
    $requestId = generateRequestId();
}

// Валидация conversation_id: только латиница/цифры/дефис, длина 8-64
// Защита от path traversal (../../../etc/passwd) и инъекций
if ($conversationId !== null) {
    if (!is_string($conversationId) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $conversationId)) {
        $conversationId = null;
    }
}

// Ограничение длины сообщения (защита от переполнения токенов)
if (mb_strlen($message) > 2000) {
    respond([
        'ok' => false,
        'error' => 'Сообщение слишком длинное (макс. 2000 символов)',
        'error_code' => 'message_too_long',
    ], $requestId, $action, $startSessionAt);
}

// ═══════════════════════════════════════════════════════════════
// IP для rate limit
// ═══════════════════════════════════════════════════════════════
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
} elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
    $ip = trim($ips[0]);
}

// ═══════════════════════════════════════════════════════════════
// Идемпотентность — BEFORE rate limit, чтобы ретраи не тратили лимиты
// ═══════════════════════════════════════════════════════════════
$cacheableActions = ['chat', 'lead'];
if (in_array($action, $cacheableActions, true)) {
    $cacheFile = LOGS_DIR . '/req_' . md5($requestId) . '.json';
    $cached = Storage::readJson($cacheFile);
    if ($cached !== null
        && isset($cached['cached_at'])
        && (time() - (int)$cached['cached_at']) < 60
        && is_array($cached['response'] ?? null)
    ) {
        // Идемпотентный ответ — отдаём кеш, не обрабатываем повторно
        logRequest($requestId, $action . ':cached', $startSessionAt, 'cached');
        echo json_encode($cached['response'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ═══════════════════════════════════════════════════════════════
// Rate limiting
// ═══════════════════════════════════════════════════════════════
if (!checkRateLimit($ip)) {
    http_response_code(429);
    respond([
        'ok' => false,
        'error' => 'Слишком много сообщений, попробуйте через час',
        'error_code' => 'rate_limited',
    ], $requestId, $action, $startSessionAt);
}

// ═══════════════════════════════════════════════════════════════
// Проверка владения conversation_id текущей сессией
// ═══════════════════════════════════════════════════════════════
$conversationId = verifyConversationAccess($conversationId);

// ═══════════════════════════════════════════════════════════════
// Обработка действий (только публичные: chat, history, lead)
// ═══════════════════════════════════════════════════════════════
switch ($action) {

    case 'history':
        // Восстановление истории при повторном открытии страницы.
        if ($conversationId === null) {
            // Нет conversation_id или не принадлежит сессии — пустая история
            respond([
                'ok' => true,
                'messages' => [],
                'conversation_id' => null,
            ], $requestId, 'history', $startSessionAt);
        }
        try {
            $restoreConv = new Conversation($conversationId);
            // Сверим фактически используемый ID с тем, что запросили
            // (Conversation может создать новый, если файла нет)
            $actualId = $restoreConv->getId();
            if ($actualId !== $conversationId) {
                // Файл не существовал — Conversation создал новый.
                // Привязываем новый к сессии.
                linkConversationToSession($actualId);
            }
            respond([
                'ok' => true,
                'messages' => $restoreConv->getHistory(MAX_HISTORY_MESSAGES * 2),
                'conversation_id' => $restoreConv->getId(),
            ], $requestId, 'history', $startSessionAt);
        } catch (Throwable $e) {
            logError('history error: ' . $e->getMessage());
            respond([
                'ok' => true,
                'messages' => [],
                'conversation_id' => null,
            ], $requestId, 'history', $startSessionAt);
        }

    case 'chat':
        // ── Основное — сообщение в чат ─────────────────────────
        if ($message === '') {
            respond([
                'ok' => false,
                'error' => 'Пустое сообщение',
                'error_code' => 'empty_message',
            ], $requestId, $action, $startSessionAt);
        }

        // Загружаем или создаём диалог
        try {
            $conv = new Conversation($conversationId);
        } catch (Throwable $e) {
            logError('Conversation init: ' . $e->getMessage());
            try {
                $conv = new Conversation(null);
            } catch (Throwable $e2) {
                logError('Conversation fallback init: ' . $e2->getMessage());
                http_response_code(500);
                respond([
                    'ok' => false,
                    'error' => 'Сервер временно недоступен',
                    'error_code' => 'init_failed',
                    'fallback' => true,
                ], $requestId, $action, $startSessionAt);
            }
        }

        $convId = $conv->getId();

        // Привязываем conversation к текущей сессии
        linkConversationToSession($convId);

        // ── Загружаем модули для диалога ──────────────────────
        $card   = new ClientCard($convId);
        $stages = new SalesStages($convId);
        $disc   = new DiscAdapter($convId);

        // Если это первое сообщение (stage='new_contact') — переходим к contact_established
        if ($stages->getStage() === 'new_contact') {
            $stages->transitionTo('contact_established');
        }

        // ── Определение типа аудитории (business/customer/unknown) ──
        $historyForAudience = $conv->getHistory(MAX_HISTORY_MESSAGES);
        $audienceType = 'unknown';
        try {
            $audienceType = KnowledgeLoader::detectAudience($message, $historyForAudience);
        } catch (Throwable $e) {
            logError('Audience detection error: ' . $e->getMessage());
        }

        // Сохраняем тип аудитории в карточке
        try {
            $card->setField('audience_type', $audienceType, 'known');
        } catch (Throwable $e) {
            logError('Card audience set error: ' . $e->getMessage());
        }

        // Анализируем DISC-тип по сообщению клиента
        try {
            $disc->updateType($message);
        } catch (Throwable $e) {
            logError('DiscAdapter error: ' . $e->getMessage());
        }

        // ── Быстрый ответ (без Gemini) для простых вопросов ──
        // Возвращён для стабильности: простые приветствия и вопросы о цене
        // не должны зависеть от доступности Worker/Gemini
        try {
            $quickAnswer = Knowledge::findQuickAnswer($message, $conv->getHistory());
            if ($quickAnswer !== null) {
                $conv->addMessage('user', $message);
                $conv->addMessage('assistant', $quickAnswer);
                echo json_encode([
                    'ok' => true,
                    'text' => $quickAnswer,
                    'conversation_id' => $conv->getId(),
                    'audience_type' => $audienceType,
                    'quick' => true,
                ]);
                exit;
            }
        } catch (Throwable $e) {
            // Если findQuickAnswer упал — продолжаем через Gemini
        }

        // ── Сохраняем сообщение пользователя ДО вызова Gemini ──
        $conv->addMessage('user', $message);

        // ── История в формате Gemini contents[] ────────────────
        $history = $conv->getHistory(MAX_HISTORY_MESSAGES);

        // ── Загрузка базы знаний через KnowledgeLoader ────────
        $knowledgeContext = '';
        $loader = null;
        try {
            $loader = new KnowledgeLoader();
            $alwaysContent = $loader->loadAlways();
            $relevantContent = $loader->loadRelevant($message, $history, $audienceType);
            $knowledgeContext = $alwaysContent;
            if ($relevantContent !== '') {
                $knowledgeContext .= "\n\n--- РЕЛЕВАНТНЫЕ ДОКУМЕНТЫ ---\n" . $relevantContent;
            }
        } catch (Throwable $e) {
            logError('KnowledgeLoader error: ' . $e->getMessage());
            // Продолжаем без базы знаний — системный промпт будет работать
        }

        // ── Контекст для AI: добавляем card + stage + disc ─────
        $contextParts = [
            sprintf('Страница: %s | IP: %s | UA: %s | Аудитория: %s',
                $pageUrl !== '' ? $pageUrl : 'не указана',
                $ip,
                mb_substr($userAgent, 0, 80),
                $audienceType
            ),
        ];

        // Добавляем базу знаний в контекст
        if ($knowledgeContext !== '') {
            $contextParts[] = '--- БАЗА ЗНАНИЙ ---' . "\n" . $knowledgeContext;
        }

        // Карточка клиента
        try {
            $cardSummary = $card->getSummary();
            if ($cardSummary !== '') {
                $contextParts[] = '--- Карточка клиента ---' . "\n" . $cardSummary;
            }
        } catch (Throwable $e) {
            logError('Card summary error: ' . $e->getMessage());
        }

        // Этап продажи
        try {
            $contextParts[] = '--- Текущий этап ---' . "\n" . $stages->getStageDescription();
            $nextActions = $stages->getNextActions();
            if (!empty($nextActions)) {
                $contextParts[] = 'Рекомендуемые действия на этапе: ' . implode(' ', $nextActions);
            }
        } catch (Throwable $e) {
            logError('Stages description error: ' . $e->getMessage());
        }

        // DISC стиль
        try {
            $contextParts[] = '--- Стиль коммуникации ---' . "\n" . $disc->getStyleGuidelines();
        } catch (Throwable $e) {
            logError('Disc style error: ' . $e->getMessage());
        }

        $context = implode("\n\n", $contextParts);

        // ── Краткий контекст карточки (без AiExtractor — экономит токены) ──
        try {
            $knownFields = $card->getKnownFields();
            if (!empty($knownFields)) {
                $context .= "\nКарточка: " . implode(', ', $knownFields);
            }
            $context .= "\nЭтап: " . $stages->getStage();
        } catch (Throwable $e) {
            // Продолжаем без карточки
        }

        // ── Вызов AI (структурированный JSON-режим) ───────────
        $ai = new AIEngine();
        try {
            $result = $ai->generate($history, $context, true, $requestId);
        } catch (Throwable $e) {
            logError('AIEngine exception: ' . $e->getMessage());
            $result = ['ok' => false, 'error' => 'ai_engine_exception'];
        }

        if ($result['ok'] === true) {
            // ── Парсим структурированный ответ через AiExtractor ──
            $parsed = AiExtractor::parseResponse($result['text'] ?? '');
            $aiText = $parsed['answer'];

            // Валидируем и применяем обновления карточки
            if (!empty($parsed['client_update'])) {
                $validatedUpdates = AiExtractor::validateClientUpdate($parsed['client_update'], $card);
                foreach ($validatedUpdates as $field => $data) {
                    $card->setField($field, $data['value'], $data['status']);
                }
                $card->save();
            }

            // Валидируем и применяем предложение смены этапа
            if ($parsed['stage_suggestion'] !== null) {
                $validatedStage = AiExtractor::validateStageSuggestion($parsed['stage_suggestion'], $stages);
                if ($validatedStage !== null) {
                    $stages->transitionTo($validatedStage['stage']);
                    $stages->save();
                }
            }

            // Сохраняем next_step_suggestion в карточке
            if ($parsed['next_step_suggestion'] !== null) {
                $card->setField('next_step', $parsed['next_step_suggestion'], 'needs_clarification');
                $card->save();
            }

            // ── Эвристический авто-переход по этапам (FALLBACK) ──
            // AiExtractor выше уже мог применить предложение перехода от Gemini.
            // Эта эвристика остаётся как запасной механизм на случай, когда
            // Gemini не вернул stage_suggestion, но сообщение клиента явно
            // указывает на переход.
            try {
                $stages->analyzeAndTransition($message, $aiText, $card);
            } catch (Throwable $e) {
                logError('AnalyzeAndTransition error: ' . $e->getMessage());
            }

            // Сохраняем ответ ассистента (чистый текст без JSON-обёртки)
            $conv->addMessage('assistant', $aiText);

            // ── Сохраняем модули ────────────────────────────────
            try { $card->save(); }   catch (Throwable $e) { logError('Card save: ' . $e->getMessage()); }
            try { $stages->save(); } catch (Throwable $e) { logError('Stages save: ' . $e->getMessage()); }
            try { $disc->save(); }   catch (Throwable $e) { logError('Disc save: ' . $e->getMessage()); }

            // ── Журналирование загруженных документов ───────────
            if ($loader !== null) {
                try {
                    $loader->logLoadedDocuments($convId, $requestId, $audienceType, $stages->getStage());
                } catch (Throwable $e) {
                    logError('Knowledge log error: ' . $e->getMessage());
                }
            }

            // ── Триггер показа формы заявки ─────────────────────
            // Форма показывается ТОЛЬКО при next_step_agreed
            // НЕ показывается при lead_transferred (форма уже была)
            $currentStage = $stages->getStage();
            $showLeadForm = ($currentStage === 'next_step_agreed');

            // Кешируем успешный ответ для идемпотентности
            respond([
                'ok' => true,
                'text' => $aiText,
                'conversation_id' => $convId,
                'stage' => $currentStage,
                'audience_type' => $audienceType,
                'show_lead_form' => $showLeadForm,
                'disc_type' => $disc->getType(),
                'request_id' => $requestId,
            ], $requestId, $action, $startSessionAt, true);
        }

        // ── Ошибка Gemini ──────────────────────────────────────
        // ВАЖНО: НЕ сохраняем текст ошибки как ответ ассистента!
        logError('Gemini error: ' . ($result['error'] ?? 'unknown') . ' | conv=' . $convId . ' | req=' . $requestId);

        // Сохраняем модули даже при ошибке (DISC и card уже могли обновиться)
        try { $card->save(); }   catch (Throwable $e) { logError('Card save on error: ' . $e->getMessage()); }
        try { $stages->save(); } catch (Throwable $e) { logError('Stages save on error: ' . $e->getMessage()); }
        try { $disc->save(); }   catch (Throwable $e) { logError('Disc save on error: ' . $e->getMessage()); }

        respond([
            'ok' => false,
            'error' => 'Кратко недоступен — оставьте заявку, мы перезвоним',
            'error_code' => 'ai_unavailable',
            'conversation_id' => $convId,
            'fallback' => true,
            'request_id' => $requestId,
        ], $requestId, $action, $startSessionAt);

    case 'lead':
        // ── Сохранение заявки с использованием LeadManager ────
        // Форма: name, phone, email (опционально)
        $name  = is_string($input['name']  ?? null) ? trim($input['name'])  : '';
        $phone = is_string($input['phone'] ?? null) ? trim($input['phone']) : '';
        $email = is_string($input['email'] ?? null) ? trim($input['email']) : '';

        // Минимальная валидация: имя или телефон должны быть
        if ($name === '' && $phone === '') {
            respond([
                'ok' => false,
                'error' => 'Укажите имя или телефон',
                'error_code' => 'missing_contact',
            ], $requestId, $action, $startSessionAt);
        }

        // Если conversation_id валиден — используем LeadManager с карточкой и этапом
        if ($conversationId !== null) {
            try {
                $card   = new ClientCard($conversationId);
                $stages = new SalesStages($conversationId);
                $lm     = new LeadManager($conversationId);

                // Создаём лид из карточки + этапа + данных формы
                $leadData = $lm->createLeadFromCard($card, $stages, [
                    'name'  => $name,
                    'phone' => $phone,
                    'email' => $email,
                ]);

                $leadId = $lm->saveLead($leadData);
                if ($leadId !== '') {
                    // Переводим стадию в lead_transferred
                    $stages->transitionTo('lead_transferred');
                    $card->setField('contact', $phone !== '' ? $phone : $email, 'known');
                    if ($name !== '') {
                        $card->setField('name', $name, 'known');
                    }

                    // Сохраняем обновлённые модули
                    $card->save();
                    $stages->save();

                    // Уведомление менеджера
                    try { $lm->sendNotification($leadData); } catch (Throwable $e) { logError('Notification: ' . $e->getMessage()); }

                    respond([
                        'ok' => true,
                        'message' => 'Заявка принята! Мы свяжемся с вами в течение рабочего дня.',
                        'lead_id' => $leadId,
                        'conversation_id' => $conversationId,
                        'stage' => $stages->getStage(),
                        'request_id' => $requestId,
                    ], $requestId, $action, $startSessionAt, true);
                }
            } catch (Throwable $e) {
                logError('LeadManager error: ' . $e->getMessage() . ' | req=' . $requestId);
                // фолбэк на старый механизм Leads::create
            }
        }

        // ── Фолбэк: старый механизм Leads::create ─────────────
        $leadData = [
            'name'             => $name,
            'phone'            => $phone,
            'email'            => $email,
            'business'         => is_string($input['business'] ?? null) ? trim($input['business']) : '',
            'city'             => is_string($input['city'] ?? null) ? trim($input['city']) : '',
            'segment'          => is_string($input['segment'] ?? null) ? trim($input['segment']) : '',
            'notes'            => is_string($input['notes'] ?? null) ? trim($input['notes']) : '',
            'source'           => 'website_chat',
            'conversation_id'  => $conversationId ?? '',
            'ip'               => $ip,
        ];

        try {
            $result = Leads::create($leadData);
            respond([
                'ok' => true,
                'message' => 'Заявка принята! Мы свяжемся с вами в течение рабочего дня.',
                'lead_id' => $result['lead']['id'] ?? '',
                'request_id' => $requestId,
            ], $requestId, $action, $startSessionAt, true);
        } catch (Throwable $e) {
            logError('Leads::create error: ' . $e->getMessage() . ' | req=' . $requestId);
            respond([
                'ok' => false,
                'error' => 'Не удалось сохранить заявку. Позвоните: ' . PARTNER_PHONE,
                'error_code' => 'lead_save_failed',
            ], $requestId, $action, $startSessionAt);
        }

    default:
        // Неизвестное действие — не раскрываем список возможных действий
        respond([
            'ok' => false,
            'error' => 'Неизвестное действие',
            'error_code' => 'unknown_action',
        ], $requestId, $action, $startSessionAt);
}

// ═══════════════════════════════════════════════════════════════
// Вспомогательные функции
// ═══════════════════════════════════════════════════════════════

/**
 * Универсальный ответ клиенту с логированием и опциональным кешированием.
 *
 * @param array  $response   Данные ответа
 * @param string $requestId  UUID v4 запроса (для кеша и лога)
 * @param string $action     Действие (chat/history/lead)
 * @param float  $startedAt  microtime(true) старта запроса
 * @param bool   $cacheable  Кешировать ответ (только для успешных chat/lead)
 */
function respond(array $response, string $requestId, string $action, float $startedAt, bool $cacheable = false): void
{
    $durationMs = (int)round((microtime(true) - $startedAt) * 1000);
    $isOk = ($response['ok'] ?? false) === true;
    $errorCode = $response['error_code'] ?? ($isOk ? 'ok' : 'error');

    // Кешируем только успешные ответы для идемпотентности
    if ($cacheable && $isOk && $requestId !== '' && in_array($action, ['chat', 'lead'], true)) {
        $cacheFile = LOGS_DIR . '/req_' . md5($requestId) . '.json';
        @Storage::writeJson($cacheFile, [
            'cached_at' => time(),
            'request_id' => $requestId,
            'action' => $action,
            'response' => $response,
        ]);
    }

    logRequest($requestId, $action, $startedAt, $isOk ? 'ok' : $errorCode, $durationMs);

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Логирует запрос без чувствительных данных.
 * Формат: timestamp | request_id | action | duration_ms | status
 */
function logRequest(string $requestId, string $action, float $startedAt, string $status, ?int $durationMs = null): void
{
    if ($durationMs === null) {
        $durationMs = (int)round((microtime(true) - $startedAt) * 1000);
    }
    // Маскируем request_id — оставляем первые 8 символов
    $shortReq = strlen($requestId) >= 8 ? substr($requestId, 0, 8) : $requestId;
    $line = sprintf(
        "[%s] req=%s action=%s duration=%dms status=%s\n",
        date('Y-m-d H:i:s'),
        $shortReq,
        $action,
        $durationMs,
        $status
    );
    @file_put_contents(LOGS_DIR . '/requests.log', $line, FILE_APPEND | LOCK_EX);
}

function checkRateLimit(string $ip): bool {
    $file = LOGS_DIR . '/rate_' . md5($ip) . '.json';
    $data = ['hour' => 0, 'day' => 0, 'hour_time' => time(), 'day_time' => time()];

    if (is_file($file)) {
        $loaded = json_decode((string)file_get_contents($file), true);
        if (is_array($loaded) && isset($loaded['hour'], $loaded['day'], $loaded['hour_time'], $loaded['day_time'])) {
            $data = $loaded;
        }
    }

    $now = time();

    // Сброс часового счётчика
    if ($now - $data['hour_time'] > 3600) {
        $data['hour'] = 0;
        $data['hour_time'] = $now;
    }
    // Сброс дневного счётчика
    if ($now - $data['day_time'] > 86400) {
        $data['day'] = 0;
        $data['day_time'] = $now;
    }

    $data['hour']++;
    $data['day']++;

    // Атомарная запись через Storage
    @Storage::writeJsonLocked($file, $data);

    return $data['hour'] <= RATE_LIMIT_PER_HOUR && $data['day'] <= RATE_LIMIT_PER_DAY;
}

function logError(string $message): void {
    // Не логируем пути и секреты в client-visible потоки — только в errors.log
    $line = '[' . date('Y-m-d H:i:s') . "] [ERROR] $message\n";
    @file_put_contents(LOGS_DIR . '/errors.log', $line, FILE_APPEND | LOCK_EX);
}

/**
 * Проверка владения conversation_id текущей сессией.
 *
 * Логика:
 *  - Если ID нет → null (новый диалог)
 *  - Если ID в $_SESSION['conversations'] → OK, вернуть ID
 *  - Если ID НЕ в сессии и файл существует на диске → отказать (вернуть null)
 *  - Если ID НЕ в сессии и файла нет → новый диалог (вернуть null, Conversation создаст новый)
 */
function verifyConversationAccess(?string $conversationId): ?string {
    if ($conversationId === null) {
        return null;
    }

    $sessionConversations = $_SESSION['conversations'] ?? [];
    if (!is_array($sessionConversations)) {
        $sessionConversations = [];
    }

    if (in_array($conversationId, $sessionConversations, true)) {
        return $conversationId;
    }

    // Не в сессии — проверяем, существует ли файл на диске
    $file = CONVERSATIONS_DIR . '/' . $conversationId . '.json';
    if (is_file($file)) {
        // Чужой диалог — отказ (логируем без раскрытия деталей клиенту)
        logError('Denied conversation access: not in session (conv=' . substr($conversationId, 0, 8) . ')');
        return null;
    }

    // Файла нет → новый диалог. Conversation создаст новый ID.
    return null;
}

/**
 * Привязывает conversation_id к текущей сессии (с лимитом 10 штук).
 */
function linkConversationToSession(string $convId): void {
    if (!isset($_SESSION['conversations']) || !is_array($_SESSION['conversations'])) {
        $_SESSION['conversations'] = [];
    }
    if (!in_array($convId, $_SESSION['conversations'], true)) {
        if (count($_SESSION['conversations']) >= 10) {
            array_shift($_SESSION['conversations']);
        }
        $_SESSION['conversations'][] = $convId;
    }
}

/**
 * Генерирует UUID v4 (RFC 4122) через random_bytes.
 */
function generateRequestId(): string {
    $bytes = random_bytes(16);
    // Версия 4
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    // Вариант RFC 4122
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}

/**
 * Валидация UUID v4.
 */
function isValidRequestId(string $id): bool {
    return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id);
}

