<?php

namespace App\Console\Commands;

use App\Models\NlpConfig;
use App\Services\ChatBotService;
use App\Services\Nlp\EnhancedIntentMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Evaluates intent recognition against a labelled CSV (columns: text,intent).
 * Use intent "unknown" for out-of-scope messages that the bot should not answer.
 *
 *   php artisan nlp:evaluate storage/app/nlp-eval/dataset_contoh.csv
 *   php artisan nlp:evaluate data.csv --variants=baseline,full --threshold=0.5
 */
class EvaluateNlp extends Command
{
    protected $signature = 'nlp:evaluate
        {file : CSV file with columns text,intent}
        {--variants=baseline,original_logic,N,S,F,N+S,N+F,S+F,N+S+F : Variants to run}
        {--threshold= : Acceptance threshold for the enhanced variants (default 0.5)}
        {--kb= : Optional CSV (intent,pattern,keywords,response,priority) that replaces the knowledge base during this run only}
        {--out=storage/app/nlp-eval/results : Output folder}';

    protected $description = 'Evaluate chatbot intent recognition (accuracy, macro P/R/F1, confusion matrix, threshold sweep, latency)';

    /** Variant name => [normalize, stem, scoring]. */
    protected const VARIANTS = [
        'original_logic' => [false, false, false],
        'N' => [true, false, false],
        'S' => [false, true, false],
        'F' => [false, false, true],
        'N+S' => [true, true, false],
        'N+F' => [true, false, true],
        'S+F' => [false, true, true],
        'N+S+F' => [true, true, true],
    ];

    public function handle(ChatBotService $chatBot): int
    {
        $rows = $this->readCsv($this->argument('file'));
        if ($rows === null) {
            return self::FAILURE;
        }
        $outDir = base_path($this->option('out'));
        @mkdir($outDir, 0775, true);

        // Optional knowledge base for this run only: loaded inside a transaction that is always rolled back.
        $kbTransaction = false;
        if ($this->option('kb')) {
            $kbRows = $this->readKb($this->option('kb'));
            if ($kbRows === null) {
                return self::FAILURE;
            }
            DB::beginTransaction();
            $kbTransaction = true;
            \App\Models\CsTrainingData::query()->delete();
            foreach ($kbRows as $row) {
                \App\Models\CsTrainingData::create($row);
            }
            \Illuminate\Support\Facades\Cache::forget('cs_training_data_active');
            \Illuminate\Support\Facades\Cache::forget('nlp_training_data');
            $this->info('Knowledge base for this run: '.count($kbRows).' patterns, '.count(array_unique(array_column($kbRows, 'intent'))).' intents');
        }

        try {
            return $this->evaluate($chatBot, $rows, $outDir);
        } finally {
            if ($kbTransaction) {
                DB::rollBack();
                \Illuminate\Support\Facades\Cache::forget('cs_training_data_active');
                \Illuminate\Support\Facades\Cache::forget('nlp_training_data');
            }
        }
    }

