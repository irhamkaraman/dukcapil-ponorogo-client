<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ConversationLog;
use App\Models\WhatsAppAllowList;
use App\Models\WhatsAppUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class AllowListController extends Controller
{
    public function index(Request $request): View
    {
        $query = WhatsAppAllowList::with('approver');

        if ($request->filled('status') && in_array($request->status, ['pending', 'allow', 'blocked'], true)) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $normalizedSearch = WhatsAppAllowList::normalizePhone($search);

            $query->where(function ($q) use ($search, $normalizedSearch) {
                $q->where('phone_number', 'like', "%{$search}%")
                    ->orWhere('push_name', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");

                if ($normalizedSearch !== '') {
                    $q->orWhere('phone_number', 'like', "%{$normalizedSearch}%");
                }
            });
        }

        $entries = $query
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'allow' THEN 1 ELSE 2 END")
            ->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->paginate(20)
            ->withQueryString();

        $counts = [
            'total' => WhatsAppAllowList::count(),
            'pending' => WhatsAppAllowList::pending()->count(),
            'allow' => WhatsAppAllowList::allowed()->count(),
            'blocked' => WhatsAppAllowList::blocked()->count(),
        ];

        return view('admin.allow-list.index', compact('entries', 'counts'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'phone_number' => 'required|string|min:8|max:32',
            'push_name' => 'nullable|string|max:120',
            'status' => 'required|in:allow,pending,blocked',
            'notes' => 'nullable|string|max:255',
        ]);

        $normalizedPhone = WhatsAppAllowList::normalizePhone($validated['phone_number']);
        if (strlen($normalizedPhone) < 8) {
            return back()
                ->withErrors(['phone_number' => 'Format nomor WhatsApp tidak valid. Gunakan awalan 08 atau 628.'])
                ->withInput();
        }

        $existing = WhatsAppAllowList::where('phone_number', $normalizedPhone)->first();
        if ($existing) {
            return back()
                ->withErrors(['phone_number' => "Nomor {$normalizedPhone} sudah terdaftar di Allow List."])
                ->withInput();
        }

        $entry = WhatsAppAllowList::create([
            'phone_number' => $normalizedPhone,
            'push_name' => $validated['push_name'] ?? null,
            'status' => $validated['status'],
            'notes' => $validated['notes'] ?? null,
            'approved_by' => $validated['status'] === 'allow' ? auth()->id() : null,
            'approved_at' => $validated['status'] === 'allow' ? now() : null,
        ]);

        AuditLog::log('allow_list.created', $entry, [], $entry->toArray());

        return redirect()->route('admin.allow-list.index')
            ->with('success', "Nomor {$normalizedPhone} berhasil ditambahkan dengan status {$validated['status']}.");
    }

    public function approve(WhatsAppAllowList $allowList): RedirectResponse
    {
        $oldStatus = $allowList->status;

        $allowList->update([
            'status' => 'allow',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        AuditLog::log('allow_list.approved', $allowList, ['status' => $oldStatus], ['status' => 'allow']);

        $notifyResult = $this->sendApprovalNotification($allowList);

        if ($notifyResult['success']) {
            return back()->with('success', "Nomor {$allowList->phone_number} disetujui (Allow) dan notifikasi WhatsApp telah dikirim.");
        }

        return back()->with('success', "Nomor {$allowList->phone_number} disetujui (Allow), namun notifikasi WhatsApp gagal dikirim: {$notifyResult['error']}");
    }

    /**
     * Send WhatsApp approval notification via n8n private sender webhook.
     */
    protected function sendApprovalNotification(WhatsAppAllowList $allowList): array
    {
        $webhookUrl = (string) config('services.n8n.whatsapp_sender_url', '');
        if ($webhookUrl === '') {
            return [
                'success' => false,
                'error' => 'URL webhook belum dikonfigurasi.',
            ];
        }

        $greeting = $allowList->push_name
            ? "Halo, *{$allowList->push_name}*! 👋"
            : "Halo! 👋";

        $message = "{$greeting}\n\n"
            . "Anda telah *diizinkan* untuk mengobrol dengan *Chatbot Resmi DUKCAPIL Kabupaten Ponorogo*.\n\n"
            . "Silakan kirimkan pertanyaan Anda atau ketik *menu* / *halo* untuk mulai menggunakan layanan informasi administrasi kependudukan kami.\n\n"
            . "_Pesan ini dikirim secara otomatis oleh sistem DUKCAPIL Ponorogo._";

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->post($webhookUrl, [
                    'to' => $allowList->phone_number,
                    'message' => $message,
                ]);

            if ($response->successful()) {
                $whatsappUser = WhatsAppUser::firstOrCreate(
                    ['phone_number' => $allowList->phone_number],
                    [
                        'name' => $allowList->push_name,
                        'status' => 'active',
                    ]
                );

                ConversationLog::create([
                    'whatsapp_user_id' => $whatsappUser->id,
                    'message_id' => uniqid('waha_allow_'),
                    'direction' => 'outgoing',
                    'message_content' => $message,
                    'message_type' => 'text',
                    'status' => 'sent',
                    'intent' => 'allow_list_approved',
                    'metadata' => [
                        'source' => 'n8n_whatsapp_sender_private',
                        'response' => $response->json(),
                    ],
                ]);

                return ['success' => true];
            }

            $errorMessage = 'HTTP ' . $response->status();
            Log::warning('Failed to send allow-list approval notification via n8n', [
                'phone_number' => $allowList->phone_number,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [
                'success' => false,
                'error' => $errorMessage,
            ];
        } catch (\Throwable $e) {
            Log::warning('Exception sending allow-list approval notification via n8n', [
                'phone_number' => $allowList->phone_number,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function block(WhatsAppAllowList $allowList): RedirectResponse
    {
        $oldStatus = $allowList->status;

        $allowList->update([
            'status' => 'blocked',
        ]);

        AuditLog::log('allow_list.blocked', $allowList, ['status' => $oldStatus], ['status' => 'blocked']);

        return back()->with('success', "Nomor {$allowList->phone_number} diblokir.");
    }

    public function setPending(WhatsAppAllowList $allowList): RedirectResponse
    {
        $oldStatus = $allowList->status;

        $allowList->update([
            'status' => 'pending',
            'approved_by' => null,
            'approved_at' => null,
        ]);

        AuditLog::log('allow_list.pending', $allowList, ['status' => $oldStatus], ['status' => 'pending']);

        return back()->with('success', "Nomor {$allowList->phone_number} dikembalikan ke status Pending.");
    }

    public function destroy(WhatsAppAllowList $allowList): RedirectResponse
    {
        $phone = $allowList->phone_number;
        AuditLog::log('allow_list.deleted', $allowList, $allowList->toArray(), []);
        $allowList->delete();

        return back()->with('success', "Nomor {$phone} dihapus dari Allow List.");
    }
}
