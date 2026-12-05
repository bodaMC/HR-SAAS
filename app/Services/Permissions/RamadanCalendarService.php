<?php

namespace App\Services\Permissions;

use App\Models\BalanceReviewItem;
use App\Services\Notification\WorkflowNotificationService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * D08: Ramadan windows come from the company calendar (kind = ramadan, tentative or confirmed) and from windows
 * stored in a policy version, which HR entered deliberately and which count as confirmed. Dates are never invented.
 */
class RamadanCalendarService
{
    /** Days either side of a tentative window that are held, because the real start and end follow moon sighting. D08: the approved sighting uncertainty is one day. */
    public const TENTATIVE_MARGIN_DAYS = 1;

    /** @return list<array{from:string,to:string,status:string,source:string,id:?int}> */
    public function windows(int $companyId, array $rules): array
    {
        $out = [];
        foreach ($rules['ramadan_windows'] ?? [] as $w) {
            $out[$w['from'].'|'.$w['to']] = ['from' => $w['from'], 'to' => $w['to'], 'status' => 'confirmed', 'source' => 'policy', 'id' => null];
        }
        foreach (DB::table('company_holidays')->where('company_id', $companyId)->where('kind', 'ramadan')->where('is_active', true)->whereNull('deleted_at')->orderBy('start_date')->get() as $h) {
            $key = substr((string) $h->start_date, 0, 10).'|'.substr((string) $h->end_date, 0, 10);
            if (isset($out[$key]) && $h->confirmation_status !== 'confirmed') {
                continue;
            }
            $out[$key] = ['from' => substr((string) $h->start_date, 0, 10), 'to' => substr((string) $h->end_date, 0, 10), 'status' => $h->confirmation_status, 'source' => 'calendar', 'id' => $h->id];
        }

        return array_values($out);
    }

    /** The span used for holds: the window itself when confirmed, widened by the sighting margin when tentative. */
    public function holdSpan(array $window): array
    {
        if ($window['status'] === 'confirmed') {
            return [$window['from'], $window['to']];
        }
        $m = self::TENTATIVE_MARGIN_DAYS;

        return [CarbonImmutable::parse($window['from'])->subDays($m)->toDateString(), CarbonImmutable::parse($window['to'])->addDays($m)->toDateString()];
    }

    /**
     * R05/D08: the Ramadan effect of one date under the current calendar, in one place so that submission, approval and
     * revalidation cannot disagree. A confirmed window blocks its own dates; a tentative one holds the dates it could
     * cover (with the sighting margin) and the months that would share the quota. With no reviewed window for the year
     * at all, strict mode blocks every permission until HR sets one.
     *
     * @return array{blocks:list<array{code:string}>,warnings:list<array{code:string}>,period_from:string,period_to:string}
     */
    public function windowEffects(?int $companyId, array $rules, string $date): array
    {
        $mode = $rules['ramadan_mode'] ?? 'disabled';
        $periodFrom = CarbonImmutable::parse($date)->startOfMonth()->toDateString();
        $periodTo = CarbonImmutable::parse($date)->endOfMonth()->toDateString();
        $blocks = [];
        $warnings = [];
        if ($mode === 'disabled') {
            return ['blocks' => $blocks, 'warnings' => $warnings, 'period_from' => $periodFrom, 'period_to' => $periodTo];
        }
        $companyId ??= app(TenantContext::class)->get()?->id;
        $windows = $companyId ? $this->windows($companyId, $rules)
            : array_map(fn ($w) => $w + ['status' => 'confirmed', 'source' => 'policy', 'id' => null], $rules['ramadan_windows'] ?? []);
        foreach ($windows as $window) {
            [$holdFrom, $holdTo] = $this->holdSpan($window);
            $tentative = $window['status'] !== 'confirmed';
            if ($date >= $holdFrom && $date <= $holdTo) {
                $code = $tentative ? 'permission_ramadan_tentative_hold' : 'permission_ramadan';
                if ($mode === 'strict') {
                    $blocks[] = ['code' => $code];
                } elseif ($mode === 'warning') {
                    $warnings[] = ['code' => $code];
                }
            }
            $fromMonth = substr($window['from'], 0, 7);
            $toMonth = substr($window['to'], 0, 7);
            if ($fromMonth !== $toMonth && in_array(substr($date, 0, 7), [$fromMonth, $toMonth], true)) {
                $periodFrom = CarbonImmutable::parse($window['from'])->startOfMonth()->toDateString();
                $periodTo = CarbonImmutable::parse($window['to'])->endOfMonth()->toDateString();
                if ($tentative && ! ($date >= $holdFrom && $date <= $holdTo)) {
                    $hold = ['code' => 'permission_ramadan_shared_quota_unconfirmed'];
                    $mode === 'strict' ? $blocks[] = $hold : ($mode === 'warning' ? $warnings[] = $hold : null);
                }
            }
        }
        $status = $companyId ? $this->yearStatus($companyId, $rules, (int) substr($date, 0, 4)) : ($windows === [] ? 'missing' : (in_array('confirmed', array_column($windows, 'status'), true) ? 'confirmed' : 'tentative'));
        if ($status === 'missing' && $mode === 'strict') {
            $blocks[] = ['code' => 'permission_ramadan_dates_unconfirmed'];
        }

        return ['blocks' => $blocks, 'warnings' => $warnings, 'period_from' => $periodFrom, 'period_to' => $periodTo];
    }

