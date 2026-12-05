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
        foreach ([
            'leave_allocations' => ['statutory_entitlement_days', 'allocated_days', 'carried_over_days', 'converted_from_compensatory_days', 'used_days', 'pending_days'],
            'casual_leave_trackers' => ['max_quota_days', 'used_quota_days', 'pending_quota_days'],
            'sick_leave_trackers' => ['policy_threshold_days', 'used_sick_days', 'excess_sick_days', 'total_penalty_deduction_days'],
            'compensatory_balances' => ['total_earned_hours', 'used_as_permission_hours', 'converted_to_leave_hours'],
        ] as $name => $fields) {
            Schema::table($name, function (Blueprint $table) use ($fields) {
                foreach ($fields as $field) {
                    $table->decimal($field, 24, 12)->default(in_array($field, ['policy_threshold_days', 'max_quota_days'], true) ? 7 : 0)->change();
                }
            });
        }
        Schema::create('balance_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('balance_policy_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('leave_allocation_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source_key', 190);
            $table->string('kind', 50);
            $table->string('bucket', 30);
            $table->string('unit', 10);
            $table->decimal('amount', 24, 12);
            $table->date('effective_date');
            $table->date('covered_from')->nullable();
            $table->date('covered_to')->nullable();
            $table->json('metadata');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'source_key']);
            $table->index(['company_id', 'employee_id', 'effective_date']);
        });
        foreach (['leave_requests', 'permission_requests'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('balance_policy_id')->nullable()->constrained()->restrictOnDelete();
                $table->json('policy_exceptions')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Balance precision and posting history require a reviewed forward migration; narrowing decimals can destroy earned fractions.');
    }
};
