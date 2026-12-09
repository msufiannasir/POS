<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * Bulk Product Import audit row. Company-scoped like every other tenant model
 * so a shop only ever sees its own import history.
 */
class ProductImport extends Model
{
    use BelongsToCompany;

    protected $table = 'product_imports';

    protected $fillable = [
        'company_id', 'user_id', 'warehouse_id',
        'original_filename', 'mime', 'row_count',
        'mode', 'match_key', 'stock_mode',
        'created_count', 'updated_count', 'skipped_count', 'error_count',
        'status', 'error_report_path', 'mapping',
    ];

    protected $casts = [
        'row_count'     => 'integer',
        'created_count' => 'integer',
        'updated_count' => 'integer',
        'skipped_count' => 'integer',
        'error_count'   => 'integer',
        'mapping'       => 'array',
    ];
}
