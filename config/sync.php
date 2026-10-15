<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sync role
    |--------------------------------------------------------------------------
    | 'cloud'   — the central online server (default). Captures NOTHING; it is
    |             the authoritative target that desktop installs push up to.
    | 'desktop' — a downloaded Windows install running on a shop PC against its
    |             own LOCAL database. Every transaction it makes is also recorded
    |             into the `sync_outbox` table, then pushed to the cloud by the
    |             `sync:push` command whenever internet is available.
    */
    'role' => env('SYNC_ROLE', 'cloud'),

    /*
    |--------------------------------------------------------------------------
    | Cloud target (desktop only)
    |--------------------------------------------------------------------------
    | Where a desktop install pushes its queued operations. base_url is the
    | root of the central server (e.g. https://techsolspos.techsolsint.com);
    | token is a Passport bearer token for THIS shop's cloud account, written
    | into the install during activation. The cloud authenticates the push with
    | its normal auth:api guard and binds the shop's company from that token.
    */
    'base_url' => env('CLOUD_SYNC_BASE_URL', ''),
    'token'    => env('CLOUD_SYNC_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Push tuning
    |--------------------------------------------------------------------------
    */
    'batch'        => (int) env('SYNC_BATCH', 100),
    'max_attempts' => (int) env('SYNC_MAX_ATTEMPTS', 10),

];
