<?php

namespace App\Http\Controllers\Invoice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Invoices\InvoiceCollection;
use App\Models\Config\ProductCategorie;
use App\Models\Invoice\Invoice;
use App\Models\Invoice\InvoiceItem;
use App\Models\Product\Product;
use App\Models\Supplier\Supplier;
use App\Services\Purchases\PurchasePdfService;
// MODELS
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InvoiceXmlImportController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->get('search');
        $supplier = $request->supplier_id;
        $start_date = $request->start_date;
        $end_date = $request->end_date;
        $page = $request->get('page', 1);
        $per_page = $request->get('per_page', 10);

        $invoices = Invoice::with(['supplier', 'invoice_items', 'expenseDetails', 'financeRecords', 'accountPayable'])
            ->filterAdvance($search, $start_date, $end_date, $supplier)
            ->orderBy('id', 'desc')
            ->paginate($per_page, ['*'], 'page', $page);

        return response()->json([
            'total' => $invoices->total(),
            'count' => $invoices->count(),
            'per_page' => $invoices->perPage(),
            'current_page' => $invoices->currentPage(),
            'total_pages' => $invoices->lastPage(),
            'from' => $invoices->firstItem(),
            'to' => $invoices->lastItem(),
            'has_more_pages' => $invoices->hasMorePages(),
            'next_page_url' => $invoices->nextPageUrl(),
            'prev_page_url' => $invoices->previousPageUrl(),
            'first_page_url' => $invoices->url(1),
            'last_page_url' => $invoices->url($invoices->lastPage()),
            'invoices' => InvoiceCollection::make($invoices),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'xml' => 'required|file',
            'item_type' => 'required',
        ]);

        DB::beginTransaction();

        try {
            /** -----------------------------
             * 1. READ XML FILE
             * ------------------------------*/
            $file = $request->file('xml');
            $xmlContent = file_get_contents($file->getRealPath());

            // Remove BOM if exists
            $xmlContent = preg_replace('/^\xEF\xBB\xBF/', '', $xmlContent);

            // Si el XML viene escapado como entidades HTML (Ej: comprobantes de ERP de ciertos proveedores)
            if (stripos($xmlContent, '&lt;factura') !== false) {
                $xmlContent = html_entity_decode($xmlContent, ENT_QUOTES | ENT_XML1, 'UTF-8');
            }

            libxml_use_internal_errors(true);
            $xml = false;

            // El enfoque más infalible en Ecuador: Extraer estrictamente el nodo <factura> ignorando envolturas
            if (preg_match('/<factura[\s\S]*?<\/factura>/i', $xmlContent, $matches)) {
                $cleanXml = trim($matches[0]);
                if (strpos($cleanXml, '<?xml') === false) {
                    $cleanXml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $cleanXml;
                }
                $xml = simplexml_load_string($cleanXml, 'SimpleXMLElement', LIBXML_NOCDATA);
            } else {
                // Fallback tradicional
                $xml = simplexml_load_string($xmlContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($xml !== false && isset($xml->comprobante)) {
                    $xml = simplexml_load_string((string) $xml->comprobante, 'SimpleXMLElement', LIBXML_NOCDATA);
                }
            }

            if ($xml === false || !isset($xml->infoTributaria)) {
                $errors = libxml_get_errors();
                $errorMsg = 'El archivo no es un XML válido del SRI o está corrupto.';
                if (!empty($errors)) {
                    $errorMsg .= ' (Detalle: ' . trim($errors[0]->message) . ')';
                    libxml_clear_errors();
                }
                throw new \Exception($errorMsg);
            }

            /** -----------------------------
             * 3. ACCESS KEY (DUPLICATE CHECK)
             * ------------------------------*/
            $accessKey = (string) $xml->infoTributaria->claveAcceso;

            // 1. VALIDACIÓN CRÍTICA: ¿Ya existe esta factura?
            $facturaExiste = Invoice::where('access_key', $accessKey)->exists();

            if ($facturaExiste) {
                return response()->json([
                    'status' => 422,
                    'message' => 'La factura con clave de acceso ' . $accessKey . ' ya fue ingresada anteriormente. El stock no ha sido modificado.',
                    'access_key' => $accessKey,
                    'error_type' => 'duplicate_invoice'
                ], 422); // Error de validación
            }

            /** -----------------------------
             * 4. SUPPLIER
             * ------------------------------*/
            $phone = null;
            $email = null;
            if (isset($xml->infoAdicional->campoAdicional)) {
                foreach ($xml->infoAdicional->campoAdicional as $campo) {
                    $nombre = strtolower((string) $campo['nombre']);
                    if (str_contains($nombre, 'email') || str_contains($nombre, 'correo') || str_contains($nombre, 'mail')) {
                        $email = trim((string) $campo);
                    }
                    if (str_contains($nombre, 'telefono') || str_contains($nombre, 'celular') || str_contains($nombre, 'telf') || str_contains($nombre, 'phone')) {
                        $phone = trim((string) $campo);
                    }
                }
            }

            $rawRuc = trim((string) $xml->infoTributaria->ruc);
            if (strlen($rawRuc) === 12 && !str_starts_with($rawRuc, '0')) {
                $rawRuc = '0' . $rawRuc;
            }
            $rawName = strtoupper(trim((string) ($xml->infoTributaria->razonSocial ?: $xml->infoTributaria->nombreComercial)));
            $rawTrade = strtoupper(trim((string) $xml->infoTributaria->nombreComercial));
            $rawAddress = strtoupper(trim((string) $xml->infoTributaria->dirMatriz));

            $supplier = Supplier::where('ruc', $rawRuc)
                ->orWhere('tax_id', $rawRuc)
                ->orWhere('ruc', ltrim($rawRuc, '0'))
                ->orWhereRaw('LOWER(TRIM(name)) = ?', [strtolower($rawName)])
                ->first();

            if (!$supplier) {
                $supplier = Supplier::create([
                    'tax_id' => $rawRuc,
                    'name' => $rawName,
                    'ruc' => $rawRuc,
                    'trade_name' => $rawTrade,
                    'address' => $rawAddress,
                    'phone' => $phone ? trim($phone) : null,
                    'email' => $email ? strtolower(trim($email)) : null,
                ]);
            }

            // Si el proveedor ya existía pero no tenía teléfono o correo y los encontramos en este XML, actualizarlos
            $updatedData = [];
            if (empty($supplier->phone) && !empty($phone)) {
                $updatedData['phone'] = trim($phone);
            }
            if (empty($supplier->email) && !empty($email)) {
                $updatedData['email'] = strtolower(trim($email));
            }
            if (!empty($updatedData)) {
                $supplier->update($updatedData);
            }

            /** -----------------------------
             * 5. INVOICE
             * ------------------------------*/
            $issueDate = Carbon::createFromFormat('d/m/Y', (string) $xml->infoFactura->fechaEmision);

            // IVA / impuestos
            $tax = 0;
            if (isset($xml->infoFactura->totalConImpuestos->totalImpuesto)) {
                foreach ($xml->infoFactura->totalConImpuestos->totalImpuesto as $taxItem) {
                    $tax += (float) $taxItem->valor;
                }
            }

            // Descuento global
            $globalDiscount = 0;
            if (isset($xml->infoFactura->totalDescuento)) {
                $globalDiscount = (float) $xml->infoFactura->totalDescuento;
            }

            $subtotal_factura = $request->has('taller_subtotal') ? (float) $request->taller_subtotal : (float) $xml->infoFactura->totalSinImpuestos;
            $tax_factura = $request->has('taller_iva') ? (float) $request->taller_iva : $tax;
            $total_factura = $request->has('taller_total') ? (float) $request->taller_total : (float) $xml->infoFactura->importeTotal;

            $invoice = Invoice::create([
                'supplier_id' => $supplier->id,
                'document_type' => 'invoice',
                'access_key' => $accessKey,
                'invoice_number' => (string) $xml->infoTributaria->secuencial,
                'issue_date' => $issueDate,
                'subtotal' => $subtotal_factura,
                'discount' => $globalDiscount,
                'tax' => $tax_factura,
                'total' => $total_factura,
                'invoice_process' => 2, // 2 = no procesado por defecto
            ]);

            /** -----------------------------
             * 6. INVOICE ITEMS (PRODUCTS)
             * ------------------------------*/
            $selectedIndicesJson = $request->input('selected_indices');
            $selectedIndices = $selectedIndicesJson ? json_decode($selectedIndicesJson, true) : null;

            $itemIndex = 0;
            foreach ($xml->detalles->detalle as $item) {
                if ($selectedIndices !== null && !in_array($itemIndex, $selectedIndices)) {
                    $itemIndex++;
                    continue;
                }
                // Descuento por línea
                $lineDiscount = isset($item->descuento) ? (float) $item->descuento : 0;

                // Datos base
                $item_type = (int) $request->item_type;
                $quantity = (float) $item->cantidad;
                if ($quantity <= 0) $quantity = 1;
                $unitPrice = (float) $item->precioUnitario;
                $subtotal = (float) $item->precioTotalSinImpuesto;

                if ($unitPrice <= 0 && $quantity > 0 && $subtotal > 0) {
                    $unitPrice = round($subtotal / $quantity, 4);
                }
                if ($subtotal <= 0 && $quantity > 0 && $unitPrice > 0) {
                    $subtotal = round(($quantity * $unitPrice) - $lineDiscount, 4);
                }

                // Impuestos por ítem
                $itemTax = 0;
                if (isset($item->impuestos->impuesto)) {
                    foreach ($item->impuestos->impuesto as $taxItem) {
                        $itemTax += (float) $taxItem->valor;
                    }
                }

                // Total final del ítem
                $total = round($subtotal - $lineDiscount + $itemTax, 2);

                /** -----------------------------
                 * 6.1 VERIFICAR Y CREAR/ACTUALIZAR PRODUCTO
                 * ------------------------------*/
                $code = trim((string) $item->codigoPrincipal);
                $description = (string) $item->descripcion;

                // Solo procesar productos si item_type = 1

                $invoice_items = InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'code' => $code,
                    'description' => $description,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal, // ✅ CLAVE para evitar error SQL
                    'discount' => $lineDiscount,
                    'tax' => $itemTax,
                    'total' => $total,
                    'item_type' => $item_type,
                ]);

                $itemIndex++;
            }

            DB::commit();

            /** -----------------------------
             * RESPONSE (NO TOCADO)
             * ------------------------------*/
            return response()->json(
                [
                    'status' => 200,
                    'message' => 'Factura importada con éxito.',
                    'data' => [
                        'id' => $invoice->id,
                        'supplier' => [
                            'id' => $invoice->supplier->id,
                            'name' => $invoice->supplier->name,
                            'trade_name' => $invoice->supplier->trade_name,
                            'address' => $invoice->supplier->address,
                            'tax_id' => $invoice->supplier->tax_id,
                        ],
                        'invoice_number' => $invoice->invoice_number,
                        'issue_date' => $invoice->issue_date,
                        'subtotal' => $invoice->subtotal,
                        'disscount' => $invoice->disscount,
                        'tax' => $invoice->tax,
                        'total' => $invoice->total,
                        'invoice_items' => $invoice_items,
                    ],
                ],
                201,
            );
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(
                [
                    'message' => 'Error importing invoice',
                    'error' => $e->getMessage(),
                ],
                500,
            );
        }
    }

    public function generateNextInternalNumber(): string
    {
        $lastInternal = Invoice::where('invoice_number', 'LIKE', 'INT-%')->orderByDesc('id')->first();
        $nextNum = 1;
        if ($lastInternal && preg_match('/INT-(\d+)/i', $lastInternal->invoice_number, $matches)) {
            $nextNum = ((int)$matches[1]) + 1;
        }
        return 'INT-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);
    }

    public function nextInternalNumber()
    {
        return response()->json([
            'status' => 200,
            'next_internal_number' => $this->generateNextInternalNumber(),
        ]);
    }

    public function config()
    {
        $suppliers = Supplier::orderBy('name', 'asc')->get();
        $category = ProductCategorie::orderBy('title', 'asc')->get();
        $brands = Product::whereNotNull('brand')
            ->where('brand', '!=', '')
            ->distinct()
            ->orderBy('brand', 'asc')
            ->pluck('brand');

        // Marcas más registradas en el sistema (ordenadas por frecuencia real en products)
        $topBrands = Product::query()
            ->selectRaw('UPPER(TRIM(brand)) as normalized_brand, COUNT(*) as total_count')
            ->whereNotNull('brand')
            ->whereRaw("TRIM(brand) != ''")
            ->whereRaw("UPPER(TRIM(brand)) NOT IN ('SM', 'S/M', 'N/A', 'NA', 'SIN MARCA', 'GENERICA', 'GENÉRICA')")
            ->groupByRaw('UPPER(TRIM(brand))')
            ->orderByDesc('total_count')
            ->limit(10)
            ->pluck('normalized_brand')
            ->values();

        return response()->json([
            'status' => 200,
            'suppliers' => $suppliers,
            'categories' => $category,
            'brands' => $brands,
            'top_brands' => $topBrands,
            'next_internal_number' => $this->generateNextInternalNumber(),
        ]);
    }

    public function checkDuplicate(Request $request)
    {
        $accessKey = trim($request->get('access_key', ''));
        $invoiceNumber = trim($request->get('invoice_number', ''));
        $supplierRuc = trim($request->get('supplier_ruc', ''));
        $supplierId = $request->get('supplier_id');

        $duplicate = null;

        // 1. Buscar por Clave de Acceso exacta
        if (!empty($accessKey) && strlen($accessKey) >= 10 && !str_contains($accessKey, 'e+')) {
            $duplicate = Invoice::with(['supplier', 'invoice_items'])
                ->where('access_key', $accessKey)
                ->first();
        }

        // 2. Si no se encontró por clave de acceso, buscar por número de factura y proveedor
        if (!$duplicate && !empty($invoiceNumber)) {
            $cleanSecuencial = ltrim($invoiceNumber, '0');
            if (empty($cleanSecuencial)) {
                $cleanSecuencial = '0';
            }
            $paddedSecuencial = str_pad($cleanSecuencial, 9, '0', STR_PAD_LEFT);

            $query = Invoice::with(['supplier', 'invoice_items'])
                ->where(function ($q) use ($invoiceNumber, $cleanSecuencial, $paddedSecuencial) {
                    $q->where('invoice_number', $invoiceNumber)
                      ->orWhere('invoice_number', $paddedSecuencial)
                      ->orWhere('invoice_number', 'LIKE', "%{$paddedSecuencial}")
                      ->orWhere('invoice_number', 'LIKE', "%{$cleanSecuencial}");
                });

            // Normalizar variaciones de RUC (con y sin cero inicial)
            $rucsToMatch = [];
            if (!empty($supplierRuc)) {
                $rucsToMatch[] = $supplierRuc;
                $rucsToMatch[] = ltrim($supplierRuc, '0');
                $rucsToMatch[] = str_pad($supplierRuc, 13, '0', STR_PAD_LEFT);
            }

            // Buscar todos los IDs de proveedores que coincidan
            $supplierIds = [];
            if (!empty($supplierId) && is_numeric($supplierId)) {
                $supplierIds[] = (int)$supplierId;
            }
            if (!empty($rucsToMatch)) {
                $matchingSupIds = Supplier::whereIn('ruc', $rucsToMatch)
                    ->orWhereIn('tax_id', $rucsToMatch)
                    ->pluck('id')
                    ->toArray();
                $supplierIds = array_unique(array_merge($supplierIds, $matchingSupIds));
            }

            if (!empty($supplierIds)) {
                $query->whereIn('supplier_id', $supplierIds);
                $duplicate = $query->first();
            } else {
                $duplicate = $query->first();
            }
        }

        if ($duplicate) {
            return response()->json([
                'status' => 200,
                'exists' => true,
                'message' => 'Esta factura ya fue registrada previamente en el sistema.',
                'invoice' => [
                    'id' => $duplicate->id,
                    'invoice_number' => $duplicate->invoice_number,
                    'access_key' => $duplicate->access_key,
                    'issue_date' => $duplicate->issue_date ? Carbon::parse($duplicate->issue_date)->format('Y-m-d') : null,
                    'total' => (float)$duplicate->total,
                    'supplier' => $duplicate->supplier ? [
                        'id' => $duplicate->supplier->id,
                        'name' => $duplicate->supplier->name,
                        'ruc' => $duplicate->supplier->ruc,
                    ] : null,
                    'created_at' => $duplicate->created_at ? $duplicate->created_at->format('d/m/Y H:i') : null,
                ]
            ]);
        }

        return response()->json([
            'status' => 200,
            'exists' => false,
        ]);
    }

    public function pdf(Request $request, $id, PurchasePdfService $pdfService)
    {
        $invoice = Invoice::findOrFail($id);
        $download = $request->boolean('download');

        return $pdfService->generatePurchasePdf($invoice, $download);
    }

    public function show($id)
    {
        $invoice = Invoice::with([
            'supplier',
            'invoice_items',
            'expenseDetails',
            'financeRecords.paymentDistributions.account',
            'accountPayable',
        ])->findOrFail($id);

        return response()->json(
            [
                'status' => 200,
                'data' => [
                    'id' => $invoice->id,
                    'supplier' => [
                        'id' => $invoice->supplier->id,
                        'name' => $invoice->supplier->name,
                        'trade_name' => $invoice->supplier->trade_name,
                        'address' => $invoice->supplier->address,
                        'tax_id' => $invoice->supplier->tax_id,
                        'ruc' => $invoice->supplier->ruc,
                    ],
                    'invoice_number' => $invoice->invoice_number,
                    'document_type' => $invoice->document_type ?: 'invoice',
                    'invoice_process' => $invoice->invoice_process,
                    'is_expense' => (bool) $invoice->is_expense,
                    'issue_date' => $invoice->issue_date,
                    'subtotal' => $invoice->subtotal,
                    'discount' => $invoice->discount,
                    'tax' => $invoice->tax,
                    'total' => $invoice->total,
                    'invoice_items' => $invoice->invoice_items,
                    'expense_details' => $invoice->expenseDetails,
                    'finance_records' => $invoice->financeRecords,
                    'account_payable' => $invoice->accountPayable,
                ],
            ],
            200,
        );
    }

    public function updateType(Request $request, $id)
    {
        $request->validate([
            'item_type' => 'required|int|max:55',
            'usage_type' => 'nullable|string|in:commercial_product,workshop_consumable,workshop_stock_unit',
            'product_categorie_id' => 'nullable|int|exists:product_categories,id',
            'brand' => 'nullable|string|max:100',
        ]);
        $invoiceItem = InvoiceItem::find($id);
        if (!$invoiceItem) {
            return response()->json(['message' => 'Item de factura no encontrado'], 404);
        }
        $invoiceItem->item_type = (int) $request->input('item_type');

        if ($request->has('usage_type')) {
            $invoiceItem->usage_type = $request->input('usage_type');
        } else {
            $invoiceItem->usage_type = $invoiceItem->item_type == 3 
                ? 'workshop_stock_unit' 
                : ($invoiceItem->item_type == 2 ? 'workshop_consumable' : 'commercial_product');
        }

        // Actualizar categoría si se proporciona
        if ($request->has('product_categorie_id')) {
            $invoiceItem->product_categorie_id = $request->input('product_categorie_id');
        }

        // Actualizar marca si se proporciona
        if ($request->has('brand')) {
            $newBrand = trim($request->input('brand')) ?: 'SM';
            $invoiceItem->brand = $newBrand;

            if (!empty($invoiceItem->code)) {
                Product::where('sku', $invoiceItem->code)
                    ->orWhere('code_aux', $invoiceItem->code)
                    ->update(['brand' => $newBrand]);
            }
        }

        // Sincronizar usage_type en el producto si ya existe en catálogo
        if (!empty($invoiceItem->code)) {
            Product::where('sku', $invoiceItem->code)
                ->orWhere('code_aux', $invoiceItem->code)
                ->update(['usage_type' => $invoiceItem->usage_type]);
        }

        $invoiceItem->save();

        return response()->json([
            'invoiceItem' => $invoiceItem->fresh(['category']),
            'status' => 200,
        ]);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'supplier_id' => 'nullable|exists:suppliers,id',
            'access_key' => 'nullable|string',
            'invoice_number' => 'required|string',
            'issue_date' => 'required|date',
            'subtotal' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'invoice_process' => 'nullable|integer',
            'customer_id' => 'nullable|exists:users,id',
            'sucursal_id' => 'nullable|exists:sucursales,id',
        ]);

        $invoice = Invoice::find($id);
        if (!$invoice) {
            return response()->json(['message' => 'Factura no encontrada'], 404);
        }

        $invoice->update($validated);

        return response()->json([
            'invoice' => $invoice->fresh(['supplier', 'customer', 'sucursal']),
            'status' => 200,
        ]);
    }

    public function processInvoice(Request $request)
    {
        try {
            // Validar datos requeridos
            $validated = $request->validate([
                'invoice' => 'required|integer|exists:invoices,id',
                'categorie_id' => 'nullable|int|exists:product_categories,id',
                'payment_type' => 'required|string|in:efectivo,credito,aporte',
                'account_id' => 'nullable|integer|exists:accounts,id',
                'partner_id' => 'nullable|integer|exists:partners,id',
                'payment_distributions' => 'nullable|array',
                'payment_distributions.*.account_id' => 'required|integer|exists:accounts,id',
                'payment_distributions.*.amount' => 'required|numeric|min:0.01',
                'payment_distributions.*.payment_method' => 'required|string',
            ]);

            // Obtener la factura actual
            $invoiceModel = Invoice::with('supplier')->find($validated['invoice']);
            if (!$invoiceModel) {
                return response()->json([
                    'status' => 404,
                    'message' => 'Factura no encontrada',
                ], 404);
            }

            // Obtener todos los ítems de la factura
            $invoiceItems = InvoiceItem::where('invoice_id', $invoiceModel->id)->get();

            if ($invoiceItems->isEmpty()) {
                return response()->json([
                    'status' => 404,
                    'message' => 'No se encontraron ítems en esta factura',
                ], 404);
            }

            // Validar que todos los ítems de tipo producto comercial para venta tengan categoría asignada
            foreach ($invoiceItems as $invoiceItem) {
                $isCommercial = (int) $invoiceItem->item_type === 1 || $invoiceItem->usage_type === Product::USAGE_COMMERCIAL_PRODUCT;
                if ($isCommercial && empty($invoiceItem->product_categorie_id) && empty($validated['categorie_id'])) {
                    return response()->json([
                        'status' => 422,
                        'message' => 'No se puede procesar la factura porque hay productos físicos de venta sin categoría asignada. Por favor, asigne categorías en el detalle de la factura antes de procesarla.',
                    ], 422);
                }
            }

            $processedCount = 0;
            $defaultWarehouseId = \App\Models\Config\Warehouse::first()?->id ?? 1;
            $defaultUnitId = \App\Models\Config\Unit::first()?->id ?? 1;
            $defaultTaxRate = (float) config('app.default_tax_rate', 15.00);

            // Procesar cada ítem de la factura según su clasificación (Comercial vs Insumo Taller)
            foreach ($invoiceItems as $invoiceItem) {
                $category = $validated['categorie_id'] ?? $invoiceItem->product_categorie_id;

                $item_type = (int) $invoiceItem->item_type;
                $usage_type = $invoiceItem->usage_type ?: ($item_type === 3 ? Product::USAGE_WORKSHOP_STOCK_UNIT : ($item_type === 2 ? Product::USAGE_WORKSHOP_CONSUMABLE : Product::USAGE_COMMERCIAL_PRODUCT));
                $code = $invoiceItem->code;
                $description = $invoiceItem->description;
                $quantity = (float) $invoiceItem->quantity;
                $subtotal = (float) $invoiceItem->subtotal; // Subtotal sin IVA, con descuentos aplicados
                $itemTotal = (float) $invoiceItem->total;

                $isCommercial = $usage_type === Product::USAGE_COMMERCIAL_PRODUCT || $item_type === 1;
                $isWorkshopStock = $usage_type === Product::USAGE_WORKSHOP_STOCK_UNIT || $item_type === 3;
                $isWorkshopConsumable = $usage_type === Product::USAGE_WORKSHOP_CONSUMABLE || $item_type === 2;

                $realPurchasePrice = $quantity > 0 ? ($subtotal / $quantity) : 0;
                $salePrice = $realPurchasePrice * 1.5; // Margen referencial del 50%
                $profit = max(0.0, $salePrice - $realPurchasePrice);
                $maxDiscount = round($profit * 0.50, 2);
                $discountPercentage = $salePrice > 0 ? round(($maxDiscount / $salePrice) * 100, 2) : 0.0;

                $codeAux = !empty($invoiceItem->code_aux) 
                    ? $invoiceItem->code_aux 
                    : (!empty($code) ? ('LE' . $code) : null);

                // 1. PRODUCTO COMERCIAL PARA VENTA (Inventario regular en POS)
                if ($isCommercial) {
                    $product = Product::withTrashed()
                        ->where(function ($q) use ($code, $description) {
                            $q->where('sku', $code);
                            if (!empty($description)) {
                                $q->orWhere('description', $description);
                            }
                        })
                        ->first();

                    if (!$product) {
                        $product = Product::create([
                            'description' => $description,
                            'sku' => $code,
                            'imagen' => null,
                            'code_aux' => $codeAux,
                            'uses' => null,
                            'product_categorie_id' => $category,
                            'warehouse_id' => $defaultWarehouseId,
                            'unit_id' => $defaultUnitId,
                            'supplier_id' => $invoiceModel->supplier_id,
                            'price' => $realPurchasePrice,
                            'price_sale' => $salePrice,
                            'purchase_price' => $realPurchasePrice,
                            'tax_rate' => $defaultTaxRate,
                            'max_discount' => $maxDiscount,
                            'discount_percentage' => $discountPercentage,
                            'brand' => !empty($invoiceItem->brand) ? $invoiceItem->brand : 'SM',
                            'stock' => $quantity,
                            'item_type' => 1,
                            'usage_type' => Product::USAGE_COMMERCIAL_PRODUCT,
                            'min_stock' => 1,
                            'max_stock' => 5,
                            'is_taxable' => 1,
                            'is_gift' => 2,
                            'notes' => 'Producto importado desde la Factura: ' . $invoiceModel->invoice_number,
                            'state' => 1,
                        ]);
                        $processedCount++;
                    } else {
                        if ($product->trashed()) {
                            $product->restore();
                            $product->stock = 0;
                        }

                        $product->stock += $quantity;
                        $product->state = 1;
                        $product->item_type = 1;
                        $product->usage_type = Product::USAGE_COMMERCIAL_PRODUCT;
                        $product->price = $realPurchasePrice;
                        $product->price_sale = $salePrice;
                        $product->purchase_price = $realPurchasePrice;
                        $product->max_discount = $maxDiscount;
                        $product->discount_percentage = $discountPercentage;
                        if (!empty($invoiceItem->brand) && $invoiceItem->brand !== 'SM') {
                            $product->brand = $invoiceItem->brand;
                        }
                        if (empty($product->code_aux) && !empty($codeAux)) {
                            $product->code_aux = $codeAux;
                        }
                        $product->save();
                        $processedCount++;
                    }
                }
                // 2. INSUMO POR CAJA/ENVASE (Stock interno de taller)
                elseif ($isWorkshopStock) {
                    $product = Product::withTrashed()
                        ->where(function ($q) use ($code, $description) {
                            $q->where('sku', $code);
                            if (!empty($description)) {
                                $q->orWhere('description', $description);
                            }
                        })
                        ->first();

                    if (!$product) {
                        $product = Product::create([
                            'description' => $description,
                            'sku' => $code,
                            'imagen' => null,
                            'code_aux' => $codeAux,
                            'uses' => null,
                            'product_categorie_id' => $category ?: \App\Models\Config\ProductCategorie::first()?->id,
                            'warehouse_id' => $defaultWarehouseId,
                            'unit_id' => $defaultUnitId,
                            'supplier_id' => $invoiceModel->supplier_id,
                            'price' => $realPurchasePrice,
                            'price_sale' => $realPurchasePrice,
                            'purchase_price' => $realPurchasePrice,
                            'tax_rate' => $defaultTaxRate,
                            'brand' => !empty($invoiceItem->brand) ? $invoiceItem->brand : 'N/A',
                            'stock' => $quantity, // Envases / cajas en taller
                            'item_type' => 3,
                            'usage_type' => Product::USAGE_WORKSHOP_STOCK_UNIT,
                            'min_stock' => 1,
                            'max_stock' => 10,
                            'is_taxable' => 1,
                            'is_gift' => 2,
                            'notes' => 'Insumo Taller por Envase de Factura: ' . $invoiceModel->invoice_number,
                            'state' => 1,
                        ]);
                        $processedCount++;
                    } else {
                        if ($product->trashed()) {
                            $product->restore();
                            $product->stock = 0;
                        }

                        $product->stock += $quantity;
                        $product->state = 1;
                        $product->item_type = 3;
                        $product->usage_type = Product::USAGE_WORKSHOP_STOCK_UNIT;
                        $product->price = $realPurchasePrice;
                        $product->purchase_price = $realPurchasePrice;
                        if (!empty($invoiceItem->brand) && $invoiceItem->brand !== 'SM') {
                            $product->brand = $invoiceItem->brand;
                        }
                        $product->save();
                        $processedCount++;
                    }

                    ExpenseDetail::create([
                        'invoice_id' => $invoiceModel->id,
                        'description' => trim((string) $description) . " ({$quantity} envases/cajas)",
                        'category' => 'Insumos Taller (Stock Envases)',
                        'total' => $itemTotal,
                    ]);
                }
                // 3. INSUMO DIRECTO / GASTO OPERATIVO INMEDIATO
                else {
                    ExpenseDetail::create([
                        'invoice_id' => $invoiceModel->id,
                        'description' => trim((string) $description),
                        'category' => 'Insumos Directos de Taller',
                        'total' => $itemTotal,
                    ]);
                }
            }

            // Actualizar el estado de la factura (1 = procesada)
            $invoiceModel->update([
                'invoice_process' => 1
            ]);

            // --- REGISTRAR MOVIMIENTO FINANCIERO / CUENTA POR PAGAR ---
            // Solo si no existe ya un registro para evitar duplicados en la parte financiera y cuentas por pagar
            $exists = \App\Models\Finance\FinanceRecord::where('invoice_number', $invoiceModel->invoice_number)->exists();
            $payableExists = \App\Models\Finance\AccountPayable::where('invoice_id', $invoiceModel->id)->exists();

            if (!$exists && !$payableExists) {
                if ($validated['payment_type'] === 'efectivo') {
                    $hasDistributions = !empty($validated['payment_distributions']);

                    if ($hasDistributions) {
                        $totalDist = array_sum(array_column($validated['payment_distributions'], 'amount'));
                        if (abs($totalDist - $invoiceModel->total) > 0.01) {
                            return response()->json([
                                'status' => 422,
                                'message' => 'La suma de los montos de pago ($' . number_format($totalDist, 2) . ') debe coincidir con el total de la factura ($' . number_format($invoiceModel->total, 2) . ').',
                            ], 422);
                        }
                    } else {
                        if (empty($validated['account_id'])) {
                            return response()->json([
                                'status' => 422,
                                'message' => 'Se requiere seleccionar al menos una cuenta para registrar el pago.',
                            ], 422);
                        }
                    }

                    $supplierName = $invoiceModel->supplier ? ($invoiceModel->supplier->trade_name ?? $invoiceModel->supplier->name) : ('#' . $invoiceModel->supplier_id);
                    $financeRecord = new \App\Models\Finance\FinanceRecord([
                        'type' => \App\Models\Finance\FinanceRecord::TYPE_EXPENSE, // 1 = Egreso
                        'amount' => $invoiceModel->total,
                        'invoice_number' => $invoiceModel->invoice_number,
                        'description' => 'Pago por Compra XML a Proveedor ' . $supplierName,
                        'user_id' => Auth::check() ? Auth::id() : 1,
                        'entry_date' => \Carbon\Carbon::parse($invoiceModel->issue_date)->toDateString()
                    ]);

                    if (!$hasDistributions) {
                        $financeRecord->account_id = $validated['account_id'];
                    } else {
                        $financeRecord->account_id = $validated['payment_distributions'][0]['account_id'];
                    }

                    $financeRecord->save();

                    if ($hasDistributions) {
                        foreach ($validated['payment_distributions'] as $dist) {
                            $distribution = \App\Models\Finance\PaymentDistribution::create([
                                'finance_record_id' => $financeRecord->id,
                                'account_id' => $dist['account_id'],
                                'amount' => $dist['amount'],
                                'payment_method' => $dist['payment_method'],
                            ]);

                            $distribution->registerMovement(
                                $dist['account_id'],
                                'expense',
                                $dist['amount'],
                                $financeRecord->description . ' - ' . ($dist['payment_method'] === 'cash' ? 'Efectivo' : 'Transferencia'),
                                $financeRecord->entry_date instanceof \Carbon\Carbon ? $financeRecord->entry_date->toDateString() : $financeRecord->entry_date,
                                [
                                    'finance_record_id' => $financeRecord->id,
                                    'record_type' => 1,
                                    'invoice' => $financeRecord->invoice_number,
                                ]
                            );

                            $account = \App\Models\Finance\Account::find($dist['account_id']);
                            if ($account) {
                                $account->updateBalance($dist['amount'], 1); // 1 = Egreso
                            }
                        }
                    } else {
                        $accountId = $validated['account_id'];
                        $distribution = \App\Models\Finance\PaymentDistribution::create([
                            'finance_record_id' => $financeRecord->id,
                            'account_id' => $accountId,
                            'amount' => $invoiceModel->total,
                            'payment_method' => $financeRecord->payment_method ?? 'cash',
                        ]);

                        $distribution->registerMovement(
                            $accountId,
                            'expense',
                            $invoiceModel->total,
                            $financeRecord->description,
                            $financeRecord->entry_date instanceof \Carbon\Carbon ? $financeRecord->entry_date->toDateString() : $financeRecord->entry_date,
                            [
                                'finance_record_id' => $financeRecord->id,
                                'record_type' => 1,
                                'invoice' => $financeRecord->invoice_number,
                            ]
                        );

                        $account = \App\Models\Finance\Account::find($accountId);
                        if ($account) {
                            $account->updateBalance($invoiceModel->total, 1);
                        }
                    }
                } else if ($validated['payment_type'] === 'aporte') {
                    if (empty($validated['partner_id'])) {
                        return response()->json([
                            'status' => 422,
                            'message' => 'Se requiere seleccionar un socio para el pago con aporte.',
                        ], 422);
                    }

                    // Buscar la cuenta ligada a los aportes de capital del socio
                    $aporte = \App\Models\Partner\AporteCapital::where('partner_id', $validated['partner_id'])->latest()->first();
                    if (!$aporte || !$aporte->cuenta_id) {
                        return response()->json([
                            'status' => 422,
                            'message' => 'El socio seleccionado no tiene aportes de capital ni cuenta asociada.',
                        ], 422);
                    }

                    $accountId = $aporte->cuenta_id;

                    $supplierName = $invoiceModel->supplier ? ($invoiceModel->supplier->trade_name ?? $invoiceModel->supplier->name) : ('#' . $invoiceModel->supplier_id);
                    $financeRecord = new \App\Models\Finance\FinanceRecord([
                        'type' => \App\Models\Finance\FinanceRecord::TYPE_EXPENSE, // 1 = Egreso
                        'amount' => $invoiceModel->total,
                        'invoice_number' => $invoiceModel->invoice_number,
                        'description' => 'Pago por Compra XML a Proveedor ' . $supplierName . ' (Financiado por Aporte de Socio)',
                        'user_id' => Auth::check() ? Auth::id() : 1,
                        'account_id' => $accountId,
                        'entry_date' => \Carbon\Carbon::parse($invoiceModel->issue_date)->toDateString()
                    ]);

                    $financeRecord->save();

                    $distribution = \App\Models\Finance\PaymentDistribution::create([
                        'finance_record_id' => $financeRecord->id,
                        'account_id' => $accountId,
                        'amount' => $invoiceModel->total,
                        'payment_method' => $financeRecord->payment_method ?? 'cash',
                    ]);

                    $distribution->registerMovement(
                        $accountId,
                        'expense',
                        $invoiceModel->total,
                        $financeRecord->description,
                        $financeRecord->entry_date instanceof \Carbon\Carbon ? $financeRecord->entry_date->toDateString() : $financeRecord->entry_date,
                        [
                            'finance_record_id' => $financeRecord->id,
                            'record_type' => 1,
                            'invoice' => $financeRecord->invoice_number,
                        ]
                    );

                    $account = \App\Models\Finance\Account::find($accountId);
                    if ($account) {
                        $account->updateBalance($invoiceModel->total, 1);
                    }
                } else if ($validated['payment_type'] === 'credito') {
                    \App\Models\Finance\AccountPayable::create([
                        'supplier_id' => $invoiceModel->supplier_id,
                        'invoice_id' => $invoiceModel->id,
                        'total_amount' => $invoiceModel->total,
                        'amount_paid' => 0,
                        'status' => 'pending',
                        'due_date' => \Carbon\Carbon::now()->addDays(30), // Por defecto 30 días
                    ]);
                }
            }

            return response()->json([
                'message' => $processedCount . ' producto(s) procesado(s) correctamente',
                'status' => 200,
                'invoice' => $invoiceModel->fresh(['supplier']),
                'processed_items' => $processedCount,
                'total_items' => $invoiceItems->count(),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 422,
                'message' => 'Error de validación',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al procesar la factura',
                'error' => $th->getMessage(),
            ], 500);
        }
    }
    public function destroy($id)
    {
        return DB::transaction(function () use ($id) {
            try {
                $invoice = Invoice::findOrFail($id);

                // 1. Revertir inventario si es ingreso de inventario y la factura fue procesada
                if (!$invoice->is_expense && (int) $invoice->invoice_process === 1) {
                    $invoiceItems = InvoiceItem::where('invoice_id', $invoice->id)->get();
                    foreach ($invoiceItems as $item) {
                        if ((int) $item->item_type === 1 || (int) $item->item_type === 3 || $item->usage_type === Product::USAGE_WORKSHOP_STOCK_UNIT) { // 1 = Mercadería comercial, 3 = Insumo por envase
                            $product = null;
                            if (!empty($item->code)) {
                                $product = Product::where('sku', $item->code)->first();
                            }
                            if (!$product && !empty($item->description)) {
                                $product = Product::where('description', $item->description)->first();
                            }

                            if ($product) {
                                // Revertir stock restando la cantidad comprada
                                $product->stock = max(0, (float) $product->stock - (float) $item->quantity);
                                $product->save();
                            }
                        }
                    }
                }

                // 2. Revertir Cuentas por Pagar (Compras a Crédito)
                $accountPayable = \App\Models\Finance\AccountPayable::where('invoice_id', $invoice->id)->first();
                if ($accountPayable) {
                    if ((float) $accountPayable->amount_paid > 0) {
                        return response()->json([
                            'status' => 400,
                            'message' => 'No se puede eliminar la factura porque ya existen abonos o pagos asociados a la cuenta por pagar.'
                        ], 400);
                    }
                    $accountPayable->delete();
                }

                // 3. Revertir Movimientos Financieros (Pagos al Contado/Aportes)
                if ($invoice->invoice_number) {
                    $financeRecords = \App\Models\Finance\FinanceRecord::where('invoice_number', $invoice->invoice_number)->get();
                    foreach ($financeRecords as $financeRecord) {
                        $paymentDistributions = $financeRecord->paymentDistributions;
                        if ($paymentDistributions && $paymentDistributions->count() > 0) {
                            foreach ($paymentDistributions as $distribution) {
                                // Eliminar el movimiento financiero asociado
                                if (method_exists($distribution, 'financialMovement')) {
                                    $distribution->financialMovement()->delete();
                                }

                                // Revertir saldo en la cuenta bancaria / efectivo
                                $account = \App\Models\Finance\Account::find($distribution->account_id);
                                if ($account) {
                                    // Como fue un egreso (type = 1), devolvemos el dinero usando type=0 (Ingreso)
                                    $account->updateBalance($distribution->amount, 0);
                                }
                            }
                        } else {
                            // Lógica de respaldo
                            if (method_exists($financeRecord, 'financialMovement')) {
                                $financeRecord->financialMovement()->delete();
                            }
                            $account = \App\Models\Finance\Account::find($financeRecord->account_id);
                            if ($account) {
                                $account->updateBalance($financeRecord->amount, 0);
                            }
                        }
                        // Borrar el registro financiero
                        $financeRecord->delete();
                    }
                }

                // 4. Borrar detalles (gastos o items) y la factura
                \App\Models\Invoice\ExpenseDetail::where('invoice_id', $invoice->id)->delete();
                InvoiceItem::where('invoice_id', $invoice->id)->delete();
                $invoice->delete();

                return response()->json([
                    'status' => 200,
                    'message' => 'Factura y todos sus registros asociados eliminados correctamente.',
                ]);
            } catch (\Exception $e) {
                return response()->json([
                    'status' => 500,
                    'message' => 'Error al eliminar la factura.',
                    'error' => $e->getMessage()
                ], 500);
            }
        });
    }
}
