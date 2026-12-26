<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-white leading-tight">{{ __('Ubah Entri Kamus') }}</h2>
    </x-slot>
    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900">
                    <form action="{{ route('admin.nlp-dictionary.update', $entry) }}" method="POST">
                        @method('PUT')
                        @include('admin.nlp-dictionary._form')
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
