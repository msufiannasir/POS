<?php

namespace App\Support;

use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Subscription state + expiry enforcement (SaaS command center, Phase 3).
 *
 * OFFLINE-FIRST SAFE: enforcement is gated by config('subscription.enforce') which defaults OFF
 * (shadow mode — logs the would-be lock, never blocks). The lock is DATE-based with a grace
 * window: a shop keeps working through `grace_days` after subscription_ends_at, then becomes
 * 'expired'. Because the expiry date syncs down to the desktop, an expired shop stays locked
 * until a RENEWED date arrives — which only happens when it reconnects to the cloud. That is
 * exactly "a customer cannot keep using an expired subscription indefinitely without reconnecting".
 *
 * State machine (from the stored dates — no network needed):
 *   none    : no trial/subscription dates set → never locked (back-compat for existing shops)
 *   trial   : is_trial and now <= trial_ends_at
 *   active  : now <= subscription_ends_at
 *   grace   : past subscription_ends_at but within grace_days (works, but warn)
 *   expired : past subscription_ends_at + grace_days (lockable when enforcement is ON)
 */
class Subscription
{
    public static function enforcementEnabled(): bool
    {
        return (bool) config('subscription.enforce', false);
    }

    public static function graceDays(): int
    {
        return (int) config('subscription.grace_days', 7);
    }

    /** The subscription state string for a company. */
    public static function state(Company $company): string
    {
        $now   = Carbon::now();
        $trial = $company->trial_ends_at ? Carbon::parse($company->trial_ends_at) : null;
        $subs  = $company->subscription_ends_at ? Carbon::parse($company->subscription_ends_at) : null;

        // No dates at all → not on an enforced subscription (existing shops keep working).
        if (!$trial && !$subs) {
            return 'none';
        }

        // Active trial takes precedence.
        if (!empty($company->is_trial) && $trial && $now->lte($trial)) {
            return 'trial';
        }

        if ($subs) {
            if ($now->lte($subs)) {
                return 'active';
            }
            // Past the paid period → grace, then expired.
            if ($now->lte((clone $subs)->addDays(self::graceDays()))) {
                return 'grace';
            }
            return 'expired';
        }

        // Trial-only shop whose trial has ended and no paid subscription set.
        if ($trial) {
            if ($now->lte((clone $trial)->addDays(self::graceDays()))) {
                return 'grace';
            }
            return 'expired';
        }

        return 'none';
    }

    /** Should this company be locked right now? (enforcement ON + state expired) */
    public static function shouldLock(Company $company): bool
    {
        return self::enforcementEnabled() && self::state($company) === 'expired';
    }

    /**
     * Shadow-mode hook: when enforcement is OFF but the shop WOULD be locked, log it once so the
     * super-admin can soak the impact before flipping the switch. Returns true if it would lock.
     */
    public static function wouldLock(Company $company): bool
    {
        if (self::state($company) !== 'expired') {
            return false;
        }
        if (!self::enforcementEnabled()) {
            Log::info('[subscription] SHADOW would-lock', [
                'company_id' => $company->id,
                'name'       => $company->name,
                'ends_at'    => (string) $company->subscription_ends_at,
            ]);
        }
        return true;
    }

    /** Display info for the panel / navbar expiry bar. */
    public static function info(Company $company): array
    {
        $state = self::state($company);
        $end   = $company->subscription_ends_at ?: $company->trial_ends_at;
        $daysLeft = null;
        if ($end) {
            $daysLeft = (int) Carbon::now()->startOfDay()->diffInDays(Carbon::parse($end)->startOfDay(), false);
        }
        return [
            'state'      => $state,
            'ends_at'    => $end,
            'days_left'  => $daysLeft,                // negative = days past expiry
            'is_trial'   => (bool) $company->is_trial,
            'locked'     => self::shouldLock($company),
            'enforced'   => self::enforcementEnabled(),
            'grace_days' => self::graceDays(),
        ];
    }
}
