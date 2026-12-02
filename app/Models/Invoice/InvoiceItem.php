<?php

namespace App\Models\Invoice;

use App\Models\Config\ProductCategorie;
use Illuminate\Database\Eloquent\Model;

class InvoiceItem extends Model

{
    protected $table = 'invoice_items';

    protected $fillable = [
        'invoice_id',
        'code',
        'description',
        'quantity',
        'unit_price',
        'discount',
        'subtotal',
        'tax',
        'total',
        'item_type',
        'usage_type',
        'is_for_colleague',
        'product_categorie_id',
        'brand',
    ];

    protected $casts = [
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'discount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'tax' => 'decimal:2',
        'total' => 'decimal:2',
        'is_for_colleague' => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->created_at = now()->setTimezone('America/Guayaquil');
        });

        static::updating(function ($model) {
            $model->updated_at = now()->setTimezone('America/Guayaquil');
        });
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class , 'invoice_id');
    }

    public function category()
    {
        return $this->belongsTo(ProductCategorie::class , 'product_categorie_id');
    }

    public function getFormattedUnitPriceAttribute()
    {
        return '$' . number_format($this->unit_price, 2);
    }

    public function getFormattedSubtotalAttribute()
    {
        return '$' . number_format($this->subtotal, 2);
    }

    public function getFormattedTaxAttribute()
    {
        return '$' . number_format($this->tax, 2);
    }

    public function getFormattedTotalAttribute()
    {
        return '$' . number_format($this->total, 2);
    }
}
