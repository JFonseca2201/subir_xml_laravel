<?php

namespace App\Services\Sales;

use App\Models\Sales\Sale;
use App\Models\Sales\SaleDetail;
use App\Models\Product\Product as ModelsProduct;
use App\Models\WorkOrder\WorkOrder;
use App\Models\Finance\FinanceRecord;
use App\Models\Finance\FinancialMovement;
use App\Models\Finance\Account;
use App\Services\SequenceService;
use App\Services\WorkOrder\WorkOrderSaleSync;
use App\Jobs\ProcessElectronicInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Exception;

class SaleUpdateService
{
    public function __construct(
        protected SaleFinanceService $financeService,
        protected SaleReminderService $reminderService
    ) {}

    /**
     * Actualiza una venta o cotización existente.
     */
    public function updateSale(Sale $sale, Request $request): array
    {
        // Regla de seguridad: Si la venta ya está anulada, no debería editarse
        if ($sale->status === 'canceled') {
            return [
                'status' => 400,
                'data' => [
                    'success' => false,
                    'message' => 'No se puede editar una venta que ya ha sido anulada.'
                ]
            ];
        }

        // Regla SRI: Las facturas electrónicas ya emitidas (no borradores) no pueden ser modificadas
        if ($sale->document_type === 'invoice' && ($sale->status !== 'draft' || !empty($sale->sri_access_key) || !empty($sale->sri_status))) {
            return [
                'status' => 422,
                'data' => [
                    'success' => false,
                    'message' => 'Las facturas electrónicas ya creadas no pueden ser modificadas. Si requiere corregir valores o anular, gestione una Nota de Crédito según corresponda.'
                ]
            ];
        }

        // Regla: Si la cotización ya fue convertida, está bloqueada
        if ($sale->document_type === 'quote' && $sale->is_converted) {
            return [
                'status' => 400,
                'data' => [
                    'success' => false,
                    'message' => 'Esta cotización ya fue convertida en venta/factura y no puede modificarse.'
                ]
            ];
        }

        // Reglas de conversión de tipo de documento:
        // 1. Cotización (quote) puede convertirse a Nota de Venta (sale_note) o Factura (invoice).
        // 2. Nota de Venta (sale_note) puede convertirse a Factura (invoice).
        // 3. Factura (invoice) NO se puede convertir a Nota de Venta ni Cotización.
        // 4. Nota de Venta (sale_note) NO se puede convertir a Cotización.
        if ($request->has('document_type') && $request->document_type !== $sale->document_type) {
            $newType = $request->document_type;
            $currentType = $sale->document_type;

            if ($currentType === 'invoice' && $sale->status !== 'draft') {
                return [
                    'status' => 400,
                    'data' => [
                        'success' => false,
                        'message' => 'Una factura no puede convertirse en nota de venta ni en cotización.'
                    ]
                ];
            }

            if ($currentType === 'sale_note' && $newType === 'quote') {
                return [
                    'status' => 400,
                    'data' => [
                        'success' => false,
                        'message' => 'Una nota de venta no puede convertirse en cotización.'
                    ]
                ];
            }
        }

        $wasQuote = $sale->document_type === 'quote';
        $wasDraft = $sale->status === 'draft';
        $isNowSale = $request->has('document_type') && $request->document_type !== 'quote';
        $isDraft = $request->boolean('is_draft');
        $isFinishingDraft = $wasDraft && !$isDraft;

        // Validar pagos distribuidos solo si no es cotización y no es borrador
        $docType = $request->has('document_type') ? $request->document_type : $sale->document_type;
        $clientId = $request->has('client_id') ? $request->client_id : $sale->client_id;

        // Validaciones fiscales para Facturación Electrónica SRI
        if ($docType === 'invoice' && !$isDraft && $clientId) {
            $client = \App\Models\Client\Client::find($clientId);
            if ($client) {
                $docNum = trim($client->n_document ?? '');
                $clientName = strtoupper(trim(($client->name ?? '') . ' ' . ($client->surname ?? '')));
                $isFinalConsumer = in_array($docNum, ['9999999999999', '9999999999']) || str_contains($clientName, 'CONSUMIDOR FINAL');

                $expectedTotal = $sale->total;
                if ($request->has('items')) {
                    $subtotalItems = 0;
                    foreach ($request->items as $item) {
                        $subtotalItems += ($item['quantity'] * $item['price']) - ($item['discount'] ?? 0);
                    }
                    $expectedTotal = $request->has('total') && (float)$request->total > 0 ? (float)$request->total : $subtotalItems;
                }

                if ($isFinalConsumer && (float)$expectedTotal >= 50.00) {
                    return [
                        'status' => 422,
                        'data' => [
                            'success' => false,
                            'message' => 'Por normativa del SRI, no se pueden emitir Facturas a Consumidor Final por montos iguales o superiores a $50.00.',
                            'error' => 'final_consumer_limit_exceeded'
                        ]
                    ];
                }

                if (!$isFinalConsumer) {
                    if (!ctype_digit($docNum) || !in_array(strlen($docNum), [10, 13])) {
                        return [
                            'status' => 422,
                            'data' => [
                                'success' => false,
                                'message' => "La identificación del cliente ($docNum) no es válida para facturación electrónica SRI. Debe tener 10 dígitos (cédula) o 13 dígitos (RUC).",
                                'error' => 'invalid_tax_identification'
                            ]
                        ];
                    }
                }
            }
        }
        if ($docType !== 'quote' && !$isDraft) {
            $hasDistributions = $request->has('payment_distributions');
            $isCredited = $request->has('is_credited') ? $request->boolean('is_credited') : $sale->is_credited;

            // Recalcular el total esperado de los items (los precios ya incluyen IVA en el sistema)
            $rawNet = 0;
            if ($request->has('items')) {
                foreach ($request->items as $item) {
                    $rawNet += ($item['quantity'] * $item['price']) - ($item['discount'] ?? 0);
                }
            } else {
                $rawNet = (float)$sale->total;
            }

            if ($docType === 'invoice') {
                $finalTotal = $request->has('total') && (float)$request->total > 0 ? (float)$request->total : round($rawNet, 2);
                if ($request->has('subtotal') && (float)$request->subtotal > 0) {
                    $subtotal = (float)$request->subtotal;
                    $taxAmount = $request->has('tax_amount') && (float)$request->tax_amount >= 0 ? (float)$request->tax_amount : round($finalTotal - $subtotal, 2);
                } else {
                    $calcSubtotal = 0;
                    $calcTax = 0;
                    foreach ($sale->details as $d) {
                        $rate = (float)($d->tax_rate ?? 15.0);
                        $itemGross = (float)$d->total;
                        if ($rate > 0) {
                            $base = round($itemGross / (1 + ($rate / 100)), 2);
                            $tax = round($itemGross - $base, 2);
                        } else {
                            $base = $itemGross;
                            $tax = 0.00;
                        }
                        $calcSubtotal += $base;
                        $calcTax += $tax;
                    }
                    $subtotal = round($calcSubtotal, 2);
                    $taxAmount = round($calcTax, 2);
                }
            } else {
                $finalTotal = $request->has('total') && (float)$request->total > 0 ? (float)$request->total : round($rawNet, 2);
                $subtotal = $finalTotal;
                $taxAmount = 0.00;
            }

            if ($hasDistributions) {
                $distributions = $request->payment_distributions;
                if ((!is_array($distributions) || count($distributions) === 0) && !$isCredited) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'Debe registrar al menos un pago para la venta.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                $totalDist = (is_array($distributions) && count($distributions) > 0) ? array_sum(array_column($distributions, 'amount')) : 0;
                if ($totalDist <= 0 && !$isCredited) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'Debe registrar al menos un pago para la venta.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                if ($totalDist > $finalTotal + 0.01) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'La suma de los pagos no puede ser mayor al total.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                if (abs($totalDist - $finalTotal) <= 0.01) {
                    $paymentStatus = 'paid';
                } elseif ($totalDist > 0) {
                    $paymentStatus = 'partial';
                } else {
                    $paymentStatus = 'pending';
                }
                $request->merge(['payment_status' => $paymentStatus]);
            } else {
                if ($request->payment_status === 'pending') {
                    $totalDist = 0;
                } else {
                    $totalDist = $sale->financeRecord ? $sale->financeRecord->paymentDistributions->sum('amount') : 0;
                }
                if ($totalDist <= 0 && !$isCredited) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'Debe registrar al menos un pago para la venta.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                if ($totalDist > $finalTotal + 0.01) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'La suma de los pagos no puede ser mayor al total.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                if (abs($totalDist - $finalTotal) <= 0.01) {
                    $paymentStatus = 'paid';
                } elseif ($totalDist > 0) {
                    $paymentStatus = 'partial';
                } else {
                    $paymentStatus = 'pending';
                }
                $request->merge(['payment_status' => $paymentStatus]);
            }
        }

        // Validar stock estricto (incluyendo borradores y finalización de borradores, sumando ítems repetidos)
        if ($docType !== 'quote') {
            $itemsToCheck = $request->has('items') ? $request->items : $sale->details->map(fn ($d) => [
                'id' => $d->id,
                'product_id' => $d->product_id,
                'quantity' => $d->quantity,
            ])->toArray();

            $requestedByProduct = [];
            foreach ($itemsToCheck as $item) {
                if (!empty($item['product_id'])) {
                    $pid = (int) $item['product_id'];
                    $requestedByProduct[$pid] = ($requestedByProduct[$pid] ?? 0) + (float) ($item['quantity'] ?? 1);
                }
            }

            $alreadyDeductedByProduct = [];
            if (!$wasQuote && !$wasDraft) {
                foreach ($sale->details as $oldDetail) {
                    if ($oldDetail->product_id) {
                        $pid = (int) $oldDetail->product_id;
                        $alreadyDeductedByProduct[$pid] = ($alreadyDeductedByProduct[$pid] ?? 0) + (float) $oldDetail->quantity;
                    }
                }
            }

            foreach ($requestedByProduct as $productId => $totalRequested) {
                $product = ModelsProduct::find($productId);
                if ($product && (int) $product->item_type === 1) {
                    $availableStock = (float) ($product->stock ?? 0);
                    $alreadyDeducted = $alreadyDeductedByProduct[$productId] ?? 0.0;
                    $quantityNeeded = $totalRequested - $alreadyDeducted;

                    if ($alreadyDeducted <= 0 && $availableStock <= 0) {
                        return [
                            'status' => 422,
                            'data' => [
                                'success' => false,
                                'message' => "El producto «{$product->description}» tiene stock 0 (agotado) y no puede incluirse en la venta ni en borrador.",
                                'error' => 'stock_insufficient'
                            ]
                        ];
                    }

                    if ($quantityNeeded > 0 && $availableStock < $quantityNeeded) {
                        return [
                            'status' => 422,
                            'data' => [
                                'success' => false,
                                'message' => "Stock insuficiente para el producto: {$product->description}. Stock disponible: {$availableStock}, Requerido adicional: {$quantityNeeded}",
                                'error' => 'stock_insufficient'
                            ]
                        ];
                    }
                }
            }
        }

        // Validar descuentos y margen (sólo aplica para item_type == 1 / Productos Físicos)
        if ($request->has('items')) {
            foreach ($request->items as $item) {
                if (isset($item['product_id']) && $item['product_id']) {
                    $product = ModelsProduct::find($item['product_id']);
                    if ($product && $product->item_type == 1) {
                        $itemDiscount = (float) ($item['discount'] ?? 0.00);
                        $finalPrice = ($item['quantity'] * $item['price']) - $itemDiscount;
                        $minFinalPrice = $item['quantity'] * ($product->purchase_price ?? 0.00);
                        if ($finalPrice < $minFinalPrice) {
                            return [
                                'status' => 400,
                                'data' => [
                                    'success' => false,
                                    'message' => "El descuento excede el margen permitido para el producto: {$product->description}. El precio final no puede ser menor al costo de compra (\${$product->purchase_price} c/u).",
                                    'error' => 'price_below_cost'
                                ]
                            ];
                        }

                        if ($product->discount_percentage > 0) {
                            $maxAllowedByPct = ($item['quantity'] * $item['price']) * ($product->discount_percentage / 100);
                            if ($itemDiscount > $maxAllowedByPct) {
                                return [
                                    'status' => 400,
                                    'data' => [
                                        'success' => false,
                                        'message' => "El descuento total excede el porcentaje máximo permitido ({$product->discount_percentage}%) para el producto: {$product->description}.",
                                        'error' => 'discount_exceeded'
                                    ]
                                ];
                            }
                        }

                        if ($product->max_discount > 0) {
                            $maxAllowedByVal = $item['quantity'] * $product->max_discount;
                            if ($itemDiscount > $maxAllowedByVal) {
                                return [
                                    'status' => 400,
                                    'data' => [
                                        'success' => false,
                                        'message' => "El descuento total excede el máximo permitido para el producto: {$product->description}.",
                                        'error' => 'discount_exceeded'
                                    ]
                                ];
                            }
                        }
                    }
                }
            }
        }

        $oldDocumentNumber = $sale->document_number;

        $status = $sale->status;
        if ($isFinishingDraft) {
            $status = ($request->document_type === 'quote' || $request->payment_status === 'pending' || $request->payment_status === 'partial') ? 'pending' : 'completed';
        } else if ($isDraft) {
            $status = 'draft';
        } else if ($sale->status !== 'canceled') {
            if ($request->has('payment_status')) {
                if ($request->payment_status === 'paid') {
                    $status = 'completed';
                } elseif ($request->payment_status === 'pending' || $request->payment_status === 'partial') {
                    $status = 'pending';
                }
            }
        }

        DB::transaction(function () use ($sale, $request, $status, $oldDocumentNumber, $wasQuote, $isNowSale, $wasDraft, $isFinishingDraft, $isDraft, $docType) {
            $updateData = $request->only([
                'document_number',
                'client_id',
                'vehicle_id',
                'mileage',
                'service_date',
                'observations',
                'payment_method',
                'document_type',
                'payment_status',
                'is_credited',
                'work_order_id'
            ]);
            if ($request->has('work_order_id')) {
                $wo = WorkOrder::find($request->work_order_id);
                $updateData['work_order_number'] = $wo ? $wo->number : null;
            }

            // Si se mantiene como borrador, conservar su código BORR- sin consumir secuencial oficial
            if ($isDraft) {
                $updateData['document_number'] = $oldDocumentNumber;
            } elseif ($isFinishingDraft && (empty($updateData['document_number']) || str_starts_with(strtoupper((string) $oldDocumentNumber), 'BORR-') || str_starts_with(strtoupper((string) ($updateData['document_number'] ?? '')), 'BORR-'))) {
                // Al finalizar un borrador, asignar recién el secuencial oficial definitivo
                $requestedFinalNumber = (!empty($updateData['document_number']) && !str_starts_with(strtoupper((string) $updateData['document_number']), 'BORR-'))
                    ? $updateData['document_number']
                    : null;
                $updateData['document_number'] = $docType === 'quote'
                    ? SequenceService::consumeQuoteNumber($requestedFinalNumber)
                    : SequenceService::consumeNumber($docType, $requestedFinalNumber);
            } elseif ($request->has('document_type') && $request->document_type === 'invoice' && $sale->document_type !== 'invoice') {
                // Si se está convirtiendo a factura y no tiene secuencial oficial asignado
                $updateData['document_type'] = 'invoice';
                if (empty($updateData['document_number']) || $updateData['document_number'] === $oldDocumentNumber) {
                    $updateData['document_number'] = SequenceService::getNextInvoiceNumber($request->document_number);
                }
            }

            $sale->update($updateData + ['status' => $status]);

            if ($request->has('technicians')) {
                $technicianIds = WorkOrderSaleSync::resolveTechnicianIds($request, null);
                WorkOrderSaleSync::syncTechniciansToSale($sale, $technicianIds);
            }

            if ($request->has('document_number') && $request->document_number !== $oldDocumentNumber) {
                $financeRecord = FinanceRecord::where('invoice_number', $oldDocumentNumber)->first();
                if ($financeRecord) {
                    $financeRecord->update([
                        'work_order_number' => WorkOrderSaleSync::resolveFinanceWorkOrderNumber(
                            $sale->work_order_id,
                            $request->document_number
                        ),
                        'invoice_number' => $request->document_number,
                        'description' => 'Venta: ' . $sale->document_type . ' - ' . $request->document_number,
                    ]);
                }

                if (method_exists($sale, 'financialMovement')) {
                    $movements = FinancialMovement::where('movable_id', $sale->id)
                        ->where('movable_type', get_class($sale))
                        ->get();

                    foreach ($movements as $movement) {
                        $newDesc = str_replace($oldDocumentNumber, $request->document_number, $movement->description);
                        $metadata = $movement->metadata ?? [];
                        if (isset($metadata['document_number']) && $metadata['document_number'] === $oldDocumentNumber) {
                            $metadata['document_number'] = $request->document_number;
                        }

                        $movement->update([
                            'description' => $newDesc,
                            'metadata' => $metadata
                        ]);
                    }
                }
            }

            // Si se proporcionan items, actualizar el detalle
            if ($request->has('items')) {
                $itemIds = array_filter(array_map('intval', array_column($request->items, 'id')));

                if (!$wasQuote && !$wasDraft) {
                    $itemsToDelete = $sale->details->whereNotIn('id', $itemIds);
                    foreach ($itemsToDelete as $deletedItem) {
                        if ($deletedItem->product_id) {
                            $product = ModelsProduct::find($deletedItem->product_id);
                            if ($product && $product->item_type == 1) {
                                $product->stock += $deletedItem->quantity;
                                $product->save();
                            }
                        }
                    }
                }

                if (!empty($itemIds)) {
                    $sale->details()->whereNotIn('id', $itemIds)->delete();
                } else {
                    $sale->details()->delete();
                }

                foreach ($request->items as $item) {
                    $itemTotal = ($item['quantity'] * $item['price']) - ($item['discount'] ?? 0);

                    if (isset($item['id'])) {
                        $detail = $sale->details->firstWhere('id', $item['id']);

                        if ($detail) {
                            if (!$wasQuote && !$wasDraft) {
                                if ($detail->product_id == ($item['product_id'] ?? null)) {
                                    if ($detail->product_id) {
                                        $product = ModelsProduct::where('id', $detail->product_id)->lockForUpdate()->first();
                                        if ($product && (int) $product->item_type === 1) {
                                            $diff = $item['quantity'] - $detail->quantity;
                                            if ($diff > 0 && $product->stock < $diff) {
                                                throw new \Exception("Stock insuficiente para actualizar el producto '{$product->description}'. Disponible: {$product->stock}, Requerido adicional: {$diff}");
                                            }
                                            $product->decrement('stock', $diff);
                                        }
                                    }
                                } else {
                                    if ($detail->product_id) {
                                        $oldProduct = ModelsProduct::where('id', $detail->product_id)->lockForUpdate()->first();
                                        if ($oldProduct && (int) $oldProduct->item_type === 1) {
                                            $oldProduct->increment('stock', $detail->quantity);
                                        }
                                    }
                                    if (isset($item['product_id']) && $item['product_id']) {
                                        $newProduct = ModelsProduct::where('id', $item['product_id'])->lockForUpdate()->first();
                                        if ($newProduct && (int) $newProduct->item_type === 1) {
                                            if ($newProduct->stock < $item['quantity']) {
                                                throw new \Exception("Stock insuficiente para el nuevo producto '{$newProduct->description}'. Disponible: {$newProduct->stock}, Solicitado: {$item['quantity']}");
                                            }
                                            $newProduct->decrement('stock', $item['quantity']);
                                        }
                                    }
                                }
                            }

                            $detail->update([
                                'product_id' => $item['product_id'] ?? null,
                                'description' => $item['description'],
                                'quantity' => $item['quantity'],
                                'price' => $item['price'],
                                'discount' => $item['discount'] ?? 0,
                                'total' => $itemTotal,
                            ]);
                        }
                    } else {
                        $sale->details()->create([
                            'product_id' => $item['product_id'] ?? null,
                            'description' => $item['description'],
                            'quantity' => $item['quantity'],
                            'price' => $item['price'],
                            'discount' => $item['discount'] ?? 0,
                            'total' => $itemTotal,
                        ]);

                        if (!$wasQuote && !$wasDraft && isset($item['product_id']) && $item['product_id']) {
                            $product = ModelsProduct::where('id', $item['product_id'])->lockForUpdate()->first();
                            if ($product && (int) $product->item_type === 1) {
                                if ($product->stock < $item['quantity']) {
                                    throw new \Exception("Stock insuficiente para el producto '{$product->description}'. Disponible: {$product->stock}, Solicitado: {$item['quantity']}");
                                }
                                $product->decrement('stock', $item['quantity']);
                            }
                        }
                    }
                }

                $rawNet = $sale->details()->sum('total');
                if ($sale->document_type === 'invoice') {
                    $total = $request->has('total') && (float)$request->total > 0 ? (float)$request->total : round($rawNet, 2);
                    if ($request->has('subtotal') && (float)$request->subtotal > 0) {
                        $subtotal = (float)$request->subtotal;
                        $taxAmount = $request->has('tax_amount') && (float)$request->tax_amount >= 0 ? (float)$request->tax_amount : round($total - $subtotal, 2);
                    } else {
                        $calcSubtotal = 0;
                        $calcTax = 0;
                        foreach ($sale->details as $d) {
                            $rate = (float)($d->tax_rate ?? 15.0);
                            $itemGross = (float)$d->total;
                            if ($rate > 0) {
                                $base = round($itemGross / (1 + ($rate / 100)), 2);
                                $tax = round($itemGross - $base, 2);
                            } else {
                                $base = $itemGross;
                                $tax = 0.00;
                            }
                            $calcSubtotal += $base;
                            $calcTax += $tax;
                        }
                        $subtotal = round($calcSubtotal, 2);
                        $taxAmount = round($calcTax, 2);
                    }
                } else {
                    $total = $request->has('total') && (float)$request->total > 0 ? (float)$request->total : round($rawNet, 2);
                    $subtotal = $total;
                    $taxAmount = 0.00;
                }

                $sale->update([
                    'subtotal' => $subtotal,
                    'tax_amount' => $taxAmount,
                    'total' => $total,
                ]);
            }

            $currentUserId = auth('api')->id() ?? auth()->id() ?? $sale->user_id ?? \App\Models\User::first()?->id ?? 1;

            if (!$wasQuote && !$wasDraft && $sale->document_type !== 'quote' && $sale->status !== 'draft') {
                $this->financeService->processFinancialRecord($sale, $request->all(), $currentUserId);
            }

            if (($wasQuote && $isNowSale) || $isFinishingDraft) {
                $sale->status = $status;
                $sale->save();

                $itemsToDeduct = $request->has('items')
                    ? $request->items
                    : $sale->details()->get()->map(fn ($d) => [
                        'product_id' => $d->product_id,
                        'quantity' => $d->quantity,
                    ])->toArray();

                foreach ($itemsToDeduct as $item) {
                    if (isset($item['product_id']) && $item['product_id']) {
                        $product = ModelsProduct::where('id', $item['product_id'])->lockForUpdate()->first();
                        if ($product && (int) $product->item_type === 1) {
                            $qty = (float) ($item['quantity'] ?? 1);
                            if ((float) ($product->stock ?? 0) <= 0 || (float) $product->stock < $qty) {
                                throw new \Exception("Stock insuficiente al finalizar venta para el producto '{$product->description}'. Disponible: {$product->stock}, Solicitado: {$qty}");
                            }
                            $product->decrement('stock', $qty);
                        }
                    }
                }

                if ($docType !== 'quote') {
                    $this->financeService->processFinancialRecord($sale, $request->all(), $currentUserId);

                    if ($sale->work_order_id) {
                        $linkedWorkOrder = WorkOrder::find($sale->work_order_id);
                        if ($linkedWorkOrder) {
                            WorkOrderSaleSync::markAsDelivered($linkedWorkOrder);
                        }
                    }
                }
            }
        });

        if (!$isDraft && $sale->status !== 'draft') {
            $this->reminderService->syncReplacementReminders($sale);
        }

        // Despachar job SRI únicamente si es factura definitiva (JAMÁS en borradores ni anuladas)
        if (!$isDraft && $sale->status !== 'draft' && $sale->status !== 'canceled' && $sale->document_type === 'invoice' && (empty($sale->sri_status) || $sale->sri_status === 'CREADA')) {
            try {
                $sale->update(['sri_status' => 'CREADA']);
                if (config('sri.autoprocess', true)) {
                    ProcessElectronicInvoice::dispatch($sale->id);
                }
            } catch (Exception $e) {
                \Illuminate\Support\Facades\Log::error("[SRI] Error al despachar factura electrónica en actualización para venta #{$sale->id}: " . $e->getMessage());
            }
        }

        return [
            'status' => 200,
            'data' => [
                'success' => true,
                'message' => 'El registro fue actualizado correctamente.',
                'data' => $sale->load('details')
            ]
        ];
    }

