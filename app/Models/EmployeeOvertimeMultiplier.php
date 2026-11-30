<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 3.6 work policy record. Always queried with an explicit company_id filter by App\WorkPolicies\WorkPolicyService. */
class EmployeeOvertimeMultiplier extends Model
{
    protected $table = 'employee_overtime_multipliers';

    protected $guarded = ['id', 'company_id'];
}
