<?php

namespace App\Models;

use App\Approval\ApprovalRoutingMode;
use App\Approval\ApprovalStepCondition;
use App\Tenancy\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4.1.B: the tenant's configured sequential approval route for one request type.
 *
 * A route exists only when the tenant saved one. No route means the request type keeps its previous behaviour,
 * so an untouched tenant is unaffected by this phase.
 */
class ApprovalRoute extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'request_type',
        'department_id',
        'routing_classification',
        'source',
        'substitute_exempt_leave_type_ids',
        'reminders_enabled',
        'reminder_after_hours',
        'reminder_repeat_hours',
        'updated_by',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'retired_at' => 'datetime',
            'substitute_exempt_leave_type_ids' => 'array',
            'reminders_enabled' => 'boolean',
            'reminder_after_hours' => 'integer',
            'reminder_repeat_hours' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ApprovalRoute $route) {
            if (empty($route->uuid)) {
                $route->uuid = Str::uuid()->toString();
            }
        });
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalRouteStep::class)->orderBy('step_order');
    }

    public function scopeCurrent(Builder $query): void
    {
        if (Schema::hasColumn('approval_routes', 'retired_at')) {
            $query->whereNull('retired_at');
        }
    }

    /**
     * The route that applies to one request type, for one department when one is given.
     *
     * A department override wins over the tenant default. A tenant that configured no override keeps its
     * default, and a tenant that configured neither keeps the previous behaviour of the request type.
     */
    public static function forType(int $companyId, string $requestType, ?int $departmentId = null): ?self
    {
        $base = fn () => self::withoutGlobalScopes()
            ->current()
            ->where('company_id', $companyId)
            ->where('request_type', $requestType);

        if ($departmentId !== null) {
            $override = $base()->where('department_id', $departmentId)->first();
            if ($override) {
                return $override;
            }
        }

        $route = $base()->whereNull('department_id')->first();
        if (! $route && Schema::hasColumn('approval_routes', 'retired_at') && self::withoutGlobalScopes()->where('company_id', $companyId)->where('request_type', $requestType)
            ->whereNull('department_id')->whereNotNull('retired_at')->exists()) {
            throw ValidationException::withMessages(['route' => ['A replacement approval route must be saved before new submissions.']]);
        }

        return $route;
    }

    /**
     * Whether project manager approval is mandatory under this route.
     *
     * An explicit classification wins; otherwise it is derived from the route's own steps, so a route saved
     * before this setting existed keeps the behaviour it was saved with.
     */
    public function classification(): string
    {
        if (in_array($this->routing_classification, ApprovalRoutingMode::CLASSIFICATIONS, true)) {
            return (string) $this->routing_classification;
        }

        return ApprovalRoutingMode::classifyFromSteps($this->steps->map(fn (ApprovalRouteStep $step) => ['source' => $step->source])->all());
    }

    /** The named mode these steps correspond to, or custom. */
    public function mode(): string
    {
        return ApprovalRoutingMode::ofSteps(
            $this->steps->map(fn (ApprovalRouteStep $step) => ['source' => $step->source, 'conditions' => $step->conditions ?: [ApprovalStepCondition::ALWAYS]])->all(),
            (string) $this->request_type,
        );
    }
}
