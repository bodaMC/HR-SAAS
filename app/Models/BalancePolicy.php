<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Database\Factories\BalancePolicyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BalancePolicy extends Model
{
    /** @use HasFactory<BalancePolicyFactory> */
    use BelongsToCompany, HasFactory;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['rules' => 'array', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d', 'previous_effective_to' => 'date:Y-m-d', 'cancelled_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $policy) => $policy->uuid ??= (string) Str::uuid());
    }
}
