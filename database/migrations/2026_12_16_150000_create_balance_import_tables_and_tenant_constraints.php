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
        Schema::table('employees', fn (Blueprint $table) => $table->unique(['company_id', 'uuid'], 'employees_company_uuid_unique'));
        Schema::table('leave_allocations', fn (Blueprint $table) => $table->unique(['company_id', 'id'], 'leave_allocations_company_id_unique'));
        foreach (['balance_movements', 'overtime_time_balances'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete());
        }
        foreach (['balance_movements', 'sick_leave_trackers', 'leave_requests', 'permission_requests'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreign(['company_id', 'balance_policy_id'])->references(['company_id', 'id'])->on('balance_policies')->restrictOnDelete());
        }
        Schema::table('balance_movements', fn (Blueprint $table) => $table->foreign(['company_id', 'leave_allocation_id'])->references(['company_id', 'id'])->on('leave_allocations')->restrictOnDelete());
        Schema::create('balance_import_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('adapter', 50);
            $table->string('content_hash', 64);
            $table->date('as_of');
            $table->unsignedSmallInteger('year');
            $table->date('covered_from');
            $table->date('covered_to');
            $table->string('mode', 20);
            $table->string('status', 30)->default('staged');
            $table->json('metadata');
            $table->unsignedBigInteger('created_by');
            $table->text('reason');
            $table->timestamps();
            $table->unique(['company_id', 'content_hash']);
            $table->unique(['company_id', 'id']);
        });
        Schema::create('balance_import_rows', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('batch_id');
            $table->foreign(['company_id', 'batch_id'])->references(['company_id', 'id'])->on('balance_import_batches')->restrictOnDelete();
            $table->string('source_name', 200);
            $table->string('normalized_name', 200);
            $table->date('hire_date')->nullable();
            $table->string('source_identity', 64);
            $table->string('row_hash', 64);
            $table->uuid('employee_uuid')->nullable();
            $table->foreign(['company_id', 'employee_uuid'])->references(['company_id', 'uuid'])->on('employees')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->json('amounts');
            $table->json('match_snapshot')->nullable();
            $table->text('match_reason')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'row_hash']);
        });
        Schema::create('balance_legacy_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('source_identity', 64);
            $table->uuid('employee_uuid')->nullable();
            $table->foreign(['company_id', 'employee_uuid'])->references(['company_id', 'uuid'])->on('employees')->restrictOnDelete();
            $table->boolean('is_ambiguous')->default(false);
            $table->unsignedBigInteger('confirmed_by');
            $table->text('reason');
            $table->timestamps();
            $table->unique(['company_id', 'source_identity']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Import identity mappings and opening coverage are permanent history; use reviewed forward recovery.');
    }
};
