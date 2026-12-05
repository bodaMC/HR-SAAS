<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** An effective-dated On Leave or Suspended period. Entitlement uses these, never the employee's current status. */
class EmployeeStatusInterval extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d', 'voided_at' => 'datetime'];
    }

    /** Active intervals of the given statuses that overlap [from, until). */
    public static function overlapping(int $companyId, int $employeeId, array $statuses, string $from, string $until)
    {
        return static::where('company_id', $companyId)->where('employee_id', $employeeId)->whereNull('voided_at')->whereIn('status', $statuses)
            ->where('effective_from', '<', $until)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $from))->orderBy('effective_from')->get();
    }
}
