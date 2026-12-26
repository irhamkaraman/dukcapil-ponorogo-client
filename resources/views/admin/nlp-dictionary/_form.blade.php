@csrf
<div class="mb-4">
    <label for="type" class="block text-sm font-medium text-gray-700">Jenis *</label>
    <select name="type" id="type" required
        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
        @foreach($types as $value => $label)
            <option value="{{ $value }}" @selected(old('type', $entry->type) === $value)>{{ $label }}</option>
        @endforeach
    </select>
    @error('type') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
    <ul class="mt-2 text-sm text-gray-500 list-disc list-inside space-y-0.5">
        <li><b>Kata tidak baku / sinonim</b>: kata yang ditulis warga diganti bentuk baku, misalnya <code>piye</code> → <code>bagaimana</code>, <code>keliru</code> → <code>salah</code>.</li>
        <li><b>Frasa</b>: beberapa kata diganti satu istilah, misalnya <code>kartu identitas anak</code> → <code>kia</code>.</li>
        <li><b>Kata pengisi</b>: kata yang diabaikan saat mencocokkan, misalnya <code>lur</code>, <code>ndan</code>.</li>
        <li><b>Sapaan, terima kasih, penutup</b>: kata untuk mengenali pesan basa-basi pendek, misalnya <code>sugeng</code>, <code>suwun</code>, <code>pamit</code>.</li>
    </ul>
</div>

<div class="mb-4">
    <label for="term" class="block text-sm font-medium text-gray-700">Kata atau frasa yang ditulis warga *</label>
    <input type="text" name="term" id="term" value="{{ old('term', $entry->term) }}" required maxlength="100"
        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
    @error('term') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
    <p class="mt-1 text-sm text-gray-500">Huruf kecil dan tanpa tanda baca; sistem merapikannya otomatis.</p>
</div>

<div class="mb-4">
    <label for="replacement" class="block text-sm font-medium text-gray-700">Bentuk baku</label>
    <input type="text" name="replacement" id="replacement" value="{{ old('replacement', $entry->replacement) }}" maxlength="100"
        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
    @error('replacement') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
    <p class="mt-1 text-sm text-gray-500">Wajib untuk kata tidak baku dan frasa. Pakai kata yang juga dipakai di basis pengetahuan.</p>
</div>

<div class="mb-4">
    <label for="note" class="block text-sm font-medium text-gray-700">Catatan</label>
    <input type="text" name="note" id="note" value="{{ old('note', $entry->note) }}" maxlength="255"
        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
</div>

<div class="mb-6">
    <label class="flex items-center">
        <input type="checkbox" name="is_active" value="1" {{ old('is_active', $entry->is_active ?? true) ? 'checked' : '' }}
            class="rounded border-gray-300 text-indigo-600 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
        <span class="ml-2 text-sm text-gray-700">Aktif</span>
    </label>
</div>

<div class="flex items-center justify-end gap-3">
    <a href="{{ route('admin.nlp-dictionary.index') }}" class="text-gray-600 hover:text-gray-900">Batal</a>
    <button type="submit" class="bg-blue-500 hover:bg-blue-700 text-white font-bold py-2 px-4 rounded">Simpan</button>
</div>
