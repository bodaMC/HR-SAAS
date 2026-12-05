<?php

$starter = [
    'eligible_payment_bases' => ['monthly'],
    // D04: statuses that stop NEW grants (tenant-editable subset of on_leave, suspended). Empty means all non-terminated statuses earn.
    'entitlement_non_earning_statuses' => [],
    'annual_first_year_days' => '0', 'annual_standard_days' => '0', 'annual_qualified_days' => '0',
    'annual_grant_strategy' => 'calendar_segments', 'annual_carry_limit_days' => null, 'annual_carry_expiry_months' => null,
    'qualification_age_years' => 50, 'qualification_insurance_years' => 10, 'qualification_date_basis' => null,
    'casual_cap_days' => '0', 'sick_annual_days' => '0', 'sick_excess_factor' => '0',
    'sick_grant_timing' => null, 'sick_settlement_order' => null,
    'annual_saturday_threshold_workdays' => 5, 'annual_excluded_weekdays' => [5],
    'early_service_months' => 3, 'early_service_date_basis' => null,
    'early_service_mode' => 'warning', 'holiday_adjacency_mode' => 'warning',
    'insufficient_annual_mode' => 'warning', 'casual_cap_mode' => 'warning',
    'special_grants' => [], 'special_day_basis' => null,
    // R4 finding 4: the owner-approved conversion ratio (Misrconsult 540 minutes per annual leave day). Null means
    // the tenant has not set one and the effective scheduled workday applies, which is the pre-decision behaviour.
    'compensatory_conversion_minutes' => null,
    'regular_minutes' => 0, 'regular_durations' => [60, 120], 'other_permission_min_minutes' => 30,
    'mixed_component_rule' => null,
    'permission_source_order' => ['regular', 'compensatory', 'overtime', 'deduction'],
    'permission_rates' => ['regular' => '1', 'compensatory' => '1', 'overtime' => '1', 'deduction' => '1'],
    'medical_permission_enabled' => false, 'ramadan_mode' => 'strict', 'ramadan_windows' => [],
    'compensatory_credit_factor' => '1', 'compensatory_expiry_months' => null, 'overtime_minutes_basis' => null,
    'ordinary_absence_factor' => '1', 'admin_deduction_units' => ['days', 'minutes'], 'reward_units' => ['currency'],
    'notify_manual_adjustments' => false, 'notify_imports' => false, 'notify_admin_awards' => null,
    'import_schema_confirmed' => false,
];

return [
    'version' => 3,
    // These are configuration templates. Calculators never select a rule by tenant name or company id.
    'templates' => [
        'general' => ['version' => 1, 'name' => 'General starter', 'name_ar' => 'إعداد عام مبدئي', 'rules' => $starter],
        // R01/P-01: the reference template now carries every rule the owner has already decided (D08, D11, D13, D14,
        // D15). Official calendar dates and the live cutover date stay tenant readiness inputs, not template values.
        'misrconsult' => ['version' => 3, 'name' => 'Misrconsult approved reference', 'name_ar' => 'سياسات مصر كونسلت المعتمدة', 'rules' => array_replace($starter, [
            'annual_first_year_days' => '15', 'annual_standard_days' => '21', 'annual_qualified_days' => '30',
            'qualification_date_basis' => 'explicit_qualification_date', 'early_service_date_basis' => 'requested_date',
            'casual_cap_days' => '7', 'sick_annual_days' => '7', 'sick_excess_factor' => '0.25', 'regular_minutes' => 120,
            'special_grants' => ['marriage' => 2, 'child_birth' => 1, 'parent_death' => 1, 'child_death' => 1, 'spouse_death' => 1, 'sibling_death' => 1],
            // D11: seven days on 1 January, proportional remaining-year entitlement at hire, year-end settlement from
            // available annual first and payroll for the remainder.
            'sick_grant_timing' => 'annual_prorated', 'sick_settlement_order' => 'before_carryover',
            // D13: special event grants are counted in working days.
            'special_day_basis' => 'working',
            // D14: mixed non-free sources settle per source with an aggregate minimum of 30 minutes and strict 60/120 free slots.
            'mixed_component_rule' => 'per_source_minimum', 'other_permission_min_minutes' => 30, 'regular_durations' => [60, 120],
            // D15: approved unpaid overtime is tracked in raw approved minutes; finance alone values it.
            'overtime_minutes_basis' => 'approved_unpaid_raw_minutes',
        ])],
    ],
    'open_decisions' => [
        // Settled by D09 and D10 respectively; kept out of the open list so readiness is not read as incomplete.
        'notify_admin_awards' => 'Notifications for new administrative rewards/penalties',
    ],
    // Existing effective-dated policy families stay authoritative; presets do not duplicate their histories.
    'existing_policy_references' => ['work_schedules', 'employee_work_assignments', 'employee_work_settings', 'lateness_policies', 'overtime_policies', 'midday_departure_policies', 'hourly_policies', 'approval_routes'],
];
