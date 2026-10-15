<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per product a customer checked on the public price-check page (/cp).
 *
 * Written from a PUBLIC (unauthenticated) context, so it carries an explicit company_id and does
 * NOT use the tenant global scope — reads filter by company_id directly. Anonymous: the only
 * grouping key is a per-device session id generated in the browser (no personal data).
 */
class CustomerScan extends Model
{
    public $timestamps = false;

    protected $fillable = ['company_id', 'session_id', 'code', 'product_name', 'price', 'found', 'created_at'];

    protected $casts = [
        'found' => 'boolean',
        'price' => 'float',
    ];

    /** Best-effort log of one customer price check. Never throws into the request. */
    public static function record($companyId, ?string $sid, string $code, ?string $name, $price, bool $found): void
    {
        try {
            if (!$companyId) return;
            static::create([
                'company_id'   => (int) $companyId,
                'session_id'   => $sid ? substr($sid, 0, 64) : null,
                'code'         => substr($code, 0, 190),
                'product_name' => $name ? substr($name, 0, 190) : null,
                'price'        => $found ? $price : null,
                'found'        => $found,
                'created_at'   => now(),
            ]);
        } catch (\Throwable $e) {
            // Logging must never break a customer's price check.
        }
    }
}
