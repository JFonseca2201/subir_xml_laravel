<?php

namespace App\Imports\Product;

use App\Models\Config\ProductCategorie;
use App\Models\Config\Unit;
use App\Models\Config\Warehouse;
use App\Models\Product\Product;
use App\Models\Supplier\Supplier;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\SkipsErrors;
use Maatwebsite\Excel\Concerns\SkipsFailures;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;
use Illuminate\Support\Str;

class ImportProducts implements ToModel, WithHeadingRow, WithValidation, SkipsEmptyRows
{
    /**
    * @param Collection $collection
    */
     use Importable, SkipsErrors, SkipsFailures;

     public function prepareForValidation($data, $index)
     {
         foreach (['supplier_id', 'almacen', 'unidad', 'sku', 'code_aux', 'marca', 'imagen', 'uses', 'notes'] as $nullableKey) {
             if (array_key_exists($nullableKey, $data)) {
                 $val = trim((string) ($data[$nullableKey] ?? ''));
                 if ($val === '' || strtolower($val) === 'null') {
                     $data[$nullableKey] = null;
                 } else {
                     $data[$nullableKey] = $val;
                 }
             }
         }

         if ((!isset($data['price']) || $data['price'] === '' || $data['price'] === null) && isset($data['price_sale']) && is_numeric($data['price_sale'])) {
             $data['price'] = $data['price_sale'];
         }
         if ((!isset($data['price_sale']) || $data['price_sale'] === '' || $data['price_sale'] === null) && isset($data['price']) && is_numeric($data['price'])) {
             $data['price_sale'] = $data['price'];
         }

         return $data;
     }

     public function model(array $row)
     {
        $description = strtoupper(trim((string) ($row['description'] ?? '')));
        $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
        $sku = $sku !== '' ? $sku : null;

        // Validar duplicidad por descripción (nombre) o por SKU (código)
        $isDuplicate = Product::where('description', $description)
            ->when(!empty($sku), function ($query) use ($sku) {
                return $query->orWhere('sku', $sku);
            })->exists();

        if ($isDuplicate) {
            return null;
        }

        $categoriaName = trim($row['categoria'] ?? '');
        $product_categorie = ProductCategorie::where('title', 'like', '%' . $categoriaName . '%')->first();

        if (!$product_categorie && !empty($categoriaName)) {
            $product_categorie = ProductCategorie::create([
                'title' => strtoupper($categoriaName),
                'state' => 1 // Asumimos 1 como estado activo por defecto
            ]);
        }
        
        $warehouse = null;
        $almacenName = trim($row['almacen'] ?? '');
        if (!empty($almacenName)) {
            $warehouse = Warehouse::where('name', 'like', '%' . $almacenName . '%')->first();
        }

        $unit = null;
        $unitName = trim($row['unidad'] ?? '');
        if (!empty($unitName)) {
            $unit = Unit::where('name', 'like', '%' . $unitName . '%')->first();
        }

        $distribuidor = !empty($row['supplier_id']) ? Supplier::find($row['supplier_id']) : null;

         switch (Str::lower(trim($row['item_type'] ?? ''))) {
             case 'producto':
                 $item_type = 1;
                 break;
             case 'servicio':
                 $item_type = 2;
                 break;
             default:
                 $item_type = 1; // Valor por defecto
         }   


         $priceVal = floatval($row['price'] ?? 0);
         $priceSaleVal = (isset($row['price_sale']) && $row['price_sale'] !== '' && $row['price_sale'] !== null)
             ? floatval($row['price_sale'])
             : $priceVal;

         return new Product([
            'description' => $description,
            'sku' => $sku,
            'imagen' => $row['imagen'] ?? null,
            'code_aux' => !empty($row['code_aux']) ? strtoupper(trim((string) $row['code_aux'])) : null,
            'uses' => $row['uses'] ?? null,
            'product_categorie_id' => $product_categorie->id,
            'warehouse_id' => $warehouse ? $warehouse->id : (Warehouse::value('id') ?? 1),
            'unit_id' => $unit ? $unit->id : (Unit::value('id') ?? 1),
            'supplier_id' => $distribuidor ? $distribuidor->id : null,
            'price' => $priceVal,
            'price_sale' => $priceSaleVal,
            'purchase_price' => floatval($row['purchase_price'] ?? 0),
            'tax_rate' => floatval($row['tax_rate'] ?? config('app.default_tax_rate', 15.00)),
            'max_discount' => floatval($row['max_discount'] ?? 0),
            'discount_percentage' => floatval($row['discount_percentage'] ?? 0),
            'brand' => strtoupper(trim((string) ($row['marca'] ?? ''))),
            'stock' => floatval($row['stock'] ?? 0),
            'item_type' => $item_type,
            'min_stock' => floatval($row['min_stock'] ?? 0),
            'max_stock' => floatval($row['max_stock'] ?? 0),
            'is_taxable' => (strcasecmp(trim((string) ($row['is_taxable'] ?? '')), 'si') === 0) ? 1 : 2,
            'is_gift' => (strcasecmp(trim((string) ($row['is_gift'] ?? '')), 'si') === 0) ? 1 : 2,
            'notes' => $row['notes'] ?? null,
            'state' => (strcasecmp(trim((string) ($row['state'] ?? 'activo')), 'activo') === 0) ? 1 : 2,
         ]);
     }
     public function rules(): array
     {
         return [                          '*.description' => 'required|string',
              '*.sku' => 'nullable',
              '*.imagen' => 'nullable|string',
              '*.code_aux' => 'nullable|string',
              '*.uses' => 'nullable|string',
              '*.categoria' => 'required|string',
              '*.almacen' => 'nullable|exists:warehouses,name',
              '*.unidad' => 'nullable|exists:units,name',
              '*.supplier_id' => 'nullable|exists:suppliers,id',
              '*.price' => 'required|numeric',
              '*.price_sale' => 'nullable|numeric',
              '*.purchase_price' => 'nullable|numeric',
              '*.tax_rate' => 'nullable|numeric',
              '*.max_discount' => 'nullable|numeric',
              '*.discount_percentage' => 'nullable|numeric',
              '*.marca' => 'nullable|string',
              '*.stock' => 'nullable|numeric',
              '*.item_type' => 'nullable|string',
              '*.min_stock' => 'nullable|numeric',
              '*.max_stock' => 'nullable|numeric',
              '*.is_taxable' => 'nullable|string',
              '*.is_gift' => 'nullable|string',
              '*.notes' => 'nullable|string',
              '*.state' => 'nullable|string',
         ];
     }
}