<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kamus Kata: words the admin adds to the NLP engine's normalization dictionary,
     * phrase list, filler list and small-talk lists, without changing code.
     */
    public function up(): void
    {
        Schema::create('nlp_dictionary_entries', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);           // normalisasi | frasa | pengisi | sapaan | terima_kasih | penutup
            $table->string('term', 100);          // the word or phrase as citizens write it (stored lowercase)
            $table->string('replacement', 100)->nullable(); // standard form; only for normalisasi and frasa
            $table->string('note', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['type', 'term']);
            $table->index(['is_active', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nlp_dictionary_entries');
    }
};
