<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConversationLog;
use App\Models\WhatsAppAllowList;
use App\Models\WhatsAppUser;
use App\Services\ChatBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WahaAllowListController extends Controller
{
    public function __construct(protected ChatBotService $chatBotService) {}

    /**
     * Check whether an incoming WAHA sender is allowed to receive bot replies.
     * Unknown senders are saved as "pending" for admin approval in the dashboard.
     */
    public function checkAllow(Request $request): JsonResponse
    {
        $expectedSecret = (string) config('services.n8n.webhook_secret', '');
        if ($expectedSecret === '') {
            Log::error('WAHA allow-list check rejected: N8N_WEBHOOK_SECRET not configured');

            return response()->json([
                'error' => 'Webhook secret is not configured',
            ], 503);
        }

        $providedSecret = $request->header('X-Api-Key')
            ?? $request->bearerToken()
            ?? '';

        if (!hash_equals($expectedSecret, (string) $providedSecret)) {
            return response()->json([
                'error' => 'Unauthorized',
            ], 401);
        }

        $validated = $request->validate([
            'phone_number' => 'nullable|string|max:64',
            'lid' => 'nullable|string|max:64',
            'push_name' => 'nullable|string|max:120',
            'message' => 'nullable|string|max:4000',
            'message_id' => 'nullable|string|max:120',
            'session' => 'nullable|string|max:120',
        ]);

        $rawPhone = (string) ($validated['phone_number'] ?? '');
        $lid = isset($validated['lid']) ? trim($validated['lid']) : null;
        $normalizedPhone = $rawPhone !== '' ? WhatsAppAllowList::normalizePhone($rawPhone) : '';

        if ($normalizedPhone === '' && ($lid === null || $lid === '')) {
            return response()->json([
                'error' => 'phone_number or lid is required',
            ], 422);
        }

        $entry = null;
        if ($normalizedPhone !== '') {
            $entry = WhatsAppAllowList::where('phone_number', $normalizedPhone)->first();
        }
        if (!$entry && $lid) {
            $entry = WhatsAppAllowList::where('wa_lid', $lid)->first();
        }

        // Atomic deduplication & anti-spam burst protection (guards concurrent webhook bursts)
        $incomingMessageId = $validated['message_id'] ?? null;
        if ($incomingMessageId && !Cache::add('waha:dedup:' . sha1($incomingMessageId), 1, 120)) {
            return response()->json([
                'allowed' => false,
                'status' => 'duplicate',
                'is_new' => false,
                'phone_number' => $entry?->phone_number ?? ($normalizedPhone !== '' ? $normalizedPhone : $lid),
                'reply' => null,
            ]);
        }

        $senderKey = $normalizedPhone !== '' ? $normalizedPhone : (string) $lid;
        if ($senderKey !== '' && !Cache::add('waha:cooldown:' . sha1($senderKey), 1, 3)) {
            return response()->json([
                'allowed' => false,
                'status' => 'rate_limited',
                'is_new' => false,
                'phone_number' => $entry?->phone_number ?? $senderKey,
                'reply' => null,
            ]);
        }

        $messageText = trim((string) ($validated['message'] ?? ''));
        $preview = $messageText !== '' ? Str::limit($messageText, 240) : null;
        $pushName = isset($validated['push_name']) && trim($validated['push_name']) !== ''
            ? Str::limit(trim($validated['push_name']), 120, '')
            : null;

        if (!$entry) {
            $entry = WhatsAppAllowList::create([
                'phone_number' => $normalizedPhone !== '' ? $normalizedPhone : $lid,
                'wa_lid' => $lid,
                'push_name' => $pushName,
                'status' => 'pending',
                'message_count' => 1,
                'last_message_preview' => $preview,
                'last_message_at' => now(),
            ]);

            return response()->json([
                'allowed' => false,
                'status' => 'pending',
                'is_new' => true,
                'phone_number' => $entry->phone_number,
                'reply' => null,
            ]);
        }

        $updates = [
            'message_count' => ($entry->message_count ?? 0) + 1,
            'last_message_at' => now(),
        ];

        if ($normalizedPhone !== '' && str_ends_with((string) $entry->phone_number, '@lid')) {
            $updates['phone_number'] = $normalizedPhone;
        }
        if ($lid && !$entry->wa_lid) {
            $updates['wa_lid'] = $lid;
        }
        if ($pushName !== null) {
            $updates['push_name'] = $pushName;
        }
        if ($preview !== null) {
            $updates['last_message_preview'] = $preview;
        }

        $entry->update($updates);
        $entry->refresh();

        if ($entry->status !== 'allow') {
            return response()->json([
                'allowed' => false,
                'status' => $entry->status,
                'is_new' => false,
                'phone_number' => $entry->phone_number,
                'reply' => null,
            ]);
        }

        // Allowed sender: log conversation and generate chatbot reply
        $whatsappUser = WhatsAppUser::firstOrCreate(
            ['phone_number' => $entry->phone_number],
            [
                'name' => $entry->push_name,
                'status' => 'active',
            ]
        );

        if ($entry->push_name && !$whatsappUser->name) {
            $whatsappUser->update(['name' => $entry->push_name]);
        }

        $incomingMessageId = $validated['message_id'] ?? uniqid('waha_in_');

        ConversationLog::create([
            'whatsapp_user_id' => $whatsappUser->id,
            'message_id' => $incomingMessageId,
            'direction' => 'incoming',
            'message_content' => $messageText !== '' ? $messageText : '[non-text message]',
            'message_type' => 'text',
            'status' => 'delivered',
            'metadata' => [
                'source' => 'n8n_waha',
                'session' => $validated['session'] ?? null,
                'lid' => $lid,
            ],
        ]);

        if ($messageText === '') {
            return response()->json([
                'allowed' => true,
                'status' => 'allow',
                'is_new' => false,
                'phone_number' => $entry->phone_number,
                'reply' => null,
            ]);
        }

        $replyData = $this->chatBotService->generateReplyForText($messageText);

        ConversationLog::create([
            'whatsapp_user_id' => $whatsappUser->id,
            'message_id' => uniqid('waha_out_'),
            'direction' => 'outgoing',
            'message_content' => $replyData['message'],
            'message_type' => 'text',
            'status' => 'sent',
            'intent' => $replyData['intent'] ?? null,
            'metadata' => [
                'source' => $replyData['source'] ?? 'nlp',
                'confidence' => $replyData['confidence'] ?? 0,
                'session' => $validated['session'] ?? null,
            ],
        ]);

        return response()->json([
            'allowed' => true,
            'status' => 'allow',
            'is_new' => false,
            'phone_number' => $entry->phone_number,
            'reply' => $replyData['message'],
            'intent' => $replyData['intent'] ?? null,
            'confidence' => $replyData['confidence'] ?? 0,
        ]);
    }
}
