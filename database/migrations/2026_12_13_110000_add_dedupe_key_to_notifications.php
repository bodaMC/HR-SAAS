<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
Phase 4.1.D: notification de-duplication.
|
| A nullable key with a per-user unique index. Existing rows keep NULL (NULLs are never equal, so the
| index does not constrain them) and every notification written without a key behaves exactly as before.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('dedupe_key', 191)->nullable();
            $table->unique(['company_id', 'user_id', 'dedupe_key'], 'notifications_dedupe_unique');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique('notifications_dedupe_unique');
            $table->dropColumn('dedupe_key');
        });
    }
};
