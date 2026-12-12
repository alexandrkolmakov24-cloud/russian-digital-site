<?php
/**
 * RCB AI — DISC-адаптер v1.0
 *
 * Определяет тип коммуникации клиента по модели DISC:
 *   D — Dominance      (доминирование): короткие, прямые сообщения
 *   I — Influence      (влияние):       дружелюбие, эмоции, восклицания
 *   S — Steadiness     (постоянство):   спокойные, размеренные сообщения
 *   C — Compliance     (соответствие):  детальные, с вопросами, аналитические
 *
 * На основе обнаруженных сигналов подбирает стиль ответа AI.
 *
 * Хранение: JSON в CONVERSATIONS_DIR/disc_type_{conversation_id}.json
 */

require_once __DIR__ . '/config.php';

class DiscAdapter {

    public const TYPES = ['D', 'I', 'S', 'C', 'unknown'];

    /** Рекомендации стиля для AI-промпта */
    private const STYLE_GUIDELINES = [
        'D' => 'Отвечай коротко, конкретно, по существу. Цель, сроки, стоимость, варианты. Без воды и долгих вступлений.',
        'I' => 'Дружелюбный разговор, примеры, вовлечение, признание идей клиента. Можно лёгкие эмоции.',
        'S' => 'Спокойный темп, последовательность, понятные этапы, без давления. Дай клиенту время на решение.',
        'C' => 'Факты, логика, сравнения, точные условия, ограничения. Структурируй ответ.',
        'unknown' => 'Нейтральная деловая манера, постепенно адаптируйся под реакцию клиента.',
    ];

    /** Короткие подписи типов для отладки */
    private const TYPE_LABELS = [
        'D' => 'Доминирование',
        'I' => 'Влияние',
        'S' => 'Постоянство',
        'C' => 'Соответствие',
        'unknown' => 'Не определён',
    ];

    private string $conversationId;
    private string $type = 'unknown';
    private float $confidence = 0.0;
    /** Счётчик сигналов по каждому типу: ['D'=>3, 'I'=>1, ...] */
    private array $signalCounts = ['D' => 0, 'I' => 0, 'S' => 0, 'C' => 0];
    private int $messagesAnalyzed = 0;
    private int $createdAt;
    private int $updatedAt;

    public function __construct(string $conversationId) {
        $this->conversationId = $conversationId;
        $this->createdAt = time();
        $this->updatedAt = time();
        $this->load();
    }

    // ─────────────────────────────────────────────────────────────
    // Публичные методы
    // ─────────────────────────────────────────────────────────────

    public function getType(): string {
        return $this->type;
    }

    public function getTypeConfidence(): float {
        return $this->confidence;
    }

    public function getTypeLabel(): string {
        return self::TYPE_LABELS[$this->type] ?? 'Не определён';
    }

