<?php

namespace App\Models;

use App\Tenancy\Traits\BelongsToCompany;
use Database\Factories\PolicyPresetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PolicyPreset extends Model
{
    /** @use HasFactory<PolicyPresetFactory> */
    use BelongsToCompany, HasFactory;

    protected $guarded = ['id', 'company_id'];

    protected $attributes = ['is_active' => true, 'template_version' => 1];

    protected function casts(): array
    {
        return ['rules' => 'array', 'base_rules' => 'array', 'is_active' => 'boolean', 'template_version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $preset) => $preset->uuid ??= (string) Str::uuid());
    }
}
