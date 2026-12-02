<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Phase 4.1.B: one ordered step of a configured approval route.
 *
 * The step stores the RULE (source, optional configured position or employee, conditions). The approver is
 * resolved per submission and never stored here.
 */
class ApprovalRouteStep extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'approval_route_id',
        'step_order',
        'source',
        'position_id',
        'employee_id',
        'conditions',
        'allow_alternative',
    ];

    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'conditions' => 'array',
            'allow_alternative' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ApprovalRouteStep $step) {
            if (empty($step->uuid)) {
                $step->uuid = Str::uuid()->toString();
            }
        });
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(ApprovalRoute::class, 'approval_route_id');
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(OrgPosition::class, 'position_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
