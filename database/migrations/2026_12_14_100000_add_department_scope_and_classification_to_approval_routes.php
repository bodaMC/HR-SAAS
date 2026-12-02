<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phase 4.1 UAT remediation: department-scoped approval routes and the routing classification.
|
| Additive only. A route with no department is the tenant default and behaves exactly as it did before this
| migration. A route with a department overrides the tenant default for employees of that department only.
| The classification says whether project manager approval is mandatory (project_based) or not
| (administrative). A route without an explicit classification derives it from its own steps, so an existing
| tenant keeps the routing it already configured.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_routes', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->after('request_type');
            $table->string('routing_classification', 20)->nullable()->after('department_id');
            // A department override can only name a department of the same tenant (composite foreign key).
            $table->foreign(['company_id', 'department_id'])->references(['company_id', 'id'])->on('departments');
        });

        Schema::table('approval_routes', fn (Blueprint $table) => $table->dropUnique(['company_id', 'request_type']));

        // One tenant default per request type, and one override per department and request type.
        DB::statement('CREATE UNIQUE INDEX approval_routes_tenant_default_unique ON approval_routes (company_id, request_type) WHERE department_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX approval_routes_department_unique ON approval_routes (company_id, request_type, department_id) WHERE department_id IS NOT NULL');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE approval_routes ADD CONSTRAINT aroutes_classification_ck CHECK (routing_classification IS NULL OR routing_classification IN ('administrative','project_based'))");
        }
    }

    public function down(): void
    {
        // Rollback safeguard: department overrides are configuration the tenant created. Rolling back deletes them, so it is
        // refused unless an operator explicitly acknowledges that loss (CONURE_ACK_DROP_DEPARTMENT_ROUTES=1) after exporting them.
        $overrides = DB::table('approval_routes')->whereNotNull('department_id')->count();
        if ($overrides > 0 && getenv('CONURE_ACK_DROP_DEPARTMENT_ROUTES') !== '1') {
            throw new RuntimeException("Refusing to roll back: {$overrides} department route override(s) exist and would be deleted. Export them, then set CONURE_ACK_DROP_DEPARTMENT_ROUTES=1 to acknowledge.");
        }

        DB::statement('DROP INDEX IF EXISTS approval_routes_department_unique');
        DB::statement('DROP INDEX IF EXISTS approval_routes_tenant_default_unique');
        // Department overrides cannot survive without their column, and the tenant default is what remains.
        DB::table('approval_routes')->whereNotNull('department_id')->delete();

        Schema::table('approval_routes', function (Blueprint $table) {
            $table->unique(['company_id', 'request_type']);
            $table->dropForeign(['company_id', 'department_id']);
            $table->dropColumn(['department_id', 'routing_classification']);
        });
    }
};