    /**
     * Anula una venta completa, revirtiendo stock, finanzas y liberando la orden de trabajo asociada.
     */
    public function deleteSale(Sale $sale, ?string $cancellationReason = null): array
    {
        if ($sale->status === 'canceled') {
            return [
                'status' => 400,
                'data' => [
                    'success' => false,
                    'message' => 'Esta venta ya se encuentra anulada.'
                ]
            ];
        }

        DB::transaction(function () use ($sale, $cancellationReason) {
            // 1. Reversar movimientos de cuentas y registros financieros de todos los tramos de forma atómica
            $financeRecordId = null;
            if ($sale->financeRecord) {
                $financeRecord = $sale->financeRecord;
                $financeRecordId = $financeRecord->id;

                foreach ($financeRecord->paymentDistributions as $distribution) {
                    // No revertir distribuciones que corresponden a anticipos previos de OT (ese dinero sigue en la OT)
                    if (!empty($distribution->is_advance)) {
                        continue;
                    }
                    $account = Account::lockForUpdate()->find($distribution->account_id);
                    if ($account) {
                        $account->updateBalance($distribution->amount, FinanceRecord::TYPE_EXPENSE);
                    }
                }

                $financeRecord->paymentDistributions()->delete();
                $financeRecord->delete();
            }

            // 2. Eliminar TODOS los tramos de movimientos financieros asociados a la venta (incluye pagos mixtos)
            FinancialMovement::where('movable_type', get_class($sale))
                ->where('movable_id', $sale->id)
                ->delete();

            if ($financeRecordId) {
                FinancialMovement::where('metadata->finance_record_id', $financeRecordId)->delete();
            }

            // 3. Revertir stock si era una venta activa (nunca para cotizaciones ni borradores ni ya canceladas)
            if ($sale->document_type !== 'quote' && $sale->status !== 'canceled' && $sale->status !== 'draft') {
                foreach ($sale->details as $detail) {
                    if ($detail->product_id) {
                        $product = ModelsProduct::where('id', $detail->product_id)->lockForUpdate()->first();
                        if ($product && (int) $product->item_type === 1) {
                            $product->increment('stock', $detail->quantity);
                        }
                    }
                }
            }

            // 4. Liberar la Orden de Trabajo asociada para que pueda volver a ser facturada
            if ($sale->work_order_id) {
                $workOrder = WorkOrder::find($sale->work_order_id);
                if ($workOrder) {
                    // Si estaba como entregada por la facturación, volver a 'ready'
                    if ($workOrder->status === 'delivered') {
                        $workOrder->update(['status' => 'ready']);
                    }
                }
            }

            // 5. Marcar venta como anulada (canceled), desvincularla y registrar motivo
            $updateData = [
                'status' => 'canceled',
                'payment_status' => 'pending',
                'work_order_id' => null,
            ];
            if (!empty($cancellationReason)) {
                $updateData['cancellation_reason'] = $cancellationReason;
            }
            $sale->update($updateData);

            // Ejecuta soft delete de Eloquent para llenar el campo deleted_at
            $sale->delete();
        });

        return [
            'status' => 200,
            'data' => [
                'success' => true,
                'message' => 'El documento ha sido anulado correctamente. Se revirtió el stock, los registros contables y la orden de trabajo quedó disponible para ser facturada nuevamente.'
            ]
        ];
    }

