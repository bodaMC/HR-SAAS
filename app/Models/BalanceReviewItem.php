<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** An actionable, deduplicated accounting issue. Never stores salary or other private detail. */
class BalanceReviewItem extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['detail' => 'array', 'last_seen_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    /** Open or refresh one issue per (company, subject key); a repeat only counts the occurrence. */
    public static function raise(int $companyId, string $kind, string $subjectKey, array $detail = [], ?int $employeeId = null, ?int $year = null, ?int $policyId = null): self
    {
        $item = static::where('company_id', $companyId)->where('subject_key', $subjectKey)->lockForUpdate()->first();
        if ($item) {
            $item->update(['status' => 'open', 'resolved_at' => null, 'occurrences' => $item->occurrences + 1, 'last_seen_at' => now(), 'detail' => $detail]);

            return $item;
        }

        return static::create(['company_id' => $companyId, 'employee_id' => $employeeId, 'balance_policy_id' => $policyId, 'kind' => $kind, 'subject_key' => $subjectKey,
            'status' => 'open', 'year' => $year, 'detail' => $detail, 'last_seen_at' => now()]);
    }

    public static function resolveKey(int $companyId, string $subjectKey, ?int $userId, string $note): void
    {
        static::where('company_id', $companyId)->where('subject_key', $subjectKey)->where('status', 'open')
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by' => $userId, 'resolution_note' => $note]);
    }
}
