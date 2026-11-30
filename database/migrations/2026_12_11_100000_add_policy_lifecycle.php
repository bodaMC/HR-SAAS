<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['lateness' => 'lateness_policies', 'overtime' => 'overtime_policies', 'midday' => 'midday_departure_policies', 'hourly' => 'hourly_policies'] as $type => $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->timestamp('cancelled_at')->nullable();
                $t->date('original_to')->nullable();
            });
            foreach (DB::table($table)->lazyById() as $row) {
                $snapshot = DB::table('audit_logs')->where('company_id', $row->company_id)->where('action', "work_policy.$type.version_created")->where('auditable_id', $row->id)->value('new_values');
                $values = json_decode($snapshot ?? '', true);
                if (! is_array($values) || ! array_key_exists('effective_to', $values) || ($values['effective_from'] ?? null) !== $row->effective_from) {
                    throw new RuntimeException("Cannot establish original dates for $table row $row->id.");
                }
                DB::table($table)->where('id', $row->id)->update(['original_to' => $values['effective_to']]);
            }
            if (DB::getDriverName() === 'pgsql' && DB::selectOne('select 1 from pg_constraint where conrelid = ?::regclass and conname = ?', [$table, $table.'_no_overlap'])) {
                DB::statement("ALTER TABLE $table DROP CONSTRAINT {$table}_no_overlap");
                DB::statement("ALTER TABLE $table ADD CONSTRAINT {$table}_no_overlap EXCLUDE USING gist (company_id WITH =, daterange(effective_from, effective_to, '[]') WITH &&) WHERE (cancelled_at IS NULL)");
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Policy lifecycle history requires a forward migration.');
    }
};
