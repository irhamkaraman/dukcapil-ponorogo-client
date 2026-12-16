<?php

namespace App\Services\Nlp;

use App\Models\CsTrainingData;
use Illuminate\Support\Collection;
use Sastrawi\Stemmer\StemmerFactory;

/**
 * Enhanced rule-based intent matcher with three switchable components,
 * so that each one can be evaluated on its own (ablation study):
 *
 *  - normalize : maps informal Indonesian words and abbreviations to standard forms
 *  - stem      : reduces affixed words to their root with the Sastrawi stemmer
 *  - scoring   : token-based scoring (pattern coverage + most specific keyword)
 *                instead of the original substring/length-ratio formula
 *
 * With every component switched off, the matcher reproduces the original
 * ChatBotService::calculateConfidence() formula on the same training data.
 */
class EnhancedIntentMatcher
{
    /** Informal words and abbreviations -> standard Indonesian (general slang, not tuned per intent). */
    public const SLANG = [
        'bikin' => 'buat', 'bkin' => 'buat', 'gimana' => 'bagaimana', 'gmn' => 'bagaimana',
        'gmna' => 'bagaimana', 'bgmn' => 'bagaimana', 'gimna' => 'bagaimana',
        'ngurus' => 'urus', 'ngurusnya' => 'urusnya', 'ngurusin' => 'urus', 'nyetak' => 'cetak',
        'ilang' => 'hilang', 'akte' => 'akta', 'ga' => 'tidak', 'gak' => 'tidak', 'nggak' => 'tidak',
        'ngga' => 'tidak', 'enggak' => 'tidak', 'tdk' => 'tidak', 'udah' => 'sudah', 'udh' => 'sudah',
        'sdh' => 'sudah', 'blm' => 'belum', 'dmn' => 'dimana', 'brp' => 'berapa', 'yg' => 'yang',
        'sy' => 'saya', 'aja' => 'saja', 'tlg' => 'tolong', 'thx' => 'terima kasih',
        'makasih' => 'terima kasih', 'terimakasih' => 'terima kasih', 'trims' => 'terima kasih',
        'dgn' => 'dengan', 'utk' => 'untuk', 'krn' => 'karena', 'jg' => 'juga', 'bs' => 'bisa',
        'gk' => 'tidak', 'tp' => 'tapi', 'sm' => 'sama', 'lg' => 'lagi', 'skrg' => 'sekarang',
        'ektp' => 'ektp',
    ];

    /** Multi-word forms -> one canonical form (applied before the word map). */
    public const PHRASES = [
        'kartu keluarga' => 'kk',
        'kartu tanda penduduk' => 'ktp',
        'e ktp' => 'ektp',
        'ktp elektronik' => 'ektp',
        'ktp el' => 'ektp',
        'di mana' => 'dimana',
    ];

    /** Filler words ignored by the token scorer (greeting particles, pronouns, politeness). */
    public const FILLERS = [
        'min', 'kak', 'admin', 'pak', 'bu', 'mas', 'mbak', 'gan', 'ya', 'yah', 'dong', 'sih',
        'deh', 'nih', 'kah', 'lah', 'mau', 'ingin', 'tanya', 'nanya', 'saya', 'aku', 'kami',
        'yang', 'untuk', 'di', 'ke', 'dari', 'itu', 'ini', 'dan', 'atau', 'nya', 'juga', 'kan',
    ];

    /** Tokens never passed to the stemmer (acronyms and names). */
    protected const PROTECTED = ['ktp', 'kk', 'ektp', 'dukcapil', 'ponorogo', 'akta'];

    protected array $options;
    protected ?\Sastrawi\Stemmer\StemmerInterface $stemmer = null;
    protected array $stemCache = [];
    protected array $rows = [];

    public function __construct(array $options = [], ?Collection $trainingData = null)
    {
        $this->options = array_merge(['normalize' => true, 'stem' => true, 'scoring' => true], $options);

        if ($this->options['stem']) {
            $this->stemmer = (new StemmerFactory())->createStemmer();
        }

        $trainingData ??= CsTrainingData::active()->byPriority()->get();

        // Pre-process the knowledge base once with exactly the same pipeline as user messages.
        foreach ($trainingData as $data) {
            $pattern = $this->transform($data->pattern);
            $keywords = [];
            foreach ((array) ($data->keywords ?? []) as $keyword) {
                $keywords[] = $this->transform($keyword);
            }
            $this->rows[] = [
                'model' => $data,
                'intent' => $data->intent,
                'priority' => (int) $data->priority,
                'pattern' => $pattern,
                'pattern_tokens' => $this->contentTokens($pattern),
                'keywords' => $keywords,
            ];
        }
    }

