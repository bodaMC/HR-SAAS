<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class CompensatoryBalance extends Model
{
    use BelongsToCompany, HasFactory, SoftDeletes;

    protected $fillable = [
        'employee_id',
        'total_earned_hours',
        'used_as_permission_hours',
        'converted_to_leave_hours',
        'pending_permission_hours',
    ];

    protected function casts(): array
    {
        return [
            'total_earned_hours' => 'decimal:12',
            'used_as_permission_hours' => 'decimal:12',
            'converted_to_leave_hours' => 'decimal:12',
            'pending_permission_hours' => 'decimal:12',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CompensatoryBalance $balance) {
            if (empty($balance->uuid)) {
                $balance->uuid = Str::uuid()->toString();
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function getAvailableHoursAttribute(): float
    {
        return max(0.0, (float) bcround($this->availableExact(), 2));
    }

    public function availableExact(): string
    {
        return bcsub(bcsub(bcsub($this->total_earned_hours, $this->used_as_permission_hours, 12), $this->converted_to_leave_hours, 12), (string) ($this->pending_permission_hours ?? '0'), 12);
    }
}
