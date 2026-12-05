<?php

$common = ['working_days' => [0, 1, 2, 3, 4], 'attendance_type' => 'flexible', 'break_minutes' => 0];

return [
    'standard' => $common + ['name' => 'Misrconsult standard schedule', 'name_ar' => 'جدول مصر كونسلت المعتاد',
        'kind' => 'standard', 'is_default' => true, 'start_time' => '08:30', 'earliest_start_time' => '07:30', 'daily_minutes' => 540],
    'ramadan' => $common + ['name' => 'Misrconsult Ramadan schedule', 'name_ar' => 'جدول مصر كونسلت في رمضان',
        'kind' => 'temporary', 'is_default' => false, 'start_time' => '08:30', 'earliest_start_time' => '08:00', 'daily_minutes' => 390],
];
