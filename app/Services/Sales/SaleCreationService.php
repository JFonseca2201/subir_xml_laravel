<?php

namespace App\Services\Sales;

use App\Models\Sales\Sale;
use App\Models\Product\Product as ModelsProduct;
use App\Models\WorkOrder\WorkOrder;
use App\Models\Sales\Quote;
use App\Services\SequenceService;
use App\Services\WorkOrder\WorkOrderSaleSync;
use App\Services\InvoiceStorageService;
use App\Jobs\ProcessElectronicInvoice;
use App\Mail\System\TestNotificationMail;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\Request;
use Exception;

class SaleCreationService
{
    public function __construct(
        protected SaleFinanceService $financeService,
        protected SaleReminderService $reminderService
    ) {}

    /**
     * Procesa la creación de una venta, nota de venta o cotización.
     */
    public function createSale(Request $request, int $userId): array
    {
        $linkedWorkOrder = null;
        $workOrderAdvances = collect();
        $totalAdvances = 0.0;
        if ($request->work_order_id) {
            $linkedWorkOrder = WorkOrderSaleSync::assertReadyForInvoicing((int) $request->work_order_id);
            if ($linkedWorkOrder) {
                $linkedWorkOrder->loadMissing(['advances.account']);
                $workOrderAdvances = $linkedWorkOrder->advances()->whereNull('deleted_at')->get();
                $totalAdvances = (float) $workOrderAdvances->sum('amount');
            }
        }

        $isDraft = $request->boolean('is_draft');

        // Validaciones fiscales para Facturación Electrónica SRI
        if ($request->document_type === 'invoice' && !$isDraft && $request->client_id) {
            $client = \App\Models\Client\Client::find($request->client_id);
            if ($client) {
                $docNum = trim($client->n_document ?? '');
                $clientName = strtoupper(trim(($client->name ?? '') . ' ' . ($client->surname ?? '')));
                $isFinalConsumer = in_array($docNum, ['9999999999999', '9999999999']) || str_contains($clientName, 'CONSUMIDOR FINAL');

                if ($isFinalConsumer && (float)$request->total >= 50.00) {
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

        // Validar y estructurar pagos distribuidos solo si no es cotización y no es borrador
        if ($request->document_type !== 'quote' && !$isDraft) {
            $incomingDists = $request->payment_distributions ?? [];
            if (!is_array($incomingDists)) {
                $incomingDists = [];
            }

            // Si la OT tiene anticipos previos, asegurar que el desglose de pagos refleje el anticipo de forma dividida
            if ($totalAdvances > 0) {
                $hasAdvanceDist = collect($incomingDists)->contains(fn ($d) => !empty($d['is_advance']));

                if (!$hasAdvanceDist) {
                    $advanceDists = [];
                    foreach ($workOrderAdvances as $adv) {
                        $advanceDists[] = [
                            'account_id' => $adv->account_id,
                            'amount' => (float) $adv->amount,
                            'payment_method' => $adv->payment_method ?: 'Efectivo',
                            'is_advance' => true,
                            'work_order_advance_id' => $adv->id,
                        ];
                    }

                    $incomingSum = array_sum(array_column($incomingDists, 'amount'));
                    $expectedBalance = max(0, (float) $request->total - $totalAdvances);

                    // Si el cliente envió el saldo a cobrar hoy (ej. $100) o no envió distribuciones:
                    if (abs($incomingSum - $expectedBalance) <= 0.05 || count($incomingDists) === 0) {
                        $incomingDists = array_merge($advanceDists, $incomingDists);
                    } elseif (abs($incomingSum - (float) $request->total) <= 0.05) {
                        // Si se envió el total completo ($120) sin separar el anticipo, separar para no duplicar
                        $adjustedRegular = [];
                        $remAdvance = $totalAdvances;
                        foreach ($incomingDists as $d) {
                            $amt = (float) $d['amount'];
                            if ($remAdvance > 0) {
                                if ($amt <= $remAdvance) {
                                    $remAdvance -= $amt;
                                } else {
                                    $d['amount'] = round($amt - $remAdvance, 2);
                                    $d['is_advance'] = false;
                                    $remAdvance = 0;
                                    $adjustedRegular[] = $d;
                                }
                            } else {
                                $d['is_advance'] = false;
                                $adjustedRegular[] = $d;
                            }
                        }
                        $incomingDists = array_merge($advanceDists, $adjustedRegular);
                    } else {
                        $incomingDists = array_merge($advanceDists, $incomingDists);
                    }

                    $request->merge(['payment_distributions' => $incomingDists]);
                }
            }

            if ($request->payment_status === 'pending' || $request->boolean('is_credited')) {
                $pStatus = $totalAdvances > 0 ? 'partial' : 'pending';
                $request->merge([
                    'payment_status' => $pStatus,
                    'is_credited' => true,
                    'payment_method' => $request->payment_method ?: ($totalAdvances > 0 ? 'Anticipo / Crédito' : 'Crédito / Pendiente'),
                ]);
            } else {
                $hasDistributions = !empty($incomingDists) && count($incomingDists) > 0;

                if (!$hasDistributions) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'Debe registrar al menos un pago para la venta.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                $totalDist = array_sum(array_column($incomingDists, 'amount'));

                if ($totalDist <= 0) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'Debe registrar al menos un pago para la venta.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                if ($totalDist > $request->total + 0.05) {
                    return [
                        'status' => 400,
                        'data' => [
                            'success' => false,
                            'message' => 'La suma de los pagos no puede ser mayor al total.',
                            'error' => 'validation_error'
                        ]
                    ];
                }

                if (abs($totalDist - $request->total) <= 0.05) {
                    $paymentStatus = 'paid';
                } elseif ($totalDist > 0) {
                    $paymentStatus = 'partial';
                } else {
                    $paymentStatus = 'pending';
                }

                $request->merge(['payment_status' => $paymentStatus]);
            }
        }

        // 2. Validar stock estricto antes de procesar la venta o borrador (aplica a todo producto físico excepto cotizaciones)
        if ($request->document_type !== 'quote') {
            $requestedQuantities = [];
            foreach ($request->items as $item) {
                if (isset($item['product_id']) && $item['product_id']) {
                    $pid = (int) $item['product_id'];
                    $requestedQuantities[$pid] = ($requestedQuantities[$pid] ?? 0) + (float) ($item['quantity'] ?? 1);
                }
            }

            foreach ($requestedQuantities as $productId => $totalQty) {
                $product = ModelsProduct::find($productId);
                if ($product && (int) $product->item_type === 1) {
                    $availableStock = (float) ($product->stock ?? 0);
                    if ($availableStock <= 0) {
                        return [
                            'status' => 422,
                            'data' => [
                                'success' => false,
                                'message' => "El producto «{$product->description}» tiene stock 0 (agotado) y no puede incluirse en la venta ni en borrador.",
                                'error' => 'stock_insufficient'
                            ]
                        ];
                    }
                    if ($availableStock < $totalQty) {
                        return [
                            'status' => 422,
                            'data' => [
                                'success' => false,
                                'message' => "Stock insuficiente para el producto: {$product->description}. Stock disponible: {$availableStock}, Solicitado: {$totalQty}",
                                'error' => 'stock_insufficient'
                            ]
                        ];
                    }
                }
            }
        }

        // 3. Validar descuentos y margen (sólo aplica para item_type == 1 / Productos Físicos)
        foreach ($request->items as $item) {
            if (isset($item['product_id']) && $item['product_id']) {
                $product = ModelsProduct::find($item['product_id']);
                if ($product && $product->item_type == 1) {
                    // A. Validar que el precio final no sea menor al precio de compra (purchase_price)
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

                    // B. Validar porcentaje de descuento máximo definido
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

                    // C. Validar max_discount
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

        $paymentMethod = $this->financeService->resolveSalePaymentMethod($request->all(), $request->payment_method ?: 'Efectivo');

        // 4. Iniciamos la transacción para asegurar consistencia atómica
        $sale = DB::transaction(function () use ($request, $linkedWorkOrder, $paymentMethod, $isDraft, $userId) {
            if ($isDraft) {
                // Los borradores jamás consumen secuencial oficial de factura/nota de venta
                do {
                    $documentNumber = 'BORR-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
                } while (Sale::where('document_number', $documentNumber)->exists());
            } elseif ($request->document_type === 'quote') {
                $documentNumber = SequenceService::consumeQuoteNumber($request->document_number);
            } else {
                $documentNumber = SequenceService::consumeNumber($request->document_type, $request->document_number);
            }

            // A. Crear la cabecera de la venta
            $sale = Sale::create([
                'document_type' => $request->document_type,
                'document_number' => $documentNumber,
                'client_id' => $request->client_id,
                'vehicle_id' => $request->vehicle_id,
                'work_order_id' => $request->work_order_id,
                'work_order_number' => $linkedWorkOrder ? $linkedWorkOrder->number : ($request->work_order_number ?? ($request->work_order_id ? WorkOrder::find($request->work_order_id)?->number : null)),
                'user_id' => $userId,
                'mileage' => $request->mileage,
                'service_date' => $request->service_date ?? now()->format('Y-m-d'),
                'subtotal' => $request->subtotal,
                'tax_amount' => $request->tax_amount,
                'total' => $request->total,
                'status' => $isDraft ? 'draft' : ($request->document_type === 'quote' || $request->payment_status === 'pending' || $request->payment_status === 'partial' ? 'pending' : 'completed'),
                'payment_status' => $request->payment_status,
                'is_credited' => $request->is_credited,
                'payment_method' => $paymentMethod,
                'observations' => $request->observations,
            ]);

            // B. Registrar cada producto/servicio del detalle
            foreach ($request->items as $item) {
                $qty      = (float)($item['quantity'] ?? 1);
                $price    = (float)($item['price'] ?? 0);
                $discount = (float)($item['discount'] ?? 0);
                $defaultTaxRate = (float) config('app.default_tax_rate', 15.00);
                $taxRate  = isset($item['tax_rate']) ? (float)$item['tax_rate'] : $defaultTaxRate;
                $base     = ($qty * $price) - $discount;
                $taxValue = round($base * ($taxRate / 100), 2);

                $sale->details()->create([
                    'product_id'  => $item['product_id'] ?? null,
                    'description' => $item['description'],
                    'quantity'    => $qty,
                    'price'       => $price,
                    'discount'    => $discount,
                    'tax_rate'    => $taxRate,
                    'tax_value'   => $taxValue,
                    'total'       => $base,
                ]);

                // Deducir stock de forma atómica y segura con bloqueo pesimista solo si no es cotización ni borrador
                if ($request->document_type !== 'quote' && !$isDraft && isset($item['product_id']) && $item['product_id']) {
                    $product = ModelsProduct::where('id', $item['product_id'])->lockForUpdate()->first();
                    if ($product && (int) $product->item_type === 1) {
                        if ((float) ($product->stock ?? 0) <= 0 || (float) $product->stock < $qty) {
                            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                                'success' => false,
                                'message' => "Stock insuficiente durante el procesamiento para el producto: {$product->description}. Disponible: {$product->stock}, Solicitado: {$qty}",
                                'error' => 'stock_insufficient',
                            ], 422));
                        }
                        $product->decrement('stock', $qty);
                    }
                }
            }

            // 💰 Actualizar cuentas financieras si no es cotización ni borrador
            if ($request->document_type !== 'quote' && !$isDraft) {
                $reqData = $request->all();
                $reqData['payment_method'] = $paymentMethod;
                $this->financeService->processFinancialRecord($sale, $reqData, $userId);
            }

            $technicianIds = WorkOrderSaleSync::resolveTechnicianIds($request, $linkedWorkOrder);
            if (!empty($technicianIds)) {
                WorkOrderSaleSync::syncTechniciansToSale($sale, $technicianIds);
            }

            if ($linkedWorkOrder && !$isDraft) {
                WorkOrderSaleSync::markAsDelivered($linkedWorkOrder);
            }

            if ($request->document_type === 'invoice' && !$isDraft) {
                $sale->update(['sri_status' => 'CREADA']);
            }

            if ($request->has('quote_id') && $request->quote_id) {
                Quote::where('id', $request->quote_id)->update([
                    'converted_sale_id' => $sale->id,
                    'status' => 'completed',
                ]);
            }

            return $sale;
        });

        // ── Despachar job de Facturación Electrónica SRI (JAMÁS en borradores) ──
        if (!$isDraft && $sale->document_type === 'invoice' && $sale->status !== 'draft' && $sale->status !== 'canceled') {
            try {
                ProcessElectronicInvoice::dispatch($sale->id);
                Log::info("[SRI] Job despachado para venta #{$sale->id}");
            } catch (\Throwable $e) {
                Log::error("[SRI] Error al despachar factura electrónica para venta #{$sale->id}: " . $e->getMessage());
            }
        }

        // 📬 Envío automático de email con comprobante PDF (JAMÁS en borradores)
        if (!$isDraft && $sale->document_type !== 'quote' && $sale->status !== 'draft' && $sale->status !== 'canceled') {
            try {
                $sale->load(['client', 'vehicle', 'user', 'details.product', 'technicians', 'financeRecord.paymentDistributions.account']);

                $vehicleBrands = config('vehicle_brands', []);
                if ($sale->vehicle && isset($sale->vehicle->brand)) {
                    $brandId = $sale->vehicle->brand;
                    $sale->vehicle->brand = $vehicleBrands[$brandId] ?? $brandId;
                }

                $pdf = Pdf::loadView('sales.pdf_sale', ['sale' => $sale, 'isEmail' => true]);
                $pdfRawData = $pdf->output();
                $pdfFileName = $sale->document_type . '_' . $sale->document_number . '.pdf';

                $data = [
                    'titulo_asunto' => ($sale->document_type === 'invoice' ? 'Factura' : 'Nota de Venta') . ' #' . $sale->document_number,
                    'cliente' => $sale->client->full_name ?? 'Cliente',
                    'mensaje_principal' => 'Tu transacción ha sido procesada con éxito. Agradecemos tu confianza en Luxury Evys. Adjunto a este correo encontrarás el comprobante oficial en formato PDF con el detalle de los servicios prestados.',
                    'vehiculo' => $sale->vehicle ? ($sale->vehicle->brand . ' ' . $sale->vehicle->model) : 'N/A',
                    'placa' => $sale->vehicle->license_plate ?? 'N/A',
                    'accion' => 'Comprobante de Servicio Generado',
                    'encuesta_url' => 'https://docs.google.com/forms/d/1pcVsHD2XcGbghjW4j7XgDVihb5-oB7otvnvMbd4sBY0/viewform'
                ];

                if (!empty($sale->client->email)) {
                    Mail::to($sale->client->email)->send(
                        new TestNotificationMail($data, $pdfRawData, $pdfFileName)
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('Error al enviar email automático de venta:', ['error' => $e->getMessage()]);
            }
        }

        if (!$isDraft && $sale->status !== 'draft') {
            $this->reminderService->syncReplacementReminders($sale);
        }

        // Guardar comprobantes adjuntos si fueron enviados en el request
        if ($request->hasFile('receipts')) {
            try {
                $storageService = app(InvoiceStorageService::class);
                $clientName = $sale->client->full_name ?? ($sale->client ? trim(($sale->client->name ?? '') . ' ' . ($sale->client->surname ?? '')) : 'Cliente');
                $storageService->attachReceiptsToModel(
                    $sale,
                    $sale->document_number ?: $sale->id,
                    $clientName,
                    $request->file('receipts'),
                    $sale->service_date ?? now()
                );
            } catch (Exception $e) {
                Log::warning('Error al adjuntar comprobantes a Sale:', ['error' => $e->getMessage()]);
            }
        }

        return [
            'status' => 201,
            'data' => [
                'success' => true,
                'message' => 'El registro se procesó correctamente.',
                'data' => $sale->load(['details', 'technicians', 'attachments'])
            ]
        ];
    }
}
