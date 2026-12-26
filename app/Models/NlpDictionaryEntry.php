<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class NlpDictionaryEntry extends Model
{
    public const CACHE_KEY = 'nlp_dictionary_active';

    /** Entry types and their labels in the admin panel. */
    public const TYPES = [
        'normalisasi' => 'Kata tidak baku / sinonim',
        'frasa' => 'Frasa',
        'pengisi' => 'Kata pengisi (diabaikan)',
        'sapaan' => 'Sapaan',
        'terima_kasih' => 'Ucapan terima kasih',
        'penutup' => 'Penutup percakapan',
    ];

    /** Types that need a standard form (replacement). */
    public const NEEDS_REPLACEMENT = ['normalisasi', 'frasa'];

    protected $fillable = ['type', 'term', 'replacement', 'note', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        // The engine reads the dictionary from cache; any change takes effect on the next message.
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    public function setTermAttribute($value): void
    {
        $this->attributes['term'] = self::clean($value);
    }

    public function setReplacementAttribute($value): void
    {
        $this->attributes['replacement'] = $value === null || trim((string) $value) === '' ? null : self::clean($value);
    }

    /** Same cleaning the engine applies to messages: lowercase, no punctuation, single spaces. */
    public static function clean(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
