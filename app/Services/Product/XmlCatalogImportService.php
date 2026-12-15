<?php

namespace App\Services\Product;

use App\Models\Config\ProductCategorie;
use App\Models\Config\Unit;
use App\Models\Config\Warehouse;
use App\Models\Product\Product;
use App\Models\Supplier\Supplier;
use Illuminate\Support\Facades\DB;

class XmlCatalogImportService
{
    public const DEFAULT_NEW_MARGIN_MULTIPLIER = 1.45; // 45% de ganancia sobre costo neto
    public const MAX_DISCOUNT_PROFIT_RATIO = 0.50;     // Tope máximo: 50% de la utilidad

    /**
     * Lee un XML de factura del SRI exclusivamente para vista previa de catálogo de productos.
     * NO crea compras, facturas, proveedores, kardex ni movimientos financieros.
     */
    public function parseXmlForCatalog(string $xmlContent): array
    {
        $xml = $this->loadSriFacturaXml($xmlContent);

        // Metadatos informativos del emisor y comprobante (solo referencia visual)
        $rawRuc = trim((string) ($xml->infoTributaria->ruc ?? ''));
        if (strlen($rawRuc) === 12 && !str_starts_with($rawRuc, '0')) {
            $rawRuc = '0' . $rawRuc;
        }
        $rawName = strtoupper(trim((string) ($xml->infoTributaria->razonSocial ?: ($xml->infoTributaria->nombreComercial ?? ''))));
        $estab = trim((string) ($xml->infoTributaria->estab ?? ''));
        $ptoEmi = trim((string) ($xml->infoTributaria->ptoEmi ?? ''));
        $secuencial = trim((string) ($xml->infoTributaria->secuencial ?? ''));
        $invoiceNumber = ($estab && $ptoEmi && $secuencial)
            ? "{$estab}-{$ptoEmi}-{$secuencial}"
            : ($secuencial ?: 'S/N');
        $issueDate = trim((string) ($xml->infoFactura->fechaEmision ?? ''));

        // Buscar si el proveedor ya existe en BD (SOLO LECTURA, nunca crea proveedor)
        $matchedSupplier = null;
        if ($rawRuc !== '' || $rawName !== '') {
            $matchedSupplier = Supplier::query()
                ->where(function ($q) use ($rawRuc, $rawName) {
                    if ($rawRuc !== '') {
                        $q->where('ruc', $rawRuc)
                            ->orWhere('tax_id', $rawRuc)
                            ->orWhere('ruc', ltrim($rawRuc, '0'));
                    }
                    if ($rawName !== '') {
                        $q->orWhereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($rawName, 'UTF-8')]);
                    }
                })
                ->first();
        }

        if (!isset($xml->detalles->detalle)) {
            throw new \RuntimeException('El archivo XML no contiene nodos <detalles><detalle> con productos.');
        }

        // Cargar marcas reales del catálogo para auto-detección desde la descripción del XML
        $knownBrands = Product::query()
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->distinct()
            ->pluck('brand')
            ->map(fn ($b) => strtoupper(trim((string) $b)))
            ->filter(fn ($b) => mb_strlen($b, 'UTF-8') >= 3 && !in_array($b, ['SM', 'S/M', 'SIN MARCA', 'GENERICA', 'GENÉRICA', 'N/A'], true))
            ->unique()
            ->sortByDesc(fn ($b) => mb_strlen($b, 'UTF-8'))
            ->values()
            ->all();

        $items = [];
        $seenSkusInXml = [];
        $seenDescsInXml = [];
        $index = 0;

        foreach ($xml->detalles->detalle as $detalle) {
            $sku = strtoupper(trim((string) ($detalle->codigoPrincipal ?? '')));
            $codeAux = strtoupper(trim((string) ($detalle->codigoAuxiliar ?? '')));
            $description = strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) ($detalle->descripcion ?? ''))));

            $isLogisticsOrService = $this->isLogisticsOrServiceLine($sku, $description);
            $detectedBrand = $this->detectBrandFromDescription($description, $knownBrands);

            $quantity = round((float) ($detalle->cantidad ?? 0), 2);
            if ($quantity < 0) {
                $quantity = 0.00;
            }

            $grossUnitPrice = round((float) ($detalle->precioUnitario ?? 0), 4);
            $xmlDiscount = round((float) ($detalle->descuento ?? 0), 2);
            $xmlSubtotal = round((float) ($detalle->precioTotalSinImpuesto ?? 0), 4);

            // Cálculo de costo unitario neto considerando descuento del XML
            if ($quantity > 0 && $xmlSubtotal > 0) {
                $netUnitCost = round($xmlSubtotal / $quantity, 2);
            } elseif ($quantity > 0 && $grossUnitPrice > 0) {
                $netUnitCost = round(max(0.0, ($quantity * $grossUnitPrice) - $xmlDiscount) / $quantity, 2);
            } else {
                $netUnitCost = round(max(0.0, $grossUnitPrice - $xmlDiscount), 2);
            }

            $unitDiscount = $quantity > 0
                ? round($xmlDiscount / $quantity, 2)
                : round($xmlDiscount, 2);

            // Detección de impuestos del ítem
            $taxInfo = $this->extractItemTaxInfo($detalle);

            // Verificar si el producto ya existe en `products` (por SKU o descripción normalizada)
            $existing = $this->findExistingProduct($sku, $description);

            // Verificar si está repetido dentro del mismo archivo XML
            $skuKey = $sku !== '' ? mb_strtolower($sku, 'UTF-8') : null;
            $descKey = $description !== '' ? mb_strtolower($description, 'UTF-8') : null;
            $duplicateInXml = ($skuKey && isset($seenSkusInXml[$skuKey]))
                || ($descKey && isset($seenDescsInXml[$descKey]));
            if ($skuKey) {
                $seenSkusInXml[$skuKey] = true;
            }
            if ($descKey) {
                $seenDescsInXml[$descKey] = true;
            }

            if ($existing) {
                // Producto EXISTENTE:
                // - Stock se REEMPLAZA directamente por la cantidad del XML
                // - purchase_price se actualiza con el costo unitario neto del XML
                // - price_sale se MANTIENE intacto (editable manualmente en vista previa)
                // - max_discount y discount_percentage se recalculan al tope del 50% de la utilidad
                $currentSalePrice = round((float) ($existing->price_sale > 0 ? $existing->price_sale : $existing->price), 2);
                $discountMetrics = $this->computeDiscountMetrics($netUnitCost, $currentSalePrice, null);

                $items[] = [
                    'index' => $index,
                    'selected' => !$duplicateInXml && !$isLogisticsOrService,
                    'exists' => true,
                    'is_trashed' => $existing->trashed(),
                    'is_logistics_or_service' => $isLogisticsOrService,
                    'duplicate_in_xml' => $duplicateInXml,
                    'existing_product_id' => $existing->id,
                    'match_reason' => ($sku !== '' && mb_strtolower(trim((string) $existing->sku), 'UTF-8') === mb_strtolower($sku, 'UTF-8'))
                        ? 'SKU'
                        : 'Descripción',
                    'sku' => $existing->sku ?: $sku,
                    'code_aux' => $existing->code_aux ?: ($codeAux ?: null),
                    'description' => $existing->description ?: $description,
                    'xml_description' => $description,
                    'brand' => ($existing->brand && strtoupper(trim($existing->brand)) !== 'SM') ? $existing->brand : ($detectedBrand ?: ($existing->brand ?: 'SM')),
                    'brand_auto_detected' => (bool) ($detectedBrand && (!$existing->brand || strtoupper(trim($existing->brand)) === 'SM')),
                    'product_categorie_id' => $existing->product_categorie_id,
                    'warehouse_id' => $existing->warehouse_id,
                    'unit_id' => $existing->unit_id,
                    'supplier_id' => $existing->supplier_id ?: $matchedSupplier?->id,
                    'current_stock' => round((float) $existing->stock, 2),
                    'new_stock' => $quantity,
                    'xml_quantity' => $quantity,
                    'xml_gross_unit_price' => round($grossUnitPrice, 2),
                    'xml_discount' => $xmlDiscount,
                    'xml_unit_discount' => $unitDiscount,
                    'xml_subtotal' => round($xmlSubtotal, 2),
                    'current_purchase_price' => round((float) $existing->purchase_price, 2),
                    'purchase_price' => $netUnitCost,
                    'current_price_sale' => $currentSalePrice,
                    'price_sale' => $currentSalePrice,
                    'max_discount' => $discountMetrics['max_discount'],
                    'max_allowed_discount' => $discountMetrics['max_allowed_discount'],
                    'discount_percentage' => $discountMetrics['discount_percentage'],
                    'profit' => $discountMetrics['profit'],
                    'tax_rate' => $taxInfo['tax_rate'],
                    'is_taxable' => $taxInfo['is_taxable'],
                    'tax_detail' => $taxInfo,
                ];
            } else {
                // Producto NUEVO:
                // - stock = cantidad del XML
                // - purchase_price = costo unitario neto del XML
                // - price_sale = costo neto * 1.45 (45% de ganancia, redondeado a 2 decimales)
                // - max_discount = 50% de (price_sale - purchase_price)
                $suggestedSalePrice = round($netUnitCost * self::DEFAULT_NEW_MARGIN_MULTIPLIER, 2);
                $discountMetrics = $this->computeDiscountMetrics($netUnitCost, $suggestedSalePrice, null);

                $items[] = [
                    'index' => $index,
                    'selected' => !$duplicateInXml && !$isLogisticsOrService,
                    'exists' => false,
                    'is_trashed' => false,
                    'is_logistics_or_service' => $isLogisticsOrService,
                    'duplicate_in_xml' => $duplicateInXml,
                    'existing_product_id' => null,
                    'match_reason' => null,
                    'sku' => $sku,
                    'code_aux' => $codeAux ?: null,
                    'description' => $description,
                    'xml_description' => $description,
                    'brand' => $detectedBrand ?: '',
                    'brand_auto_detected' => (bool) $detectedBrand,
                    'product_categorie_id' => null,
                    'warehouse_id' => null,
                    'unit_id' => null,
                    'supplier_id' => $matchedSupplier?->id,
                    'current_stock' => null,
                    'new_stock' => $quantity,
                    'xml_quantity' => $quantity,
                    'xml_gross_unit_price' => round($grossUnitPrice, 2),
                    'xml_discount' => $xmlDiscount,
                    'xml_unit_discount' => $unitDiscount,
                    'xml_subtotal' => round($xmlSubtotal, 2),
                    'current_purchase_price' => null,
                    'purchase_price' => $netUnitCost,
                    'current_price_sale' => null,
                    'price_sale' => $suggestedSalePrice,
                    'max_discount' => $discountMetrics['max_discount'],
                    'max_allowed_discount' => $discountMetrics['max_allowed_discount'],
                    'discount_percentage' => $discountMetrics['discount_percentage'],
                    'profit' => $discountMetrics['profit'],
                    'tax_rate' => $taxInfo['tax_rate'],
                    'is_taxable' => $taxInfo['is_taxable'],
                    'tax_detail' => $taxInfo,
                ];
            }

            $index++;
        }

        $newCount = collect($items)->where('exists', false)->count();
        $existingCount = collect($items)->where('exists', true)->count();
        $logisticsCount = collect($items)->where('is_logistics_or_service', true)->count();

        return [
            'document' => [
                'invoice_number' => $invoiceNumber,
                'issue_date' => $issueDate,
                'supplier_ruc' => $rawRuc,
                'supplier_name' => $rawName,
                'matched_supplier_id' => $matchedSupplier?->id,
                'matched_supplier_name' => $matchedSupplier?->name,
            ],
            'summary' => [
                'total_items' => count($items),
                'new_items' => $newCount,
                'existing_items' => $existingCount,
                'logistics_items' => $logisticsCount,
            ],
            'items' => $items,
        ];
    }

    /**
     * Crea productos nuevos y actualiza productos existentes EXCLUSIVAMENTE en `products`.
     * Garantiza:
     * - CERO registros en `invoices`, `invoice_items`, `kardex`, `finance_records`, `financial_movements`, `accounts`.
     * - Stock sobrescrito exactamente con la cantidad del XML (sin sumar ni restar).
     * - Tope de descuento máximo siempre <= 50% de la utilidad `(price_sale - purchase_price) * 0.50`.
     */
    public function storeCatalogItems(array $items, array $defaults = []): array
    {
        $defaultCategoryId = !empty($defaults['product_categorie_id'])
            ? (int) $defaults['product_categorie_id']
            : (ProductCategorie::where('state', 1)->orderBy('id')->value('id') ?? ProductCategorie::orderBy('id')->value('id'));

        $defaultWarehouseId = !empty($defaults['warehouse_id'])
            ? (int) $defaults['warehouse_id']
            : (Warehouse::where('state', 1)->orderBy('id')->value('id') ?? Warehouse::orderBy('id')->value('id') ?? 1);

        $defaultUnitId = !empty($defaults['unit_id'])
            ? (int) $defaults['unit_id']
            : (Unit::where('state', 1)->orderBy('id')->value('id') ?? Unit::orderBy('id')->value('id') ?? 1);

        $defaultSupplierId = !empty($defaults['supplier_id']) ? (int) $defaults['supplier_id'] : null;
        $defaultBrand = strtoupper(trim((string) ($defaults['brand'] ?? '')));
        $invoiceRef = trim((string) ($defaults['invoice_number'] ?? ''));

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $processedProducts = [];

        DB::transaction(function () use (
            $items,
            $defaultCategoryId,
            $defaultWarehouseId,
            $defaultUnitId,
            $defaultSupplierId,
            $defaultBrand,
            $invoiceRef,
            &$created,
            &$updated,
            &$skipped,
            &$errors,
            &$processedProducts
        ) {
            foreach ($items as $idx => $item) {
                $description = strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) ($item['description'] ?? ''))));
                $sku = strtoupper(trim((string) ($item['sku'] ?? '')));
                $sku = $sku !== '' ? mb_substr($sku, 0, 50, 'UTF-8') : null;
                $codeAux = strtoupper(trim((string) ($item['code_aux'] ?? '')));
                $codeAux = $codeAux !== '' ? mb_substr($codeAux, 0, 100, 'UTF-8') : null;

                if ($description === '') {
                    $errors[] = "Ítem #" . ($idx + 1) . ': La descripción es obligatoria.';
                    $skipped++;
                    continue;
                }

                // Stock exacto desde XML (o ajustado en vista previa, >= 0)
                $xmlStock = round(max(0.0, (float) ($item['new_stock'] ?? $item['xml_quantity'] ?? 0)), 2);
                $purchasePrice = round(max(0.0, (float) ($item['purchase_price'] ?? 0)), 2);

                // Datos de IVA detectados del XML
                $taxRate = round(max(0.0, min(100.0, (float) ($item['tax_rate'] ?? 0))), 2);
                $isTaxable = isset($item['is_taxable'])
                    ? ((int) $item['is_taxable'] === 1 ? 1 : 2)
                    : ($taxRate > 0 ? 1 : 2);
                if ($isTaxable === 2) {
                    $taxRate = 0.00;
                }

                // Buscar producto existente (por ID explícito o por SKU / descripción normalizada)
                $existing = null;
                if (!empty($item['existing_product_id'])) {
                    $existing = Product::withTrashed()->find((int) $item['existing_product_id']);
                }
                if (!$existing) {
                    $existing = $this->findExistingProduct($sku ?? '', $description);
                }

                $requestedMaxDiscount = array_key_exists('max_discount', $item) && $item['max_discount'] !== null && $item['max_discount'] !== ''
                    ? (float) $item['max_discount']
                    : null;

                if ($existing) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }

                    // Precio de venta: conservar el actual si no fue editado explícitamente en vista previa
                    $currentSalePrice = round((float) ($existing->price_sale > 0 ? $existing->price_sale : $existing->price), 2);
                    $incomingSalePrice = (isset($item['price_sale']) && is_numeric($item['price_sale']) && (float) $item['price_sale'] >= 0)
                        ? round((float) $item['price_sale'], 2)
                        : $currentSalePrice;

                    // Recalcular descuento máximo respetando estrictamente el tope del 50% de la utilidad
                    $discountMetrics = $this->computeDiscountMetrics($purchasePrice, $incomingSalePrice, $requestedMaxDiscount);

                    $existing->stock = $xmlStock; // Reemplazo directo (NO suma ni resta)
                    $existing->purchase_price = $purchasePrice;
                    $existing->price_sale = $incomingSalePrice;
                    $existing->price = $incomingSalePrice;
                    $existing->tax_rate = $taxRate;
                    $existing->is_taxable = $isTaxable;
                    $existing->max_discount = $discountMetrics['max_discount'];
                    $existing->discount_percentage = $discountMetrics['discount_percentage'];
                    $existing->state = 1;

                    if (!empty($item['product_categorie_id'])) {
                        $existing->product_categorie_id = (int) $item['product_categorie_id'];
                    }
                    if (!empty($item['brand'])) {
                        $existing->brand = strtoupper(trim((string) $item['brand']));
                    }
                    if (empty($existing->code_aux) && $codeAux !== null) {
                        $existing->code_aux = $codeAux;
                    }
                    if (empty($existing->supplier_id) && !empty($item['supplier_id'] ?? $defaultSupplierId)) {
                        $existing->supplier_id = (int) ($item['supplier_id'] ?? $defaultSupplierId);
                    }

                    $existing->save();
                    $updated++;
                    $processedProducts[] = [
                        'id' => $existing->id,
                        'action' => 'updated',
                        'sku' => $existing->sku,
                        'description' => $existing->description,
                        'stock' => (float) $existing->stock,
                        'purchase_price' => (float) $existing->purchase_price,
                        'price_sale' => (float) $existing->price_sale,
                        'max_discount' => (float) $existing->max_discount,
                        'discount_percentage' => (float) $existing->discount_percentage,
                    ];
                } else {
                    $categoryId = !empty($item['product_categorie_id'])
                        ? (int) $item['product_categorie_id']
                        : $defaultCategoryId;

                    if (!$categoryId) {
                        $errors[] = "Ítem '{$description}': Debe seleccionar una categoría válida.";
                        $skipped++;
                        continue;
                    }

                    // PVP para producto nuevo: 45% de ganancia por defecto si no vino editado
                    $salePrice = (isset($item['price_sale']) && is_numeric($item['price_sale']) && (float) $item['price_sale'] > 0)
                        ? round((float) $item['price_sale'], 2)
                        : round($purchasePrice * self::DEFAULT_NEW_MARGIN_MULTIPLIER, 2);

                    // Descuento máximo: tope estricto 50% de la utilidad
                    $discountMetrics = $this->computeDiscountMetrics($purchasePrice, $salePrice, $requestedMaxDiscount);

                    $brand = strtoupper(trim((string) ($item['brand'] ?? '')));
                    if ($brand === '') {
                        $brand = $defaultBrand !== '' ? $defaultBrand : 'SM';
                    }

                    $warehouseId = !empty($item['warehouse_id']) ? (int) $item['warehouse_id'] : $defaultWarehouseId;
                    $unitId = !empty($item['unit_id']) ? (int) $item['unit_id'] : $defaultUnitId;
                    $supplierId = !empty($item['supplier_id']) ? (int) $item['supplier_id'] : $defaultSupplierId;

                    $noteText = $invoiceRef !== ''
                        ? "Catalogado desde XML ({$invoiceRef}) sin registro de compra/kardex."
                        : 'Catalogado desde XML sin registro de compra/kardex.';

                    $product = Product::create([
                        'description' => mb_substr($description, 0, 500, 'UTF-8'),
                        'sku' => $sku,
                        'imagen' => null,
                        'code_aux' => $codeAux,
                        'uses' => null,
                        'product_categorie_id' => $categoryId,
                        'warehouse_id' => $warehouseId,
                        'unit_id' => $unitId,
                        'supplier_id' => $supplierId,
                        'price' => $salePrice,
                        'price_sale' => $salePrice,
                        'purchase_price' => $purchasePrice,
                        'tax_rate' => $taxRate,
                        'max_discount' => $discountMetrics['max_discount'],
                        'discount_percentage' => $discountMetrics['discount_percentage'],
                        'brand' => mb_substr($brand, 0, 100, 'UTF-8'),
                        'stock' => $xmlStock,
                        'item_type' => 1,
                        'usage_type' => Product::USAGE_COMMERCIAL_PRODUCT,
                        'min_stock' => 1,
                        'max_stock' => max(5, $xmlStock),
                        'is_taxable' => $isTaxable,
                        'is_gift' => 2,
                        'notes' => $noteText,
                        'state' => 1,
                    ]);

                    $created++;
                    $processedProducts[] = [
                        'id' => $product->id,
                        'action' => 'created',
                        'sku' => $product->sku,
                        'description' => $product->description,
                        'stock' => (float) $product->stock,
                        'purchase_price' => (float) $product->purchase_price,
                        'price_sale' => (float) $product->price_sale,
                        'max_discount' => (float) $product->max_discount,
                        'discount_percentage' => (float) $product->discount_percentage,
                    ];
                }
            }
        });

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'total_processed' => $created + $updated,
            'errors' => $errors,
            'products' => $processedProducts,
        ];
    }

    /**
     * Calcula el tope máximo de descuento permitido = 50% de la utilidad `(PVP - Costo) * 0.50`
     * y su porcentaje equivalente sobre el PVP (`discount_percentage`).
     */
    public function computeDiscountMetrics(float $purchasePrice, float $salePrice, ?float $requestedMaxDiscount = null): array
    {
        $profit = max(0.0, round($salePrice - $purchasePrice, 2));
        $maxAllowed = round($profit * self::MAX_DISCOUNT_PROFIT_RATIO, 2);

        if ($requestedMaxDiscount !== null) {
            $maxDiscount = round(min(max(0.0, $requestedMaxDiscount), $maxAllowed), 2);
        } else {
            $maxDiscount = $maxAllowed;
        }

        $discountPercentage = $salePrice > 0
            ? round(($maxDiscount / $salePrice) * 100, 2)
            : 0.00;

        return [
            'profit' => $profit,
            'max_allowed_discount' => $maxAllowed,
            'max_discount' => $maxDiscount,
            'discount_percentage' => $discountPercentage,
        ];
    }

    /**
     * Extrae la información de IVA desde `<impuestos><impuesto>` de un `<detalle>` SRI.
     */
    protected function extractItemTaxInfo(\SimpleXMLElement $detalle): array
    {
        $selectedTax = null;

        if (isset($detalle->impuestos->impuesto)) {
            foreach ($detalle->impuestos->impuesto as $imp) {
                $codigo = trim((string) ($imp->codigo ?? ''));
                // En SRI Ecuador, código "2" corresponde a IVA
                if ($codigo === '2') {
                    $selectedTax = $imp;
                    break;
                }
                if ($selectedTax === null) {
                    $selectedTax = $imp;
                }
            }
        }

        if ($selectedTax === null) {
            $defaultRate = (float) config('app.default_tax_rate', 15.00);
            return [
                'codigo' => '2',
                'codigo_porcentaje' => '4',
                'tarifa' => $defaultRate,
                'base_imponible' => 0.00,
                'valor' => 0.00,
                'tax_rate' => $defaultRate,
                'is_taxable' => $defaultRate > 0 ? 1 : 2,
            ];
        }

        $codigo = trim((string) ($selectedTax->codigo ?? '2'));
        $codigoPorcentaje = trim((string) ($selectedTax->codigoPorcentaje ?? ''));
        $tarifa = isset($selectedTax->tarifa) && trim((string) $selectedTax->tarifa) !== ''
            ? round((float) $selectedTax->tarifa, 2)
            : null;
        $baseImponible = round((float) ($selectedTax->baseImponible ?? 0), 2);
        $valor = round((float) ($selectedTax->valor ?? 0), 2);

        if ($tarifa !== null && $tarifa > 0) {
            $taxRate = $tarifa;
            $isTaxable = 1;
        } elseif ($valor > 0 && $baseImponible > 0) {
            $taxRate = round(($valor / $baseImponible) * 100, 2);
            $isTaxable = 1;
        } elseif ($tarifa === 0.0 || in_array($codigoPorcentaje, ['0', '6', '7'], true)) {
            $taxRate = 0.00;
            $isTaxable = 2;
        } else {
            // Mapeo estándar SRI de codigoPorcentaje IVA
            $sriMap = [
                '2' => 12.00,
                '3' => 14.00,
                '4' => 15.00,
                '5' => 5.00,
                '8' => 8.00,
                '10' => 13.00,
            ];
            if (isset($sriMap[$codigoPorcentaje])) {
                $taxRate = $sriMap[$codigoPorcentaje];
                $isTaxable = 1;
            } else {
                $taxRate = 0.00;
                $isTaxable = 2;
            }
        }

        return [
            'codigo' => $codigo,
            'codigo_porcentaje' => $codigoPorcentaje,
            'tarifa' => $taxRate,
            'base_imponible' => $baseImponible,
            'valor' => $valor,
            'tax_rate' => $taxRate,
            'is_taxable' => $isTaxable,
        ];
    }

    /**
     * Busca un producto existente priorizando registros activos por SKU o descripción normalizada.
     */
    protected function findExistingProduct(string $sku, string $description): ?Product
    {
        $skuLower = mb_strtolower(trim($sku), 'UTF-8');
        $descLower = mb_strtolower(trim($description), 'UTF-8');

        if ($skuLower === '' && $descLower === '') {
            return null;
        }

        // 1. Buscar primero entre productos activos
        $active = Product::query()
            ->where(function ($q) use ($skuLower, $descLower) {
                if ($skuLower !== '') {
                    $q->whereRaw('LOWER(TRIM(sku)) = ?', [$skuLower]);
                }
                if ($descLower !== '') {
                    $q->orWhereRaw('LOWER(TRIM(description)) = ?', [$descLower]);
                }
            })
            ->first();

        if ($active) {
            return $active;
        }

        // 2. Fallback: buscar en papelera para restaurar si existió previamente
        return Product::onlyTrashed()
            ->where(function ($q) use ($skuLower, $descLower) {
                if ($skuLower !== '') {
                    $q->whereRaw('LOWER(TRIM(sku)) = ?', [$skuLower]);
                }
                if ($descLower !== '') {
                    $q->orWhereRaw('LOWER(TRIM(description)) = ?', [$descLower]);
                }
            })
            ->first();
    }

    /**
     * Carga un XML de factura SRI reutilizando la lógica robusta de extracción de <factura>.
     */
    protected function loadSriFacturaXml(string $xmlContent): \SimpleXMLElement
    {
        // Remover BOM UTF-8 si existe
        $xmlContent = (string) preg_replace('/^\xEF\xBB\xBF/', '', $xmlContent);

        // Decodificar entidades HTML si el comprobante vino escapado (&lt;factura)
        if (stripos($xmlContent, '&lt;factura') !== false) {
            $xmlContent = html_entity_decode($xmlContent, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        libxml_use_internal_errors(true);
        $xml = false;

        if (preg_match('/<factura[\s\S]*?<\/factura>/i', $xmlContent, $matches)) {
            $cleanXml = trim($matches[0]);
            if (strpos($cleanXml, '<?xml') === false) {
                $cleanXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $cleanXml;
            }
            $xml = simplexml_load_string($cleanXml, 'SimpleXMLElement', LIBXML_NOCDATA);
        } else {
            $xml = simplexml_load_string($xmlContent, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml !== false && isset($xml->comprobante)) {
                $xml = simplexml_load_string((string) $xml->comprobante, 'SimpleXMLElement', LIBXML_NOCDATA);
            }
        }

        if ($xml === false || !isset($xml->infoTributaria)) {
            $errors = libxml_get_errors();
            $detail = !empty($errors) ? ' (Detalle: ' . trim($errors[0]->message) . ')' : '';
            libxml_clear_errors();
            throw new \RuntimeException('El archivo no es un XML válido de factura del SRI o está corrupto.' . $detail);
        }

        return $xml;
    }

    /**
     * Detecta si una línea del XML corresponde a gastos de logística, flete, envío o servicio
     * para desmarcarla automáticamente en la vista previa y evitar que ingrese al catálogo por error.
     */
    protected function isLogisticsOrServiceLine(string $sku, string $description): bool
    {
        $combined = mb_strtoupper(trim($sku . ' ' . $description), 'UTF-8');
        $folded = strtr($combined, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
        ]);

        $patterns = [
            '/\bSERV[\-_]?LOG\b/u',
            '/\bLOGISTIC[AO]S?\b/u',
            '/\bSERVICIO\s+LOGISTIC[AO]\b/u',
            '/\bFLETE[S]?\b/u',
            '/\bTRANSPORTE\b/u',
            '/\bENVIO[S]?\b/u',
            '/\bDESPACHO\b/u',
            '/\bEMBALAJE\b/u',
            '/\bGASTO[S]?\s+DE\s+ENVIO\b/u',
            '/\bCOMISION(ES)?\s+(BANCARIA|TARJETA|SERVICIO)\b/u',
            '/\bRECARGO\s+(FINANCIERO|ENVIO|LOGISTICO)\b/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $folded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Intenta detectar la marca comercial del producto desde su descripción XML
     * comparando contra marcas ya existentes en el catálogo (coincidencia por palabra completa).
     */
    protected function detectBrandFromDescription(string $description, array $knownBrands): ?string
    {
        if ($description === '' || empty($knownBrands)) {
            return null;
        }

        $haystack = ' ' . preg_replace('/[^A-Z0-9]+/u', ' ', mb_strtoupper($description, 'UTF-8')) . ' ';

        foreach ($knownBrands as $brand) {
            $cleanBrand = trim((string) preg_replace('/[^A-Z0-9]+/u', ' ', $brand));
            if (mb_strlen($cleanBrand, 'UTF-8') < 3) {
                continue;
            }
            if (str_contains($haystack, ' ' . $cleanBrand . ' ')) {
                return $brand;
            }
        }

        return null;
    }
}
