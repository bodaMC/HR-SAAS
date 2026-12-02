<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 4.1 correction: a permission request carries the project it belongs to, so a project step in the
     * configured route resolves exactly as it does for leave. Additive and nullable: existing requests stay valid
     * and keep the routing they were created with.
     */
    public function up(): void
    {
        Schema::table('permission_requests', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('employee_id')->constrained('projects')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('permission_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
        });
    }
};
