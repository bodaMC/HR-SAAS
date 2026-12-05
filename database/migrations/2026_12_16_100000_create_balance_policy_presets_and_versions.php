<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('policy_presets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('key', 80);
            $table->string('name');
            $table->string('name_ar')->nullable();
            $table->string('template_key', 80)->nullable();
            $table->unsignedInteger('template_version')->default(1);
            $table->json('base_rules');
            $table->json('rules');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->unique(['company_id', 'key']);
            $table->unique(['company_id', 'id']);
        });
        Schema::create('balance_policies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('policy_preset_id');
            $table->foreign(['company_id', 'policy_preset_id'])->references(['company_id', 'id'])->on('policy_presets')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->json('rules');
            $table->string('rules_hash', 64);
            $table->unsignedInteger('preset_version');
            $table->unsignedBigInteger('previous_policy_id')->nullable();
            $table->date('previous_effective_to')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('reason', 1000);
            $table->timestamps();
            $table->index(['company_id', 'effective_from']);
            $table->unique(['company_id', 'id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE balance_policies ADD CONSTRAINT balance_policy_dates_ck CHECK (effective_to IS NULL OR effective_from <= effective_to)');
            DB::statement("ALTER TABLE balance_policies ADD CONSTRAINT balance_policy_no_overlap EXCLUDE USING gist (company_id WITH =, daterange(effective_from, effective_to, '[]') WITH &&) WHERE (cancelled_at IS NULL)");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('balance_policies')->exists()) {
            throw new RuntimeException('Balance policy history exists; use a reviewed forward migration.');
        }
        Schema::dropIfExists('balance_policies');
        Schema::dropIfExists('policy_presets');
    }
};
