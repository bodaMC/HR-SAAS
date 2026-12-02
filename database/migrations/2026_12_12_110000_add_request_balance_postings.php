<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['leave_requests', 'permission_requests'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->json('balance_postings')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['leave_requests', 'permission_requests'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('balance_postings'));
        }
    }
};
