<?php

namespace App\Services\Nlp;

use App\Models\CsTrainingData;
use Illuminate\Support\Collection;
use Sastrawi\Stemmer\StemmerFactory;

/**
 * Enhanced intent matcher with switchable preprocessing, retrieval matchers
 * (original, token, tfidf, bm25), rule layer R (Javanese/synonyms + small-talk),
 * and admin Kamus Kata dictionary integration.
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

    /** Filler words ignored by the token and retrieval scorers (greeting particles, pronouns, politeness). */
    public const FILLERS = [
        'min', 'kak', 'admin', 'pak', 'bu', 'mas', 'mbak', 'gan', 'ya', 'yah', 'dong', 'sih',
        'deh', 'nih', 'kah', 'lah', 'mau', 'ingin', 'tanya', 'nanya', 'saya', 'aku', 'kami',
        'yang', 'untuk', 'di', 'ke', 'dari', 'itu', 'ini', 'dan', 'atau', 'nya', 'juga', 'kan',
    ];

    /** Tokens never passed to the stemmer (acronyms and names). */
    protected const PROTECTED = ['ktp', 'kk', 'ektp', 'dukcapil', 'ponorogo', 'akta'];

    /**
     * Rule layer R (option 'rules'): Javanese words and everyday synonyms common in
     * WhatsApp messages, added to the normalization dictionary.
     */
    public const SLANG_EXTRA = [
        'piye' => 'bagaimana', 'pripun' => 'bagaimana', 'kepiye' => 'bagaimana',
        'opo' => 'apa', 'nopo' => 'apa', 'napa' => 'apa', 'sampun' => 'sudah', 'wes' => 'sudah', 'wis' => 'sudah',
        'dereng' => 'belum', 'durung' => 'belum', 'mboten' => 'tidak', 'ora' => 'tidak', 'gak' => 'tidak',
        'pundi' => 'dimana', 'ngendi' => 'dimana', 'endi' => 'mana', 'pinten' => 'berapa', 'piro' => 'berapa',
        'kulo' => 'saya', 'kula' => 'saya', 'gawe' => 'buat', 'damel' => 'buat', 'ndamel' => 'buat',
        'keliru' => 'salah', 'benerin' => 'betul', 'benerke' => 'betul', 'betulin' => 'betul', 'bener' => 'betul',
        'rubah' => 'ubah', 'ngubah' => 'ubah', 'tgl' => 'tanggal', 'tggl' => 'tanggal', 'nyari' => 'cari',
        'cetakin' => 'cetak', 'bikinin' => 'buat', 'kehilangan' => 'hilang', 'pindahan' => 'pindah',
        'syaratnya' => 'syarat', 'brkas' => 'berkas', 'dokumennya' => 'dokumen', 'lama' => 'lama',
    ];

    public const FILLERS_EXTRA = ['ta', 'to', 'toh', 'kok', 'banget', 'nggih', 'njih', 'ngih', 'lho', 'loh', 'mbok', 'nopo'];

    /**
     * Small-talk rule (option 'rules'): a short message whose words all belong to one class
     * is rewritten to that class's canonical query.
     */
    public const SMALLTALK = [
        'thanks' => ['terima', 'kasih', 'makasih', 'makasi', 'mksh', 'trims', 'thanks', 'thank', 'thx', 'tq', 'ty',
            'tengkyu', 'suwun', 'nuwun', 'maturnuwun', 'nuhun', 'hatur', 'matur', 'membantu', 'terimakasih'],
        'closing' => ['pamit', 'pamitan', 'dadah', 'bye', 'babay', 'jumpa', 'cukup', 'selesai', 'udahan', 'jelas',
            'paham', 'ngerti', 'mengerti', 'clear'],
        'greeting' => ['halo', 'hallo', 'hello', 'helo', 'hai', 'hay', 'hi', 'pagi', 'siang', 'sore', 'malam', 'selamat',
            'assalamualaikum', 'asalamualaikum', 'assalamu', 'alaikum', 'salam', 'kulonuwun', 'kulo', 'nuwun', 'sugeng',
            'enjing', 'sonten', 'dalu', 'permisi', 'punten', 'p', 'ping', 'test', 'tes', 'om', 'swastiastu', 'wr', 'wb'],
    ];

    public const SMALLTALK_EXTRAS = ['min', 'kak', 'admin', 'pak', 'bu', 'mas', 'mbak', 'gan', 'ya', 'yah', 'dong', 'nih',
        'deh', 'sih', 'banget', 'banyak', 'lagi', 'dulu', 'nggih', 'njih', 'ngih', 'oke', 'ok', 'okey', 'sip', 'siap',
        'mantap', 'sangat', 'infonya', 'info', 'atas', 'nya', 'sudah', 'udah', 'dah', 'itu', 'aja', 'saja', 'sampai',
        'semua', 'dukcapil', 'ponorogo', 'mau', 'tanya', 'nanya', 'gitu', 'aja'];

    /** Query for each small-talk class: the canonical question of that intent in the knowledge base. */
    public const SMALLTALK_QUERIES = ['thanks' => 'terima kasih', 'closing' => 'udah itu aja', 'greeting' => 'halo'];

    /** Kamus Kata entry type => small-talk class. */
    protected const DICTIONARY_SMALLTALK = ['sapaan' => 'greeting', 'terima_kasih' => 'thanks', 'penutup' => 'closing'];

    /** BM25 parameters: the usual defaults (Robertson & Zaragoza), fixed before any evaluation. */
    public const BM25_K1 = 1.2;
    public const BM25_B = 0.75;

    protected array $slang = self::SLANG;
    protected array $fillers = self::FILLERS;
    protected array $phrases = self::PHRASES;
    protected array $smalltalk = self::SMALLTALK;

    protected array $options;
    protected ?\Sastrawi\Stemmer\StemmerInterface $stemmer = null;
    protected array $stemCache = [];
    protected array $rows = [];

    /** Retrieval index over the knowledge-base patterns (tfidf / bm25 matchers). */
    protected array $index = ['df' => [], 'idf' => [], 'n' => 0, 'avgdl' => 0.0, 'docs' => []];

    /**
     * Options: normalize, stem, rules, dictionary (bool); matcher = 'original' | 'token' | 'tfidf' | 'bm25'.
     * The older 'scoring' flag maps to 'token' (true) or 'original' (false) when no matcher is given.
     */
    public function __construct(array $options = [], ?Collection $trainingData = null)
    {
        $this->options = array_merge(['normalize' => true, 'stem' => true, 'scoring' => true], $options);
        $this->options['matcher'] ??= $this->options['scoring'] ? 'token' : 'original';
        $this->options['scoring'] = $this->options['matcher'] === 'token';
        $this->options['rules'] ??= false;

        if ($this->options['rules']) {
            $this->slang = array_merge(self::SLANG, self::SLANG_EXTRA);
            $this->fillers = array_merge(self::FILLERS, self::FILLERS_EXTRA);
        }
        if ($this->options['dictionary'] ?? true) {
            $this->applyDictionary();
        }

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
                'terms' => $this->terms($pattern),
            ];
        }

        if (in_array($this->options['matcher'], ['tfidf', 'bm25'], true)) {
            $this->buildIndex();
        }
    }

    /** Content terms of a transformed text, duplicates kept (term frequency matters for retrieval). */
    protected function terms(string $text): array
    {
        return array_values(array_filter(explode(' ', $text), fn ($t) => $t !== '' && !in_array($t, $this->fillers, true)));
    }

    /** Document frequencies, IDF and (for TF-IDF) L2-normalised pattern vectors. */
    protected function buildIndex(): void
    {
        $n = count($this->rows);
        $df = [];
        $total = 0;
        foreach ($this->rows as $row) {
            foreach (array_unique($row['terms']) as $t) {
                $df[$t] = ($df[$t] ?? 0) + 1;
            }
            $total += count($row['terms']);
        }
        $idf = [];
        foreach ($df as $t => $d) {
            $idf[$t] = $this->options['matcher'] === 'bm25'
                ? log(1 + ($n - $d + 0.5) / ($d + 0.5))
                : log((1 + $n) / (1 + $d)) + 1;
        }
        $docs = [];
        foreach ($this->rows as $i => $row) {
            $tf = array_count_values($row['terms']);
            if ($this->options['matcher'] === 'tfidf') {
                $vec = [];
                foreach ($tf as $t => $c) {
                    $vec[$t] = $c * $idf[$t];
                }
                $docs[$i] = ['vec' => $this->l2($vec)];
            } else {
                $docs[$i] = ['tf' => $tf, 'len' => count($row['terms'])];
            }
        }
        $this->index = ['df' => $df, 'idf' => $idf, 'n' => $n, 'avgdl' => $n ? $total / $n : 0.0, 'docs' => $docs];
    }

    protected function l2(array $vec): array
    {
        $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vec)));
        if ($norm > 0) {
            foreach ($vec as $t => $v) {
                $vec[$t] = $v / $norm;
            }
        }

        return $vec;
    }

    /**
     * Retrieval score of the message against one pattern, in [0, 1].
     */
    protected function retrievalScore(array $queryTerms, array $queryVec, float $bm25Max, int $i): float
    {
        $doc = $this->index['docs'][$i];
        if ($this->options['matcher'] === 'tfidf') {
            $s = 0.0;
            foreach ($queryVec as $t => $w) {
                $s += $w * ($doc['vec'][$t] ?? 0.0);
            }

            return $s;
        }
        if ($bm25Max <= 0) {
            return 0.0;
        }
        $k1 = self::BM25_K1;
        $b = self::BM25_B;
        $s = 0.0;
        foreach ($queryTerms as $t) {
            $f = $doc['tf'][$t] ?? 0;
            if ($f === 0) {
                continue;
            }
            $s += $this->index['idf'][$t] * ($f * ($k1 + 1)) / ($f + $k1 * (1 - $b + $b * $doc['len'] / max($this->index['avgdl'], 1e-9)));
        }

        return min(1.0, $s / $bm25Max);
    }

    /**
     * Add the admin's Kamus Kata entries (table nlp_dictionary_entries) to the built-in lists.
     */
    protected function applyDictionary(): void
    {
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('nlp_dictionary_entries')) {
                return;
            }
            $rows = \Illuminate\Support\Facades\Cache::rememberForever(\App\Models\NlpDictionaryEntry::CACHE_KEY, fn () => \App\Models\NlpDictionaryEntry::active()
                ->get(['type', 'term', 'replacement'])->toArray());
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $term = (string) $row['term'];
            $replacement = (string) ($row['replacement'] ?? '');
            if ($term === '') {
                continue;
            }
            switch ($row['type']) {
                case 'normalisasi':
                case 'frasa':
                    if ($replacement === '') {
                        break;
                    }
                    if (str_contains($term, ' ')) {
                        $this->phrases[$term] = $replacement;
                    } else {
                        $this->slang[$term] = $replacement;
                    }
                    break;
                case 'pengisi':
                    $this->fillers[] = $term;
                    break;
                default:
                    if (isset(self::DICTIONARY_SMALLTALK[$row['type']])) {
                        $class = self::DICTIONARY_SMALLTALK[$row['type']];
                        foreach (explode(' ', $term) as $word) {
                            $this->smalltalk[$class][] = $word;
                        }
                    }
            }
        }
        // Longer phrases first, so "kartu tanda penduduk" is replaced before "kartu".
        uksort($this->phrases, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    }

    /** Small-talk class of a short message, or null (rule layer R). */
    public function smallTalkClass(string $message): ?string
    {
        $words = array_values(array_filter(explode(' ', trim(preg_replace('/\s+/', ' ',
            preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($message)))))));
        if ($words === [] || count($words) > 6) {
            return null;
        }
        $content = array_values(array_diff($words, self::SMALLTALK_EXTRAS));
        if ($content === [] || count($content) > 4) {
            return null;
        }
        foreach ($this->smalltalk as $class => $core) {
            if (array_diff($content, $core) === []) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Detect the intent of a message. Returns the best intent and its raw confidence;
     * the caller applies the acceptance threshold.
     */
    public function detect(string $message): array
    {
        if ($this->options['rules'] && ($class = $this->smallTalkClass($message)) !== null) {
            $message = self::SMALLTALK_QUERIES[$class];
        }
        $text = $this->transform($message);
        $matcher = $this->options['matcher'];
        $tokens = $matcher === 'token' ? array_flip($this->contentTokens($text)) : [];

        $queryTerms = [];
        $queryVec = [];
        $bm25Max = 0.0;
        if ($matcher === 'tfidf' || $matcher === 'bm25') {
            $queryTerms = $this->terms($text);
            $maxIdf = $this->index['idf'] ? max($this->index['idf']) : 0.0;
            if ($matcher === 'tfidf') {
                foreach (array_count_values($queryTerms) as $t => $c) {
                    if (isset($this->index['idf'][$t])) {
                        $queryVec[$t] = $c * $this->index['idf'][$t];
                    }
                }
                $unseen = 0.0;
                foreach (array_count_values($queryTerms) as $t => $c) {
                    if (!isset($this->index['idf'][$t])) {
                        $unseen += ($c * $maxIdf) ** 2;
                    }
                }
                $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $queryVec)) + $unseen);
                foreach ($queryVec as $t => $v) {
                    $queryVec[$t] = $norm > 0 ? $v / $norm : 0.0;
                }
            } else {
                foreach ($queryTerms as $t) {
                    $bm25Max += ($this->index['idf'][$t] ?? $maxIdf) * (self::BM25_K1 + 1);
                }
            }
        }

        $best = null;
        $bestScore = 0.0;
        $bestSpecificity = -1;

        foreach ($this->rows as $i => $row) {
            [$score, $specificity] = match ($matcher) {
                'token' => $this->tokenScore($text, $tokens, $row),
                'tfidf', 'bm25' => [$text === $row['pattern'] ? 1.0 : $this->retrievalScore($queryTerms, $queryVec, $bm25Max, $i), 0],
                default => [$this->originalScore($text, $row), 0],
            };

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
            foreach ($this->phrases as $from => $to) {
                $text = str_replace(' '.$from.' ', ' '.$to.' ', $text);
            }
            $words = explode(' ', trim($text));
            foreach ($words as &$word) {
                $word = $this->slang[$word] ?? $word;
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
        $tokens = array_filter(explode(' ', $text), fn ($t) => $t !== '' && !in_array($t, $this->fillers, true));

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
