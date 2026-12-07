<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->uuid('request_key');
            $table->char('request_hash', 64);
            $table->string('action', 24);
            $table->text('reason');
            $table->json('decision');
            $table->timestampTz('created_at');
            $table->unique(['company_id', 'request_key']);
        });
        Schema::create('attendance_report_overrides', function (Blueprint $table) {
            $table->foreignId('import_id')->primary()->constrained('attendance_imports');
            $table->date('attendance_date');
            $table->boolean('active');
            $table->foreignId('correction_id')->constrained('attendance_corrections');
        });
        Schema::create('attendance_row_overrides', function (Blueprint $table) {
            $table->foreignId('row_id')->primary()->constrained('attendance_import_rows');
            $table->foreignId('employee_id')->nullable()->constrained();
            $table->string('disposition', 24);
            $table->unsignedBigInteger('after_import_id')->nullable();
            $table->json('punches')->nullable();
            $table->foreignId('correction_id')->constrained('attendance_corrections');
        });
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->unsignedBigInteger('source_row_id')->nullable()->change();
            $table->foreignId('manual_in_id')->nullable()->constrained('attendance_corrections');
            $table->foreignId('manual_out_id')->nullable()->constrained('attendance_corrections');
        });
    }

    public function down(): void
    {
        // A code rollback can leave the additive tables in place and retain all approved decisions.
        if (DB::table('attendance_corrections')->exists()) {
            throw new RuntimeException('Restore the pre-R1 backup to roll back the schema after a correction.');
        }
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manual_in_id');
            $table->dropConstrainedForeignId('manual_out_id');
            $table->unsignedBigInteger('source_row_id')->nullable(false)->change();
        });
        Schema::dropIfExists('attendance_row_overrides');
        Schema::dropIfExists('attendance_report_overrides');
        Schema::dropIfExists('attendance_corrections');
    }
};
