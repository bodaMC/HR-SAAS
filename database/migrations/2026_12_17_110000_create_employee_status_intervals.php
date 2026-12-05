<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_status_intervals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $table->string('status', 20);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->text('reason');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'employee_id', 'effective_from']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE employee_status_intervals ADD CONSTRAINT esi_status_valid CHECK (status IN ('on_leave','suspended'))");
            DB::statement('ALTER TABLE employee_status_intervals ADD CONSTRAINT esi_dates_valid CHECK (effective_to IS NULL OR effective_to >= effective_from)');
            DB::statement("ALTER TABLE employee_status_intervals ADD CONSTRAINT esi_no_overlap EXCLUDE USING gist (employee_id WITH =, daterange(effective_from, coalesce(effective_to + 1, 'infinity'::date), '[)') WITH &&) WHERE (voided_at IS NULL)");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Status intervals are accounting history; use reviewed forward recovery.');
    }
};
