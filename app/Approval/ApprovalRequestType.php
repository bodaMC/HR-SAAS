<?php

namespace App\Approval;

/**
 * Phase 4.1.B: the request types a tenant can configure a sequential approval route for.
 *
 * Only LEAVE and PERMISSION have a submission path in this phase. The remaining types are configured now
 * because the approved routing for them is known, and their modules arrive in later phases (4.2 leave detail,
 * 4.4 overtime, 4.5 missions and departure). A configured route for a type that cannot be submitted yet is
 * stored and validated, never executed.
 */
final class ApprovalRequestType
{
    public const LEAVE = 'leave';

    public const PERMISSION = 'permission';

    public const EXECUTIVE_LEAVE = 'executive_leave';

    public const OVERTIME = 'overtime';

    public const BUSINESS_MISSION = 'business_mission';

    public const MIDDAY_DEPARTURE = 'midday_departure';

    /** @var list<string> */
    public const ALL = [
        self::LEAVE, self::PERMISSION, self::EXECUTIVE_LEAVE,
        self::OVERTIME, self::BUSINESS_MISSION, self::MIDDAY_DEPARTURE,
    ];

    /** Types whose submission path exists today. */
    public const LIVE = [self::LEAVE, self::PERMISSION];

    public static function isLive(string $type): bool
    {
        return in_array($type, self::LIVE, true);
    }

    public static function isKnown(string $type): bool
    {
        return in_array($type, self::ALL, true);
    }
}
