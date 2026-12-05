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
        Schema::table('approval_routes', fn (Blueprint $table) => $table->timestamp('retired_at')->nullable());
        DB::statement('DROP INDEX approval_routes_tenant_default_unique');
        DB::statement('DROP INDEX approval_routes_department_unique');
        DB::statement('CREATE UNIQUE INDEX approval_routes_tenant_default_unique ON approval_routes (company_id, request_type) WHERE department_id IS NULL AND retired_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX approval_routes_department_unique ON approval_routes (company_id, request_type, department_id) WHERE department_id IS NOT NULL AND retired_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('approval_routes')->whereNotNull('retired_at')->exists()) {
            throw new RuntimeException('Archived approval routes must be reviewed before removing retirement support.');
        }
        DB::statement('DROP INDEX approval_routes_tenant_default_unique');
        DB::statement('DROP INDEX approval_routes_department_unique');
        DB::statement('CREATE UNIQUE INDEX approval_routes_tenant_default_unique ON approval_routes (company_id, request_type) WHERE department_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX approval_routes_department_unique ON approval_routes (company_id, request_type, department_id) WHERE department_id IS NOT NULL');
        Schema::table('approval_routes', fn (Blueprint $table) => $table->dropColumn('retired_at'));
    }
};
