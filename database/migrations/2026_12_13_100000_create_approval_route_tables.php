<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Phase 4.1.B: tenant-configurable sequential approval routes.
|
| Additive only. No existing table is modified and no previously applied migration is touched. A tenant
| without a configured route for a request type keeps the behaviour it had before this phase.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_routes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('request_type', 40);
            $table->string('source', 20)->default('manual'); // manual | generated | initialized
            $table->boolean('reminders_enabled')->default(true);
            $table->unsignedSmallInteger('reminder_after_hours')->default(24);
            $table->unsignedSmallInteger('reminder_repeat_hours')->default(24);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'request_type']);
            // Parent of the tenant-composite foreign keys below.
            $table->unique(['company_id', 'id']);
        });

        Schema::create('approval_route_steps', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('approval_route_id');
            $table->unsignedSmallInteger('step_order');
            $table->string('source', 40);
            $table->unsignedBigInteger('position_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->json('conditions')->nullable();
            $table->boolean('allow_alternative')->default(true);
            $table->timestamps();

            $table->unique(['approval_route_id', 'step_order']);
            $table->foreign('approval_route_id')->references('id')->on('approval_routes')->cascadeOnDelete();
            // A configured position or employee must belong to the SAME company (composite foreign key).
            $table->foreign(['company_id', 'position_id'])->references(['company_id', 'id'])->on('org_positions');
            $table->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE approval_route_steps ADD CONSTRAINT ars_source_ck CHECK (source IN ('direct_manager','department_manager','project_manager','acting_manager','executive_position','designated_approver','hr','substitute'))");
            DB::statement('ALTER TABLE approval_route_steps ADD CONSTRAINT ars_order_ck CHECK (step_order >= 1)');
            DB::statement("ALTER TABLE approval_routes ADD CONSTRAINT aroutes_source_ck CHECK (source IN ('manual','generated','initialized'))");
            DB::statement('ALTER TABLE approval_routes ADD CONSTRAINT aroutes_reminder_ck CHECK (reminder_after_hours >= 1 AND reminder_repeat_hours >= 1)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_route_steps');
        Schema::dropIfExists('approval_routes');
    }
};
