<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3.6 Work Policy Management. Additive only: new tables, plus two nullable/defaulted columns on company_holidays.
 * Policy rows are effective-dated versions that are never edited in place once effective, so the policy that applied on a past date stays reproducible.
 */
return new class extends Migration
{
    private function base(Blueprint $t): void
    {
        $t->id();
        $t->uuid('uuid')->unique();
        $t->foreignId('company_id')->constrained('companies')->onDelete('restrict');
    }

    private function dates(Blueprint $t): void
    {
        $t->date('effective_from');
        $t->date('effective_to')->nullable();
        $t->unsignedBigInteger('created_by')->nullable(); // plain reference, as in the project tables (no FK to users)
        $t->timestamps();
    }

    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $t) {
            $this->base($t);
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('kind', 12)->default('standard'); // standard | temporary (seasonal, tenant-wide, dates required)
            $t->boolean('is_default')->default(false);   // tenant default (standard schedules only)
            $t->json('working_days');                    // 0 = Sunday ... 6 = Saturday
            $t->unsignedSmallInteger('daily_minutes');
            $t->string('start_time', 5);                 // HH:MM
            $t->string('attendance_type', 8)->default('fixed'); // fixed | flexible
            $t->string('earliest_start_time', 5)->nullable();
            $t->unsignedSmallInteger('break_minutes')->default(0);
            $this->dates($t);
            $t->boolean('is_active')->default(true);
            $t->index(['company_id', 'kind', 'effective_from']);
            $t->unique(['company_id', 'id'], 'work_schedules_company_id_id_unique');
        });

        Schema::create('lateness_policies', function (Blueprint $t) {
            $this->base($t);
            $t->unsignedSmallInteger('allowance_minutes')->default(0);
            $t->boolean('include_morning_lateness')->default(true);
            $t->boolean('include_early_departure')->default(true);
            $t->boolean('late_stay_compensates')->default(false);
            $t->string('multiplier_applies_to', 8)->default('entire'); // entire | excess
            $this->dates($t);
            $t->index(['company_id', 'effective_from']);
            $t->unique(['company_id', 'id'], 'lateness_policies_company_id_id_unique');
        });
        Schema::create('lateness_policy_tiers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->onDelete('restrict');
            $t->unsignedBigInteger('lateness_policy_id');
            $t->foreign(['company_id', 'lateness_policy_id'], 'lpt_policy_tenant_fk')->references(['company_id', 'id'])->on('lateness_policies')->cascadeOnDelete();
            $t->unsignedInteger('from_minutes');
            $t->unsignedInteger('to_minutes')->nullable();
            $t->decimal('multiplier', 6, 3);
            $t->unique(['lateness_policy_id', 'from_minutes']);
        });

        Schema::create('overtime_policies', function (Blueprint $t) {
            $this->base($t);
            $t->unsignedSmallInteger('min_minutes')->default(0);
            $t->unsignedSmallInteger('rounding_interval_minutes')->default(15);
            $t->string('rounding_method', 8)->default('nearest'); // nearest | up | down
            $t->boolean('requires_authorization')->default(true);
            $t->string('dayoff_earliest_start', 5)->nullable();
            $t->string('holiday_earliest_start', 5)->nullable();
            $t->boolean('allow_manual_reduction')->default(true);
            $t->unsignedSmallInteger('comp_min_minutes')->default(0);
            $t->unsignedSmallInteger('comp_rounding_interval_minutes')->default(15);
            $t->string('comp_rounding_method', 8)->default('nearest');
            $this->dates($t);
            $t->index(['company_id', 'effective_from']);
        });

        Schema::create('midday_departure_policies', function (Blueprint $t) {
            $this->base($t);
            // Supported settlement orders only (no workflow engine): c = compensatory time, o = overtime, p = payroll deduction.
            $t->string('settlement_order', 8)->default('c,o,p');
            $t->boolean('rejected_counts_in_lateness')->default(false);
            $this->dates($t);
            $t->index(['company_id', 'effective_from']);
        });

        Schema::create('hourly_policies', function (Blueprint $t) {
            $this->base($t);
            $t->unsignedSmallInteger('rounding_interval_minutes')->default(15);
            $t->string('rounding_method', 8)->default('nearest');
            $this->dates($t);
            $t->index(['company_id', 'effective_from']);
        });

        Schema::create('employee_work_assignments', function (Blueprint $t) {
            $this->base($t);
            $t->unsignedBigInteger('employee_id');
            $t->unsignedBigInteger('work_schedule_id');
            $t->foreign(['company_id', 'employee_id'], 'ewa_employee_tenant_fk')->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $t->foreign(['company_id', 'work_schedule_id'], 'ewa_schedule_tenant_fk')->references(['company_id', 'id'])->on('work_schedules')->restrictOnDelete();
            $t->string('reason', 500)->nullable();
            $this->dates($t);
            $t->unsignedBigInteger('trimmed_id')->nullable(); // the earlier version this one cut short, and its end date before that,
            $t->date('trimmed_prev_to')->nullable(); // so a cancel gives back exactly that and nothing else
            $t->index(['company_id', 'employee_id', 'effective_from']);
        });

        Schema::create('employee_work_settings', function (Blueprint $t) {
            $this->base($t);
            $t->unsignedBigInteger('employee_id');
            $t->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $t->string('payment_basis', 8)->default('monthly'); // monthly | hourly (separate from job title, position and role)
            $t->string('hourly_eligible_start', 5)->nullable();
            $t->string('reason', 500)->nullable();
            $this->dates($t);
            $t->unsignedBigInteger('trimmed_id')->nullable(); // the earlier version this one cut short, and its end date before that,
            $t->date('trimmed_prev_to')->nullable(); // so a cancel gives back exactly that and nothing else
            $t->index(['company_id', 'employee_id', 'effective_from']);
        });

        Schema::create('employee_overtime_multipliers', function (Blueprint $t) {
            $this->base($t);
            $t->unsignedBigInteger('employee_id');
            $t->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $t->decimal('multiplier', 6, 3)->default(1.000);
            $t->string('reason', 500)->nullable();
            $this->dates($t);
            $t->unsignedBigInteger('trimmed_id')->nullable(); // the earlier version this one cut short, and its end date before that,
            $t->date('trimmed_prev_to')->nullable(); // so a cancel gives back exactly that and nothing else
            $t->index(['company_id', 'employee_id', 'effective_from']);
        });

        Schema::table('company_holidays', function (Blueprint $t) {
            $t->string('name_ar')->nullable()->after('name');
            $t->boolean('is_active')->default(true)->after('year');
        });

        if (DB::getDriverName() === 'pgsql') {
            foreach (['work_schedules' => 'effective_from <= coalesce(effective_to, effective_from)', 'lateness_policies' => 'effective_from <= coalesce(effective_to, effective_from)', 'overtime_policies' => 'effective_from <= coalesce(effective_to, effective_from)',
                'midday_departure_policies' => 'effective_from <= coalesce(effective_to, effective_from)', 'hourly_policies' => 'effective_from <= coalesce(effective_to, effective_from)', 'employee_work_assignments' => 'effective_from <= coalesce(effective_to, effective_from)',
                'employee_work_settings' => 'effective_from <= coalesce(effective_to, effective_from)', 'employee_overtime_multipliers' => 'effective_from <= coalesce(effective_to, effective_from)'] as $tbl => $ck) {
                DB::statement("ALTER TABLE $tbl ADD CONSTRAINT {$tbl}_dates_ck CHECK ($ck)");
            }
            DB::statement("ALTER TABLE work_schedules ADD CONSTRAINT ws_values_ck CHECK (daily_minutes BETWEEN 1 AND 1440 AND break_minutes < daily_minutes AND kind IN ('standard','temporary') AND attendance_type IN ('fixed','flexible') AND (kind = 'standard' OR NOT is_default) AND (attendance_type = 'flexible' OR earliest_start_time IS NULL))");
            DB::statement("ALTER TABLE lateness_policies ADD CONSTRAINT lp_values_ck CHECK (multiplier_applies_to IN ('entire','excess'))");
            DB::statement('ALTER TABLE lateness_policy_tiers ADD CONSTRAINT lpt_values_ck CHECK (multiplier > 0 AND (to_minutes IS NULL OR to_minutes >= from_minutes))');
            DB::statement("ALTER TABLE overtime_policies ADD CONSTRAINT ot_values_ck CHECK (rounding_interval_minutes BETWEEN 1 AND 60 AND comp_rounding_interval_minutes BETWEEN 1 AND 60 AND rounding_method IN ('nearest','up','down') AND comp_rounding_method IN ('nearest','up','down'))");
            DB::statement("ALTER TABLE midday_departure_policies ADD CONSTRAINT md_values_ck CHECK (settlement_order IN ('c,o,p','o,c,p','c,p','o,p','p'))");
            DB::statement("ALTER TABLE hourly_policies ADD CONSTRAINT hp_values_ck CHECK (rounding_interval_minutes BETWEEN 1 AND 60 AND rounding_method IN ('nearest','up','down'))");
            DB::statement("ALTER TABLE employee_work_settings ADD CONSTRAINT ews_values_ck CHECK (payment_basis IN ('monthly','hourly') AND (payment_basis = 'hourly' OR hourly_eligible_start IS NULL))");
            DB::statement('ALTER TABLE employee_overtime_multipliers ADD CONSTRAINT eom_values_ck CHECK (multiplier > 0 AND multiplier <= 9.999)');
            $gist = DB::selectOne("select 1 as ok from pg_available_extensions where name = 'btree_gist'");
            if ($gist) {
                DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
                $w = "daterange(effective_from, coalesce(effective_to + 1, 'infinity'::date), '[)')";
                // No ambiguous overlap: one effective row per tenant (versioned policies) or per employee (assignments and employee settings) on any date.
                foreach (['lateness_policies', 'overtime_policies', 'midday_departure_policies', 'hourly_policies'] as $tbl) {
                    DB::statement("ALTER TABLE $tbl ADD CONSTRAINT {$tbl}_no_overlap EXCLUDE USING gist (company_id WITH =, $w WITH &&)");
                }
                foreach (['employee_work_settings', 'employee_overtime_multipliers'] as $tbl) {
                    DB::statement("ALTER TABLE $tbl ADD CONSTRAINT {$tbl}_no_overlap EXCLUDE USING gist (company_id WITH =, employee_id WITH =, $w WITH &&)");
                }
                DB::statement("ALTER TABLE employee_work_assignments ADD CONSTRAINT employee_work_assignments_no_overlap EXCLUDE USING gist (company_id WITH =, employee_id WITH =, $w WITH &&)");
                DB::statement("ALTER TABLE work_schedules ADD CONSTRAINT ws_one_default_overlap EXCLUDE USING gist (company_id WITH =, $w WITH &&) WHERE (is_active AND is_default)");
                DB::statement("ALTER TABLE work_schedules ADD CONSTRAINT ws_one_temporary_overlap EXCLUDE USING gist (company_id WITH =, $w WITH &&) WHERE (is_active AND kind = 'temporary')");
            } else {
                // PostgreSQL contrib extension btree_gist is required for database-level overlap protection. Without it the service still refuses overlaps, but the database does not.
                fwrite(STDERR, "WARNING: btree_gist is not available. Work policy overlap constraints were NOT created; overlap protection is application-level only.\n");
            }
        }
    }

    public function down(): void
    {
        Schema::table('company_holidays', function (Blueprint $t) {
            $t->dropColumn(['name_ar', 'is_active']);
        });
        foreach (['employee_overtime_multipliers', 'employee_work_settings', 'employee_work_assignments', 'hourly_policies', 'midday_departure_policies', 'overtime_policies', 'lateness_policy_tiers', 'lateness_policies', 'work_schedules'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
