<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * UAT-09 (owner decision): a conversion has to be reversible safely, and the reversal has to be visible as history.
     *
     * The three columns record who reversed which conversion and why. Nothing is deleted and no conversion is rewritten
     * in place: the original row keeps its hours, its days and the ratio it was made with.
     */
    public function up(): void
    {
        Schema::table('compensatory_conversions', function (Blueprint $table) {
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reversal_reason', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('compensatory_conversions', function (Blueprint $table) {
            $table->dropForeign(['reversed_by_user_id']);
            $table->dropColumn(['reversed_at', 'reversed_by_user_id', 'reversal_reason']);
        });
    }
};
