<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3.5 FINAL V2: links assignments to the exact lifecycle event that ended them (no timestamp matching) and lets lifecycle events describe a
 * subproject or phase. Additive only: nullable columns and indexes. Rolling back drops only these columns and is safe at any time
 * (the links are then lost, so selective restore is unavailable until they are written again; no assignment row is removed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_transitions', function (Blueprint $t) {
            $t->string('scope_type', 20)->nullable()->after('project_id');
            $t->unsignedBigInteger('scope_id')->nullable()->after('scope_type');
            $t->index(['company_id', 'project_id', 'scope_type', 'scope_id'], 'ptrans_scope_idx');
        });
        Schema::table('project_assignments', function (Blueprint $t) {
            $t->unsignedBigInteger('end_event_id')->nullable()->after('end_reason');
            $t->index(['company_id', 'project_id', 'end_event_id'], 'pasg_end_event_idx');
        });
    }

    public function down(): void
    {
        Schema::table('project_assignments', function (Blueprint $t) {
            $t->dropIndex('pasg_end_event_idx');
            $t->dropColumn('end_event_id');
        });
        Schema::table('project_transitions', function (Blueprint $t) {
            $t->dropIndex('ptrans_scope_idx');
            $t->dropColumn(['scope_type', 'scope_id']);
        });
    }
};
