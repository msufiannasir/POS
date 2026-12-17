<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The single platform OneDrive connection (central M365 Business account).
 *
 * Tokens use the `encrypted` cast so they are written/read transparently but stored ciphertext —
 * a DB dump (or our own backups!) never leaks a usable Graph token.
 */
class OneDriveConnection extends Model
{
    protected $table = 'onedrive_connections';

    protected $guarded = [];

    protected $casts = [
        'access_token'  => 'encrypted',
        'refresh_token' => 'encrypted',
        'expires_at'    => 'datetime',
        'connected_at'  => 'datetime',
    ];

    /** The active connection (we keep a single row; newest wins). */
    public static function current(): ?self
    {
        return static::query()->orderByDesc('id')->first();
    }
}
