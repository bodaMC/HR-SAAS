<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * New workflows retain the submission actor. Existing approval history stays intact.
     */
    public function up(): void
    {
        Schema::table('approval_workflows', function (Blueprint $table) {
            $table->foreignId('submitted_by_user_id')->nullable();
            $table->foreign(['submitted_by_user_id', 'company_id'], 'workflow_submitter_tenant_fk')
                ->references(['id', 'company_id'])->on('users')->restrictOnDelete();
        });
        Schema::table('org_positions', function (Blueprint $table) {
            $table->boolean('executive_leave_recording')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('approval_workflows', function (Blueprint $table) {
            // The composite key is named explicitly. SQLite cannot drop a foreign key by name, so there the key is
            // named by its columns and the table is rebuilt, which is how that driver reverses any foreign key.
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->dropForeign(['submitted_by_user_id', 'company_id']);
            } else {
                $table->dropForeign('workflow_submitter_tenant_fk');
            }
            $table->dropColumn('submitted_by_user_id');
        });
        Schema::table('org_positions', function (Blueprint $table) {
            $table->dropColumn('executive_leave_recording');
        });
    }
};
