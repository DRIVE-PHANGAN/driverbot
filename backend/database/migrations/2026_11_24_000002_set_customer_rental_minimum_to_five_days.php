<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_policies', function (Blueprint $table): void {
            $table->unsignedInteger('minimum_days')->default(5)->change();
        });

        // This is a one-time change of the current admission settings, not a
        // permanent floor. All categories inherit five unless changed later.
        $now = now();
        DB::table('rental_policies')->upsert([[
            'id' => 1,
            'minimum_days' => 5,
            'category_minimum_days' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['id'], ['minimum_days', 'category_minimum_days', 'updated_at']);
    }

    public function down(): void
    {
        // Admission settings are owner-editable business data. Rolling back
        // code must not restore an old limit over the owner's subsequent edits.
    }
};
