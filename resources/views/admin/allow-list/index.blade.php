<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap justify-between items-center gap-3">
            <div>
                <h2 class="font-semibold text-xl text-white leading-tight">
                    {{ __('WhatsApp Allow List') }}
                </h2>
                <p class="text-xs text-whatsapp-100 mt-0.5">
                    Kontrol nomor WhatsApp yang diizinkan menerima balasan otomatis bot melalui n8n &amp; WAHA
                </p>
            </div>
            <button type="button"
                    onclick="window.dispatchEvent(new CustomEvent('open-add-allow-modal'))"
                    class="bg-white hover:bg-whatsapp-50 text-whatsapp-700 font-bold py-2 px-4 rounded-lg shadow transition">
                + Tambah Nomor
            </button>
        </div>
    </x-slot>

    <div class="py-10" x-data="{
        showAddModal: {{ $errors->any() ? 'true' : 'false' }},
        confirmDeleteUrl: '',
        confirmDeletePhone: '',
        showDeleteModal: false,
        openDelete(url, phone) {
            this.confirmDeleteUrl = url;
            this.confirmDeletePhone = phone;
            this.showDeleteModal = true;
        }
    }" @open-add-allow-modal.window="showAddModal = true">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if(session('success'))
                <div class="bg-green-50 border-l-4 border-green-500 text-green-800 px-4 py-3 rounded shadow-sm" role="alert">
                    <span class="block sm:inline font-medium">✓ {{ session('success') }}</span>
                </div>
            @endif

            @if($errors->any())
                <div class="bg-red-50 border-l-4 border-red-500 text-red-800 px-4 py-3 rounded shadow-sm" role="alert">
                    @foreach($errors->all() as $error)
                        <div class="text-sm font-medium">✗ {{ $error }}</div>
                    @endforeach
                </div>
            @endif

            <!-- Summary Cards -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <a href="{{ route('admin.allow-list.index') }}"
                   class="bg-white rounded-xl shadow p-5 border-l-4 border-gray-500 hover:shadow-md transition">
                    <div class="text-xs font-semibold text-gray-500 uppercase">Total Nomor</div>
                    <div class="text-2xl font-bold text-gray-900 mt-1">{{ $counts['total'] }}</div>
                </a>
                <a href="{{ route('admin.allow-list.index', ['status' => 'pending']) }}"
                   class="bg-white rounded-xl shadow p-5 border-l-4 border-amber-500 hover:shadow-md transition">
                    <div class="text-xs font-semibold text-amber-600 uppercase">Pending Approval</div>
                    <div class="text-2xl font-bold text-amber-700 mt-1">{{ $counts['pending'] }}</div>
                </a>
                <a href="{{ route('admin.allow-list.index', ['status' => 'allow']) }}"
                   class="bg-white rounded-xl shadow p-5 border-l-4 border-green-500 hover:shadow-md transition">
                    <div class="text-xs font-semibold text-green-600 uppercase">Allowed (Aktif)</div>
                    <div class="text-2xl font-bold text-green-700 mt-1">{{ $counts['allow'] }}</div>
                </a>
                <a href="{{ route('admin.allow-list.index', ['status' => 'blocked']) }}"
                   class="bg-white rounded-xl shadow p-5 border-l-4 border-red-500 hover:shadow-md transition">
                    <div class="text-xs font-semibold text-red-600 uppercase">Blocked</div>
                    <div class="text-2xl font-bold text-red-700 mt-1">{{ $counts['blocked'] }}</div>
                </a>
            </div>

            <!-- Filter Bar -->
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-xl">
                <div class="p-5">
                    <form method="GET" action="{{ route('admin.allow-list.index') }}" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                        <div class="md:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Cari Nomor / Nama / Catatan</label>
                            <input type="text"
                                   name="search"
                                   value="{{ request('search') }}"
                                   placeholder="Contoh: 62812... atau 0812..."
                                   class="w-full rounded-lg border-gray-300 shadow-sm focus:border-whatsapp-500 focus:ring-whatsapp-500 text-sm">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Filter Status</label>
                            <select name="status" class="w-full rounded-lg border-gray-300 shadow-sm focus:border-whatsapp-500 focus:ring-whatsapp-500 text-sm">
                                <option value="">Semua Status</option>
                                <option value="pending" {{ request('status') === 'pending' ? 'selected' : '' }}>Pending</option>
                                <option value="allow" {{ request('status') === 'allow' ? 'selected' : '' }}>Allow</option>
                                <option value="blocked" {{ request('status') === 'blocked' ? 'selected' : '' }}>Blocked</option>
                            </select>
                        </div>
                        <div class="flex gap-2">
                            <button type="submit" class="flex-1 bg-whatsapp-600 hover:bg-whatsapp-700 text-white font-semibold py-2 px-4 rounded-lg text-sm transition">
                                Filter
                            </button>
                            @if(request()->hasAny(['search', 'status']))
                                <a href="{{ route('admin.allow-list.index') }}" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-semibold py-2 px-3 rounded-lg text-sm transition">
                                    Reset
                                </a>
                            @endif
                        </div>
                    </form>
                </div>
            </div>

            <!-- Allow List Table -->
            <div class="bg-white overflow-hidden shadow-lg sm:rounded-xl">
                <div class="p-6">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Nomor WA</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Nama / Pushname</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Status</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Pesan Terakhir</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Hit</th>
                                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase tracking-wider">Aktivitas</th>
                                    <th class="px-4 py-3 text-right text-xs font-semibold text-gray-600 uppercase tracking-wider">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                @forelse($entries as $entry)
                                    <tr class="hover:bg-gray-50 transition">
                                        <td class="px-4 py-4 whitespace-nowrap">
                                            <div class="text-sm font-mono font-bold text-gray-900">{{ $entry->phone_number }}</div>
                                            @if($entry->wa_lid)
                                                <div class="text-xs text-gray-400 font-mono">LID: {{ $entry->wa_lid }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap">
                                            <div class="text-sm font-medium text-gray-900">{{ $entry->push_name ?? '-' }}</div>
                                            @if($entry->notes)
                                                <div class="text-xs text-gray-500">{{ $entry->notes }}</div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap">
                                            @if($entry->status === 'allow')
                                                <span class="px-2.5 py-1 inline-flex text-xs font-bold rounded-full bg-green-100 text-green-800 border border-green-300">
                                                    ✓ Allow
                                                </span>
                                            @elseif($entry->status === 'pending')
                                                <span class="px-2.5 py-1 inline-flex text-xs font-bold rounded-full bg-amber-100 text-amber-800 border border-amber-300">
                                                    ⏳ Pending
                                                </span>
                                            @else
                                                <span class="px-2.5 py-1 inline-flex text-xs font-bold rounded-full bg-red-100 text-red-800 border border-red-300">
                                                    ✕ Blocked
                                                </span>
                                            @endif
                                            @if($entry->approved_at && $entry->status === 'allow')
                                                <div class="text-[11px] text-gray-400 mt-1">
                                                    oleh {{ $entry->approver?->name ?? 'Admin' }}
                                                </div>
                                            @endif
                                        </td>
                                        <td class="px-4 py-4 max-w-xs">
                                            <div class="text-sm text-gray-700 truncate" title="{{ $entry->last_message_preview }}">
                                                {{ $entry->last_message_preview ?? '-' }}
                                            </div>
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap text-sm text-gray-600 font-mono">
                                            {{ $entry->message_count }}
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap text-xs text-gray-500">
                                            {{ $entry->last_message_at ? $entry->last_message_at->diffForHumans() : $entry->created_at->diffForHumans() }}
                                        </td>
                                        <td class="px-4 py-4 whitespace-nowrap text-right text-xs font-medium space-x-1">
                                            @if($entry->status !== 'allow')
                                                <form method="POST" action="{{ route('admin.allow-list.approve', $entry) }}" class="inline">
                                                    @csrf
                                                    <button type="submit" class="bg-whatsapp-600 hover:bg-whatsapp-700 text-white px-2.5 py-1.5 rounded font-semibold transition">
                                                        Allow
                                                    </button>
                                                </form>
                                            @endif
                                            @if($entry->status !== 'blocked')
                                                <form method="POST" action="{{ route('admin.allow-list.block', $entry) }}" class="inline">
                                                    @csrf
                                                    <button type="submit" class="bg-red-600 hover:bg-red-700 text-white px-2.5 py-1.5 rounded font-semibold transition">
                                                        Block
                                                    </button>
                                                </form>
                                            @endif
                                            @if($entry->status !== 'pending')
                                                <form method="POST" action="{{ route('admin.allow-list.pending', $entry) }}" class="inline">
                                                    @csrf
                                                    <button type="submit" class="bg-amber-500 hover:bg-amber-600 text-white px-2.5 py-1.5 rounded font-semibold transition">
                                                        Pending
                                                    </button>
                                                </form>
                                            @endif
                                            <button type="button"
                                                    @click="openDelete('{{ route('admin.allow-list.destroy', $entry) }}', '{{ $entry->phone_number }}')"
                                                    class="bg-gray-200 hover:bg-gray-300 text-gray-700 px-2.5 py-1.5 rounded font-semibold transition">
                                                Hapus
                                            </button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="px-6 py-10 text-center text-sm text-gray-500">
                                            Belum ada nomor di Allow List. Saat seseorang mengirim pesan ke WhatsApp WAHA, nomornya akan otomatis masuk dengan status <strong>Pending</strong>.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4">
                        {{ $entries->links() }}
                    </div>
                </div>
            </div>
        </div>

        <!-- Add Number Modal -->
        <div x-show="showAddModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div @click.outside="showAddModal = false" class="bg-white rounded-xl shadow-xl max-w-md w-full overflow-hidden">
                <div class="bg-whatsapp-600 px-6 py-4 flex justify-between items-center">
                    <h3 class="text-lg font-bold text-white">Tambah Nomor ke Allow List</h3>
                    <button type="button" @click="showAddModal = false" class="text-white hover:text-whatsapp-100 text-xl font-bold">&times;</button>
                </div>
                <form method="POST" action="{{ route('admin.allow-list.store') }}" class="p-6 space-y-4">
                    @csrf
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Nomor WhatsApp <span class="text-red-500">*</span></label>
                        <input type="text" name="phone_number" value="{{ old('phone_number') }}" required placeholder="081234567890 atau 6281234567890"
                               class="w-full rounded-lg border-gray-300 shadow-sm focus:border-whatsapp-500 focus:ring-whatsapp-500 text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Nama / Label</label>
                        <input type="text" name="push_name" value="{{ old('push_name') }}" placeholder="Contoh: Petugas Loket / Bos"
                               class="w-full rounded-lg border-gray-300 shadow-sm focus:border-whatsapp-500 focus:ring-whatsapp-500 text-sm">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Status Awal</label>
                        <select name="status" class="w-full rounded-lg border-gray-300 shadow-sm focus:border-whatsapp-500 focus:ring-whatsapp-500 text-sm">
                            <option value="allow" {{ old('status', 'allow') === 'allow' ? 'selected' : '' }}>Allow (Langsung Diizinkan)</option>
                            <option value="pending" {{ old('status') === 'pending' ? 'selected' : '' }}>Pending</option>
                            <option value="blocked" {{ old('status') === 'blocked' ? 'selected' : '' }}>Blocked</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Catatan</label>
                        <input type="text" name="notes" value="{{ old('notes') }}" placeholder="Opsional"
                               class="w-full rounded-lg border-gray-300 shadow-sm focus:border-whatsapp-500 focus:ring-whatsapp-500 text-sm">
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="showAddModal = false" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-semibold">
                            Batal
                        </button>
                        <button type="submit" class="px-4 py-2 bg-whatsapp-600 hover:bg-whatsapp-700 text-white rounded-lg text-sm font-semibold">
                            Simpan
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Delete Confirmation Modal (Custom, no window.confirm) -->
        <div x-show="showDeleteModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div @click.outside="showDeleteModal = false" class="bg-white rounded-xl shadow-xl max-w-sm w-full p-6">
                <h3 class="text-lg font-bold text-gray-900 mb-2">Hapus Nomor?</h3>
                <p class="text-sm text-gray-600 mb-5">
                    Nomor <span class="font-mono font-bold text-gray-900" x-text="confirmDeletePhone"></span> akan dihapus dari Allow List. Jika nomor tersebut mengirim chat lagi, statusnya akan masuk kembali sebagai Pending.
                </p>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="showDeleteModal = false" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-semibold">
                        Batal
                    </button>
                    <form :action="confirmDeleteUrl" method="POST">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-sm font-semibold">
                            Ya, Hapus
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
