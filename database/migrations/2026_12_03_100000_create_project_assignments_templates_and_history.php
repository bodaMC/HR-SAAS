<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3.5: effective-dated project assignments, tenant phase templates and project lifecycle history.
 * Additive only. No existing table or row is changed; employee_projects, project_engineer_id and projects.is_active stay as they are.
 * Tenant safety: every link is a composite (company_id, id) foreign key. Date windows, seats and shape are PostgreSQL constraints
 * (exclusion constraints need btree_gist); ProjectService enforces the same rules under the tenant lock so SQLite behaves identically.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_phases', fn (Blueprint $t) => $t->unique(['company_id', 'id'], 'project_phases_company_id_id_unique'));
        Schema::table('project_subprojects', fn (Blueprint $t) => $t->unique(['company_id', 'id'], 'project_subprojects_company_id_id_unique'));

        Schema::create('project_assignments', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id');
            $t->foreignId('project_id');
            $t->foreignId('employee_id');
            $t->foreignId('project_role_id');
            // Copy of the role's functional class at assignment time. A role's class cannot change once used, so this never drifts; it lets the database enforce seats.
            $t->enum('role_class', ['main_manager', 'additional_manager', 'deputy_manager', 'assistant_manager', 'acting_manager', 'discipline_lead', 'coordinator', 'member']);
            $t->enum('scope_type', ['project', 'subproject', 'phase'])->default('project');
            $t->foreignId('subproject_id')->nullable();
            $t->foreignId('phase_id')->nullable();
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->text('notes')->nullable();
            $t->enum('status', ['active', 'ended', 'cancelled', 'voided'])->default('active');
            $t->string('end_cause', 40)->nullable();
            $t->text('end_reason')->nullable();
            $t->foreignId('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('source', 20)->default('manual');
            $t->foreignId('previous_assignment_id')->nullable();
            $t->string('correction_id', 40)->nullable();
            $t->foreignId('created_by')->nullable();
            $t->unsignedBigInteger('legacy_employee_project_id')->nullable()->unique();
            $t->timestamps();

            $t->foreign(['company_id', 'project_id'])->references(['company_id', 'id'])->on('projects')->restrictOnDelete();
            $t->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $t->foreign(['company_id', 'project_role_id'])->references(['company_id', 'id'])->on('project_roles')->restrictOnDelete();
            $t->foreign(['company_id', 'project_id', 'subproject_id'], 'pasg_subproject_fk')->references(['company_id', 'project_id', 'id'])->on('project_subprojects')->restrictOnDelete();
            $t->foreign(['company_id', 'project_id', 'phase_id'], 'pasg_phase_fk')->references(['company_id', 'project_id', 'id'])->on('project_phases')->restrictOnDelete();
            $t->foreign('previous_assignment_id')->references('id')->on('project_assignments')->restrictOnDelete();
            $t->index(['company_id', 'project_id', 'status']);
            $t->index(['company_id', 'employee_id', 'status']);
        });

        Schema::create('project_phase_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->string('code', 50);
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'id']);
            $t->timestamps();
        });
        Schema::create('project_phase_template_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id');
            $t->foreignId('template_id');
            $t->string('code', 50);
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->unsignedInteger('sequence')->default(0);
            $t->foreign(['company_id', 'template_id'])->references(['company_id', 'id'])->on('project_phase_templates')->cascadeOnDelete();
            $t->unique(['template_id', 'code']);
            $t->timestamps();
        });

        // One row per lifecycle step (activate, hold, resume, complete, cancel, archive, restore, reopen). "cycle" counts closures so reopened projects keep every earlier closure.
        Schema::create('project_transitions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id');
            $t->foreignId('project_id');
            $t->string('action', 30);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20);
            $t->date('effective_on');
            $t->unsignedInteger('cycle')->default(1);
            $t->foreignId('actor_id')->nullable();
            $t->text('reason')->nullable();
            $t->json('summary')->nullable();
            $t->timestamps();
            $t->foreign(['company_id', 'project_id'])->references(['company_id', 'id'])->on('projects')->restrictOnDelete();
            $t->index(['company_id', 'project_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE project_assignments ADD CONSTRAINT pasg_dates_ck CHECK (ends_on IS NULL OR ends_on >= starts_on)');
            DB::statement("ALTER TABLE project_assignments ADD CONSTRAINT pasg_shape_ck CHECK ((scope_type = 'project' AND subproject_id IS NULL AND phase_id IS NULL) OR (scope_type = 'subproject' AND subproject_id IS NOT NULL AND phase_id IS NULL) OR (scope_type = 'phase' AND phase_id IS NOT NULL AND subproject_id IS NULL))");
            DB::statement("ALTER TABLE project_assignments ADD CONSTRAINT pasg_main_project_scope_ck CHECK (role_class <> 'main_manager' OR scope_type = 'project')");
            DB::statement('ALTER TABLE project_phases ADD CONSTRAINT pphase_dates_ck CHECK ((planned_end IS NULL OR planned_start IS NULL OR planned_end >= planned_start) AND (actual_end IS NULL OR actual_start IS NULL OR actual_end >= actual_start))');
            DB::statement('ALTER TABLE projects ADD CONSTRAINT prj_dates_ck CHECK (expected_end_date IS NULL OR start_date IS NULL OR expected_end_date >= start_date)');
            $gist = DB::selectOne("select 1 as ok from pg_available_extensions where name = 'btree_gist'");
            if ($gist) {
                DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
                $w = "daterange(starts_on, coalesce(ends_on + 1, 'infinity'::date), '[)')";
                // The same employee cannot hold the same role on the same direct scope twice at the same time.
                DB::statement("ALTER TABLE project_assignments ADD CONSTRAINT pasg_no_duplicate_overlap EXCLUDE USING gist (company_id WITH =, project_id WITH =, employee_id WITH =, project_role_id WITH =, scope_type WITH =, (coalesce(subproject_id, 0)) WITH =, (coalesce(phase_id, 0)) WITH =, $w WITH &&) WHERE (status = 'active')");
                // One concurrent main manager per project.
                DB::statement("ALTER TABLE project_assignments ADD CONSTRAINT pasg_one_main_manager EXCLUDE USING gist (company_id WITH =, project_id WITH =, $w WITH &&) WHERE (status = 'active' AND role_class = 'main_manager')");
                // One concurrent acting manager per direct scope target.
                DB::statement("ALTER TABLE project_assignments ADD CONSTRAINT pasg_one_acting_per_scope EXCLUDE USING gist (company_id WITH =, project_id WITH =, scope_type WITH =, (coalesce(subproject_id, 0)) WITH =, (coalesce(phase_id, 0)) WITH =, $w WITH &&) WHERE (status = 'active' AND role_class = 'acting_manager')");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_transitions');
        Schema::dropIfExists('project_phase_template_items');
        Schema::dropIfExists('project_phase_templates');
        Schema::dropIfExists('project_assignments');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE project_phases DROP CONSTRAINT IF EXISTS pphase_dates_ck');
            DB::statement('ALTER TABLE projects DROP CONSTRAINT IF EXISTS prj_dates_ck');
        }
        Schema::table('project_subprojects', fn (Blueprint $t) => $t->dropUnique('project_subprojects_company_id_id_unique'));
        Schema::table('project_phases', fn (Blueprint $t) => $t->dropUnique('project_phases_company_id_id_unique'));
    }
};
