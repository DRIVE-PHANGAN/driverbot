<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Additive and off by default: the previous release ignores the column.
        Schema::table('admin_users', fn (Blueprint $table) => $table->boolean('can_view_finance')->default(false));
    }

    public function down(): void
    {
        Schema::table('admin_users', fn (Blueprint $table) => $table->dropColumn('can_view_finance'));
    }
};
