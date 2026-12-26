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

        $enhancedThreshold = (float) ($this->option('threshold') ?? 0.5);
        $baselineThreshold = (float) NlpConfig::getValue('nlp_confidence_threshold', config('nlp.confidence_threshold', 0.3));

        $summary = [];
        $sweeps = [];
        $predictionsOut = [];

        foreach (array_map('trim', explode(',', $this->option('variants'))) as $variant) {
            if ($variant === 'baseline') {
                $raw = $this->runBaseline($chatBot, $rows);
                $threshold = $baselineThreshold;
            } elseif (isset(self::VARIANTS[$variant])) {
                [$n, $s, $f] = self::VARIANTS[$variant];
                $matcher = new EnhancedIntentMatcher(['normalize' => $n, 'stem' => $s, 'scoring' => $f]);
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
