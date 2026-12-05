<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Database\Factories\BalanceMovementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BalanceMovement extends Model
{
    /** @use HasFactory<BalanceMovementFactory> */
    use BelongsToCompany, HasFactory;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:12', 'metadata' => 'array', 'effective_date' => 'date', 'covered_from' => 'date', 'covered_to' => 'date'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $row) => $row->uuid ??= (string) Str::uuid());
        static::updating(fn () => throw new \LogicException('Balance movements are immutable; record a compensating movement.'));
        static::deleting(fn () => throw new \LogicException('Balance movements are permanent history.'));
    }
}
