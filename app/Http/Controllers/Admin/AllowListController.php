<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\WhatsAppAllowList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return back()->with('success', "Nomor {$allowList->phone_number} disetujui (Allow) dan sekarang dapat menerima balasan bot.");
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
