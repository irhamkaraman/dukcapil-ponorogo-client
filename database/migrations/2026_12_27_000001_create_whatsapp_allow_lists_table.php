<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_allow_lists', function (Blueprint $table) {
            $table->id();
            $table->string('phone_number')->unique();
            $table->string('wa_lid')->nullable()->index();
            $table->string('push_name')->nullable();
            $table->enum('status', ['pending', 'allow', 'blocked'])->default('pending')->index();
            $table->unsignedInteger('message_count')->default(0);
            $table->string('last_message_preview', 255)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_allow_lists');
    }
};
