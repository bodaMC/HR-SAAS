<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * UAT-17 (owner decision): casual and sick leave no longer pass through the substitute step; annual leave keeps it.
     * Which leave types skip the substitute step is tenant configuration, so the route can carry the list. A null value
     * means the product default (casual and sick), and existing history is untouched because the setting is read only
     * when a new submission's route is resolved.
     */
    public function up(): void
    {
        Schema::table('approval_routes', function (Blueprint $table) {
            $table->json('substitute_exempt_leave_type_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('approval_routes', function (Blueprint $table) {
            $table->dropColumn('substitute_exempt_leave_type_ids');
        });
    }
};
