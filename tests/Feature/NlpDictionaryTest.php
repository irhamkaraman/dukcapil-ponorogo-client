<?php

use App\Models\CsTrainingData;
use App\Models\NlpDictionaryEntry;
use App\Models\User;
use App\Services\Nlp\EnhancedIntentMatcher;

function dictionaryAdmin(): User
{
    return User::factory()->create(['role' => 'admin', 'is_active' => true]);
}

test('admin can open the Kamus Kata page', function () {
    $this->actingAs(dictionaryAdmin())->get(route('admin.nlp-dictionary.index'))
        ->assertOk()->assertSee('Kamus Kata');
});

test('admin can add a word and it is stored cleaned', function () {
    $this->actingAs(dictionaryAdmin())->post(route('admin.nlp-dictionary.store'), [
        'type' => 'normalisasi', 'term' => '  Pundi? ', 'replacement' => 'Dimana', 'is_active' => '1',
    ])->assertRedirect(route('admin.nlp-dictionary.index'));

    expect(NlpDictionaryEntry::first())->term->toBe('pundi')->replacement->toBe('dimana')->is_active->toBeTrue();
});

test('normalisasi needs a standard form and duplicates are refused', function () {
    $admin = dictionaryAdmin();
    $this->actingAs($admin)->post(route('admin.nlp-dictionary.store'), ['type' => 'normalisasi', 'term' => 'pundi'])
        ->assertSessionHasErrors('replacement');

    NlpDictionaryEntry::create(['type' => 'pengisi', 'term' => 'lur', 'is_active' => true]);
    $this->actingAs($admin)->post(route('admin.nlp-dictionary.store'), ['type' => 'pengisi', 'term' => 'Lur'])
        ->assertSessionHasErrors('term');
});

test('viewer cannot manage the dictionary', function () {
    $viewer = User::factory()->create(['role' => 'viewer', 'is_active' => true]);
    $this->actingAs($viewer)->post(route('admin.nlp-dictionary.store'), ['type' => 'pengisi', 'term' => 'lur'])
        ->assertForbidden();
});

test('a dictionary word lets the engine match a message it could not match before', function () {
    $kb = collect([
        new CsTrainingData(['intent' => 'jam_buka', 'pattern' => 'jam buka kantor', 'keywords' => ['jam', 'buka'], 'response' => 'x', 'priority' => 50]),
        new CsTrainingData(['intent' => 'syarat_kk', 'pattern' => 'syarat membuat kk baru', 'keywords' => ['kk'], 'response' => 'y', 'priority' => 50]),
    ]);

    $before = (new EnhancedIntentMatcher(['matcher' => 'bm25', 'rules' => true], $kb))->detect('bukak e jam pinten');
    NlpDictionaryEntry::create(['type' => 'normalisasi', 'term' => 'bukak', 'replacement' => 'buka', 'is_active' => true]);
    $after = (new EnhancedIntentMatcher(['matcher' => 'bm25', 'rules' => true], $kb))->detect('bukak e jam pinten');

    expect($after['intent'])->toBe('jam_buka')
        ->and($after['confidence'])->toBeGreaterThan($before['intent'] === 'jam_buka' ? $before['confidence'] : 0.0);
});

test('a small-talk word from the dictionary is recognised', function () {
    $m = new EnhancedIntentMatcher(['matcher' => 'bm25', 'rules' => true], collect());
    expect($m->smallTalkClass('maturswun min'))->toBeNull();

    NlpDictionaryEntry::create(['type' => 'terima_kasih', 'term' => 'maturswun', 'is_active' => true]);
    $m = new EnhancedIntentMatcher(['matcher' => 'bm25', 'rules' => true], collect());
    expect($m->smallTalkClass('maturswun min'))->toBe('thanks');
});

test('inactive entries and evaluation runs ignore the dictionary', function () {
    NlpDictionaryEntry::create(['type' => 'normalisasi', 'term' => 'bukak', 'replacement' => 'buka', 'is_active' => false]);
    $m = new EnhancedIntentMatcher(['matcher' => 'bm25'], collect());
    expect($m->transform('bukak'))->toBe('bukak');

    NlpDictionaryEntry::query()->update(['is_active' => true]);
    \Illuminate\Support\Facades\Cache::forget(NlpDictionaryEntry::CACHE_KEY);
    expect((new EnhancedIntentMatcher(['matcher' => 'bm25', 'dictionary' => false], collect()))->transform('bukak'))->toBe('bukak')
        ->and((new EnhancedIntentMatcher(['matcher' => 'bm25'], collect()))->transform('bukak'))->toBe('buka');
});