    /**
     * Detect the intent of a message. Returns the best intent and its raw confidence;
     * the caller applies the acceptance threshold.
     */
    public function detect(string $message): array
    {
        $text = $this->transform($message);
        $tokens = $this->options['scoring'] ? array_flip($this->contentTokens($text)) : [];

        $best = null;
        $bestScore = 0.0;
        $bestSpecificity = -1;

        foreach ($this->rows as $row) {
            [$score, $specificity] = $this->options['scoring']
                ? $this->tokenScore($text, $tokens, $row)
                : [$this->originalScore($text, $row), 0];

            $better = $score > $bestScore
                || ($score === $bestScore && $score > 0 && $specificity > $bestSpecificity)
                || ($score === $bestScore && $score > 0 && $specificity === $bestSpecificity
                    && $best && $row['priority'] > $best['priority']);

            if ($better) {
                $best = $row;
                $bestScore = $score;
                $bestSpecificity = $specificity;
            }
        }

        return [
            'intent' => $best['intent'] ?? 'unknown',
            'confidence' => round($bestScore, 4),
            'matched_pattern' => $best['model']->pattern ?? null,
            'training_data' => $best['model'] ?? null,
            'processed' => $text,
        ];
    }

    /** Lowercase, strip punctuation, collapse spaces, then the optional normalize and stem steps. */
    public function transform(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if ($this->options['normalize']) {
            $text = ' '.$text.' ';
            foreach (self::PHRASES as $from => $to) {
                $text = str_replace(' '.$from.' ', ' '.$to.' ', $text);
            }
            $words = explode(' ', trim($text));
            foreach ($words as &$word) {
                $word = self::SLANG[$word] ?? $word;
            }
            unset($word);
            $text = trim(preg_replace('/\s+/', ' ', implode(' ', $words)));
        }

        if ($this->stemmer) {
            $words = explode(' ', $text);
            foreach ($words as &$word) {
                if ($word === '' || in_array($word, self::PROTECTED, true)) {
                    continue;
                }
                $word = $this->stemCache[$word] ??= $this->stemmer->stem($word);
            }
            unset($word);
            $text = trim(implode(' ', $words));
        }

        return $text;
    }

    protected function contentTokens(string $text): array
    {
        $tokens = array_filter(explode(' ', $text), fn ($t) => $t !== '' && !in_array($t, self::FILLERS, true));

        return array_values(array_unique($tokens));
    }

    /**
     * Token scorer: 0.6 x share of pattern words present + 0.4 x specificity of the
     * longest keyword whose words all appear in the message (1 word = 0.5, 2+ words = 1.0).
     */
    protected function tokenScore(string $text, array $tokenSet, array $row): array
    {
        if ($text === $row['pattern']) {
            return [1.0, 99];
        }

        $patternTokens = $row['pattern_tokens'];
        $coverage = 0.0;
        if (count($patternTokens) > 0) {
            $hits = 0;
            foreach ($patternTokens as $t) {
                if (isset($tokenSet[$t])) {
                    $hits++;
                }
            }
            $coverage = $hits / count($patternTokens);
        }

        $longest = 0;
        foreach ($row['keywords'] as $keyword) {
            $kwTokens = $this->contentTokens($keyword);
            if (count($kwTokens) === 0) {
                continue;
            }
            $all = true;
            foreach ($kwTokens as $t) {
                if (!isset($tokenSet[$t])) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $longest = max($longest, count($kwTokens));
            }
        }
        $keywordScore = min(1.0, $longest / 2);

        return [min(1.0, 0.6 * $coverage + 0.4 * $keywordScore), $longest];
    }

    /** The original ChatBotService::calculateConfidence() formula, applied to transformed text. */
    protected function originalScore(string $message, array $row): float
    {
        $confidence = 0;
        $pattern = $row['pattern'];
        if ($message === $pattern) {
            return 1.0;
        }
        $lengthDiff = abs(strlen($message) - strlen($pattern));
        if ($lengthDiff > max(strlen($message), strlen($pattern)) * 0.7) {
            return 0;
        }
        if ($pattern !== '' && (str_contains($message, $pattern) || ($message !== '' && str_contains($pattern, $message)))) {
            $confidence += 0.6;
        }
        $keywords = $row['keywords'];
        if ($confidence === 0 && count($keywords) === 0) {
            return 0;
        }
        if (count($keywords) > 0) {
            $matched = 0;
            foreach ($keywords as $keyword) {
                if ($keyword !== '' && str_contains($message, $keyword)) {
                    $matched++;
                }
            }
            $confidence += ($matched / count($keywords)) * 0.4;
        }
        if ($confidence > 0) {
            $messageWords = explode(' ', $message);
            $patternWords = explode(' ', $pattern);
            $common = array_intersect($messageWords, $patternWords);
            if (count($patternWords) > 0) {
                $confidence += (count($common) / count($patternWords)) * 0.3;
            }
        }

        return min($confidence, 1.0);
    }
}
