<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_previews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->date('attendance_date');
            $table->json('source');
            $table->timestampTz('expires_at')->index();
        });
        Schema::create('attendance_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->date('attendance_date');
            $table->string('source_kind', 24);
            $table->string('format', 16);
            $table->char('file_hash', 64);
            $table->char('row_fingerprint', 64);
            $table->unsignedInteger('revision');
            $table->boolean('full_company');
            $table->unsignedInteger('row_count');
            $table->unsignedInteger('mapped_count');
            $table->unsignedInteger('unresolved_count');
            $table->unsignedInteger('coverage_gap');
            $table->json('groups');
            $table->unsignedInteger('blank_count');
            $table->timestampTz('created_at');
            $table->unique(['company_id', 'attendance_date', 'revision']);
            $table->index(['company_id', 'attendance_date', 'file_hash']);
        });
        Schema::create('attendance_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('source_kind', 24);
            $table->char('identity', 64);
            $table->string('name');
            $table->string('department')->nullable();
            $table->foreignId('employee_id')->constrained();
            $table->char('employee_identity', 64);
            $table->unsignedInteger('version');
            $table->timestampTz('updated_at');
            $table->unique(['company_id', 'source_kind', 'identity']);
        });
        Schema::create('attendance_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_id')->constrained('attendance_imports');
            $table->unsignedInteger('source_row');
            $table->char('identity', 64);
            $table->json('observation')->nullable();
            $table->foreignId('original_row_id')->nullable()->constrained('attendance_import_rows');
            $table->foreignId('employee_id')->nullable()->constrained();
            $table->foreignId('mapping_id')->nullable()->constrained('attendance_mappings');
            $table->unsignedInteger('mapping_version')->nullable();
            $table->foreignId('prior_row_id')->nullable()->constrained('attendance_import_rows');
            $table->string('outcome', 24);
            $table->unique(['import_id', 'source_row']);
            $table->index(['import_id', 'employee_id']);
        });
        Schema::create('attendance_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('employee_id')->constrained();
            $table->date('attendance_date');
            $table->char('clock_in', 5)->nullable();
            $table->char('clock_out', 5)->nullable();
            $table->foreignId('source_row_id')->constrained('attendance_import_rows');
            $table->foreignId('clock_in_row_id')->nullable()->constrained('attendance_import_rows');
            $table->foreignId('clock_out_row_id')->nullable()->constrained('attendance_import_rows');
            $table->unique(['company_id', 'employee_id', 'attendance_date']);
            $table->index(['company_id', 'attendance_date']);
        });
        Schema::create('attendance_apply_receipts', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained();
            $table->uuid('request_key');
            $table->char('payload_hash', 64);
            $table->foreignId('import_id')->constrained('attendance_imports');
            $table->primary(['company_id', 'request_key']);
        });
    }

    public function down(): void
    {
        foreach (['attendance_apply_receipts', 'attendance_days', 'attendance_import_rows', 'attendance_mappings', 'attendance_imports', 'attendance_previews'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