    /**
     * Elimina un ítem específico del detalle de una venta.
     */
    public function deleteSaleDetail(int $detailId): array
    {
        $detail = SaleDetail::find($detailId);

        if (!$detail) {
            return [
                'status' => 404,
                'data' => [
                    'success' => false,
                    'message' => 'El ítem de venta no existe.'
                ]
            ];
        }

        $sale = $detail->sale;
        if (!$sale) {
            return [
                'status' => 404,
                'data' => [
                    'success' => false,
                    'message' => 'Venta asociada no encontrada.'
                ]
            ];
        }

        if ($sale->status === 'canceled') {
            return [
                'status' => 400,
                'data' => [
                    'success' => false,
                    'message' => 'No se puede modificar una venta que ya ha sido anulada.'
                ]
            ];
        }

        if ($sale->document_type === 'invoice' && $sale->sri_status === 'AUTORIZADA') {
            return [
                'status' => 422,
                'data' => [
                    'success' => false,
                    'message' => 'No se pueden eliminar ítems de una factura ya autorizada por el SRI.'
                ]
            ];
        }

        DB::transaction(function () use ($detail, $sale) {
            if ($sale->document_type !== 'quote' && $sale->status !== 'draft') {
                if ($detail->product_id) {
                    $product = ModelsProduct::find($detail->product_id);
                    if ($product && $product->item_type == 1) {
                        $product->stock += $detail->quantity;
                        $product->save();
                    }
                }
            }

            $detail->delete();

            $subtotal = 0;
            $taxAmount = 0;
            foreach ($sale->details as $d) {
                $subtotal += (float) $d->total;
                if ($sale->document_type === 'invoice' && (int) ($d->is_taxable ?? 1) === 1) {
                    $rate = (float) ($d->tax_rate ?? ($sale->sucursale?->tax_rate ?? 15));
                    $taxAmount += round((float) $d->total * ($rate / 100), 2);
                }
            }
            $total = round($subtotal + $taxAmount, 2);

            $sale->update([
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total' => $total,
            ]);
        });

        return [
            'status' => 200,
            'data' => [
                'success' => true,
                'message' => 'El ítem fue eliminado de la base de datos correctamente.',
                'sale' => $sale->fresh()
            ]
        ];
    }
}
