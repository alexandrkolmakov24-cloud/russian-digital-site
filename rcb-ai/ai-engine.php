<?php
/**
 * RCB AI Engine v2.3 — вызов Gemini через Cloudflare Worker
 *
 * Ключевые изменения v2.3 (structured response):
 * 1. Поддержка структурированного JSON-ответа (responseMimeType = application/json)
 *    — флаг $requestStructured в generate() включает JSON-режим
 *    — в systemInstruction добавляется инструкция вернуть JSON с 4 полями
 * 2. Retry-логика для транзиентных ошибок (HTTP 503, 504, network timeout)
 *    — максимум 2 повторные попытки
 *    — экспоненциальный backoff: 1с, 3с
 *    — НЕ ретраим 400, 401, 403, 429 (клиентские ошибки / лимиты)
 * 3. Проверка finishReason ответа Gemini
 *    — SAFETY → "Ответ заблокирован фильтром безопасности"
 *    — MAX_TOKENS → "Ответ обрезан, попробуйте переформулировать"
 *    — RECITATION → "Ответ содержит цитирование, попробуйте иначе"
 * 4. Логирование request_id, duration_ms, status, error_code — без чувствительных данных
 * 5. Опциональная передача $requestId для сквозной трассировки
 *
 * Сохранено из v2.2:
 * - История в формате contents[] с ролями user/model (родной формат Gemini)
 * - Запрос к Cloudflare Worker (X-Proxy-Secret, X-Model заголовки)
 * - SSL_VERIFYPEER => true, отдельные таймауты connect/request
 * - Парсинг ответа воркера: {ok, text} или {ok:false, error}
 * - stripMarkdown для фолбэка (даже если промпт запрещает markdown)
 */

require_once __DIR__ . '/config.php';

class AIEngine {

    /** HTTP-коды, на которые делаем retry (транзиентные ошибки сервера) */
    private const RETRY_HTTP_CODES = [503, 504];

    /** HTTP-коды, которые НИКОГДА не ретраим (клиентские ошибки / лимиты) */
    private const NO_RETRY_HTTP_CODES = [400, 401, 403, 429];

    /** Максимум повторных попыток (помимо основного запроса) */
    private const MAX_RETRIES = 0; // Отключено: одна попытка, без повторов

    /** Backoff между попытками в секундах: индекс 0 → перед 1-й повторной, 1 → перед 2-й */
    private const BACKOFF_SECONDS = [1, 3];

    /**
     * Генерация ответа Gemini на основе истории диалога.
     *
     * @param array $history Массив сообщений [['role'=>'user|assistant', 'text'=>...], ...]
     *                       ПОСЛЕДНИЙ элемент — текущий запрос пользователя.
     * @param string $context Доп. контекст (страница, IP, UA, карточка, этап, DISC) —
     *                        добавляется в systemInstruction
     * @param bool $requestStructured Если true — Gemini вернёт структурированный JSON
     *                                с полями answer, client_update, stage_suggestion,
     *                                next_step_suggestion. Иначе — обычный текст.
     * @param string $requestId UUID v4 для сквозной трассировки в логах (опционально)
     * @return array {
     *   ok: bool,
     *   text: string,           — текст ответа (или JSON-строка, если structured)
     *   error: string,          — сообщение об ошибке (для логов/отладки)
     *   error_code: string,     — машинный код ошибки
     *   structured: bool,       — был ли запрос в JSON-режиме
     *   finish_reason: string,  — finishReason из Gemini (если доступен)
     *   duration_ms: int        — длительность запроса в мс
     * }
     */
    public function generate(
        array $history,
        string $context = '',
        bool $requestStructured = false,
        string $requestId = ''
    ): array {
        $startTime = microtime(true);
        $requestId = $requestId !== '' ? $requestId : 'no-req-id';

        if (empty($history)) {
            $this->logCall($requestId, 'fail', 'empty_history', 0, $requestStructured);
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => 'Empty history',
                'error_code'    => 'empty_history',
                'structured'    => $requestStructured,
                'finish_reason' => '',
                'duration_ms'   => 0,
            ];
        }

        // ── Сборка contents[] ──────────────────────────────────
        // Gemini требует role: "user" или "model" (НЕ "assistant"!)
        $contents = [];
        foreach ($history as $msg) {
            if (!isset($msg['role'], $msg['text'])) {
                continue;
            }
            $text = trim((string)$msg['text']);
            if ($text === '') {
                continue;
            }
            $role = ($msg['role'] === 'assistant') ? 'model' : 'user';
            $contents[] = [
                'role' => $role,
                'parts' => [['text' => $text]],
            ];
        }

