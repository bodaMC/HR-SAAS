<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * UAT-02: an applied import row must be reversible exactly. The snapshot records the counter values the row wrote,
     * so a reversal restores those values instead of guessing from later movements, and a reversal is refused when the
     * counter has moved since (someone else's later change is never erased).
     */
    public function up(): void
    {
        Schema::table('balance_import_rows', function (Blueprint $table) {
            $table->json('applied_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('balance_import_rows', function (Blueprint $table) {
            $table->dropColumn('applied_snapshot');
        });
    }
};
