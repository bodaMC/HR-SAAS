<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('balance_movements', fn (Blueprint $table) => $table->unique(['company_id', 'id'], 'balance_movements_company_id_unique'));
        Schema::table('leave_requests', fn (Blueprint $table) => $table->unique(['company_id', 'id'], 'leave_requests_company_id_unique'));
        Schema::create('balance_absence_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $table->unsignedBigInteger('leave_request_id');
            $table->foreign(['company_id', 'leave_request_id'])->references(['company_id', 'id'])->on('leave_requests')->restrictOnDelete();
            $table->unsignedBigInteger('balance_movement_id');
            $table->foreign(['company_id', 'balance_movement_id'])->references(['company_id', 'id'])->on('balance_movements')->restrictOnDelete();
            $table->date('absence_date');
            $table->boolean('is_active')->default(true);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX balance_absence_active_day ON balance_absence_days (company_id,employee_id,absence_date) WHERE is_active');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Verified absence classification and reversals are permanent history; use reviewed forward recovery.');
    }
};