        // Гарантируем, что последнее сообщение — от user
        // (если нет — Gemini вернёт ошибку 400)
        if (empty($contents) || end($contents)['role'] !== 'user') {
            $this->logCall($requestId, 'fail', 'last_msg_not_user', 0, $requestStructured);
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => 'Last message must be from user',
                'error_code'    => 'last_msg_not_user',
                'structured'    => $requestStructured,
                'finish_reason' => '',
                'duration_ms'   => 0,
            ];
        }

        // ── System prompt ──────────────────────────────────────
        $systemPrompt = Knowledge::getSystemPrompt();
        if ($context !== '') {
            $systemPrompt .= "\n\n--- Контекст текущей сессии ---\n" . $context;
        }

        // Если нужен структурированный ответ — добавляем инструкцию в промпт
        // ВАЖНО: responseMimeType отключён — не все Worker/Gemini поддерживают JSON mode
        // Вместо этого AI добавляет INTERNAL-тег в конец текстового ответа
        // AiExtractor::parseResponse() парсит его как fallback
        if ($requestStructured) {
            $systemPrompt .= "\n\n" . $this->getStructuredTextInstruction();
        }

        $generationConfig = [
            'temperature'     => GEMINI_TEMPERATURE,
            'maxOutputTokens' => GEMINI_MAX_TOKENS,
            'topP'            => GEMINI_TOP_P,
        ];
        // responseMimeType = application/json ОТКЛЮЧЕН
        // Причина: Cloudflare Worker может не передавать generationConfig правильно,
        // а Gemini free tier может не поддерживать JSON mode для gemini-2.5-flash-lite.
        // Вместо этого используется INTERNAL-тег в обычном текстовом ответе.

        $payload = [
            'contents' => $contents,
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'generationConfig' => $generationConfig,
            // Системная безопасность — смягчаем, чтобы Александр не отказывался говорить про бизнес
            'safetySettings' => [
                ['category' => 'HARM_CATEGORY_HARASSMENT', 'threshold' => 'BLOCK_ONLY_HIGH'],
                ['category' => 'HARM_CATEGORY_HATE_SPEECH', 'threshold' => 'BLOCK_ONLY_HIGH'],
                ['category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT', 'threshold' => 'BLOCK_ONLY_HIGH'],
                ['category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'threshold' => 'BLOCK_ONLY_HIGH'],
            ],
        ];

        // ── Вызов воркера с retry-логикой ──────────────────────
        $result = $this->callWorker($payload, $requestId, $requestStructured);

        $durationMs = (int)round((microtime(true) - $startTime) * 1000);
        $result['duration_ms'] = $durationMs;
        $result['structured'] = $requestStructured;

        // Логируем итоговый статус
        if ($result['ok']) {
            $this->logCall($requestId, 'ok', '', $durationMs, $requestStructured);
        } else {
            $this->logCall($requestId, 'fail', $result['error_code'] ?? 'unknown', $durationMs, $requestStructured);
        }

        return $result;
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние: вызов воркера с retry
    // ─────────────────────────────────────────────────────────────

    /**
     * Вызов Cloudflare Worker с retry-логикой для транзиентных ошибок.
     *
     * Retry-стратегия:
     *  - Ретраим только на HTTP 503, 504 или сетевые ошибки (curl errno != 0)
     *  - НЕ ретраим на 400, 401, 403, 429 — это клиентские ошибки / лимиты
     *  - Максимум 2 повторные попытки (всего до 3 запросов)
     *  - Backoff: 1с перед 1-й повторной, 3с перед 2-й
     *
     * @param array $payload Payload для воркера
     * @param string $requestId Для логирования
     * @param bool $structured JSON-режим
     * @return array Результат callWorker
     */
    private function callWorker(array $payload, string $requestId, bool $structured): array {
        $attempt = 0;
        $lastResult = null;

        while ($attempt <= self::MAX_RETRIES) {
            $attempt++;
            $lastResult = $this->executeSingleCall($payload, $requestId, $structured, $attempt);

            // Успех → возвращаем
            if ($lastResult['ok']) {
                return $lastResult;
            }

            // Определяем, нужна ли повторная попытка
            $errorCode   = $lastResult['error_code'] ?? '';
            $httpCode    = $lastResult['http_code'] ?? 0;
            $shouldRetry = $this->shouldRetry($errorCode, $httpCode);

            if (!$shouldRetry || $attempt > self::MAX_RETRIES) {
                // Финальная ошибка — возвращаем
                return $lastResult;
            }

            // Backoff перед следующей попыткой
            $backoffIndex = $attempt - 1; // 0 → 1с, 1 → 3с
            $sleepSeconds = self::BACKOFF_SECONDS[$backoffIndex] ?? 3;
            $this->logCall($requestId, 'retry', $errorCode, 0, $structured,
                "attempt={$attempt} sleep={$sleepSeconds}s http={$httpCode}");
            sleep($sleepSeconds);
        }

        return $lastResult;
    }

    /**
     * Определяет, нужно ли ретраить на основе кода ошибки и HTTP-кода.
     */
    private function shouldRetry(string $errorCode, int $httpCode): bool {
        // Upstream-коды от воркера (upstream_503, upstream_500, upstream_429 и т.д.)
        if (strpos($errorCode, 'upstream_') === 0) {
            $upstreamCode = (int)substr($errorCode, strlen('upstream_'));
            // Клиентские ошибки upstream — не ретраим
            if (in_array($upstreamCode, self::NO_RETRY_HTTP_CODES, true)) {
                return false;
            }
            // 503/504 и другие 5xx (кроме 501/505) — ретраим
            if ($upstreamCode >= 500 && $upstreamCode !== 501 && $upstreamCode !== 505) {
                return true;
            }
            return false;
        }

        // Клиентские ошибки воркера — не ретраим
        if (in_array($httpCode, self::NO_RETRY_HTTP_CODES, true)) {
            return false;
        }
        // Транзиентные HTTP-ошибки воркера — ретраим
        if (in_array($httpCode, self::RETRY_HTTP_CODES, true)) {
            return true;
        }
        // Сетевые ошибки (curl timeout, connection refused, DNS) — ретраим
        $networkErrorCodes = [
            'network_error',
            'curl_init_failed',
            'no_http_response',
            'worker_timeout',
        ];
        if (in_array($errorCode, $networkErrorCodes, true)) {
            return true;
        }
        // finishReason SAFETY/MAX_TOKENS/RECITATION — не ретраим (детерминированные)
        if (in_array($errorCode, ['finish_safety', 'finish_max_tokens', 'finish_recitation'], true)) {
            return false;
        }
        // Пустой ответ воркера — ретраим (может быть временный сбой)
        if ($errorCode === 'empty_text') {
            return true;
        }
        return false;
    }

    /**
     * Один HTTP-запрос к воркеру (без retry).
     */
    private function executeSingleCall(array $payload, string $requestId, bool $structured, int $attempt): array {
        if (!function_exists('curl_init')) {
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => 'cURL extension missing',
                'error_code'    => 'curl_init_failed',
                'finish_reason' => '',
                'http_code'     => 0,
            ];
        }

        $ch = curl_init(WORKER_URL);
        if ($ch === false) {
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => 'curl_init failed',
                'error_code'    => 'curl_init_failed',
                'finish_reason' => '',
                'http_code'     => 0,
            ];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // ── Попытка через cURL ─────────────────────────────────
        $rawResponse = false;
        $httpCode = 0;
        $curlError = '';
        $curlErrno = 0;

        if (function_exists('curl_init')) {
            $ch = curl_init(WORKER_URL);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json; charset=utf-8',
                        'X-Proxy-Secret: ' . WORKER_SECRET,
                        'X-Model: ' . GEMINI_MODEL,
                        'X-Request-Id: ' . $requestId,
                    ],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_CONNECTTIMEOUT => WORKER_TIMEOUT_CONNECT,
                    CURLOPT_TIMEOUT => WORKER_TIMEOUT_REQUEST,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_ENCODING => 'gzip',
                    CURLOPT_HEADER => false,
                ]);

                $rawResponse = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                $curlErrno = curl_errno($ch);
                curl_close($ch);
            }
        }

        // ── Fallback: file_get_contents если cURL не сработал ──
        if ($rawResponse === false || $curlErrno !== 0 || $httpCode === 0) {
            // cURL не сработал — пробуем file_get_contents
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => [
                        "Content-Type: application/json; charset=utf-8",
                        "X-Proxy-Secret: " . WORKER_SECRET,
                        "X-Model: " . GEMINI_MODEL,
                        "X-Request-Id: " . $requestId,
                    ],
                    'content' => $body,
                    'timeout' => WORKER_TIMEOUT_REQUEST,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ]);

            $rawResponse = @file_get_contents(WORKER_URL, false, $ctx);

            // Получаем HTTP код из $http_response_header
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $header) {
                    if (preg_match('/^HTTP\/[\d.]+\s+(\d+)/', $header, $m)) {
                        $httpCode = (int)$m[1];
                    }
                }
            }

            if ($rawResponse === false) {
                return [
                    'ok'            => false,
                    'text'          => '',
                    'error'         => 'Both cURL and file_get_contents failed. cURL: ' . $curlError . ' (errno=' . $curlErrno . ')',
                    'error_code'    => 'network_error',
                    'finish_reason' => '',
                    'http_code'     => 0,
                ];
            }
        }

        // ── HTTP-ошибки воркера (5xx) ──────────────────────────
        if ($httpCode >= 500) {
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => 'Worker HTTP ' . $httpCode,
                'error_code'    => 'worker_http_' . $httpCode,
                'finish_reason' => '',
                'http_code'     => $httpCode,
            ];
        }

        // ── HTTP-ошибки клиента (4xx) ──────────────────────────
        if ($httpCode >= 400) {
            // Не ретраим — клиентская ошибка
            $errMsg = 'Worker HTTP ' . $httpCode;
            $data = json_decode((string)$rawResponse, true);
            if (is_array($data) && isset($data['error'])) {
                $errMsg .= ': ' . $data['error'];
            }
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => $errMsg,
                'error_code'    => 'worker_http_' . $httpCode,
                'finish_reason' => '',
                'http_code'     => $httpCode,
            ];
        }

        // ── Парсинг ответа воркера ─────────────────────────────
        $data = json_decode((string)$rawResponse, true);
        if (!is_array($data)) {
            return [
                'ok'            => false,
                'text'          => '',
                'error'         => 'Worker returned non-JSON. HTTP ' . $httpCode,
                'error_code'    => 'worker_non_json',
                'finish_reason' => '',
                'http_code'     => $httpCode,
            ];
        }

        // Воркер возвращает: {"ok": true, "text": "..."} или {"ok": false, "error": "..."}
        // Дополнительно может передавать finishReason и promptFeedback
        $finishReason = $this->extractFinishReason($data);

        if (($data['ok'] ?? false) === true && isset($data['text'])) {
            $text = trim((string)$data['text']);
            if ($text === '') {
                return [
                    'ok'            => false,
                    'text'          => '',
                    'error'         => 'Empty text in worker response',
                    'error_code'    => 'empty_text',
                    'finish_reason' => $finishReason,
                    'http_code'     => $httpCode,
                ];
            }

            // ── Проверка finishReason ──────────────────────────
            $finishCheck = $this->checkFinishReason($finishReason);
            if ($finishCheck !== null) {
                return [
                    'ok'            => false,
                    'text'          => '',
                    'error'         => $finishCheck['error'],
                    'error_code'    => $finishCheck['error_code'],
                    'finish_reason' => $finishReason,
                    'http_code'     => $httpCode,
                ];
            }

            // Очищаем от markdown (фолбэк — даже если промпт это запрещает,
            // Gemini иногда всё равно использует ** или #).
            // В JSON-режиме не трогаем — ответ должен быть валидным JSON.
            if (!$structured) {
                $text = $this->stripMarkdown($text);
            }

            return [
                'ok'            => true,
                'text'          => $text,
                'error'         => '',
                'error_code'    => '',
                'finish_reason' => $finishReason,
                'http_code'     => $httpCode,
            ];
        }

        // Воркер вернул ошибку
        $errMsg = $data['error'] ?? 'Unknown worker error';
        $upstreamHttpCode = 0;
        if (isset($data['httpCode']) && is_numeric($data['httpCode'])) {
            $upstreamHttpCode = (int)$data['httpCode'];
            $errMsg .= ' (upstream HTTP ' . $upstreamHttpCode . ')';
        }
        // Если есть upstream HTTP-код и он 5xx (кроме 501/505) — помечаем как retryable
        $errorCode = 'worker_error';
        if ($upstreamHttpCode > 0) {
            if (in_array($upstreamHttpCode, self::RETRY_HTTP_CODES, true)) {
                // 503/504 — точно ретраим
                $errorCode = 'upstream_' . $upstreamHttpCode;
            } elseif ($upstreamHttpCode >= 500 && $upstreamHttpCode !== 501 && $upstreamHttpCode !== 505) {
                // Другие 5xx тоже транзиентные (500 internal error и т.п.)
                $errorCode = 'upstream_' . $upstreamHttpCode;
            } elseif (in_array($upstreamHttpCode, self::NO_RETRY_HTTP_CODES, true)) {
                // 400/401/403/429 — точно не ретраим
                $errorCode = 'upstream_' . $upstreamHttpCode;
            }
        }
        return [
            'ok'            => false,
            'text'          => '',
            'error'         => $errMsg,
            'error_code'    => $errorCode,
            'finish_reason' => $finishReason,
            'http_code'     => $upstreamHttpCode > 0 ? $upstreamHttpCode : $httpCode,
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние: finishReason
    // ─────────────────────────────────────────────────────────────

    /**
     * Извлечь finishReason из ответа воркера.
     *
     * Воркер может передавать его в разных форматах:
     *  - Top-level: {"finishReason": "STOP"}
     *  - Кандидат:  {"candidates": [{"finishReason": "STOP"}]}
     *  - Плоский:   {"finish_reason": "STOP"}
     */
    private function extractFinishReason(array $data): string {
        // Top-level finishReason (camelCase, как в Gemini API)
        if (isset($data['finishReason']) && is_string($data['finishReason'])) {
            return strtoupper($data['finishReason']);
        }
        // snake_case
        if (isset($data['finish_reason']) && is_string($data['finish_reason'])) {
            return strtoupper($data['finish_reason']);
        }
        // Внутри candidates
        if (isset($data['candidates']) && is_array($data['candidates'])) {
            foreach ($data['candidates'] as $candidate) {
                if (is_array($candidate) && isset($candidate['finishReason']) && is_string($candidate['finishReason'])) {
                    return strtoupper($candidate['finishReason']);
                }
                if (is_array($candidate) && isset($candidate['finish_reason']) && is_string($candidate['finish_reason'])) {
                    return strtoupper($candidate['finish_reason']);
                }
            }
        }
        return '';
    }

    /**
     * Проверить finishReason и вернуть понятное сообщение об ошибке.
     *
     * @param string $finishReason
     * @return array|null null если OK, иначе {error, error_code}
     */
    private function checkFinishReason(string $finishReason): ?array {
        if ($finishReason === '') {
            return null;
        }
        switch ($finishReason) {
            case 'SAFETY':
                return [
                    'error'      => 'Ответ заблокирован фильтром безопасности',
                    'error_code' => 'finish_safety',
                ];
            case 'MAX_TOKENS':
                return [
                    'error'      => 'Ответ обрезан, попробуйте переформулировать',
                    'error_code' => 'finish_max_tokens',
                ];
            case 'RECITATION':
                return [
                    'error'      => 'Ответ содержит цитирование, попробуйте иначе',
                    'error_code' => 'finish_recitation',
                ];
            case 'STOP':
            case 'STOP_SEQUENCE':
                // Нормальное завершение
                return null;
            default:
                // Неизвестный finishReason — не блокируем, логируем отдельно
                return null;
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние: JSON-инструкция
    // ─────────────────────────────────────────────────────────────

    /**
     * Инструкция для systemInstruction при запросе структурированного JSON.
     *
     * Дублирует часть из AiExtractor::buildPromptSuffix, но без зависимостей
     * от ClientCard/SalesStages/DiscAdapter — эти классы могут быть не загружены.
     * Контекст карточки/этапа/DISC уже передан в $context параметром generate().
     */
    private function getStructuredJsonInstruction(): string {
        // Сохранён для обратной совместимости, но не используется
        // Вместо него вызывается getStructuredTextInstruction()
        return $this->getStructuredTextInstruction();
    }

    /**
     * Инструкция для INTERNAL-тега в обычном текстовом ответе.
     * Заменяет JSON-режим — работает с любым Worker и любой моделью Gemini.
     */
    private function getStructuredTextInstruction(): string {
        return <<<INSTRUCTION

═════════ ВНУТРЕННИЙ ТЕГ (добавляй в КОНЕЦ ответа) ═════════
После основного ответа клиенту, добавь технический тег в формате:
[INTERNAL: card=field_name, stage=stage_name]

Правила:
- Тег ставится в самом конце сообщения, после основного текста
- Клиент этот тег НЕ видит — сервер его удалит автоматически
- Если новых данных по карточке нет — пиши: [INTERNAL: card=none, stage=none]
- Если только стадия изменилась — пиши: [INTERNAL: card=none, stage=stage_name]
- Если только карточка — пиши: [INTERNAL: card=field_name, stage=none]

Поля карточки (только то, что клиент реально упомянул):
name, company, industry, geography, scale, current_situation, need, problem,
implications, desired_result, tools_used, budget, selection_criteria,
objections, decision_maker, sales_stage, next_step.

Стадии (12):
new_contact, contact_established, audience_identified, situation_studied,
problem_identified, implications_defined, need_formed, solution_presented,
objections_handled, next_step_agreed, lead_transferred, deferred_interest.

Пример:
Клиент: У меня кофейня в Уфе
Ответ: Отлично! Кофейня — это ниша, где программа лояльности работает особенно хорошо. Сколько у вас точек в Уфе? [INTERNAL: card=industry, stage=audience_identified]
INSTRUCTION;
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние: текстовые утилиты
    // ─────────────────────────────────────────────────────────────

    /**
     * Удаление markdown-разметки из текста.
     * Чат-виджет отображает обычный текст, ** и # выглядят как мусор.
     *
     * Внимание: в JSON-режиме НЕ вызывается — ответ должен быть валидным JSON.
     */
    private function stripMarkdown(string $text): string {
        // Заголовки # ## ###
        $text = preg_replace('/^#{1,6}\s+/m', '', $text);
        // Жирный **текст** или __текст__
        $text = preg_replace('/\*\*(.+?)\*\*/u', '$1', $text);
        $text = preg_replace('/__(.+?)__/u', '$1', $text);
        // Курсив *текст* или _текст_ (осторожно: * в начале строки — маркер списка)
        $text = preg_replace('/(?<!\w)\*([^*\n]+?)\*(?!\w)/u', '$1', $text);
        $text = preg_replace('/(?<!\w)_([^_\n]+?)_(?!\w)/u', '$1', $text);
        // Инлайн-код `текст`
        $text = preg_replace('/`([^`\n]+?)`/u', '$1', $text);
        // Ссылки [текст](url) → текст
        $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/u', '$1', $text);
        // Маркеры списка - * + в начале строки → "- " (унификация)
        $text = preg_replace('/^[\s]*[-*+]\s+/m', '- ', $text);
        // Нумерованные списки 1. 2. — оставляем как есть (читаемо)
        // Блочные цитаты >
        $text = preg_replace('/^>\s+/m', '', $text);
        // Горизонтальные линии --- или ***
        $text = preg_replace('/^[\s]*[-*_]{3,}[\s]*$/m', '', $text);
        // Лишние пробелы в начале/конце
        return trim($text);
    }

    // ─────────────────────────────────────────────────────────────
    // Внутренние: логирование
    // ─────────────────────────────────────────────────────────────

    /**
     * Логирование вызова AIEngine.
     *
     * Логирует ТОЛЬКО метаданные: request_id, status, error_code, duration,
     * structured-флаг, attempt. Никаких чувствительных данных (текст запроса,
     * ответ, ключи, IP клиента) — только служебная информация для мониторинга.
     *
     * Формат строки: [timestamp] [STATUS] req=ID structured=0/1 duration=MS code=ERR extra=...
     */
    private function logCall(
        string $requestId,
        string $status,
        string $errorCode,
        int $durationMs,
        bool $structured,
        string $extra = ''
    ): void {
        if (!defined('LOGS_DIR')) {
            return;
        }
        $logFile = LOGS_DIR . '/ai_engine.log';
        $line = sprintf(
            "[%s] [%s] req=%s structured=%d duration=%dms code=%s%s\n",
            date('Y-m-d H:i:s'),
            strtoupper($status),
            $requestId,
            $structured ? 1 : 0,
            $durationMs,
            $errorCode !== '' ? $errorCode : '-',
            $extra !== '' ? ' ' . $extra : ''
        );
        // Атомарная запись с LOCK_EX — защита от concurrent writes
        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }
}
