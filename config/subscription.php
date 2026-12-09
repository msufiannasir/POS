<?php

/*
|--------------------------------------------------------------------------
| Subscription enforcement (SaaS command center, Phase 3)
|--------------------------------------------------------------------------
| Expiry enforcement is OFF by default (shadow mode): the app LOGS when it would
| have locked a shop but does not actually block it. Flip SUBSCRIPTION_ENFORCE=true
| (then `php artisan config:cache`) once you've soaked the logs and are confident.
|
|   - enforce     : master kill-switch. false = shadow/soak (log only). true = really lock.
|   - grace_days  : days AFTER subscription_ends_at a shop still works (status 'grace', warns).
|                   Only past this window does a shop become 'expired' (lockable).
|   - lock_mode   : 'block'     = block everything (hard lock, must renew/reconnect)
|                   'read_only' = allow reads, block writes (POST/PUT/PATCH/DELETE)
*/

return [
    'enforce'    => env('SUBSCRIPTION_ENFORCE', false),
    'grace_days' => (int) env('SUBSCRIPTION_GRACE_DAYS', 7),
    'lock_mode'  => env('SUBSCRIPTION_LOCK_MODE', 'block'),
];
