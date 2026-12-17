<?php

namespace App\Http\Controllers\Api\WorkOrder;

use App\Http\Controllers\Controller;
use App\Models\WorkOrder\WorkOrder;
use App\Models\Product\Product;
use App\Services\WorkOrder\WorkOrderSaleSync;
use App\Helpers\PdfHelper;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Barryvdh\DomPDF\Facade\Pdf;

class WorkOrderController extends Controller
{
    /**
     * Get next sequence number
     */
    public function getNextNumber(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => \App\Services\SequenceService::previewNextWorkOrderNumber()
        ]);
    }
    /**
     * Store a newly created work order in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $isDraft = $request->boolean('is_draft');
        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'vehicle_id' => 'nullable|exists:vehicles,id',
            'user_id' => 'required|exists:users,id',
            'mileage' => 'nullable|integer',
            'fuel_level' => 'nullable|string|max:50',
            'observations' => 'nullable|string',
            'technicians' => 'nullable|array',
            'technicians.*' => 'exists:employees,id',
            'items' => $isDraft ? 'nullable|array' : 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.description' => 'required|string',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.type' => 'required|in:product,service',
            'number' => 'nullable|string|unique:work_orders,number',
            'date' => 'required|date',
            'is_draft' => 'nullable|boolean',
            'quote_id' => 'nullable|integer',
            'quotation_id' => 'nullable|integer',
        ], [
            'items.required' => 'Debe agregar al menos un producto o servicio a la orden de trabajo.',
            'items.min' => 'Debe agregar al menos un producto o servicio a la orden de trabajo.',
        ]);


        // Usar el número enviado si existe. Si no, se autogenerará dentro de la transacción.
        if ($request->filled('number')) {
            $validated['number'] = $request->input('number');
        }
        $validated['status'] = $request->boolean('is_draft') ? 'draft' : 'received';

        // Validar stock estricto (acumulado por producto físico) antes de crear orden o borrador
        if (isset($validated['items']) && is_array($validated['items'])) {
            $requestedByProduct = [];
            foreach ($validated['items'] as $item) {
                if (isset($item['type']) && $item['type'] === 'service') {
                    continue;
                }
                if (!empty($item['product_id'])) {
                    $pid = (int) $item['product_id'];
                    $requestedByProduct[$pid] = ($requestedByProduct[$pid] ?? 0) + (float) ($item['quantity'] ?? 1);
                }
            }

            foreach ($requestedByProduct as $productId => $totalQty) {
                $product = Product::find($productId);
                if ($product && (int) $product->item_type === 1) {
                    $available = (float) ($product->stock ?? 0);
                    if ($available <= 0) {
                        return response()->json([
                            'success' => false,
                            'message' => "El producto «{$product->description}» tiene stock 0 (agotado) y no puede incluirse en la orden de trabajo.",
                            'error' => 'stock_insufficient'
                        ], 422);
                    }
                    if ($available < $totalQty) {
                        $missing = round($totalQty - $available, 2);
                        return response()->json([
                            'success' => false,
                            'message' => "Stock insuficiente para el producto: {$product->description}. Disponible: {$available}, Solicitado: {$totalQty} (faltan {$missing}).",
                            'error' => 'stock_insufficient'
                        ], 422);
                    }
                }
            }
        }

        if (!$request->boolean('is_draft')) {
            // Validar descuentos máximos
            if (isset($validated['items']) && is_array($validated['items'])) {
                foreach ($validated['items'] as $item) {
                    if (isset($item['product_id']) && $item['product_id']) {
                        $product = Product::find($item['product_id']);
                        if ($product && $product->item_type == 1 && $product->max_discount !== null) {
                            $maxDiscountAmount = $item['quantity'] * $product->max_discount;
                            $itemDiscount = isset($item['discount']) ? $item['discount'] : 0;
                            if ($itemDiscount > $maxDiscountAmount) {
                                $maxRounded = number_format($maxDiscountAmount, 2);
                                $ingresadoRounded = number_format($itemDiscount, 2);
                                return response()->json([
                                    'success' => false,
                                    'message' => "El descuento total de \${$ingresadoRounded} ingresado en el producto '{$product->description}' supera el límite permitido. El descuento máximo total aceptado para este producto es de \${$maxRounded}.",
                                    'error' => 'discount_exceeded'
                                ], 400);
                            }
                        }
                    }
                }
            }
        }

        $workOrder = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $request) {
            $validated['number'] = \App\Services\SequenceService::consumeGlobalNumber($validated['number'] ?? null);

            $workOrder = WorkOrder::create($validated);

            // Guardar los técnicos de la orden de trabajo
            if (isset($validated['technicians']) && is_array($validated['technicians'])) {
                $workOrder->technicians()->attach($validated['technicians']);
            }

            // Guardar los items de la orden de trabajo
            if (isset($validated['items']) && is_array($validated['items'])) {
                foreach ($validated['items'] as $item) {
                    $subtotal = ($item['quantity'] * $item['unit_price']) - ($item['discount'] ?? 0);
                    $workOrder->items()->create([
                        'product_id' => $item['product_id'] ?? null,
                        'description' => $item['description'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'discount' => $item['discount'] ?? 0,
                        'subtotal' => $subtotal,
                        'type' => $item['type'],
                    ]);
                }
            }

            $quoteId = $request->input('quote_id') ?? $request->input('quotation_id');
            if ($quoteId) {
                \App\Models\Sales\Quote::where('id', $quoteId)->update([
                    'converted_work_order_id' => $workOrder->id,
                    'status' => 'completed',
                ]);

                \App\Models\Sales\Sale::where('id', $quoteId)->where('document_type', 'quote')->update([
                    'work_order_id' => $workOrder->id,
                    'status' => 'completed',
                ]);
            }

            // Generar recordatorios automáticos de mantenimiento preventivo si tiene vehículo y kilometraje
            try {
                app(\App\Services\MaintenanceSchedulerService::class)->scheduleMaintenanceFromWorkOrder($workOrder);
            } catch (\Exception $schedulerError) {
                \Illuminate\Support\Facades\Log::warning('Error al programar mantenimiento preventivo:', ['error' => $schedulerError->getMessage()]);
            }

            // Guardar comprobantes adjuntos si fueron enviados en el request
            if ($request->hasFile('receipts')) {
                try {
                    $storageService = app(\App\Services\InvoiceStorageService::class);
                    $clientName = $workOrder->client ? ($workOrder->client->full_name ?: trim(($workOrder->client->name ?? '') . ' ' . ($workOrder->client->surname ?? ''))) : 'Cliente';
                    $storageService->attachReceiptsToModel(
                        $workOrder,
                        $workOrder->number,
                        $clientName,
                        $request->file('receipts'),
                        $workOrder->date ? \Carbon\Carbon::parse($workOrder->date) : now()
                    );
                } catch (\Exception $attError) {
                    \Illuminate\Support\Facades\Log::warning('Error al adjuntar comprobantes a WorkOrder:', ['error' => $attError->getMessage()]);
                }
            }

            return $workOrder;
        });

        return response()->json([
            'message' => 'Orden de trabajo creada exitosamente',
            'data' => $workOrder->load(['client', 'vehicle', 'user', 'technicians', 'items.product', 'attachments'])
        ], 201);
    }

    /**
     * Update the specified work order in storage.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $workOrder = WorkOrder::findOrFail($id);

        // Verificar si la orden de trabajo ya tiene una factura o venta activa generada
        $activeSale = \App\Models\Sales\Sale::where('work_order_id', $workOrder->id)
            ->where('document_type', '!=', 'quote')
            ->where('status', '!=', 'canceled')
            ->first();

        if ($activeSale) {
            $docLabel = $activeSale->document_type === 'invoice' ? 'factura' : 'venta';
            return response()->json([
                'success' => false,
                'message' => "Esta orden de trabajo ya fue procesada en la {$docLabel} #{$activeSale->document_number} y no puede ser editada.",
                'error' => 'work_order_already_invoiced'
            ], 422);
        }

        $isDraft = $request->boolean('is_draft');
        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'vehicle_id' => 'nullable|exists:vehicles,id',
            'user_id' => 'required|exists:users,id',
            'mileage' => 'nullable|integer',
            'fuel_level' => 'nullable|string|max:50',
            'observations' => 'nullable|string',
            'technicians' => 'nullable|array',
            'technicians.*' => 'exists:employees,id',
            'items' => $isDraft ? 'nullable|array' : 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.description' => 'required|string',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.type' => 'required|in:product,service',
            'date' => 'required|date',
            'is_draft' => 'nullable|boolean',
        ], [
            'items.required' => 'Debe agregar al menos un producto o servicio a la orden de trabajo.',
            'items.min' => 'Debe agregar al menos un producto o servicio a la orden de trabajo.',
        ]);

        $validated['status'] = $request->boolean('is_draft') ? 'draft' : 'received';


        // Validar stock acumulado antes de actualizar (incluyendo borradores)
        if (isset($validated['items']) && is_array($validated['items'])) {
            $existingItems = [];
            foreach ($workOrder->items()->whereNotNull('product_id')->get() as $existingItem) {
                $pid = (int) $existingItem->product_id;
                $existingItems[$pid] = ($existingItems[$pid] ?? 0) + (float) $existingItem->quantity;
            }

            $requestedByProduct = [];
            foreach ($validated['items'] as $item) {
                if (isset($item['type']) && $item['type'] === 'service') {
                    continue;
                }
                if (!empty($item['product_id'])) {
                    $pid = (int) $item['product_id'];
                    $requestedByProduct[$pid] = ($requestedByProduct[$pid] ?? 0) + (float) ($item['quantity'] ?? 1);
                }
            }

            foreach ($requestedByProduct as $productId => $totalQty) {
                $product = Product::find($productId);
                if ($product && (int) $product->item_type === 1) {
                    $available = (float) ($product->stock ?? 0);
                    $existingQty = $existingItems[$productId] ?? 0;
                    $additionalQty = $totalQty - $existingQty;

                    if ($existingQty <= 0 && $available <= 0) {
                        return response()->json([
                            'success' => false,
                            'message' => "El producto «{$product->description}» tiene stock 0 (agotado) y no puede incluirse en la orden de trabajo.",
                            'error' => 'stock_insufficient'
                        ], 422);
                    }

                    if ($additionalQty > 0 && $available < $additionalQty) {
                        $missing = round($additionalQty - $available, 2);
                        return response()->json([
                            'success' => false,
                            'message' => "Stock insuficiente para el producto: {$product->description}. Disponible: {$available}, Requerido adicional: {$additionalQty} (faltan {$missing}).",
                            'error' => 'stock_insufficient'
                        ], 422);
                    }
                }
            }
        }

        if (!$request->boolean('is_draft')) {
            // Validar descuentos
            if (isset($validated['items']) && is_array($validated['items'])) {
                foreach ($validated['items'] as $item) {
                    if (isset($item['product_id']) && $item['product_id']) {
                        $product = Product::find($item['product_id']);
                        if ($product && $product->item_type == 1 && $product->max_discount !== null) {
                            $maxDiscountAmount = $item['quantity'] * $product->max_discount;
                            $itemDiscount = isset($item['discount']) ? $item['discount'] : 0;
                            if ($itemDiscount > $maxDiscountAmount) {
                                $maxRounded = number_format($maxDiscountAmount, 2);
                                $ingresadoRounded = number_format($itemDiscount, 2);
                                return response()->json([
                                    'success' => false,
                                    'message' => "El descuento total de \${$ingresadoRounded} ingresado en el producto '{$product->description}' supera el límite permitido. El descuento máximo total aceptado para este producto es de \${$maxRounded}.",
                                    'error' => 'discount_exceeded'
                                ], 400);
                            }
                        }
                    }
                }
            }
        }

        $workOrder->update($validated);

        // Guardar técnicos
        if (isset($validated['technicians']) && is_array($validated['technicians'])) {
            $workOrder->technicians()->sync($validated['technicians']);
        }

        // Actualizar items
        if (isset($validated['items']) && is_array($validated['items'])) {
            $workOrder->items()->delete();
            foreach ($validated['items'] as $item) {
                $subtotal = ($item['quantity'] * $item['unit_price']) - ($item['discount'] ?? 0);
                $workOrder->items()->create([
                    'product_id' => $item['product_id'] ?? null,
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'discount' => $item['discount'] ?? 0,
                    'subtotal' => $subtotal,
                    'type' => $item['type'],
                ]);
            }
        }

        // Generar recordatorios automáticos de mantenimiento preventivo si tiene vehículo y kilometraje
        try {
            app(\App\Services\MaintenanceSchedulerService::class)->scheduleMaintenanceFromWorkOrder($workOrder);
        } catch (\Exception $schedulerError) {
            \Illuminate\Support\Facades\Log::warning('Error al programar mantenimiento preventivo en actualización:', ['error' => $schedulerError->getMessage()]);
        }

        return response()->json([
            'message' => 'Orden de trabajo actualizada exitosamente',
            'data' => $workOrder->load(['client', 'vehicle', 'user', 'technicians', 'items.product'])
        ], 200);
    }

    /**
     * Remove the specified work order from storage.
     */
    public function destroy(int $id): JsonResponse
    {
        $workOrder = WorkOrder::findOrFail($id);

        // 1. Validar si la orden de trabajo tiene una Factura autorizada por el SRI
        $hasAuthorizedInvoice = \App\Models\Sales\Sale::where(function ($q) use ($workOrder) {
                $q->where('work_order_id', $workOrder->id)
                  ->orWhere('work_order_number', $workOrder->number);
            })
            ->where('document_type', 'invoice')
            ->whereIn('sri_status', ['AUTORIZADA', 'AUTORIZADO'])
            ->exists();

        if ($hasAuthorizedInvoice) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede eliminar la orden de trabajo porque tiene una Factura autorizada por el SRI.'
            ], 422);
        }

        if ($workOrder->sale()->where('status', '!=', 'canceled')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede eliminar una orden de trabajo que tiene una venta activa.'
            ], 400);
        }

        $workOrder->items()->delete();
        $workOrder->technicians()->detach();
        $workOrder->delete();

        \App\Services\SequenceService::decrementNumberIfMatches('work_order', $workOrder->number);

        return response()->json([
            'success' => true,
            'message' => 'Orden de trabajo eliminada exitosamente'
        ]);
    }

    /**
     * Display a listing of work orders.
     */
    public function index(Request $request): JsonResponse
    {
        $query = WorkOrder::with(['client', 'vehicle', 'user', 'sale', 'items.product', 'technicians', 'advances.account']);

        // Filtrar por estado si se proporciona
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Filtrar por cliente si se proporciona
        if ($request->has('client_id')) {
            $query->where('client_id', $request->client_id);
        }

        // Ordenar por fecha de creación descendente
        $workOrders = $query->orderBy('created_at', 'desc')->get();

        return response()->json([
            'data' => $workOrders
        ]);
    }

    /**
     * Display the specified work order.
     */
    public function show(int $id): JsonResponse
    {
        $workOrder = WorkOrder::with(['client', 'vehicle', 'user', 'sale', 'technicians', 'items.product', 'advances.account', 'advances.user'])
            ->findOrFail($id);

        return response()->json([
            'data' => $workOrder
        ]);
    }

    /**
     * Update the status of a work order.
     */
    public function updateStatus(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'required|in:draft,received,in_progress,ready,delivered'
        ]);

        $workOrder = WorkOrder::findOrFail($id);
        $workOrder->update(['status' => $validated['status']]);

        return response()->json([
            'message' => 'Estado de la orden de trabajo actualizado exitosamente',
            'data' => $workOrder->load(['client', 'vehicle', 'user', 'advances'])
        ]);
    }

    /**
     * Get work orders that are ready but not yet invoiced.
     */
    public function getReadyToInvoice(): JsonResponse
    {
        $readyOrders = WorkOrder::with(['client', 'vehicle', 'user', 'items.product', 'technicians', 'advances.account'])
            ->whereIn('status', ['ready', 'delivered'])
            ->whereDoesntHave('sale', function ($q) {
                $q->where('status', '!=', 'canceled');
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'data' => $readyOrders
        ]);
    }

    /**
     * Generate PDF for a work order.
     */
    public function generatePDF(Request $request, int $id)
    {
        $workOrder = WorkOrder::with(['client', 'vehicle', 'user', 'technicians', 'items', 'sale'])
            ->findOrFail($id);

        // Calcular totales
        $grossSubtotal = $workOrder->items->sum(function ($item) {
            return $item->quantity * $item->unit_price;
        });
        $totalDiscount = $workOrder->items->sum('discount');
        $total = $grossSubtotal - $totalDiscount;

        // Mapear el ID de la marca al nombre de la marca para el PDF
        $vehicleBrands = config('vehicle_brands', []);
        if ($workOrder->vehicle && isset($workOrder->vehicle->brand)) {
            $brandId = $workOrder->vehicle->brand;
            $workOrder->vehicle->brand = $vehicleBrands[$brandId] ?? $brandId;
        }

        $data = [
            'workOrder' => $workOrder,
            'grossSubtotal' => $grossSubtotal,
            'totalDiscount' => $totalDiscount,
            'total' => $total,
        ];

        if ($request->has('print')) {
            return view('work-orders.work_order_pdf', $data);
        }

        $pdf = Pdf::loadView('work-orders.work_order_pdf', $data);
        $fileName = PdfHelper::formatFileName('work_order', $workOrder->number, $workOrder->client, $workOrder->vehicle);
        return $pdf->stream($fileName);
    }

    /**
     * Print PDF directly to the configured Windows printer.
     */
    public function printDirect(int $id)
    {
        try {
            $workOrder = WorkOrder::with(['client', 'vehicle', 'user', 'technicians', 'items', 'sale'])
                ->findOrFail($id);

            // Calcular totales
            $grossSubtotal = $workOrder->items->sum(function ($item) {
                return $item->quantity * $item->unit_price;
            });
            $totalDiscount = $workOrder->items->sum('discount');
            $total = $grossSubtotal - $totalDiscount;

            // Mapear el ID de la marca al nombre de la marca para el PDF
            $vehicleBrands = config('vehicle_brands', []);
            if ($workOrder->vehicle && isset($workOrder->vehicle->brand)) {
                $brandId = $workOrder->vehicle->brand;
                $workOrder->vehicle->brand = $vehicleBrands[$brandId] ?? $brandId;
            }

            $data = [
                'workOrder' => $workOrder,
                'grossSubtotal' => $grossSubtotal,
                'totalDiscount' => $totalDiscount,
                'total' => $total,
            ];

            // 1. Generar el PDF y guardarlo en un archivo temporal
            $pdf = Pdf::loadView('work-orders.work_order_pdf', $data);
            $tempFileName = 'temp_order_' . $workOrder->id . '_' . time() . '.pdf';
            $tempPath = storage_path('app/' . $tempFileName);
            $pdf->save($tempPath);

            // 2. Obtener configuración
            $printerName = config('sri.printer_name', 'L5290 Series(Network)');
            $edgePath = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';

            // 3. Ejecutar comando de impresión en Windows usando msedge
            if (file_exists($edgePath)) {
                $command = sprintf(
                    'start /B "" "%s" --headless --print-to-printer="%s" "%s"',
                    $edgePath,
                    $printerName,
                    $tempPath
                );
                pclose(popen($command, 'r'));
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontró Microsoft Edge en el servidor para realizar la impresión directa.'
                ], 500);
            }

            // 4. Borrar el archivo temporal después de 15 segundos en segundo plano
            dispatch(function () use ($tempPath) {
                sleep(15);
                if (file_exists($tempPath)) {
                    unlink($tempPath);
                }
            })->afterResponse();

            return response()->json([
                'success' => true,
                'message' => 'Impresión directa enviada a: ' . $printerName
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar la impresión directa: ' . $e->getMessage()
            ], 500);
        }
    }
}
