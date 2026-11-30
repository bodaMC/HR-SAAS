<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Phase 3.6 work policy record. Always queried with an explicit company_id filter by App\WorkPolicies\WorkPolicyService. */
class OvertimePolicy extends Model
{
    protected $table = 'overtime_policies';

    protected $guarded = ['id', 'company_id'];
}
