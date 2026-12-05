<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * UAT-02 (owner decision): cancelling an import batch must let the corrected file be staged again.
     *
     * The original uniqueness was absolute, so a cancelled batch and its rows kept holding the (company, content hash)
     * and (company, row hash) keys forever, and the corrected re-staging collided with history. Uniqueness is only
     * meaningful for work that is still live: a cancelled batch and a cancelled or already reversed row are history and
     * must not block the correction. Nothing is deleted and no row is rewritten.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE balance_import_batches DROP CONSTRAINT IF EXISTS balance_import_batches_company_id_content_hash_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS balance_import_batches_live_content_hash_unique ON balance_import_batches (company_id, content_hash) WHERE status <> \'cancelled\'');

        DB::statement('ALTER TABLE balance_import_rows DROP CONSTRAINT IF EXISTS balance_import_rows_company_id_row_hash_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS balance_import_rows_live_row_hash_unique ON balance_import_rows (company_id, row_hash) WHERE status NOT IN (\'cancelled\', \'reversed\')');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS balance_import_rows_live_row_hash_unique');
        DB::statement('DROP INDEX IF EXISTS balance_import_batches_live_content_hash_unique');

        // Restoring the absolute constraint fails loudly if live duplicates exist, which is the correct outcome:
        // the operator has to decide which of the duplicates is the real one rather than have it dropped silently.
        DB::statement('ALTER TABLE balance_import_batches ADD CONSTRAINT balance_import_batches_company_id_content_hash_unique UNIQUE (company_id, content_hash)');
        DB::statement('ALTER TABLE balance_import_rows ADD CONSTRAINT balance_import_rows_company_id_row_hash_unique UNIQUE (company_id, row_hash)');
    }
};
