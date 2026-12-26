<?php

use App\Models\CsTrainingData;

function writeCsv(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'kb').'.csv';
    $h = fopen($path, 'w');
    foreach ($rows as $r) {
        fputcsv($h, $r);
    }
    fclose($h);

    return $path;
}

test('imports the DUKCAPIL FAQ layout, one entry per question', function () {
    $file = writeCsv([
        ['intent_id', 'cakupan', 'kategori', 'pertanyaan', 'jawaban'],
        ['NAS-003', 'Nasional', 'KTP-el', 'Bagaimana cara mengurus KTP-el yang hilang?', 'Bawa KK dan surat kehilangan.'],
        ['NAS-003', 'Nasional', 'KTP-el', 'min ktpku ilang ngurusnya gimana?', 'Bawa KK dan surat kehilangan.'],
        ['FBK-001', 'Umum', 'Fallback', 'mau tanya dong', 'Silakan tulis pertanyaan Anda lebih lengkap.'],
    ]);

    $this->artisan('kb:import', ['file' => $file, '--skip' => 'FBK-001'])->assertSuccessful();

    expect(CsTrainingData::count())->toBe(2)
        ->and(CsTrainingData::first()->keywords)->toContain('ktp', 'el', 'hilang')
        ->and(CsTrainingData::where('intent', 'FBK-001')->exists())->toBeFalse();
});

test('dry run changes nothing and replace asks before deleting', function () {
    CsTrainingData::create(['intent' => 'lama', 'pattern' => 'pola lama', 'response' => 'r', 'keywords' => [], 'priority' => 50, 'is_active' => true]);
    $file = writeCsv([
        ['intent', 'pattern', 'keywords', 'response', 'priority'],
        ['jam_buka', 'jam buka kantor', 'jam|buka', 'Senin-Jumat', '60'],
    ]);

    $this->artisan('kb:import', ['file' => $file, '--dry-run' => true])->assertSuccessful();
    expect(CsTrainingData::count())->toBe(1);

    $this->artisan('kb:import', ['file' => $file, '--replace' => true])
        ->expectsConfirmation('Hapus seluruh 1 entri basis pengetahuan yang ada sebelum impor?', 'no')
        ->assertFailed();
    expect(CsTrainingData::count())->toBe(1);

    $this->artisan('kb:import', ['file' => $file, '--replace' => true, '--force' => true])->assertSuccessful();
    expect(CsTrainingData::pluck('intent')->all())->toBe(['jam_buka'])
        ->and(CsTrainingData::first()->keywords)->toBe(['jam', 'buka'])
        ->and(CsTrainingData::first()->priority)->toBe(60);
});
