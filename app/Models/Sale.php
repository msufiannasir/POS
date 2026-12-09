<?php

namespace App\Models;

use App\Traits\BelongsToCompany;

use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    use BelongsToCompany;

    protected $dates = ['deleted_at'];

    protected $fillable = [
        'date', 'Ref', 'exchange_group', 'is_pos', 'client_id', 'customer_name', 'customer_phone', 'customer_address', 'note', 'engine_no', 'kilometer', 'color', 'chasis_vin', 'GrandTotal', 'qte_retturn', 'TaxNet', 'tax_rate', 'notes',
         'reg_no', 'make_model', 'total_retturn', 'warehouse_id', 'user_id', 'statut', 'discount', 'discount_percentage', 'shipping',
        'paid_amount', 'payment_statut', 'description_of_work', 'created_at', 'updated_at', 'deleted_at','shipping_status', 'is_public', 'restore_data', 'sold_by_label'
    ];

    protected $casts = [
        'is_pos' => 'integer',
        'GrandTotal' => 'double',
        'qte_retturn' => 'double',
        'total_retturn' => 'double',
        'user_id' => 'integer',
        'client_id' => 'integer',
        'warehouse_id' => 'integer',
        'discount' => 'double',
        'shipping' => 'double',
        'TaxNet' => 'double',
        'tax_rate' => 'double',
        'paid_amount' => 'double',
        'is_public' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo('App\Models\User');
    }

    public function details()
    {
        return $this->hasMany('App\Models\SaleDetail');
    }

    public function client()
    {
        return $this->belongsTo('App\Models\Client');
    }

    public function facture()
    {
        return $this->hasMany('App\Models\PaymentSale');
    }

    public function warehouse()
    {
        return $this->belongsTo('App\Models\Warehouse');
    }

}
