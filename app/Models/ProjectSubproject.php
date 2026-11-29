<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 3.5 project record. Always queried with an explicit company_id filter by App\Projects\ProjectService (no implicit tenant scope, so locked reads stay predictable). */
class ProjectSubproject extends Model
{
    protected $table = 'project_subprojects';

    protected $guarded = ['id', 'company_id'];
}
