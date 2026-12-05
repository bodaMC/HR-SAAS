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
        Schema::create('overtime_time_balances', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->bigInteger('earned_minutes')->default(0);
            $table->bigInteger('used_minutes')->default(0);
            $table->bigInteger('pending_minutes')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'employee_id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE overtime_time_balances ADD CONSTRAINT overtime_nonnegative CHECK (earned_minutes >= 0 AND used_minutes >= 0 AND pending_minutes >= 0 AND used_minutes + pending_minutes <= earned_minutes)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Recorded unpaid overtime time is permanent source history; use reviewed forward recovery.');
    }
};
