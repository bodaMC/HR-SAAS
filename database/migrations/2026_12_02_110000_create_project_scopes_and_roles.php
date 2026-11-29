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
        Schema::table('projects', function (Blueprint $table) {
            $table->unique(['company_id', 'id'], 'prj_tenant_id_key');
        });
        Schema::create('project_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->enum('functional_class', ['main_manager', 'additional_manager', 'deputy_manager', 'assistant_manager', 'acting_manager', 'discipline_lead', 'coordinator', 'member']);
            $table->boolean('is_active')->default(true);
            $table->unique(['company_id', 'code']);
            $table->unique(['company_id', 'id']);
            $table->timestamps();
        });
        Schema::create('project_subprojects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('project_id');
            $table->foreign(['company_id', 'project_id'])->references(['company_id', 'id'])->on('projects')->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->enum('status', ['planned', 'active', 'on_hold', 'completed', 'cancelled'])->default('planned');
            $table->unique(['company_id', 'project_id', 'code']);
            $table->unique(['company_id', 'project_id', 'id']);
            $table->timestamps();
        });
        Schema::create('project_phases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id');
            $table->foreignId('project_id');
            $table->foreignId('subproject_id')->nullable();
            $table->foreign(['company_id', 'project_id'])->references(['company_id', 'id'])->on('projects')->restrictOnDelete();
            $table->foreign(['company_id', 'project_id', 'subproject_id'], 'phase_subproject_fk')
                ->references(['company_id', 'project_id', 'id'])->on('project_subprojects')->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->unsignedInteger('sequence')->default(0);
            $table->date('planned_start')->nullable();
            $table->date('planned_end')->nullable();
            $table->date('actual_start')->nullable();
            $table->date('actual_end')->nullable();
            $table->enum('status', ['planned', 'active', 'on_hold', 'completed', 'cancelled'])->default('planned');
            $table->text('notes')->nullable();
            $table->unique(['company_id', 'project_id', 'id']);
            $table->unique(['subproject_id', 'code']);
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX phase_root_code ON project_phases (project_id, code) WHERE subproject_id IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_phases');
        Schema::dropIfExists('project_subprojects');
        Schema::dropIfExists('project_roles');
        Schema::table('projects', function (Blueprint $table) {
            $table->dropUnique('prj_tenant_id_key');
        });
    }
};