    /** Readiness of a year: no reviewed window at all, only tentative windows, or confirmed. */
    public function yearStatus(int $companyId, array $rules, int $year): string
    {
        if (($rules['ramadan_mode'] ?? 'disabled') === 'disabled') {
            return 'disabled';
        }
        $years = array_filter($this->windows($companyId, $rules), fn ($w) => (int) substr($w['from'], 0, 4) === $year || (int) substr($w['to'], 0, 4) === $year);
        if ($years === []) {
            return 'missing';
        }

        return in_array('confirmed', array_column($years, 'status'), true) ? 'confirmed' : 'tentative';
    }

    /**
     * Alert HR when the current or next year has no confirmed window. Raises a durable review item that resolves
     * itself once confirmed, and notifies authorized HR through the ordinary notification channel: once when an
     * item first opens, and once per cycle when a resolved item reopens. Nightly re-raises stay silent.
     */
    public function raiseReadiness(int $companyId, array $rules, string $today): array
    {
        $result = [];
        $year = (int) substr($today, 0, 4);
        foreach ([$year, $year + 1] as $y) {
            $status = $this->yearStatus($companyId, $rules, $y);
            $result[$y] = $status;
            $key = "ramadan-readiness:$y";
            if (in_array($status, ['missing', 'tentative'], true)) {
                $previous = BalanceReviewItem::where('company_id', $companyId)->where('subject_key', $key)->first();
                BalanceReviewItem::raise($companyId, 'ramadan_window_unconfirmed', $key, ['year' => $y, 'status' => $status]);
                if (! $previous) {
                    $dedupe = "ramadan-readiness-notify:{$y}";
                } elseif ($previous->status === 'resolved') {
                    $dedupe = "ramadan-readiness-notify:{$y}:reopen:".($previous->resolved_at ? $previous->resolved_at->format('YmdHis') : 'na');
                } else {
                    continue;
                }
                $this->notifyHr($companyId, $y, $status, $dedupe);
            } else {
                BalanceReviewItem::where('company_id', $companyId)->where('subject_key', $key)->where('status', 'open')
                    ->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution_note' => 'Window is confirmed or Ramadan rules are disabled.']);
            }
        }

        return $result;
    }

    /** One deduplicated notification per authorized HR user per raise cycle. */
    private function notifyHr(int $companyId, int $year, string $status, string $dedupe): void
    {
        $recipients = DB::table('user_roles as ur')
            ->join('roles as r', function ($j) {
                $j->on('r.id', '=', 'ur.role_id')->on('r.company_id', '=', 'ur.company_id');
            })
            ->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('users as u', function ($j) {
                $j->on('u.id', '=', 'ur.user_id')->on('u.company_id', '=', 'ur.company_id');
            })
            ->where('ur.company_id', $companyId)->where('u.is_active', true)->where('rp.permission', 'balances.policies.manage')
            ->distinct()->pluck('ur.user_id');
        foreach ($recipients as $userId) {
            app(WorkflowNotificationService::class)->notifyPendingReminder($companyId, (int) $userId,
                'Ramadan window needs review',
                $status === 'missing'
                    ? "No reviewed Ramadan window exists for {$year}; potentially affected permission requests are held until HR reviews the calendar."
                    : "The Ramadan window for {$year} is still tentative; held dates need confirmation after moon sighting.",
                ['year' => $year, 'status' => $status, 'subject_key' => "ramadan-readiness:{$year}"],
                $dedupe.":{$userId}");
        }
    }

    /** Impact of replacing one window with another: requests on the dates that change hands, and months whose shared period changes. */
    public function impact(int $companyId, ?array $old, ?array $new): array
    {
        $dates = [];
        foreach ([$old, $new] as $w) {
            if ($w) {
                $dates[] = [$w['from'], $w['to']];
            }
        }
        $count = function (string $status) use ($companyId, $dates) {
            return DB::table('permission_requests')->where('company_id', $companyId)->where('status', $status)
                ->where(function ($q) use ($dates) {
                    foreach ($dates as [$from, $to]) {
                        $q->orWhereBetween('date', [$from, $to]);
                    }
                })->count();
        };
        $pending = $dates ? $count('pending') : 0;
        $approved = $dates ? $count('approved') : 0;
        $months = [];
        foreach ([$old, $new] as $w) {
            if ($w) {
                $months[substr($w['from'], 0, 7)] = true;
                $months[substr($w['to'], 0, 7)] = true;
            }
        }

        return ['pending_permission_requests' => $pending, 'approved_permission_requests' => $approved, 'months_with_shared_quota' => array_keys($months)];
    }
}
