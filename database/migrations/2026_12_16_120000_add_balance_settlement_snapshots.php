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
        Schema::table('sick_leave_trackers', function (Blueprint $table) {
            $table->foreignId('balance_policy_id')->nullable()->constrained()->restrictOnDelete();
        });
        Schema::table('permission_requests', function (Blueprint $table) {
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->json('settlement_components')->nullable();
            $table->decimal('duration_hours', 24, 12)->change();
            $table->decimal('salary_deduction_hours', 24, 12)->default(0)->change();
        });
        Schema::table('permission_monthly_balances', function (Blueprint $table) {
            $table->decimal('normal_allocated_hours', 24, 12)->default(2)->change();
            $table->decimal('normal_used_hours', 24, 12)->default(0)->change();
            $table->decimal('normal_pending_hours', 24, 12)->default(0)->change();
        });
        Schema::table('compensatory_balances', function (Blueprint $table) {
            $table->decimal('pending_permission_hours', 24, 12)->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Settlement snapshots and precise minutes require reviewed forward-only recovery.');
    }
};
