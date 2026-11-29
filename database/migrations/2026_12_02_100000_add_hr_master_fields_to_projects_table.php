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
        Schema::table('projects', function (Blueprint $table) {
            $table->string('name_ar')->nullable();
            $table->string('client')->nullable();
            $table->string('project_type')->nullable();
            $table->string('location')->nullable();
            $table->date('start_date')->nullable();
            $table->date('expected_end_date')->nullable();
            $table->date('actual_end_date')->nullable();
            // Null identifies a legacy row awaiting an explicit lifecycle mapping.
            $table->enum('status', ['draft', 'active', 'on_hold', 'completed', 'cancelled', 'archived'])->nullable();
            $table->text('description')->nullable();
            $table->text('notes')->nullable();
            $table->index(['company_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'status']);
            $table->dropColumn(['name_ar', 'client', 'project_type', 'location', 'start_date', 'expected_end_date', 'actual_end_date', 'status', 'description', 'notes']);
        });
    }
};
