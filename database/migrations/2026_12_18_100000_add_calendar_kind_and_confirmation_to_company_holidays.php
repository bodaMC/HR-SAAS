<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** D08: the company calendar also carries Ramadan windows. Existing rows stay ordinary, confirmed holidays. */
    public function up(): void
    {
        Schema::table('company_holidays', function (Blueprint $t) {
            $t->string('kind', 16)->default('holiday')->after('name_ar');
            $t->string('confirmation_status', 16)->default('confirmed')->after('kind');
            $t->timestamp('confirmed_at')->nullable()->after('confirmation_status');
            $t->unsignedBigInteger('confirmed_by')->nullable()->after('confirmed_at');
            $t->index(['company_id', 'kind', 'year']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE company_holidays ADD CONSTRAINT company_holidays_kind_check CHECK (kind IN ('holiday','ramadan'))");
            DB::statement("ALTER TABLE company_holidays ADD CONSTRAINT company_holidays_confirmation_check CHECK (confirmation_status IN ('tentative','confirmed'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE company_holidays DROP CONSTRAINT IF EXISTS company_holidays_kind_check');
            DB::statement('ALTER TABLE company_holidays DROP CONSTRAINT IF EXISTS company_holidays_confirmation_check');
        }
        Schema::table('company_holidays', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'kind', 'year']);
            $t->dropColumn(['kind', 'confirmation_status', 'confirmed_at', 'confirmed_by']);
        });
    }
};