    /**
     * Анализ одного сообщения клиента.
     * Возвращает обнаруженные сигналы (для отладки/логирования).
     *
     * @return array {signals: string[], scores: array, detected: string|null}
     */
    public function analyzeMessage(string $message): array {
        $text = trim($message);
        if ($text === '') {
            return ['signals' => [], 'scores' => ['D' => 0, 'I' => 0, 'S' => 0, 'C' => 0], 'detected' => null];
        }

        $len = mb_strlen($text);
        $scores = ['D' => 0, 'I' => 0, 'S' => 0, 'C' => 0];
        $signals = [];

        // ── D: Доминирование ────────────────────────────────────
        // Короткие сообщения + повелительное наклонение + конкретные вопросы о цене/сроках
        if ($len <= 30) {
            $scores['D'] += 2;
            $signals[] = 'short_message';
        }
        // Прямые команды / императивы
        if (preg_match('/\b(дайте|назовите|скаж[иите]|посчитай|пришлите|хочу|нужно срочно)\b/iu', $text)) {
            $scores['D'] += 2;
            $signals[] = 'imperative';
        }
        // Фокус на результате / цене / сроках
        if (preg_match('/\b(цена|стоимость|срок|когда|сколько стоит|вариант|условия|итог)\b/iu', $text)) {
            $scores['D'] += 1;
            $signals[] = 'result_focus';
        }

        // ── I: Влияние ──────────────────────────────────────────
        // Эмодзи, восклицания, дружелюбные слова
        if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text)) {
            $scores['I'] += 2;
            $signals[] = 'emoji';
        }
        // Много восклицаний
        $exclCount = preg_match_all('/!/u', $text);
        if ($exclCount >= 2) {
            $scores['I'] += 1;
            $signals[] = 'exclamations';
        }
        // Дружелюбные обороты
        if (preg_match('/\b(приветик|класс|супер|отлично|классно|здорово|спасибо большое|круто|обожаю)\b/iu', $text)) {
            $scores['I'] += 2;
            $signals[] = 'friendly_words';
        }
        // Многоточия (эмоциональная недосказанность)
        if (preg_match('/\.{2,}/u', $text)) {
            $scores['I'] += 0;
        }

        // ── S: Постоянство ──────────────────────────────────────
        // Спокойные, размеренные сообщения без острых углов
        // Спокойные вводные
        if (preg_match('/\b(постепенно|спокойно|обдумаю|подумаю|разберусь|посмотрю|изучу|обсудим)\b/iu', $text)) {
            $scores['S'] += 2;
            $signals[] = 'calm_phrases';
        }
        // Вопросы о стабильности / гарантии
        if (preg_match('/\b(надёжно|надежно|гарантия|стабильн|постоянн|долго|привычный)\b/iu', $text)) {
            $scores['S'] += 1;
            $signals[] = 'stability_focus';
        }
        // Средняя длина без восклицаний и эмодзи → слегка S
        if ($len > 50 && $len < 200 && $exclCount === 0 && !preg_match('/[\x{1F300}-\x{1FAFF}]/u', $text)) {
            $scores['S'] += 1;
            $signals[] = 'measured_length';
        }

        // ── C: Соответствие ─────────────────────────────────────
        // Детальные сообщения, много вопросов, технические термины
        if ($len > 200) {
            $scores['C'] += 2;
            $signals[] = 'long_message';
        }
        // Вопросы
        $questionCount = preg_match_all('/\?/u', $text);
        if ($questionCount >= 2) {
            $scores['C'] += 2;
            $signals[] = 'multiple_questions';
        } elseif ($questionCount === 1) {
            $scores['C'] += 1;
            $signals[] = 'single_question';
        }
        // Технические / точные термины
        if (preg_match('/\b(договор|54-фз|152-фз|эквайринг|терминал|интеграция|api|настройка|конфигурация|54фз|онлайн-касса|схема|сравнение|таблица)\b/iu', $text)) {
            $scores['C'] += 2;
            $signals[] = 'technical_terms';
        }
        // Цифры / конкретика
        if (preg_match('/\b\d{2,}\b/u', $text)) {
            $scores['C'] += 1;
            $signals[] = 'numbers';
        }
        // Запятые / точные перечисления
        if (preg_match_all('/,/u', $text) >= 3) {
            $scores['C'] += 1;
            $signals[] = 'enumerations';
        }

        // Определяем доминирующий тип
        $detected = null;
        $maxScore = 0;
        foreach ($scores as $t => $s) {
            if ($s > $maxScore) {
                $maxScore = $s;
                $detected = $t;
            }
        }
        if ($maxScore === 0) {
            $detected = null;
        }

        return [
            'signals'  => $signals,
            'scores'   => $scores,
            'detected' => $detected,
        ];
    }

    /**
     * Проанализировать сообщение и обновить тип с уверенностью.
     */
    public function updateType(string $message): bool {
        $analysis = $this->analyzeMessage($message);
        $this->messagesAnalyzed++;

        // Аккумулируем сигналы
        foreach ($analysis['scores'] as $t => $s) {
            $this->signalCounts[$t] += $s;
        }

        // Пересчёт типа по накопленным сигналам
        $total = array_sum($this->signalCounts);
        if ($total === 0) {
            $this->type = 'unknown';
            $this->confidence = 0.0;
            $this->updatedAt = time();
            return true;
        }

        // Берём тип с максимальным счётом
        arsort($this->signalCounts);
        $topType = array_key_first($this->signalCounts);
        $topScore = $this->signalCounts[$topType];

        // Уверенность = доля топ-типа среди всех сигналов
        $this->confidence = round($topScore / $total, 2);
        $this->type = $topType;

        // Если уверенность слишком низкая (< 0.3) — оставляем unknown
        if ($this->confidence < 0.3 || $topScore < 2) {
            $this->type = 'unknown';
        }

        $this->updatedAt = time();
        return true;
    }

    /**
     * Рекомендации по стилю для AI-промпта.
     */
    public function getStyleGuidelines(): string {
        $guideline = self::STYLE_GUIDELINES[$this->type] ?? self::STYLE_GUIDELINES['unknown'];
        $label = self::TYPE_LABELS[$this->type] ?? 'Не определён';
        return sprintf(
            'СТИЛЬ КЛИЕНТА (DISC): %s (%s, уверенность %d%%). %s',
            $this->type,
            $label,
            (int)($this->confidence * 100),
            $guideline
        );
    }

    public function save(): bool {
        if (!is_dir(CONVERSATIONS_DIR)) {
            @mkdir(CONVERSATIONS_DIR, 0750, true);
        }
        $data = [
            'conversation_id'    => $this->conversationId,
            'type'               => $this->type,
            'confidence'         => $this->confidence,
            'signal_counts'      => $this->signalCounts,
            'messages_analyzed'  => $this->messagesAnalyzed,
            'created_at'         => $this->createdAt,
            'updated_at'         => $this->updatedAt,
            'version'            => 1,
        ];
        $file = CONVERSATIONS_DIR . '/disc_type_' . $this->conversationId . '.json';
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
        $file = CONVERSATIONS_DIR . '/disc_type_' . $this->conversationId . '.json';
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
        foreach (glob(CONVERSATIONS_DIR . '/disc_type_*.json') as $file) {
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
        $file = CONVERSATIONS_DIR . '/disc_type_' . $this->conversationId . '.json';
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
        if (!is_array($data)) {
            @unlink($file);
            return;
        }
        if (isset($data['type']) && in_array($data['type'], self::TYPES, true)) {
            $this->type = $data['type'];
        }
        if (isset($data['confidence'])) {
            $this->confidence = (float)$data['confidence'];
        }
        if (isset($data['signal_counts']) && is_array($data['signal_counts'])) {
            // Мерж, чтобы все 4 ключа были
            foreach (['D', 'I', 'S', 'C'] as $t) {
                if (isset($data['signal_counts'][$t])) {
                    $this->signalCounts[$t] = (int)$data['signal_counts'][$t];
                }
            }
        }
        if (isset($data['messages_analyzed'])) {
            $this->messagesAnalyzed = (int)$data['messages_analyzed'];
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
    DiscAdapter::cleanup();
}
