<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppAllowList extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_allow_lists';

    protected $fillable = [
        'phone_number',
        'wa_lid',
        'push_name',
        'status',
        'message_count',
        'last_message_preview',
        'last_message_at',
        'approved_by',
        'approved_at',
        'notes',
    ];

    protected $casts = [
        'message_count' => 'integer',
        'last_message_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Normalize any phone number or WhatsApp JID into 628xxx digit format.
     */
    public static function normalizePhone(string $raw): string
    {
        $stripped = preg_replace('/@.*$/', '', trim($raw));
        $digits = preg_replace('/[^0-9]/', '', $stripped ?? '');

        if ($digits === '' || $digits === null) {
            return '';
        }

        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62' . $digits;
        }

        return $digits;
    }

    public function scopeAllowed($query)
    {
        return $query->where('status', 'allow');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeBlocked($query)
    {
        return $query->where('status', 'blocked');
    }
}
