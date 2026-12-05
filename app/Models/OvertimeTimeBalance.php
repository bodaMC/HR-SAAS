<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Database\Factories\OvertimeTimeBalanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class OvertimeTimeBalance extends Model
{
    /** @use HasFactory<OvertimeTimeBalanceFactory> */
    use BelongsToCompany, HasFactory;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['earned_minutes' => 'integer', 'used_minutes' => 'integer', 'pending_minutes' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $row) => $row->uuid ??= (string) Str::uuid());
    }

    public function availableMinutes(): int
    {
        return $this->earned_minutes - $this->used_minutes - $this->pending_minutes;
    }
}
