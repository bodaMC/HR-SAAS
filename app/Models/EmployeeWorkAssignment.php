<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 3.6 work policy record. Always queried with an explicit company_id filter by App\WorkPolicies\WorkPolicyService. */
class EmployeeWorkAssignment extends Model
{
    protected $table = 'employee_work_assignments';

    protected $guarded = ['id', 'company_id'];
}
