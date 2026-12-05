<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * UAT-09 (review finding 3): a multi-day conversion has to be idempotent as one operation, whatever the tenant
     * policy is. The per-day ledger movement only exists when a policy is active, so the conversion itself records the
     * source key it was made under. A retry of the same request finds its days here instead of converting twice.
     *
     * Additive and nullable: every existing conversion keeps working and is simply not addressable by a source key.
     */
    public function up(): void
    {
        Schema::table('compensatory_conversions', function (Blueprint $table) {
            $table->string('source_key', 64)->nullable()->after('actioned_by_user_id');
            $table->unique(['company_id', 'source_key'], 'compensatory_conversions_company_source_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('compensatory_conversions', function (Blueprint $table) {
            $table->dropUnique('compensatory_conversions_company_source_key_unique');
            $table->dropColumn('source_key');
        });
    }
};
