<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Durable, deduplicated work items for accounting that needs a reviewed correction (F5, C2-C4). */
    public function up(): void
    {
        Schema::create('balance_review_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->foreign(['company_id', 'employee_id'])->references(['company_id', 'id'])->on('employees')->restrictOnDelete();
            $table->unsignedBigInteger('balance_policy_id')->nullable();
            $table->foreign(['company_id', 'balance_policy_id'])->references(['company_id', 'id'])->on('balance_policies')->restrictOnDelete();
            $table->string('kind', 60);
            $table->string('subject_key', 190);
            $table->string('status', 20)->default('open');
            $table->unsignedSmallInteger('year')->nullable();
            $table->json('detail')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'subject_key']);
            $table->index(['company_id', 'status', 'kind']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Review items are accounting history; use reviewed forward recovery.');
    }
};
