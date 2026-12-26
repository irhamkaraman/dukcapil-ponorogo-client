<x-app-layout>
    <x-slot name="header">
        <div class="flex justify-between items-center">
            <h2 class="font-semibold text-xl text-white leading-tight">{{ __('Kamus Kata') }}</h2>
            <a href="{{ route('admin.nlp-dictionary.create') }}" class="bg-white hover:bg-whatsapp-50 text-whatsapp-700 font-bold py-2 px-4 rounded-lg shadow transition">
                + {{ __('Tambah Kata') }}
            </a>
        </div>
    </x-slot>

    <div class="py-12" x-data="{
        showDeleteModal: false,
        deleteUrl: '',
        deleteTerm: '',
        openDelete(url, term) {
            this.deleteUrl = url;
            this.deleteTerm = term;
            this.showDeleteModal = true;
        }
    }">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if(session('success'))
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded" role="alert">{{ session('success') }}</div>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg p-6 text-gray-900">
                <p class="text-sm text-gray-600 mb-4">
                    Kamus ini membantu chatbot memahami kata yang ditulis warga. Satu entri berlaku untuk semua intent,
                    jadi kata seperti <code>piye</code> cukup ditambahkan sekali. Perubahan berlaku pada pesan berikutnya.
                    Kamus dipakai oleh mesin NLP lanjutan (pengaturan <code>nlp_engine = enhanced</code>).
                </p>

                <form method="GET" action="{{ route('admin.nlp-dictionary.index') }}" class="flex flex-col sm:flex-row gap-2">
                    <input type="text" name="test" value="{{ request('test') }}" placeholder="Uji kalimat, misalnya: min ktp sy ilang ngurusnya piye?"
                        class="flex-1 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                    <button type="submit" class="bg-gray-700 hover:bg-gray-900 text-white font-semibold py-2 px-4 rounded">Uji</button>
                </form>

                @if($test)
                    <dl class="mt-4 grid grid-cols-1 sm:grid-cols-4 gap-2 text-sm">
                        <dt class="font-medium text-gray-700">Kalimat setelah diproses</dt>
                        <dd class="sm:col-span-3"><code class="bg-gray-100 px-2 py-1 rounded">{{ $test['processed'] }}</code></dd>
                        <dt class="font-medium text-gray-700">Pesan basa-basi</dt>
                        <dd class="sm:col-span-3">{{ $test['smalltalk'] ? ucfirst($test['smalltalk']) : 'Bukan' }}</dd>
                        <dt class="font-medium text-gray-700">Intent terdekat</dt>
                        <dd class="sm:col-span-3">
                            {{ $test['intent'] }} (skor {{ number_format($test['confidence'], 2) }})
                            @if($test['pattern']) <span class="text-gray-500">— pola: “{{ $test['pattern'] }}”</span> @endif
                        </dd>
                    </dl>
                @endif
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg p-6 text-gray-900">
                <form method="GET" action="{{ route('admin.nlp-dictionary.index') }}" class="flex flex-col sm:flex-row gap-2 mb-4">
                    <select name="type" class="rounded-md border-gray-300 shadow-sm">
                        <option value="">Semua jenis</option>
                        @foreach($types as $value => $label)
                            <option value="{{ $value }}" @selected(request('type') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <input type="text" name="q" value="{{ request('q') }}" placeholder="Cari kata" class="flex-1 rounded-md border-gray-300 shadow-sm">
                    <button type="submit" class="bg-gray-100 hover:bg-gray-200 text-gray-800 font-semibold py-2 px-4 rounded">Saring</button>
                </form>

                @if($entries->count() > 0)
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    @foreach(['Kata warga', 'Bentuk baku', 'Jenis', 'Catatan', 'Status', 'Aksi'] as $h)
                                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ $h }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="bg-white divide-y divide-gray-200">
                                @foreach($entries as $entry)
                                    <tr>
                                        <td class="px-4 py-3 text-sm"><code class="bg-gray-100 px-2 py-1 rounded">{{ $entry->term }}</code></td>
                                        <td class="px-4 py-3 text-sm">{{ $entry->replacement ?? '—' }}</td>
                                        <td class="px-4 py-3 text-sm text-gray-700">{{ $entry->type_label }}</td>
                                        <td class="px-4 py-3 text-sm text-gray-500">{{ $entry->note }}</td>
                                        <td class="px-4 py-3 text-sm">
                                            <form action="{{ route('admin.nlp-dictionary.toggle-active', $entry) }}" method="POST" class="inline">
                                                @csrf
                                                <button type="submit" class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full {{ $entry->is_active ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800' }}">
                                                    {{ $entry->is_active ? 'Aktif' : 'Nonaktif' }}
                                                </button>
                                            </form>
                                        </td>
                                        <td class="px-4 py-3 text-sm font-medium whitespace-nowrap">
                                            <a href="{{ route('admin.nlp-dictionary.edit', $entry) }}" class="text-indigo-600 hover:text-indigo-900 mr-3">Ubah</a>
                                            <button type="button"
                                                    @click="openDelete('{{ route('admin.nlp-dictionary.destroy', $entry) }}', '{{ $entry->term }}')"
                                                    class="text-red-600 hover:text-red-900">
                                                Hapus
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-4">{{ $entries->links() }}</div>
                @else
                    <p class="text-center text-gray-500 py-8">
                        Belum ada kata di kamus. Mesin tetap memakai kamus bawaan (gimana, bikin, piye, suwun, dan lainnya).
                    </p>
                @endif
            </div>
        </div>

        <!-- Delete Confirmation Modal (Custom, no window.confirm) -->
        <div x-show="showDeleteModal" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div @click.outside="showDeleteModal = false" class="bg-white rounded-xl shadow-xl max-w-sm w-full p-6">
                <h3 class="text-lg font-bold text-gray-900 mb-2">Hapus Entri Kamus?</h3>
                <p class="text-sm text-gray-600 mb-5">
                    Kata <code class="bg-gray-100 px-1.5 py-0.5 rounded font-semibold" x-text="deleteTerm"></code> akan dihapus dari Kamus Kata.
                </p>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="showDeleteModal = false" class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg text-sm font-semibold">
                        Batal
                    </button>
                    <form :action="deleteUrl" method="POST">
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
