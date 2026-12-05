<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * R11/D13: the identity of a special event is the event date together with the evidence that proves it, not the date
     * alone. Two independently evidenced eligible events on the same day are therefore two claims, while a retry of the
     * same event (same evidence) still collides at the database, so no concurrency path can grant it twice.
     */
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS leave_event_once_active');
        DB::statement("CREATE UNIQUE INDEX leave_event_once_active ON leave_requests (company_id, employee_id, leave_type_id, special_event_date, COALESCE(evidence_reference, '')) WHERE special_event_date IS NOT NULL AND status IN ('pending','approved') AND deleted_at IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS leave_event_once_active');
        DB::statement("CREATE UNIQUE INDEX leave_event_once_active ON leave_requests (company_id, employee_id, leave_type_id, special_event_date) WHERE special_event_date IS NOT NULL AND status IN ('pending','approved') AND deleted_at IS NULL");
    }
};
