<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // D12: the per-calendar-year charge fixed at submission. Approval uses it as stored, so later holiday or schedule changes cannot move days between years.
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->json('deducted_days_by_year')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Request accounting history is retained; use reviewed forward recovery.');
    }
};
