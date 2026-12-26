<?php

namespace App\Console\Commands;

use App\Models\CsTrainingData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Import a knowledge base from CSV into cs_training_data.
 *
 * Accepted layouts (detected from the header):
 *  - DUKCAPIL FAQ:  intent_id, cakupan, kategori, pertanyaan, jawaban
 *                   (one row per question; rows of one intent share the answer)
 *  - Knowledge base: intent, pattern, keywords, response, priority
 *                   (keywords as a JSON array or separated by "|")
 */
class ImportKnowledgeBase extends Command
{
    protected $signature = 'kb:import {file : CSV file}
        {--replace : Delete all existing knowledge-base entries first}
        {--force : Do not ask for confirmation with --replace}
        {--skip= : Comma-separated intent ids to leave out}
        {--priority=50 : Priority for rows without one}
        {--dry-run : Show what would be imported, change nothing}';

    protected $description = 'Import knowledge-base entries (patterns, keywords, answers) from a CSV file';

    /** Words left out of generated keywords. */
    protected const STOPWORDS = ['yang', 'dan', 'di', 'ke', 'dari', 'untuk', 'dengan', 'apa', 'apakah', 'bagaimana',
        'cara', 'saya', 'aku', 'kami', 'kita', 'ini', 'itu', 'ada', 'bisa', 'atau', 'juga', 'jika', 'kalau', 'mau',
        'ingin', 'tanya', 'min', 'kak', 'ya', 'dong', 'sih', 'nya', 'dalam', 'pada', 'oleh', 'akan', 'sudah', 'belum',
        'tidak', 'harus', 'perlu', 'berapa', 'kapan', 'dimana', 'mana', 'siapa', 'atas', 'saja', 'lagi', 'dukcapil',
        'ponorogo', 'kabupaten', 'dinas', 'layanan'];

    public function handle(): int
    {
        $path = $this->argument('file');
        if (!is_readable($path)) {
            $this->error("File tidak dapat dibaca: {$path}");

            return self::FAILURE;
        }

        $rows = $this->readCsv($path);
        if ($rows === null) {
            return self::FAILURE;
        }

        $skip = array_filter(array_map('trim', explode(',', (string) $this->option('skip'))));
        $entries = isset($rows[0]['intent_id']) ? $this->fromFaq($rows) : $this->fromKnowledgeBase($rows);
        $entries = array_values(array_filter($entries, fn ($e) => !in_array($e['intent'], $skip, true)));

        if ($entries === []) {
            $this->warn('Tidak ada entri untuk diimpor.');

            return self::FAILURE;
        }

        $intents = count(array_unique(array_column($entries, 'intent')));
        $this->info(count($entries)." entri dari {$intents} intent siap diimpor.");
        $this->table(['intent', 'pattern', 'keywords'], array_map(fn ($e) => [
            $e['intent'], mb_strimwidth($e['pattern'], 0, 60, '…'), implode(', ', $e['keywords']),
        ], array_slice($entries, 0, 5)));

        if ($this->option('dry-run')) {
            $this->comment('Dry run: tidak ada yang diubah.');

            return self::SUCCESS;
        }

        if ($this->option('replace') && !$this->option('force')
            && !$this->confirm('Hapus seluruh '.CsTrainingData::count().' entri basis pengetahuan yang ada sebelum impor?')) {
            $this->comment('Dibatalkan.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($entries) {
            if ($this->option('replace')) {
                CsTrainingData::query()->delete();
            }
            foreach ($entries as $e) {
                CsTrainingData::updateOrCreate(
                    ['intent' => $e['intent'], 'pattern' => $e['pattern']],
                    ['response' => $e['response'], 'keywords' => $e['keywords'], 'priority' => $e['priority'], 'is_active' => true]
                );
            }
        });

        foreach (['cs_training_data_active', 'nlp_training_data'] as $key) {
            Cache::forget($key);
        }

        $this->info('Impor selesai. Total entri sekarang: '.CsTrainingData::count().'.');
        if (\App\Models\NlpConfig::getValue('nlp_engine', 'original') !== 'enhanced' && CsTrainingData::count() > 50) {
            $this->warn('Mesin aktif masih mesin awal, yang hanya memeriksa 50 entri pertama. Aktifkan mesin lanjutan: NlpConfig nlp_engine = enhanced.');
        }

        return self::SUCCESS;
    }

    /** @return array<int, array<string, string>>|null */
    protected function readCsv(string $path): ?array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        if (!$header) {
            $this->error('CSV kosong.');

            return null;
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), $header);

        $isFaq = !array_diff(['intent_id', 'pertanyaan', 'jawaban'], $header);
        $isKb = !array_diff(['intent', 'pattern', 'response'], $header);
        if (!$isFaq && !$isKb) {
            $this->error('Kolom tidak dikenali. Gunakan intent_id,kategori,pertanyaan,jawaban atau intent,pattern,keywords,response,priority.');

            return null;
        }

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if (count(array_filter($line, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
        }
        fclose($handle);

        return $rows;
    }

    /** DUKCAPIL FAQ layout: the first question of each intent is its canonical question. */
    protected function fromFaq(array $rows): array
    {
        $entries = [];
        $canonical = [];
        foreach ($rows as $r) {
            $intent = trim($r['intent_id']);
            $question = trim($r['pertanyaan']);
            if ($intent === '' || $question === '') {
                continue;
            }
            $canonical[$intent] ??= ['question' => $question, 'kategori' => trim($r['kategori'] ?? ''), 'answer' => trim($r['jawaban'])];
            $c = $canonical[$intent];
            $entries[] = [
                'intent' => $intent,
                'pattern' => $question,
                'keywords' => $this->keywords($c['kategori'].' '.$c['question']),
                'response' => trim($r['jawaban']) !== '' ? trim($r['jawaban']) : $c['answer'],
                'priority' => (int) $this->option('priority'),
            ];
        }

        return $entries;
    }

    protected function fromKnowledgeBase(array $rows): array
    {
        $entries = [];
        foreach ($rows as $r) {
            if (trim($r['intent']) === '' || trim($r['pattern']) === '') {
                continue;
            }
            $raw = trim($r['keywords'] ?? '');
            $keywords = str_starts_with($raw, '[') ? (json_decode($raw, true) ?: []) : array_filter(array_map('trim', explode('|', $raw)));
            $entries[] = [
                'intent' => trim($r['intent']),
                'pattern' => trim($r['pattern']),
                'keywords' => array_values($keywords),
                'response' => trim($r['response']),
                'priority' => is_numeric($r['priority'] ?? null) ? (int) $r['priority'] : (int) $this->option('priority'),
            ];
        }

        return $entries;
    }

    /** Distinct content words of the category and canonical question, punctuation removed. */
    protected function keywords(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);
        $words = array_filter(explode(' ', $text), fn ($w) => mb_strlen($w) > 1 && !in_array($w, self::STOPWORDS, true));

        return array_values(array_unique($words));
    }
}
