<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * R4 finding 2: an operation key is bound to one canonical request.
     *
     * The hash covers the employee, the year, the whole number of days, the reason and the key. A retry that changes any
     * of them is refused instead of being answered with the original result or posting another day. Nullable: a
     * conversion posted before this column existed is still readable, and is only replayed when the whole shape matches.
     */
    public function up(): void
    {
        Schema::table('compensatory_conversions', function (Blueprint $table) {
            $table->string('request_hash', 64)->nullable()->after('source_key');
        });
    }

    public function down(): void
    {
        Schema::table('compensatory_conversions', function (Blueprint $table) {
            $table->dropColumn('request_hash');
        });
    }
};