    protected function evaluate(ChatBotService $chatBot, array $rows, string $outDir): int
    {
        $enhancedThreshold = (float) ($this->option('threshold') ?? 0.5);
        $baselineThreshold = (float) NlpConfig::getValue('nlp_confidence_threshold', config('nlp.confidence_threshold', 0.3));

        $summary = [];
        $sweeps = [];
        $predictionsOut = [];

        foreach (array_map('trim', explode(',', $this->option('variants'))) as $variant) {
            if ($variant === 'baseline') {
                $raw = $this->runBaseline($chatBot, $rows);
                $threshold = $baselineThreshold;
            } elseif (isset(self::VARIANTS[$variant]) || str_contains($variant, ':')) {
                // "<preprocessing>:<matcher>", e.g. "N+S:bm25"; preprocessing P (basic only), N, S, N+S; +R adds the rule layer (implies N).
                if (str_contains($variant, ':')) {
                    [$pre, $m] = explode(':', $variant, 2);
                    $n = str_contains($pre, 'N');
                    $s = str_contains($pre, 'S');
                    $f = $m !== 'original';
                    $opts = ['normalize' => $n || str_contains($pre, 'R'), 'stem' => $s, 'matcher' => $m, 'rules' => str_contains($pre, 'R'), 'dictionary' => false];
                } else {
                    [$n, $s, $f] = self::VARIANTS[$variant];
                    $opts = ['normalize' => $n, 'stem' => $s, 'scoring' => $f, 'dictionary' => false];
                }
                $matcher = new EnhancedIntentMatcher($opts);
                $raw = [];
                foreach ($rows as $row) {
                    $t0 = hrtime(true);
                    $r = $matcher->detect($row['text']);
                    $raw[] = ['intent' => $r['intent'], 'confidence' => $r['confidence'], 'ms' => (hrtime(true) - $t0) / 1e6];
                }
                // Original scoring keeps the original threshold; the token scorer uses its own.
                $threshold = $f ? $enhancedThreshold : $baselineThreshold;
            } else {
                $this->warn("Unknown variant: {$variant}");
                continue;
            }

            $pred = $this->applyThreshold($raw, $threshold);
            $metrics = $this->metrics($rows, $pred);
            $lat = array_column($raw, 'ms');
            sort($lat);
            $summary[] = array_merge(['variant' => $variant, 'threshold' => $threshold], $metrics, [
                'p50_ms' => round($this->percentile($lat, 50), 3),
                'p95_ms' => round($this->percentile($lat, 95), 3),
            ]);

            foreach (range(1, 9) as $i) {
                $th = $i / 10;
                $m = $this->metrics($rows, $this->applyThreshold($raw, $th));
                $sweeps[] = ['variant' => $variant, 'threshold' => $th, 'accuracy' => $m['accuracy'],
                    'macro_f1' => $m['macro_f1'], 'fallback_in_scope' => $m['fallback_in_scope'],
                    'false_accept_oos' => $m['false_accept_oos']];
            }

            $this->writeConfusion("{$outDir}/confusion_".$this->slug($variant).'.csv', $rows, $pred);
            foreach ($rows as $i => $row) {
                $predictionsOut[] = [$variant, $row['text'], $row['intent'], $pred[$i], $raw[$i]['intent'], $raw[$i]['confidence']];
            }
        }

        $this->table(
            ['Variant', 'Thr', 'Acc', 'Macro P', 'Macro R', 'Macro F1', 'Fallback (in-scope)', 'False accept (OOS)', 'P50 ms', 'P95 ms'],
            array_map(fn ($s) => [$s['variant'], $s['threshold'], $s['accuracy'], $s['macro_precision'], $s['macro_recall'],
                $s['macro_f1'], $s['fallback_in_scope'], $s['false_accept_oos'], $s['p50_ms'], $s['p95_ms']], $summary)
        );

        $this->writeCsv("{$outDir}/summary.csv", array_keys($summary[0] ?? []), array_map('array_values', $summary));
        $this->writeCsv("{$outDir}/threshold_sweep.csv", ['variant', 'threshold', 'accuracy', 'macro_f1', 'fallback_in_scope', 'false_accept_oos'], array_map('array_values', $sweeps));
        $this->writeCsv("{$outDir}/predictions.csv", ['variant', 'text', 'gold', 'predicted', 'best_intent_raw', 'confidence'], $predictionsOut);
        $this->info('Dataset: '.count($rows).' messages, '.count(array_unique(array_column($rows, 'intent'))).' labels. Results written to '.$outDir);

        return self::SUCCESS;
    }

    /** Runs the unmodified ChatBotService::detectIntent() with its threshold set to 0, so raw scores can be swept. */
    protected function runBaseline(ChatBotService $chatBot, array $rows): array
    {
        $detect = new \ReflectionMethod($chatBot, 'detectIntent');
        $detect->setAccessible(true);
        $out = [];

        DB::beginTransaction();
        try {
            // Use Eloquent model update so the JSON cast encodes values properly on MySQL 8+
            NlpConfig::where('key', 'nlp_confidence_threshold')->get()->each->update(['value' => 0]);
            NlpConfig::where('key', 'nlp_enable_detailed_logging')->get()->each->update(['value' => false]);
            NlpConfig::where('key', 'nlp_engine')->get()->each->update(['value' => 'original']);
            foreach ($rows as $row) {
                $t0 = hrtime(true);
                $r = $detect->invoke($chatBot, $row['text']);
                $out[] = ['intent' => $r['intent'], 'confidence' => (float) $r['confidence'], 'ms' => (hrtime(true) - $t0) / 1e6];
            }
        } finally {
            DB::rollBack();
        }

        return $out;
    }

    protected function applyThreshold(array $raw, float $threshold): array
    {
        return array_map(fn ($r) => ($r['intent'] !== 'unknown' && $r['confidence'] > $threshold) ? $r['intent'] : 'unknown', $raw);
    }

