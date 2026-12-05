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
        Schema::table('leave_types', function (Blueprint $table) {
            $table->string('special_event_key', 80)->nullable();
            $table->unique(['company_id', 'special_event_key']);
        });
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->date('special_event_date')->nullable();
            $table->string('evidence_reference', 200)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Special grant attribution is permanent history; use reviewed forward recovery.');
    }
};
