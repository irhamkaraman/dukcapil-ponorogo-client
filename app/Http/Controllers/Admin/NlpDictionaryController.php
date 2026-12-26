<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NlpDictionaryEntry;
use App\Services\Nlp\EnhancedIntentMatcher;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Kamus Kata: lets officers add informal words, synonyms, phrases, filler words and
 * small-talk words to the NLP engine from the admin panel.
 */
class NlpDictionaryController extends Controller
{
    public function index(Request $request)
    {
        $query = NlpDictionaryEntry::query()->orderBy('type')->orderBy('term');
        if ($request->filled('type') && isset(NlpDictionaryEntry::TYPES[$request->type])) {
            $query->where('type', $request->type);
        }
        if ($request->filled('q')) {
            $q = '%'.NlpDictionaryEntry::clean($request->q).'%';
            $query->where(fn ($w) => $w->where('term', 'like', $q)->orWhere('replacement', 'like', $q));
        }
        $entries = $query->paginate(25)->withQueryString();

        // "Uji kalimat": show how the engine reads a sentence with the current dictionary.
        $test = null;
        if ($request->filled('test')) {
            $matcher = new EnhancedIntentMatcher(['matcher' => 'bm25', 'rules' => true]);
            $sentence = (string) $request->test;
            $result = $matcher->detect($sentence);
            $test = [
                'sentence' => $sentence,
                'smalltalk' => $matcher->smallTalkClass($sentence),
                'processed' => $result['processed'] ?? $matcher->transform($sentence),
                'intent' => $result['intent'],
                'confidence' => $result['confidence'],
                'pattern' => $result['matched_pattern'] ?? null,
            ];
        }

        return view('admin.nlp-dictionary.index', [
            'entries' => $entries,
            'types' => NlpDictionaryEntry::TYPES,
            'test' => $test,
        ]);
    }

    public function create()
    {
        return view('admin.nlp-dictionary.create', ['entry' => new NlpDictionaryEntry(['is_active' => true]), 'types' => NlpDictionaryEntry::TYPES]);
    }

    public function store(Request $request)
    {
        NlpDictionaryEntry::create($this->validated($request));

        return redirect()->route('admin.nlp-dictionary.index')->with('success', 'Kata berhasil ditambahkan ke kamus.');
    }

    public function edit(NlpDictionaryEntry $nlpDictionary)
    {
        return view('admin.nlp-dictionary.edit', ['entry' => $nlpDictionary, 'types' => NlpDictionaryEntry::TYPES]);
    }

    public function update(Request $request, NlpDictionaryEntry $nlpDictionary)
    {
        $nlpDictionary->update($this->validated($request, $nlpDictionary));

        return redirect()->route('admin.nlp-dictionary.index')->with('success', 'Entri kamus berhasil diperbarui.');
    }

    public function toggleActive(NlpDictionaryEntry $nlpDictionary)
    {
        $nlpDictionary->update(['is_active' => !$nlpDictionary->is_active]);

        return back()->with('success', 'Status entri kamus diubah.');
    }

    public function destroy(NlpDictionaryEntry $nlpDictionary)
    {
        $nlpDictionary->delete();

        return redirect()->route('admin.nlp-dictionary.index')->with('success', 'Entri kamus dihapus.');
    }

    protected function validated(Request $request, ?NlpDictionaryEntry $entry = null): array
    {
        $request->merge([
            'term' => NlpDictionaryEntry::clean((string) $request->input('term')),
            'replacement' => $request->filled('replacement') ? NlpDictionaryEntry::clean((string) $request->input('replacement')) : null,
        ]);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(NlpDictionaryEntry::TYPES))],
            'term' => ['required', 'string', 'max:100',
                Rule::unique('nlp_dictionary_entries')->where('type', $request->input('type'))->ignore($entry?->id)],
            'replacement' => [Rule::requiredIf(in_array($request->input('type'), NlpDictionaryEntry::NEEDS_REPLACEMENT, true)),
                'nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'term.unique' => 'Kata ini sudah ada di kamus untuk jenis yang sama.',
            'replacement.required' => 'Isi bentuk baku untuk jenis ini.',
        ]);

        if (!in_array($data['type'], NlpDictionaryEntry::NEEDS_REPLACEMENT, true)) {
            $data['replacement'] = null;
        }
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}