    /** Accuracy and macro precision/recall/F1 over every gold label (including "unknown"). */
    protected function metrics(array $rows, array $pred): array
    {
        $gold = array_column($rows, 'intent');
        $labels = array_values(array_unique($gold));
        $correct = 0;
        $p = $r = $f = 0.0;
        foreach ($gold as $i => $g) {
            $correct += (int) ($g === $pred[$i]);
        }
        foreach ($labels as $label) {
            $tp = $fp = $fn = 0;
            foreach ($gold as $i => $g) {
                if ($pred[$i] === $label && $g === $label) {
                    $tp++;
                } elseif ($pred[$i] === $label) {
                    $fp++;
                } elseif ($g === $label) {
                    $fn++;
                }
            }
            $prec = ($tp + $fp) ? $tp / ($tp + $fp) : 0.0;
            $rec = ($tp + $fn) ? $tp / ($tp + $fn) : 0.0;
            $p += $prec;
            $r += $rec;
            $f += ($prec + $rec) ? 2 * $prec * $rec / ($prec + $rec) : 0.0;
        }
        $n = count($labels);
        $inScope = array_keys(array_filter($gold, fn ($g) => $g !== 'unknown'));
        $oos = array_keys(array_filter($gold, fn ($g) => $g === 'unknown'));

        return [
            'accuracy' => round($correct / count($gold), 4),
            'macro_precision' => round($p / $n, 4),
            'macro_recall' => round($r / $n, 4),
            'macro_f1' => round($f / $n, 4),
            'fallback_in_scope' => count($inScope) ? round(count(array_filter($inScope, fn ($i) => $pred[$i] === 'unknown')) / count($inScope), 4) : null,
            'false_accept_oos' => count($oos) ? round(count(array_filter($oos, fn ($i) => $pred[$i] !== 'unknown')) / count($oos), 4) : null,
        ];
    }

    protected function writeConfusion(string $path, array $rows, array $pred): void
    {
        $gold = array_column($rows, 'intent');
        $labels = array_values(array_unique(array_merge($gold, $pred)));
        sort($labels);
        $matrix = array_fill_keys($labels, array_fill_keys($labels, 0));
        foreach ($gold as $i => $g) {
            $matrix[$g][$pred[$i]]++;
        }
        $out = [];
        foreach ($labels as $g) {
            $out[] = array_merge([$g], array_values($matrix[$g]));
        }
        $this->writeCsv($path, array_merge(['gold \\ predicted'], $labels), $out);
    }

    /** Knowledge-base CSV: intent,pattern,keywords (JSON array or "|"-separated),response,priority. */
    protected function readKb(string $file): ?array
    {
        $path = is_file($file) ? $file : base_path($file);
        if (!is_file($path)) {
            $this->error("Knowledge base file not found: {$file}");

            return null;
        }
        $h = fopen($path, 'r');
        $header = array_map(fn ($x) => strtolower(trim($x, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($h));
        $rows = [];
        while (($line = fgetcsv($h)) !== false) {
            if (count($line) < count($header)) {
                continue;
            }
            $r = array_combine($header, $line);
            $keywords = json_decode($r['keywords'] ?? '', true);
            if (!is_array($keywords)) {
                $keywords = array_values(array_filter(array_map('trim', explode('|', $r['keywords'] ?? ''))));
            }
            $rows[] = [
                'intent' => trim($r['intent']),
                'pattern' => trim($r['pattern']),
                'keywords' => $keywords,
                'response' => $r['response'] ?? '',
                'priority' => (int) ($r['priority'] ?? 10),
                'is_active' => true,
            ];
        }
        fclose($h);

        return $rows;
    }

    protected function readCsv(string $file): ?array
    {
        $path = is_file($file) ? $file : base_path($file);
        if (!is_file($path)) {
            $this->error("File not found: {$file}");

            return null;
        }
        $handle = fopen($path, 'r');
        $header = array_map(fn ($h) => strtolower(trim($h, " \t\n\r\0\x0B\xEF\xBB\xBF")), fgetcsv($handle));
        $ti = array_search('text', $header, true);
        $ii = array_search('intent', $header, true);
        if ($ti === false || $ii === false) {
            $this->error('CSV needs the columns: text,intent');

            return null;
        }
        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if (count($line) > max($ti, $ii) && trim($line[$ti]) !== '') {
                $rows[] = ['text' => trim($line[$ti]), 'intent' => trim($line[$ii])];
            }
        }
        fclose($handle);

        return $rows;
    }

    protected function writeCsv(string $path, array $header, array $rows): void
    {
        $h = fopen($path, 'w');
        fputcsv($h, $header);
        foreach ($rows as $row) {
            fputcsv($h, $row);
        }
        fclose($h);
    }

    protected function percentile(array $sorted, float $p): float
    {
        if (!$sorted) {
            return 0.0;
        }
        $idx = (int) ceil($p / 100 * count($sorted)) - 1;

        return $sorted[max(0, min($idx, count($sorted) - 1))];
    }

    protected function slug(string $s): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $s));
    }
}
