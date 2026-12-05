<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** D16: a reviewed, tenant-scoped cutover gate and per-employee opening coverage. Nothing is activated or granted by this migration. */
    public function up(): void
    {
        Schema::create('balance_cutovers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained('companies')->onDelete('restrict');
            $t->date('cutover_date');
            $t->string('reason', 1000);
            $t->unsignedBigInteger('activated_by');
            $t->timestamp('activated_at');
            $t->timestamps();
        });
        Schema::create('balance_cutover_coverage', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained('companies')->onDelete('restrict');
            $t->foreignId('employee_id')->constrained('employees')->onDelete('restrict');
            $t->string('source', 24); // opening_import | reviewed_start
            $t->string('reason', 1000)->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'employee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balance_cutover_coverage');
        Schema::dropIfExists('balance_cutovers');
    }
};
