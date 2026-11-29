<?php

use App\Projects\ProjectStructureService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Data seed for existing tenants: eight default project roles with English and Arabic labels. Idempotent and insert-only. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $id) {
            ProjectStructureService::ensureDefaults((int) $id);
        }
    }

    public function down(): void
    {
        // Seeded rows are left in place: roles may be referenced by assignments.
    }
};
