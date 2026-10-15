<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class PosSetting extends Model
{
    use BelongsToCompany;


    protected $fillable = [
        'note_customer', 'show_note', 'show_barcode', 'show_discount', 'show_customer',
         'show_email','show_phone','show_address','is_printable','show_Warehouse','products_per_page',
         'invoice_paper_size','print_font_size',
         'payqr_enabled','payqr_easypaisa','payqr_jazzcash','payqr_bank','payqr_raast','payqr_default_method',
         'payqr_easypaisa_img','payqr_jazzcash_img','payqr_bank_img','payqr_raast_img'
    ];

    protected $casts = [
        'show_note' => 'integer',
        'show_barcode' => 'integer',
        'show_discount' => 'integer',
        'show_customer' => 'integer',
        'show_Warehouse' => 'integer',
        'show_email' => 'integer',
        'show_phone' => 'integer',
        'show_address' => 'integer',
        'is_printable' => 'integer',
        'products_per_page' => 'integer',
        'payqr_enabled' => 'integer',
    ];

    // Mirrors the column defaults in the create_pos_settings migration and the
    // add_is_printable / show_warehouse / add_products_per_page migrations.
    const DEFAULTS = [
        'note_customer' => 'Thank You For Shopping With Us . Please Come Again',
        'show_note' => 1,
        'show_barcode' => 1,
        'show_discount' => 1,
        'show_customer' => 1,
        'show_Warehouse' => 1,
        'show_email' => 1,
        'show_phone' => 1,
        'show_address' => 1,
        'is_printable' => 1,
        'products_per_page' => 8,
        'invoice_paper_size' => 'A4',
        'print_font_size' => 'normal',
        'payqr_enabled' => 0,
        'payqr_easypaisa' => null,
        'payqr_jazzcash' => null,
        'payqr_bank' => null,
        'payqr_raast' => null,
        'payqr_default_method' => 'easypaisa',
        'payqr_easypaisa_img' => null,
        'payqr_jazzcash_img' => null,
        'payqr_bank_img' => null,
        'payqr_raast_img' => null,
    ];

    // The single settings row, or an unsaved instance carrying the defaults when
    // that row is missing or soft-deleted. Never returns null, so callers can
    // read attributes off it directly.
    public static function current()
    {
        $pos_setting = static::where('deleted_at', '=', null)->first();

        return $pos_setting ?: new static(static::DEFAULTS);
    }

    // Same, but always persisted, so the caller gets a row with an id. The settings
    // screen needs one, because it saves via PUT pos_settings/{id}. A soft-deleted
    // row is restored rather than replaced, keeping whatever note_customer and
    // toggles the shop had configured; only an empty table falls back to defaults.
    public static function currentOrCreate()
    {
        $pos_setting = static::where('deleted_at', '=', null)->first();

        if ($pos_setting) {
            return $pos_setting;
        }

        $trashed = static::whereNotNull('deleted_at')
            ->orderBy('deleted_at', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        if ($trashed) {
            // Assigned directly: deleted_at is not fillable, so update() would drop it.
            $trashed->deleted_at = null;
            $trashed->save();

            return $trashed;
        }

        return static::create(static::DEFAULTS);
    }

}
