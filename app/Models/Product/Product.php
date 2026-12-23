<?php

namespace App\Models\Product;

use App\Models\Config\ProductCategorie;
use App\Models\Config\Unit;
use App\Models\Config\Warehouse;
use App\Models\Supplier\Supplier;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * The attributes that are mass assignable.
 *
 * @var array<int, string>
 */
class Product extends Model
{
    use HasFactory, SoftDeletes;

    const USAGE_COMMERCIAL_PRODUCT = 'commercial_product';
    const USAGE_WORKSHOP_CONSUMABLE = 'workshop_consumable';
    const USAGE_WORKSHOP_STOCK_UNIT = 'workshop_stock_unit';
    const USAGE_SERVICE = 'service';

    protected $fillable = [
        'description', //name
        'sku',
        'imagen',
        'code_aux',
        'uses',
        'product_categorie_id',
        'warehouse_id',
        'unit_id',
        'supplier_id',
        'price',
        'price_sale',
        'purchase_price',
        'tax_rate',
        'max_discount',
        'discount_percentage',
        'brand',
        'stock',
        'item_type',
        'usage_type',
        'min_stock',
        'max_stock',
        'is_taxable',
        'is_gift',
        'notes',
        'state',
        'inventoried_at',
    ];

    protected $casts = [
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
        'inventoried_at' => 'datetime',
        'price' => 'decimal:2',
        'price_sale' => 'decimal:2',
        'purchase_price' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'max_discount' => 'decimal:2',
        'discount_percentage' => 'decimal:2',
        'min_stock' => 'decimal:2',
        'max_stock' => 'decimal:2',
        'is_taxable' => 'integer',
        'is_gift' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            $model->created_at = now()->setTimezone('America/Guayaquil');
            $model->updated_at = now()->setTimezone('America/Guayaquil');
        });

        static::updating(function ($model) {
            $model->updated_at = now()->setTimezone('America/Guayaquil');
        });
    }

    public function getProductImagenAttribute()
    {
        $link = null;
        if ($this->imagen) {
            $baseUrl = rtrim(config('app.url', ''), '/');
            $cleanImg = ltrim($this->imagen, '/');
            $cleanImg = preg_replace('#^storage/#', '', $cleanImg);
            $link = $baseUrl . '/storage/' . $cleanImg;
        }

        return $link;
    }

    public function scopeFilterAdvance($query, $search, $categorie_id, $warehouse_id, $unit_id, $disponibilidad, $is_gift, $supplier_id = null, $inventory_status = null, $usage_type = null)
    {
        if ($search) {
            $cleanSearch = str_replace(['-', ' ', '_', '.'], '', $search);
            $words = array_filter(explode(' ', preg_replace('/\s+/', ' ', $search)));

            $query->where(function ($q) use ($search, $cleanSearch, $words) {
                $q->where('description', 'like', '%' . $search . '%')
                    ->orWhere('sku', 'like', '%' . $search . '%')
                    ->orWhere('code_aux', 'like', '%' . $search . '%')
                    ->orWhere('uses', 'like', '%' . $search . '%')
                    ->orWhere('brand', 'like', '%' . $search . '%');

                if (strlen($cleanSearch) >= 2) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(sku, '-', ''), ' ', ''), '_', ''), '.', '') LIKE ?", ["%{$cleanSearch}%"])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(code_aux, '-', ''), ' ', ''), '_', ''), '.', '') LIKE ?", ["%{$cleanSearch}%"])
                      ->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(description, '-', ''), ' ', ''), '_', ''), '.', '') LIKE ?", ["%{$cleanSearch}%"]);
                }

                if (count($words) > 1) {
                    $q->orWhere(function ($subQ) use ($words) {
                        foreach ($words as $word) {
                            $subQ->where('description', 'like', '%' . $word . '%');
                        }
                    });
                }
            });
        }
        if ($categorie_id) {
            $query->where('product_categorie_id', $categorie_id);
        }
        if ($warehouse_id) {
            $query->where('warehouse_id', $warehouse_id);
        }
        if ($unit_id) {
            $query->where('unit_id', $unit_id);
        }
        if ($disponibilidad) {
            if ($disponibilidad === 'con_stock') {
                $query->where('stock', '>', 0);
            } elseif ($disponibilidad === 'sin_stock') {
                $query->where(function ($q) {
                    $q->whereNull('stock')->orWhere('stock', '<=', 0);
                });
            } elseif ($disponibilidad === 'stock_bajo') {
                $query->where('stock', '>', 0)
                    ->whereColumn('stock', '<=', 'min_stock');
            } else {
                $query->where('state', $disponibilidad);
            }
        }
        if ($is_gift) {
            $query->where('is_gift', $is_gift);
        }
        if ($supplier_id) {
            $query->where('supplier_id', $supplier_id);
        }
        if ($usage_type) {
            if ($usage_type === 'for_sale') {
                $query->forSale();
            } else {
                $query->where('usage_type', $usage_type);
            }
        }
        if ($inventory_status === 'inventoried') {
            $query->whereNotNull('inventoried_at');
        } elseif ($inventory_status === 'pending') {
            $query->whereNull('inventoried_at');
        }

        return $query;
    }

    public function setDescriptionAttribute($value)
    {
        $this->attributes['description'] = strtoupper(trim($value));
    }

    public function setCodeAttribute($value)
    {
        $trimmed = trim((string) $value);
        $this->attributes['code'] = $trimmed !== '' ? $trimmed : null;
    }

    public function setCodeAuxAttribute($value)
    {
        $trimmed = trim((string) $value);
        $this->attributes['code_aux'] = $trimmed !== '' ? strtoupper($trimmed) : null;
    }

    public function setSkuAttribute($value)
    {
        $trimmed = trim((string) $value);
        $this->attributes['sku'] = $trimmed !== '' ? strtoupper($trimmed) : null;
    }

    public function setBrandAttribute($value)
    {
        $this->attributes['brand'] = strtoupper(trim($value));
    }

    public function categorie()
    {
        return $this->belongsTo(ProductCategorie::class , 'product_categorie_id');
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class , 'unit_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class , 'warehouse_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class , 'supplier_id');
    }

    public function workshopConsumptions()
    {
        return $this->hasMany(\App\Models\Workshop\WorkshopConsumption::class, 'product_id');
    }

    public function scopeForSale($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('usage_type')
              ->orWhere('usage_type', self::USAGE_COMMERCIAL_PRODUCT)
              ->orWhere('item_type', 2);
        })->where(function ($q) {
            $q->whereNull('usage_type')
              ->orWhereNotIn('usage_type', [self::USAGE_WORKSHOP_CONSUMABLE, self::USAGE_WORKSHOP_STOCK_UNIT]);
        });
    }

    public function scopeWorkshopSupplies($query)
    {
        return $query->where('usage_type', self::USAGE_WORKSHOP_STOCK_UNIT);
    }
}
