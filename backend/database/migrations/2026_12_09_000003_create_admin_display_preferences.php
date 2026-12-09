<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Personal look-and-feel choices (colours, colour schemes, section order) of one administrator.
        Schema::create('admin_display_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_user_id')->constrained('admin_users')->cascadeOnDelete();
            $table->string('key', 64);
            $table->json('value');
            $table->timestampsTz();

            $table->unique(['admin_user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_display_preferences');
    }
};
