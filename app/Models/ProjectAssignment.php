<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Phase 3.5 project record. Always queried with an explicit company_id filter by App\Projects\ProjectService (no implicit tenant scope, so locked reads stay predictable). */
class ProjectAssignment extends Model
{
    protected $table = 'project_assignments';

    protected $guarded = ['id', 'company_id'];

    protected $casts = ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'ended_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $m) {
            $m->uuid = $m->uuid ?: Str::uuid()->toString();
        });
    }
}
