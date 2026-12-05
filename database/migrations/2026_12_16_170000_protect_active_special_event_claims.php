<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("CREATE UNIQUE INDEX leave_event_once_active ON leave_requests (company_id, employee_id, leave_type_id, special_event_date) WHERE special_event_date IS NOT NULL AND status IN ('pending','approved') AND deleted_at IS NULL");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS leave_event_once_active');
    }
};
