<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // D07: confidential administrator-only note on administrative movements. Never exposed through
        // employee APIs, notifications or exports; historical movements keep it null (no re-entry required).
        Schema::table('balance_movements', function (Blueprint $t) {
            $t->text('internal_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('balance_movements', function (Blueprint $t) {
            $t->dropColumn('internal_note');
        });
    }
};
