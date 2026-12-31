<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Finance\FinancialMovement;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;

class KardexController extends Controller
{
    /**
     * Display a listing of kardex movements with filters.
     */
    public function index(Request $request)
    {
        try {
            // Obtener parámetros de filtrado
            $search = $request->get('search', '');
            $categoriaId = $request->get('categoria_id');
            $movimientoTipo = $request->get('movimiento_tipo'); // income, expense, o null para todos
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');
            $perPage = $request->get('per_page', 15);

            // Establecer rango de fechas por defecto (mes actual)
            if (!$startDate || !$endDate) {
                $startDate = now()->startOfMonth()->format('Y-m-d');
                $endDate = now()->endOfMonth()->format('Y-m-d');
            }

            // Construir query con filtros dinámicos
            $query = FinancialMovement::with(['movable', 'account'])
                ->whereBetween('entry_date', [$startDate, $endDate])
                ->orderBy('entry_date', 'desc')
                ->orderBy('created_at', 'desc');

            // Filtro por tipo de movimiento (income/expense)
            if ($movimientoTipo && in_array($movimientoTipo, ['income', 'expense', 'transfer'])) {
                $query->where('type', $movimientoTipo);
            }

            // Filtro por búsqueda en descripción y/o artículos vendidos/comprados
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('description', 'LIKE', '%' . $search . '%')
                        ->orWhere(function ($subQuery) use ($search) {
                            $subQuery->whereHasMorph('movable', ['App\Models\Sales\Sale', 'App\Models\Sale\Sale'], function ($saleQuery) use ($search) {
                                $saleQuery->where('document_number', 'LIKE', '%' . $search . '%')
                                    ->orWhere('work_order_number', 'LIKE', '%' . $search . '%')
                                    ->orWhereHas('details', function ($detailQuery) use ($search) {
                                        $detailQuery->where('description', 'LIKE', '%' . $search . '%')
                                            ->orWhereHas('product', function ($prodQuery) use ($search) {
                                                $prodQuery->where('sku', 'LIKE', '%' . $search . '%')
                                                    ->orWhere('code_aux', 'LIKE', '%' . $search . '%')
                                                    ->orWhere('description', 'LIKE', '%' . $search . '%');
                                            });
                                    });
                            });
                        })
                        ->orWhere(function ($subQuery) use ($search) {
                            $subQuery->whereHasMorph('movable', ['App\Models\Finance\PaymentDistribution', 'App\Models\PaymentDistribution'], function ($distQuery) use ($search) {
                                $distQuery->where('voucher_number', 'LIKE', '%' . $search . '%')
                                    ->orWhereHas('financeRecord', function ($recordQuery) use ($search) {
                                        $recordQuery->where('invoice_number', 'LIKE', '%' . $search . '%')
                                            ->orWhereIn('invoice_number', function ($invoiceQuery) use ($search) {
                                                $invoiceQuery->select('invoice_number')
                                                    ->from('invoices')
                                                    ->whereIn('id', function ($itemSubQuery) use ($search) {
                                                        $itemSubQuery->select('invoice_id')
                                                            ->from('invoice_items')
                                                            ->where('description', 'LIKE', '%' . $search . '%')
                                                            ->orWhere('code', 'LIKE', '%' . $search . '%');
                                                    });
                                            });
                                    });
                            });
                        });
                });
            }

            // Paginar resultados
            $movimientos = $query->paginate($perPage);

            // Cargar de manera diferida la relación de detalles y productos para las ventas y compras
            $movimientos->getCollection()->loadMorph('movable', [
                'App\Models\Sales\Sale' => ['details.product'],
                'App\Models\Sale\Sale' => ['details.product'],
                'App\Models\Finance\PaymentDistribution' => ['financeRecord']
            ]);

            // Pre-calcular el mapa de movimientos más antiguos para evitar duplicar productos en facturas con pagos múltiples
            $invoiceNumbers = [];
            foreach ($movimientos as $m) {
                if ($m->movable_type === 'App\Models\Finance\PaymentDistribution') {
                    $dist = $m->movable;
                    if ($dist && $dist->financeRecord) {
                        $invoiceNumbers[] = $dist->financeRecord->invoice_number;
                    }
                }
            }
            $invoiceNumbers = array_unique(array_filter($invoiceNumbers));

            $earliestMovementsMap = [];
            if (!empty($invoiceNumbers)) {
                $allMovementsForInvoices = FinancialMovement::select(['id', 'movable_type', 'movable_id', 'entry_date'])
                    ->with(['movable'])
                    ->whereHasMorph(
                        'movable',
                        ['App\Models\Finance\PaymentDistribution', 'App\Models\PaymentDistribution'],
                        function ($q) use ($invoiceNumbers) {
                            $q->whereHas('financeRecord', function ($subQ) use ($invoiceNumbers) {
                                $subQ->whereIn('invoice_number', $invoiceNumbers);
                            });
                        }
                    )->get();

                $allMovementsForInvoices->loadMorph('movable', [
                    'App\Models\Finance\PaymentDistribution' => ['financeRecord:id,invoice_number'],
                    'App\Models\PaymentDistribution' => ['financeRecord:id,invoice_number'],
                ]);

                $groupedMovements = [];
                foreach ($allMovementsForInvoices as $m) {
                    $dist = $m->movable;
                    if ($dist && $dist->financeRecord) {
                        $invNum = $dist->financeRecord->invoice_number;
                        $groupedMovements[$invNum][] = $m;
                    }
                }

                foreach ($groupedMovements as $invNum => $movs) {
                    usort($movs, function ($a, $b) {
                        $dateA = $a->entry_date->format('Y-m-d');
                        $dateB = $b->entry_date->format('Y-m-d');
                        if ($dateA === $dateB) {
                            return $a->id <=> $b->id;
                        }
                        return strcmp($dateA, $dateB);
                    });
                    $earliestMovementsMap[$invNum] = $movs[0]->id;
                }
            }

            // Agrupar movimientos por fecha para la vista
            $movimientosAgrupadosRaw = $movimientos->getCollection()->groupBy(function ($item) {
                return $item->entry_date->format('Y-m-d');
            });

            // Calcular resúmenes por día
            $resumenPorDia = [];
            foreach ($movimientosAgrupadosRaw as $fecha => $movs) {
                $resumenPorDia[$fecha] = [
                    'fecha' => $fecha,
                    'total_ingresos_financieros' => $movs->where('type', 'income')->sum('amount'),
                    'total_egresos_financieros' => $movs->where('type', 'expense')->sum('amount'),
                    'saldo_financiero' => $movs->where('type', 'income')->sum('amount') - $movs->where('type', 'expense')->sum('amount'),
                ];
            }

            // Formatear movimientos para la respuesta
            $movimientosFormateados = [];
            foreach ($movimientos as $movimiento) {
                // Determinar tipo de concepto basado en el movable_type
                $conceptoTipo = $this->getConceptoTipo($movimiento->movable_type);

                // Caso 1: Ventas por artículo
                if ($movimiento->movable_type === 'App\Models\Sales\Sale' || $movimiento->movable_type === 'App\Models\Sale\Sale') {
                    $sale = $movimiento->movable;
                    if ($sale && $sale->relationLoaded('details') && $sale->details->isNotEmpty()) {
                        foreach ($sale->details as $detail) {
                            if ($search) {
                                $matchesSearch = stripos($detail->description, $search) !== false ||
                                    stripos((string) ($sale->document_number ?? ''), $search) !== false ||
                                    stripos((string) ($sale->work_order_number ?? ''), $search) !== false ||
                                    ($detail->product && (
                                        stripos($detail->product->sku, $search) !== false ||
                                        stripos($detail->product->code_aux, $search) !== false ||
                                        stripos($detail->product->description, $search) !== false
                                    ));
                                $matchesGeneral = stripos($movimiento->description, $search) !== false;
                                if (!$matchesSearch && !$matchesGeneral) {
                                    continue;
                                }
                            }

                            $codigo = null;
                            if ($detail->product) {
                                $codigo = $detail->product->sku ?: $detail->product->code_aux;
                            }
                            $concepto = $codigo ?: 'VENTA';
                            $saleComprobante = $this->resolveMovementComprobante($movimiento, [
                                'sale' => $sale,
                            ]);

                            $movimientosFormateados[] = [
                                'id' => $movimiento->id . '_sale_detail_' . $detail->id,
                                'fecha' => $movimiento->entry_date->format('Y-m-d'),
                                'fecha_formateada' => $movimiento->entry_date->format('d/m/Y'),
                                'movimiento_tipo' => 'entrada',
                                'concepto_tipo' => 'venta_producto',
                                'concepto' => $concepto,
                                'comprobante' => $saleComprobante,
                                'codigo_aux' => $detail->product ? $detail->product->code_aux : null,
                                'producto' => [
                                    'id' => $detail->product_id,
                                    'description' => $detail->description,
                                    'sku' => $detail->product ? $detail->product->sku : null,
                                ],
                                'servicio' => null,
                                'user' => null,
                                'cantidad_anterior' => null,
                                'cantidad_movida' => (float) $detail->quantity,
                                'cantidad_posterior' => null,
                                'precio_unitario' => (float) $detail->price,
                                'subtotal' => (float) ($detail->price * $detail->quantity),
                                'total' => (float) $detail->total,
                                'monto_financiero' => (float) $detail->total,
                                'referencia_id' => $movimiento->movable_id,
                                'referencia_tipo' => $movimiento->movable_type,
                                'descripcion' => $detail->description /* . ' (Cantidad: ' . $detail->quantity . ') - Venta #' . $sale->document_number */ ,
                                'afecta_stock' => true,
                                'account' => $movimiento->account ? [
                                    'id' => $movimiento->account->id,
                                    'name' => $movimiento->account->name,
                                ] : null,
                                'metadata' => $movimiento->metadata,
                            ];
                        }
                        continue;
                    }
                }

                // Caso 2: Compras por artículo
                if ($movimiento->movable_type === 'App\Models\Finance\PaymentDistribution') {
                    $distribution = $movimiento->movable;
                    if ($distribution && $distribution->financeRecord) {
                        $invoiceNumber = $distribution->financeRecord->invoice_number;

                        // Verificar si este movimiento es el más antiguo/primero para esta factura
                        $isEarliest = isset($earliestMovementsMap[$invoiceNumber]) && $earliestMovementsMap[$invoiceNumber] == $movimiento->id;

                        if ($isEarliest) {
                            // Buscar la Factura de compra correspondiente
                            $invoice = \App\Models\Invoice\Invoice::with('invoice_items')
                                ->where('invoice_number', $invoiceNumber)
                                ->first();

                            if ($invoice && $invoice->invoice_items->isNotEmpty()) {
                                // Calcular factor de escala para asociar proporcionalmente el pago a los artículos
                                $paymentAmount = (float) $movimiento->amount;
                                $invoiceTotal = (float) $invoice->total;
                                $scaleFactor = $invoiceTotal > 0 ? ($paymentAmount / $invoiceTotal) : 1.0;

                                foreach ($invoice->invoice_items as $item) {
                                    if ($search) {
                                        $matchesSearch = stripos($item->description, $search) !== false ||
                                            stripos($item->code, $search) !== false ||
                                            stripos((string) $invoiceNumber, $search) !== false;
                                        $matchesGeneral = stripos($movimiento->description, $search) !== false;
                                        if (!$matchesSearch && !$matchesGeneral) {
                                            continue;
                                        }
                                    }

                                    $codigo = $item->code;
                                    $concepto = $codigo ?: 'COMPRA';

                                    $product = \App\Models\Product\Product::where('sku', $item->code)->first();
                                    $codigoAux = $product ? $product->code_aux : null;

                                    $scaledAmount = (float) ($item->total * $scaleFactor);
                                    $invoiceComprobante = $this->resolveMovementComprobante($movimiento, [
                                        'invoice' => $invoice,
                                        'invoice_number' => $invoiceNumber,
                                        'distribution' => $distribution,
                                    ]);

                                    $movimientosFormateados[] = [
                                        'id' => $movimiento->id . '_invoice_item_' . $item->id,
                                        'fecha' => $movimiento->entry_date->format('Y-m-d'),
                                        'fecha_formateada' => $movimiento->entry_date->format('d/m/Y'),
                                        'movimiento_tipo' => 'salida',
                                        'concepto_tipo' => 'compra_inventario',
                                        'concepto' => $concepto,
                                        'comprobante' => $invoiceComprobante,
                                        'codigo_aux' => $codigoAux,
                                        'producto' => [
                                            'id' => $product ? $product->id : null,
                                            'description' => $item->description,
                                            'sku' => $item->code,
                                        ],
                                        'servicio' => null,
                                        'user' => null,
                                        'cantidad_anterior' => null,
                                        'cantidad_movida' => (float) $item->quantity,
                                        'cantidad_posterior' => null,
                                        'precio_unitario' => (float) $item->unit_price,
                                        'subtotal' => (float) $item->subtotal,
                                        'total' => (float) $item->total,
                                        'monto_financiero' => $scaledAmount,
                                        'referencia_id' => $movimiento->movable_id,
                                        'referencia_tipo' => $movimiento->movable_type,
                                        'descripcion' => $item->description,
                                        'afecta_stock' => true,
                                        'account' => $movimiento->account ? [
                                            'id' => $movimiento->account->id,
                                            'name' => $movimiento->account->name,
                                        ] : null,
                                        'metadata' => $movimiento->metadata,
                                    ];
                                }
                                continue;
                            }
                        } else {
                            // Si hay búsqueda activa, validar si coincide con la descripción del pago o el número de factura
                            if ($search) {
                                $matchesSearch = stripos($movimiento->description, $search) !== false ||
                                    stripos($invoiceNumber, $search) !== false;
                                if (!$matchesSearch) {
                                    continue;
                                }
                            }

                            // Egresos subsecuentes únicamente como abono financiero
                            $paymentInvoice = $invoiceNumber
                                ? \App\Models\Invoice\Invoice::select(['id', 'invoice_number', 'document_type'])->where('invoice_number', $invoiceNumber)->first()
                                : null;
                            $paymentComprobante = $this->resolveMovementComprobante($movimiento, [
                                'invoice' => $paymentInvoice,
                                'invoice_number' => $invoiceNumber,
                                'distribution' => $distribution,
                                'tipo_override' => 'Pago Compra',
                            ]);

                            $movimientosFormateados[] = [
                                'id' => $movimiento->id . '_financial_payment',
                                'fecha' => $movimiento->entry_date->format('Y-m-d'),
                                'fecha_formateada' => $movimiento->entry_date->format('d/m/Y'),
                                'movimiento_tipo' => 'salida',
                                'concepto_tipo' => 'gasto_general',
                                'concepto' => 'PAGO COMPRA',
                                'comprobante' => $paymentComprobante,
                                'codigo_aux' => null,
                                'producto' => null,
                                'servicio' => null,
                                'user' => null,
                                'cantidad_anterior' => null,
                                'cantidad_movida' => null,
                                'cantidad_posterior' => null,
                                'precio_unitario' => null,
                                'subtotal' => null,
                                'total' => null,
                                'monto_financiero' => (float) $movimiento->amount,
                                'referencia_id' => $movimiento->movable_id,
                                'referencia_tipo' => $movimiento->movable_type,
                                'descripcion' => $movimiento->description ?: ('Pago de factura de compra #' . $invoiceNumber),
                                'afecta_stock' => false,
                                'account' => $movimiento->account ? [
                                    'id' => $movimiento->account->id,
                                    'name' => $movimiento->account->name,
                                ] : null,
                                'metadata' => $movimiento->metadata,
                            ];
                            continue;
                        }
                    }
                }

                // Caso 3: Otros movimientos financieros (nómina, adelantos, transferencias, logística, etc.)
                $concepto = $this->getConceptoDisplay($movimiento->movable_type, $movimiento->description);

                if ($movimiento->type === 'transfer' || $movimiento->movable_type === 'App\Models\Finance\InternalTransfer') {
                    $toAccountId = $movimiento->metadata['to_account'] ?? null;
                    $fromAccountId = $movimiento->metadata['from_account'] ?? null;

                    // fetch both names if needed
                    $toAccountName = null;
                    if ($toAccountId) {
                        $toAccount = \App\Models\Finance\Account::find($toAccountId);
                        $toAccountName = $toAccount ? $toAccount->name : 'Cuenta Destino';
                    }

                    $transferComprobante = $this->resolveMovementComprobante($movimiento, [
                        'tipo_override' => 'Transferencia',
                    ]);

                    // 1. Salida (Gasto) - From Account
                    $movimientosFormateados[] = [
                        'id' => $movimiento->id . '_out',
                        'fecha' => $movimiento->entry_date->format('Y-m-d'),
                        'fecha_formateada' => $movimiento->entry_date->format('d/m/Y'),
                        'movimiento_tipo' => 'salida',
                        'concepto_tipo' => 'transferencia',
                        'concepto' => 'TRANSFERENCIA (SALIDA)',
                        'comprobante' => $transferComprobante,
                        'codigo_aux' => null,
                        'producto' => null,
                        'servicio' => null,
                        'user' => null,
                        'cantidad_anterior' => null,
                        'cantidad_movida' => null,
                        'cantidad_posterior' => null,
                        'precio_unitario' => null,
                        'subtotal' => null,
                        'total' => null,
                        'monto_financiero' => (float) $movimiento->amount,
                        'referencia_id' => $movimiento->movable_id,
                        'referencia_tipo' => $movimiento->movable_type,
                        'descripcion' => $movimiento->description . ' (Hacia: ' . $toAccountName . ')',
                        'afecta_stock' => false,
                        'account' => $movimiento->account ? [
                            'id' => $movimiento->account->id,
                            'name' => $movimiento->account->name,
                        ] : null,
                        'metadata' => $movimiento->metadata,
                    ];

                    // 2. Entrada (Ingreso) - To Account
                    $movimientosFormateados[] = [
                        'id' => $movimiento->id . '_in',
                        'fecha' => $movimiento->entry_date->format('Y-m-d'),
                        'fecha_formateada' => $movimiento->entry_date->format('d/m/Y'),
                        'movimiento_tipo' => 'entrada',
                        'concepto_tipo' => 'transferencia',
                        'concepto' => 'TRANSFERENCIA (INGRESO)',
                        'comprobante' => $transferComprobante,
                        'codigo_aux' => null,
                        'producto' => null,
                        'servicio' => null,
                        'user' => null,
                        'cantidad_anterior' => null,
                        'cantidad_movida' => null,
                        'cantidad_posterior' => null,
                        'precio_unitario' => null,
                        'subtotal' => null,
                        'total' => null,
                        'monto_financiero' => (float) $movimiento->amount,
                        'referencia_id' => $movimiento->movable_id,
                        'referencia_tipo' => $movimiento->movable_type,
                        'descripcion' => $movimiento->description . ' (Desde: ' . ($movimiento->account ? $movimiento->account->name : 'Desconocido') . ')',
                        'afecta_stock' => false,
                        'account' => $toAccountName ? [
                            'id' => $toAccountId,
                            'name' => $toAccountName,
                        ] : null,
                        'metadata' => $movimiento->metadata,
                    ];

                    continue;
                }

                $movimientosFormateados[] = [
                    'id' => $movimiento->id,
                    'fecha' => $movimiento->entry_date->format('Y-m-d'),
                    'fecha_formateada' => $movimiento->entry_date->format('d/m/Y'),
                    'movimiento_tipo' => $movimiento->type === 'income' ? 'entrada' : 'salida',
                    'concepto_tipo' => $conceptoTipo,
                    'concepto' => $concepto,
                    'comprobante' => $this->resolveMovementComprobante($movimiento),
                    'codigo_aux' => null,
                    'producto' => null,
                    'servicio' => null,
                    'user' => null,
                    'cantidad_anterior' => null,
                    'cantidad_movida' => null,
                    'cantidad_posterior' => null,
                    'precio_unitario' => null,
                    'subtotal' => null,
                    'total' => null,
                    'monto_financiero' => (float) $movimiento->amount,
                    'referencia_id' => $movimiento->movable_id,
                    'referencia_tipo' => $movimiento->movable_type,
                    'descripcion' => $movimiento->description,
                    'afecta_stock' => false,
                    'account' => $movimiento->account ? [
                        'id' => $movimiento->account->id,
                        'name' => $movimiento->account->name,
                    ] : null,
                    'metadata' => $movimiento->metadata,
                ];
            }

            // Agrupar los movimientos FORMATEADOS por fecha para que el frontend reciba las claves formateadas correctas
            $movimientosAgrupados = collect($movimientosFormateados)->groupBy('fecha');

            return response()->json([
                'status' => 200,
                'message' => 'Movimientos de kardex obtenidos exitosamente',
                'data' => [
                    'movimientos' => $movimientosFormateados,
                    'movimientos_agrupados' => $movimientosAgrupados,
                    'resumen_por_dia' => $resumenPorDia,
                    'pagination' => [
                        'total' => $movimientos->total(),
                        'per_page' => $movimientos->perPage(),
                        'current_page' => $movimientos->currentPage(),
                        'total_pages' => $movimientos->lastPage(),
                    ],
                    'filtros_aplicados' => [
                        'search' => $search,
                        'categoria_id' => $categoriaId,
                        'movimiento_tipo' => $movimientoTipo,
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                    ],
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener los movimientos de kardex',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Display a listing of kardex movements aggregated by product/service and month.
     */
    public function indexByProduct(Request $request)
    {
        try {
            $search = $request->get('search', '');
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');

            // Establecer rango de fechas por defecto (año actual para ver por meses)
            if (!$startDate || !$endDate) {
                $startDate = now()->startOfYear()->format('Y-m-d');
                $endDate = now()->endOfYear()->format('Y-m-d');
            }

            // Construir query con filtros de fecha
            $query = FinancialMovement::with(['movable'])
                ->whereBetween('entry_date', [$startDate, $endDate])
                ->orderBy('entry_date', 'desc');

            $movimientos = $query->get();

            // Cargar morph relations para ventas, compras y órdenes de trabajo
            $movimientos->loadMorph('movable', [
                'App\Models\Sales\Sale' => ['details.product'],
                'App\Models\Sale\Sale' => ['details.product'],
                'App\Models\Finance\PaymentDistribution' => ['financeRecord'],
                'App\Models\WorkOrder\WorkOrder' => ['items.product']
            ]);

            $processedProductInvoiceNumbers = [];
            $aggregated = [];

            foreach ($movimientos as $movimiento) {
                $monthKey = $movimiento->entry_date->format('Y-m');
                $monthName = $this->getMonthNameInSpanish((int) $movimiento->entry_date->format('n')) . ' ' . $movimiento->entry_date->format('Y');

                // Caso 1: Ventas por artículo (Sale)
                if ($movimiento->movable_type === 'App\Models\Sales\Sale' || $movimiento->movable_type === 'App\Models\Sale\Sale') {
                    $sale = $movimiento->movable;
                    if ($sale && $sale->relationLoaded('details') && $sale->details->isNotEmpty()) {
                        foreach ($sale->details as $detail) {
                            $product = $detail->product;
                            $sku = $product ? $product->sku : null;
                            $codeAux = $product ? $product->code_aux : null;
                            $description = $detail->description;

                            // Filtro de búsqueda en memoria
                            if ($search) {
                                $matches = stripos($description, $search) !== false ||
                                    ($sku && stripos($sku, $search) !== false) ||
                                    ($codeAux && stripos($codeAux, $search) !== false);
                                if (!$matches) {
                                    continue;
                                }
                            }

                            $tipo = ($product && $product->item_type == 2) ? 'servicio' : 'producto';
                            if (!$product) {
                                $tipo = 'servicio';
                            }

                            $productId = $detail->product_id ?: 0;
                            $key = $monthKey . '_' . $tipo . '_' . $productId . '_' . md5($description);

                            if (!isset($aggregated[$key])) {
                                $aggregated[$key] = [
                                    'month_key' => $monthKey,
                                    'month_name' => $monthName,
                                    'item_id' => $productId,
                                    'sku' => $sku,
                                    'code_aux' => $codeAux,
                                    'description' => $description,
                                    'tipo' => $tipo,
                                    'cantidad_vendida' => 0.0,
                                    'monto_vendido' => 0.0,
                                    'cantidad_comprada' => 0.0,
                                    'monto_comprado' => 0.0,
                                ];
                            }

                            $aggregated[$key]['cantidad_vendida'] += (float) $detail->quantity;
                            $aggregated[$key]['monto_vendido'] += (float) $detail->total;
                        }
                    }
                }

                // Caso 2: Órdenes de trabajo (WorkOrder) si están directamente en movimientos
                if ($movimiento->movable_type === 'App\Models\WorkOrder\WorkOrder') {
                    $workOrder = $movimiento->movable;
                    if ($workOrder && $workOrder->relationLoaded('items') && $workOrder->items->isNotEmpty()) {
                        foreach ($workOrder->items as $item) {
                            $product = $item->product;
                            $sku = $product ? $product->sku : null;
                            $codeAux = $product ? $product->code_aux : null;
                            $description = $item->description;

                            // Filtro de búsqueda en memoria
                            if ($search) {
                                $matches = stripos($description, $search) !== false ||
                                    ($sku && stripos($sku, $search) !== false) ||
                                    ($codeAux && stripos($codeAux, $search) !== false);
                                if (!$matches) {
                                    continue;
                                }
                            }

                            $tipo = ($product && $product->item_type == 2) ? 'servicio' : 'producto';
                            if (!$product) {
                                $tipo = 'servicio';
                            }

                            $productId = $item->product_id ?: 0;
                            $key = $monthKey . '_' . $tipo . '_' . $productId . '_' . md5($description);

                            if (!isset($aggregated[$key])) {
                                $aggregated[$key] = [
                                    'month_key' => $monthKey,
                                    'month_name' => $monthName,
                                    'item_id' => $productId,
                                    'sku' => $sku,
                                    'code_aux' => $codeAux,
                                    'description' => $description,
                                    'tipo' => $tipo,
                                    'cantidad_vendida' => 0.0,
                                    'monto_vendido' => 0.0,
                                    'cantidad_comprada' => 0.0,
                                    'monto_comprado' => 0.0,
                                ];
                            }

                            $aggregated[$key]['cantidad_vendida'] += (float) $item->quantity;
                            $aggregated[$key]['monto_vendido'] += (float) $item->subtotal;
                        }
                    }
                }

                // Caso 3: Compras por artículo (PaymentDistribution -> Invoice -> InvoiceItem)
                if ($movimiento->movable_type === 'App\Models\Finance\PaymentDistribution') {
                    $distribution = $movimiento->movable;
                    if ($distribution && $distribution->financeRecord) {
                        $invoiceNumber = $distribution->financeRecord->invoice_number;

                        if (!in_array($invoiceNumber, $processedProductInvoiceNumbers)) {
                            $processedProductInvoiceNumbers[] = $invoiceNumber;

                            $invoice = \App\Models\Invoice\Invoice::with('invoice_items')
                                ->where('invoice_number', $invoiceNumber)
                                ->first();

                            if ($invoice && $invoice->invoice_items->isNotEmpty()) {
                                foreach ($invoice->invoice_items as $item) {
                                    $sku = $item->code;
                                    $description = $item->description;

                                    $product = \App\Models\Product\Product::where('sku', $sku)->first();
                                    $codeAux = $product ? $product->code_aux : null;

                                    // Filtro de búsqueda en memoria
                                    if ($search) {
                                        $matches = stripos($description, $search) !== false ||
                                            ($sku && stripos($sku, $search) !== false) ||
                                            ($codeAux && stripos($codeAux, $search) !== false);
                                        if (!$matches) {
                                            continue;
                                        }
                                    }

                                    $tipo = ($product && $product->item_type == 2) ? 'servicio' : 'producto';
                                    $productId = $product ? $product->id : 0;
                                    $key = $monthKey . '_' . $tipo . '_' . $productId . '_' . md5($description);

                                    if (!isset($aggregated[$key])) {
                                        $aggregated[$key] = [
                                            'month_key' => $monthKey,
                                            'month_name' => $monthName,
                                            'item_id' => $productId,
                                            'sku' => $sku,
                                            'code_aux' => $codeAux,
                                            'description' => $description,
                                            'tipo' => $tipo,
                                            'cantidad_vendida' => 0.0,
                                            'monto_vendido' => 0.0,
                                            'cantidad_comprada' => 0.0,
                                            'monto_comprado' => 0.0,
                                        ];
                                    }

                                    $aggregated[$key]['cantidad_comprada'] += (float) $item->quantity;
                                    $aggregated[$key]['monto_comprado'] += (float) $item->total;
                                }
                            }
                        }
                    }
                }
            }

            // Ordenar por mes descendente, luego por monto vendido descendente
            usort($aggregated, function ($a, $b) {
                if ($a['month_key'] === $b['month_key']) {
                    return $b['monto_vendido'] <=> $a['monto_vendido'];
                }
                return strcmp($b['month_key'], $a['month_key']);
            });

            // Agrupar por mes
            $groupedByMonth = [];
            foreach ($aggregated as $item) {
                $groupedByMonth[$item['month_name']][] = $item;
            }

            return response()->json([
                'status' => 200,
                'message' => 'Kardex por producto obtenido exitosamente',
                'data' => [
                    'items' => $aggregated,
                    'items_grouped' => $groupedByMonth,
                    'filtros_aplicados' => [
                        'search' => $search,
                        'start_date' => $startDate,
                        'end_date' => $endDate,
                    ],
                ]
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener el kardex por producto',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    private function getMonthNameInSpanish(int $monthNum)
    {
        $months = [
            1 => 'Enero',
            2 => 'Febrero',
            3 => 'Marzo',
            4 => 'Abril',
            5 => 'Mayo',
            6 => 'Junio',
            7 => 'Julio',
            8 => 'Agosto',
            9 => 'Septiembre',
            10 => 'Octubre',
            11 => 'Noviembre',
            12 => 'Diciembre'
        ];
        return $months[$monthNum] ?? '';
    }

    /**
     * Resolver la información de comprobante asociada a cada movimiento del Kardex General.
     */
    private function resolveMovementComprobante(FinancialMovement $movimiento, array $context = []): array
    {
        $meta = is_array($movimiento->metadata) ? $movimiento->metadata : [];
        $movable = $movimiento->movable;

        // 1. Venta (Factura / Nota de Venta / Cotización)
        if (!empty($context['sale'])) {
            $sale = $context['sale'];
            $docType = strtolower((string) ($sale->document_type ?? 'sale_note'));
            $tipo = $docType === 'invoice'
                ? 'Factura'
                : ($docType === 'quote' ? 'Cotización' : 'Nota Venta');

            return [
                'tipo' => $tipo,
                'document_type' => $docType,
                'numero' => $sale->document_number ?: (string) $sale->id,
                'work_order_number' => $sale->work_order_number ?: null,
                'voucher' => $meta['voucher_number'] ?? null,
                'sale_id' => $sale->id,
                'invoice_id' => null,
                'movement_id' => $movimiento->id,
            ];
        }

        // 2. Compra / Pago de Factura de Proveedor
        if (!empty($context['invoice']) || !empty($context['invoice_number'])) {
            $invoice = $context['invoice'] ?? null;
            $dist = $context['distribution'] ?? null;
            $invDocType = strtolower((string) ($invoice->document_type ?? 'invoice'));
            $tipo = $context['tipo_override'] ?? ($invDocType === 'sale_note' ? 'Nota Compra' : 'Factura Compra');
            $numero = $context['invoice_number'] ?? ($invoice->invoice_number ?? null);
            $voucher = $dist->voucher_number ?? ($dist->financeRecord->voucher_number ?? ($meta['voucher_number'] ?? null));

            return [
                'tipo' => $tipo,
                'document_type' => $invDocType,
                'numero' => $numero ?: ('MOV-' . str_pad((string) $movimiento->id, 4, '0', STR_PAD_LEFT)),
                'work_order_number' => null,
                'voucher' => $voucher ?: null,
                'sale_id' => null,
                'invoice_id' => $invoice ? $invoice->id : null,
                'movement_id' => $movimiento->id,
            ];
        }

        // 3. Otros movimientos financieros (Transferencias, Aportes, Nómina, Adelantos, Devoluciones, Gastos)
        $tipoMap = [
            'App\Models\Finance\InternalTransfer' => 'Transferencia',
            'App\Models\Partner\PartnerContribution' => 'Aporte Capital',
            'App\Models\PartnerContribution' => 'Aporte Capital',
            'App\Models\Partner\AporteCapital' => 'Aporte Capital',
            'App\Models\AporteCapital' => 'Aporte Capital',
            'App\Models\Employee\EmployeePayment' => 'Pago Nómina',
            'App\Models\EmployeePayment' => 'Pago Nómina',
            'App\Models\Employee\EmployeeAdvance' => 'Adelanto',
            'App\Models\EmployeeAdvance' => 'Adelanto',
            'App\Models\Employee\EmployeeExpense' => 'Gasto Emp.',
            'App\Models\EmployeeExpense' => 'Gasto Emp.',
            'App\Models\WorkOrder\WorkOrderAdvance' => 'Abono OT',
            'App\Models\Sales\ProductReturn' => 'Devolución',
            'App\Models\ProductReturn' => 'Devolución',
            'App\Models\Sales\CreditNote' => 'Nota Crédito',
            'App\Models\Finance\FinanceRecord' => $movimiento->type === 'income' ? 'Ingreso' : 'Egreso',
            'App\Models\FinanceRecord' => $movimiento->type === 'income' ? 'Ingreso' : 'Egreso',
        ];

        $tipo = $context['tipo_override'] ?? ($tipoMap[$movimiento->movable_type] ?? ($movimiento->type === 'income' ? 'Ingreso' : 'Egreso'));

        $numero = null;
        if ($movable) {
            foreach (['document_number', 'invoice_number', 'return_number', 'receipt_number', 'reference_number', 'voucher_number', 'code', 'reference'] as $field) {
                if (!empty($movable->{$field})) {
                    $numero = trim((string) $movable->{$field});
                    break;
                }
            }
        }
        if (!$numero) {
            foreach (['document_number', 'invoice_number', 'receipt_number', 'voucher_number', 'comprobante', 'reference_number', 'reference'] as $field) {
                if (!empty($meta[$field])) {
                    $numero = trim((string) $meta[$field]);
                    break;
                }
            }
        }
        if (!$numero && preg_match('/(?:fact(?:ura)?|comp(?:robante)?|recibo|nv|nc|dev|ot)[\s#:\.\-]*([A-Z0-9\-]{3,})/i', (string) ($movimiento->description ?? ''), $m)) {
            $numero = strtoupper(trim($m[1]));
        }
        if (!$numero) {
            $prefix = $tipo === 'Transferencia' ? 'TRF-' : 'MOV-';
            $numero = $prefix . str_pad((string) ($movimiento->movable_id ?: $movimiento->id), 4, '0', STR_PAD_LEFT);
        }

        $voucher = null;
        if ($movable && !empty($movable->voucher_number) && (string) $movable->voucher_number !== (string) $numero) {
            $voucher = trim((string) $movable->voucher_number);
        } elseif (!empty($meta['voucher_number']) && (string) $meta['voucher_number'] !== (string) $numero) {
            $voucher = trim((string) $meta['voucher_number']);
        }

        return [
            'tipo' => $tipo,
            'document_type' => null,
            'numero' => $numero,
            'work_order_number' => ($movable && !empty($movable->work_order_number)) ? (string) $movable->work_order_number : ($meta['work_order_number'] ?? null),
            'voucher' => $voucher,
            'sale_id' => null,
            'invoice_id' => null,
            'movement_id' => $movimiento->id,
        ];
    }

    /**
     * Determinar el tipo de concepto basado en el movable_type
     */
    private function getConceptoTipo($movableType)
    {
        $mapping = [
            'App\Models\Sale\Sale' => 'venta_producto',
            'App\Models\Sales\Sale' => 'venta_producto',
            'App\Models\WorkOrder\WorkOrder' => 'venta_servicio',
            'App\Models\Purchase\Purchase' => 'compra_inventario',
            'App\Models\Employee\EmployeeExpense' => 'pago_sueldo',
            'App\Models\Employee\EmployeePayment' => 'pago_sueldo',
            'App\Models\Employee\EmployeeAdvance' => 'adelanto',
            'App\Models\EmployeeExpense' => 'pago_sueldo',
            'App\Models\EmployeePayment' => 'pago_sueldo',
            'App\Models\EmployeeAdvance' => 'adelanto',
            'App\Models\Partner\AporteCapital' => 'aporte_capital',
            'App\Models\AporteCapital' => 'aporte_capital',
            'App\Models\Partner\PartnerContribution' => 'aporte_capital',
            'App\Models\PartnerContribution' => 'aporte_capital',
            'App\Models\Finance\FinanceRecord' => 'gasto_general',
            'App\Models\FinanceRecord' => 'gasto_general',
            'App\Models\Finance\PaymentDistribution' => 'compra_inventario',
            'App\Models\PaymentDistribution' => 'compra_inventario',
            'App\Models\Sales\ProductReturn' => 'devolucion',
            'App\Models\ProductReturn' => 'devolucion',
        ];

        return $mapping[$movableType] ?? 'gasto_general';
    }

    /**
     * Determinar el concepto a mostrar en la columna de concepto del Kardex
     */
    private function getConceptoDisplay($movableType, $description = '')
    {
        $mapping = [
            'App\Models\Sale\Sale' => 'VENTA',
            'App\Models\Sales\Sale' => 'VENTA',
            'App\Models\WorkOrder\WorkOrder' => 'SERVICIO',
            'App\Models\Purchase\Purchase' => 'COMPRA',
            'App\Models\Employee\EmployeeExpense' => 'NÓMINA',
            'App\Models\Employee\EmployeePayment' => 'NÓMINA',
            'App\Models\Employee\EmployeeAdvance' => 'ADELANTO',
            'App\Models\EmployeeExpense' => 'NÓMINA',
            'App\Models\EmployeePayment' => 'NÓMINA',
            'App\Models\EmployeeAdvance' => 'ADELANTO',
            'App\Models\Partner\AporteCapital' => 'APORTE CAPITAL',
            'App\Models\AporteCapital' => 'APORTE CAPITAL',
            'App\Models\Partner\PartnerContribution' => 'APORTE CAPITAL',
            'App\Models\PartnerContribution' => 'APORTE CAPITAL',
            'App\Models\Finance\FinanceRecord' => 'GASTO',
            'App\Models\FinanceRecord' => 'GASTO',
            'App\Models\Finance\PaymentDistribution' => 'COMPRA',
            'App\Models\PaymentDistribution' => 'COMPRA',
            'App\Models\Sales\ProductReturn' => 'DEVOLUCIÓN',
            'App\Models\ProductReturn' => 'DEVOLUCIÓN',
        ];

        $concepto = $mapping[$movableType] ?? 'GASTO';

        // Si es un gasto general y la descripción menciona algo como logística, lo clasificamos directamente
        if ($concepto === 'GASTO' && !empty($description)) {
            if (stripos($description, 'logística') !== false || stripos($description, 'logistica') !== false) {
                return 'LOGÍSTICA';
            }
            if (stripos($description, 'aporte') !== false) {
                return 'APORTE CAPITAL';
            }
            if (stripos($description, 'nómina') !== false || stripos($description, 'nomina') !== false || stripos($description, 'sueldo') !== false) {
                return 'NÓMINA';
            }
            if (stripos($description, 'adelanto') !== false) {
                return 'ADELANTO';
            }
        }

        return $concepto;
    }

    /**
     * Kardex integral por Cliente y Vehículo (Búsqueda por Placa, RUC, Nombre)
     */
    public function indexByClientAndVehicle(Request $request)
    {
        try {
            $clientId = $request->get('client_id');
            $vehicleId = $request->get('vehicle_id');
            $plate = $request->get('plate');
            $search = $request->get('search');
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');
            $documentType = $request->get('document_type', 'all');
            $paymentStatus = $request->get('payment_status', 'all');
            $perPage = (int) $request->get('per_page', 15);

            // Base query de ventas / transacciones
            $query = \App\Models\Sales\Sale::with([
                'client',
                'vehicle',
                'details.product',
                'financeRecord.paymentDistributions',
            ]);

            // Filtro por Cliente específico
            if ($clientId) {
                $query->where('client_id', $clientId);
            }

            // Filtro por Vehículo específico
            if ($vehicleId) {
                $query->where('vehicle_id', $vehicleId);
            }

            // Filtro por Placa específica
            if ($plate) {
                $query->whereHas('vehicle', function ($vq) use ($plate) {
                    $vq->where('license_plate', 'LIKE', "%{$plate}%");
                });
            }

            // Filtro por Rango de Fechas
            if ($startDate && $endDate) {
                $query->where(function ($dq) use ($startDate, $endDate) {
                    $dq->whereBetween('service_date', [$startDate, $endDate])
                        ->orWhere(function ($sub) use ($startDate, $endDate) {
                            $sub->whereNull('service_date')
                                ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                        });
                });
            }

            // Filtro por Tipo de Comprobante
            if ($documentType && $documentType !== 'all') {
                $query->where('document_type', $documentType);
            }

            // Filtro por Estado de Pago
            if ($paymentStatus && $paymentStatus !== 'all') {
                $query->where('payment_status', $paymentStatus);
            }

            // Búsqueda textual amplia
            if ($search) {
                $vehicleBrands = config('vehicle_brands', []);
                $matchingBrandIds = [];
                foreach ($vehicleBrands as $id => $name) {
                    if (stripos($name, $search) !== false || stripos($search, (string) $name) !== false) {
                        $matchingBrandIds[] = (string) $id;
                        $matchingBrandIds[] = (int) $id;
                    }
                }

                $query->where(function ($q) use ($search, $matchingBrandIds) {
                    $q->where('document_number', 'LIKE', "%{$search}%")
                        ->orWhere('work_order_number', 'LIKE', "%{$search}%")
                        ->orWhere('observations', 'LIKE', "%{$search}%")
                        ->orWhereHas('client', function ($cq) use ($search) {
                            $cq->where('name', 'LIKE', "%{$search}%")
                                ->orWhere('surname', 'LIKE', "%{$search}%")
                                ->orWhere('full_name', 'LIKE', "%{$search}%")
                                ->orWhere('n_document', 'LIKE', "%{$search}%")
                                ->orWhere('phone', 'LIKE', "%{$search}%");
                        })
                        ->orWhereHas('vehicle', function ($vq) use ($search, $matchingBrandIds) {
                            $vq->where('license_plate', 'LIKE', "%{$search}%")
                                ->orWhere('brand', 'LIKE', "%{$search}%")
                                ->orWhere('model', 'LIKE', "%{$search}%");
                            if (!empty($matchingBrandIds)) {
                                $vq->orWhereIn('brand', array_unique($matchingBrandIds));
                            }
                        })
                        ->orWhereHas('details', function ($dq) use ($search) {
                            $dq->where('description', 'LIKE', "%{$search}%");
                        });
                });
            }

            $calculateSalePayment = function ($sale) {
                $saleTotal = (float) $sale->total;

                if ($sale->payment_status === 'paid') {
                    return [
                        'paid' => $saleTotal,
                        'due' => 0.0,
                    ];
                }

                $paid = 0.0;
                if ($sale->financeRecord) {
                    if ($sale->financeRecord->paymentDistributions && $sale->financeRecord->paymentDistributions->isNotEmpty()) {
                        $paid = (float) $sale->financeRecord->paymentDistributions->sum('amount');
                    } elseif ($sale->financeRecord->amount !== null && (float)$sale->financeRecord->amount > 0) {
                        $paid = (float) $sale->financeRecord->amount;
                    }
                }

                $due = max(0.0, $saleTotal - $paid);
                return [
                    'paid' => $paid,
                    'due' => $due,
                ];
            };

            // Calcular Métricas y KPIs sobre el query filtrado usando chunkById y columnas mínimas
            $statsQuery = (clone $query)
                ->select(['id', 'document_number', 'total', 'payment_status', 'mileage'])
                ->setEagerLoads([])
                ->with([
                    'details:id,sale_id,product_id,description,total',
                    'details.product:id,item_type',
                    'financeRecord:id,invoice_number,amount',
                    'financeRecord.paymentDistributions:id,finance_record_id,amount',
                ]);

            $totalFacturado = 0.0;
            $totalPagado = 0.0;
            $saldoPendiente = 0.0;
            $totalTransacciones = 0;

            // Calcular desglose de Repuestos vs Servicios y último kilometraje
            $totalRepuestos = 0.0;
            $totalServicios = 0.0;
            $repuestosCount = 0;
            $serviciosCount = 0;
            $maxMileage = null;

            $statsQuery->chunkById(500, function ($salesChunk) use (
                $calculateSalePayment,
                &$totalFacturado,
                &$totalPagado,
                &$saldoPendiente,
                &$totalTransacciones,
                &$totalRepuestos,
                &$totalServicios,
                &$repuestosCount,
                &$serviciosCount,
                &$maxMileage
            ) {
                foreach ($salesChunk as $sale) {
                    $totalTransacciones++;
                    $pInfo = $calculateSalePayment($sale);
                    $totalFacturado += (float) $sale->total;
                    $totalPagado += $pInfo['paid'];
                    $saldoPendiente += $pInfo['due'];

                    if ($sale->mileage !== null && ($maxMileage === null || (int) $sale->mileage > (int) $maxMileage)) {
                        $maxMileage = (int) $sale->mileage;
                    }
                    foreach ($sale->details as $detail) {
                        $isService = ($detail->product && $detail->product->item_type == 2) || (!$detail->product && (stripos($detail->description, 'servicio') !== false || stripos($detail->description, 'mano de obra') !== false || stripos($detail->description, 'alineacion') !== false || stripos($detail->description, 'balanceo') !== false));
                        if ($isService) {
                            $totalServicios += (float) $detail->total;
                            $serviciosCount++;
                        } else {
                            $totalRepuestos += (float) $detail->total;
                            $repuestosCount++;
                        }
                    }
                }
            }, 'id');

            $vehicleBrands = config('vehicle_brands', []);
            $resolveBrand = function ($brandVal) use ($vehicleBrands) {
                if ($brandVal !== null && isset($vehicleBrands[$brandVal])) {
                    return $vehicleBrands[$brandVal];
                }
                return $brandVal ?: '';
            };

            // Obtener datos del Cliente seleccionado si existe
            $selectedClient = null;
            if ($clientId) {
                $clientModel = \App\Models\Client\Client::with(['directVehicles'])->find($clientId);
                if ($clientModel) {
                    $selectedClient = [
                        'id' => $clientModel->id,
                        'name' => $clientModel->name,
                        'surname' => $clientModel->surname,
                        'full_name' => $clientModel->full_name ?: trim($clientModel->name . ' ' . $clientModel->surname),
                        'n_document' => $clientModel->n_document,
                        'type_document' => $clientModel->type_document,
                        'phone' => $clientModel->phone,
                        'email' => $clientModel->email,
                        'address' => $clientModel->address,
                        'vehicles' => $clientModel->directVehicles->map(function ($v) use ($resolveBrand) {
                            return [
                                'id' => $v->id,
                                'license_plate' => $v->license_plate,
                                'brand' => $resolveBrand($v->brand),
                                'model' => $v->model,
                                'year' => $v->year,
                                'color' => $v->color,
                            ];
                        }),
                    ];
                }
            }

            // Obtener datos del Vehículo seleccionado si existe
            $selectedVehicle = null;
            if ($vehicleId || $plate) {
                $vQuery = \App\Models\Vehicles\Vehicle::with(['client']);
                if ($vehicleId) {
                    $vQuery->where('id', $vehicleId);
                } elseif ($plate) {
                    $vQuery->where('license_plate', $plate);
                }
                $vehicleModel = $vQuery->first();
                if ($vehicleModel) {
                    $selectedVehicle = [
                        'id' => $vehicleModel->id,
                        'license_plate' => $vehicleModel->license_plate,
                        'brand' => $resolveBrand($vehicleModel->brand),
                        'model' => $vehicleModel->model,
                        'year' => $vehicleModel->year,
                        'color' => $vehicleModel->color,
                        'vehicle_type' => $vehicleModel->vehicle_type,
                        'description' => $vehicleModel->description,
                        'last_mileage' => $maxMileage,
                        'client' => $vehicleModel->client ? [
                            'id' => $vehicleModel->client->id,
                            'full_name' => $vehicleModel->client->full_name ?: trim($vehicleModel->client->name . ' ' . $vehicleModel->client->surname),
                            'n_document' => $vehicleModel->client->n_document,
                            'phone' => $vehicleModel->client->phone,
                        ] : null,
                    ];

                    // Si no había cliente seleccionado, usar el dueño del vehículo
                    if (!$selectedClient && $vehicleModel->client) {
                        $selectedClient = [
                            'id' => $vehicleModel->client->id,
                            'name' => $vehicleModel->client->name,
                            'surname' => $vehicleModel->client->surname,
                            'full_name' => $vehicleModel->client->full_name ?: trim($vehicleModel->client->name . ' ' . $vehicleModel->client->surname),
                            'n_document' => $vehicleModel->client->n_document,
                            'type_document' => $vehicleModel->client->type_document,
                            'phone' => $vehicleModel->client->phone,
                            'email' => $vehicleModel->client->email,
                            'address' => $vehicleModel->client->address,
                        ];
                    }
                }
            }

            // Paginar los resultados ordenados por fecha descendente
            $paginated = $query->orderByRaw('COALESCE(service_date, created_at) DESC')
                ->orderByDesc('id')
                ->paginate($perPage);

            // Formatear transacciones
            $transactions = $paginated->getCollection()->map(function ($sale) use ($resolveBrand, $calculateSalePayment) {
                $dateStr = $sale->service_date ? $sale->service_date->format('Y-m-d') : $sale->created_at->format('Y-m-d');
                $dateFormatted = $sale->service_date ? $sale->service_date->format('d/m/Y') : $sale->created_at->format('d/m/Y');

                $pInfo = $calculateSalePayment($sale);

                return [
                    'id' => $sale->id,
                    'document_type' => $sale->document_type,
                    'document_number' => $sale->document_number ?: ('#' . $sale->id),
                    'work_order_id' => $sale->work_order_id,
                    'work_order_number' => $sale->work_order_number,
                    'date' => $dateStr,
                    'date_formatted' => $dateFormatted,
                    'mileage' => $sale->mileage,
                    'subtotal' => (float) $sale->subtotal,
                    'tax_amount' => (float) $sale->tax_amount,
                    'total' => (float) $sale->total,
                    'paid_amount' => $pInfo['paid'],
                    'due_amount' => $pInfo['due'],
                    'payment_status' => $sale->payment_status,
                    'payment_method' => $sale->payment_method ?: 'Efectivo',
                    'observations' => $sale->observations,
                    'pdf_path' => $sale->pdf_path,
                    'client' => $sale->client ? [
                        'id' => $sale->client->id,
                        'full_name' => $sale->client->full_name ?: trim($sale->client->name . ' ' . $sale->client->surname),
                        'n_document' => $sale->client->n_document,
                        'phone' => $sale->client->phone,
                    ] : null,
                    'vehicle' => $sale->vehicle ? [
                        'id' => $sale->vehicle->id,
                        'license_plate' => $sale->vehicle->license_plate,
                        'brand' => $resolveBrand($sale->vehicle->brand),
                        'model' => $sale->vehicle->model,
                        'year' => $sale->vehicle->year,
                        'color' => $sale->vehicle->color,
                    ] : null,
                    'details' => $sale->details->map(function ($detail) {
                        $isService = ($detail->product && $detail->product->item_type == 2) || (!$detail->product && (stripos($detail->description, 'servicio') !== false || stripos($detail->description, 'mano de obra') !== false || stripos($detail->description, 'alineacion') !== false || stripos($detail->description, 'balanceo') !== false));
                        $quantity = (float) $detail->quantity;
                        $unitPrice = (float) ($detail->price ?? $detail->unit_price ?? ($quantity > 0 ? $detail->total / $quantity : 0));
                        $discount = (float) ($detail->discount ?? 0);
                        $subtotal = (float) ($detail->subtotal ?? (($unitPrice * $quantity) - $discount));
                        $taxAmount = (float) ($detail->tax_value ?? $detail->tax_amount ?? 0);
                        $total = (float) ($detail->total ?? ($subtotal + $taxAmount));

                        return [
                            'id' => $detail->id,
                            'product_id' => $detail->product_id,
                            'sku' => $detail->product ? $detail->product->sku : null,
                            'description' => $detail->description,
                            'tipo' => $isService ? 'servicio' : 'repuesto',
                            'quantity' => $quantity,
                            'unit_price' => $unitPrice,
                            'discount' => $discount,
                            'subtotal' => $subtotal,
                            'tax_amount' => $taxAmount,
                            'total' => $total,
                        ];
                    }),
                ];
            });

            return response()->json([
                'status' => 'success',
                'data' => [
                    'transactions' => $transactions,
                    'pagination' => [
                        'total' => $paginated->total(),
                        'per_page' => $paginated->perPage(),
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                    ],
                    'metrics' => [
                        'total_facturado' => $totalFacturado,
                        'total_pagado' => $totalPagado,
                        'saldo_pendiente' => $saldoPendiente,
                        'total_transacciones' => $totalTransacciones,
                        'total_repuestos' => $totalRepuestos,
                        'total_servicios' => $totalServicios,
                        'repuestos_count' => $repuestosCount,
                        'servicios_count' => $serviciosCount,
                        'ultimo_kilometraje' => $maxMileage,
                        'promedio_visita' => $totalTransacciones > 0 ? round($totalFacturado / $totalTransacciones, 2) : 0.0,
                    ],
                    'client' => $selectedClient,
                    'vehicle' => $selectedVehicle,
                ],
            ], 200);

        } catch (\Throwable $e) {
            \Log::error('Error en indexByClientAndVehicle: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => 'error',
                'message' => 'Error al obtener el kardex por cliente/vehículo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generar Reporte Completo de Kardex Cliente & Vehículo en PDF
     */
    public function generateClientVehicleReportPDF(Request $request)
    {
        try {
            $clientId = $request->get('client_id');
            $vehicleId = $request->get('vehicle_id');
            $plate = $request->get('plate');
            $search = $request->get('search');
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');
            $documentType = $request->get('document_type', 'all');
            $paymentStatus = $request->get('payment_status', 'all');

            $query = \App\Models\Sales\Sale::with([
                'client',
                'vehicle',
                'details.product',
                'financeRecord.paymentDistributions',
            ]);

            if ($clientId) {
                $query->where('client_id', $clientId);
            }

            if ($vehicleId) {
                $query->where('vehicle_id', $vehicleId);
            }

            if ($plate) {
                $query->whereHas('vehicle', function ($vq) use ($plate) {
                    $vq->where('license_plate', 'LIKE', "%{$plate}%");
                });
            }

            if ($startDate && $endDate) {
                $query->where(function ($dq) use ($startDate, $endDate) {
                    $dq->whereBetween('service_date', [$startDate, $endDate])
                        ->orWhere(function ($sub) use ($startDate, $endDate) {
                            $sub->whereNull('service_date')
                                ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                        });
                });
                $dateRangeText = date('d/m/Y', strtotime($startDate)) . ' al ' . date('d/m/Y', strtotime($endDate));
            } else {
                $dateRangeText = 'Todo el historial';
            }

            if ($documentType && $documentType !== 'all') {
                $query->where('document_type', $documentType);
            }

            if ($paymentStatus && $paymentStatus !== 'all') {
                $query->where('payment_status', $paymentStatus);
            }

            if ($search) {
                $vehicleBrands = config('vehicle_brands', []);
                $matchingBrandIds = [];
                foreach ($vehicleBrands as $id => $name) {
                    if (stripos($name, $search) !== false || stripos($search, (string) $name) !== false) {
                        $matchingBrandIds[] = (string) $id;
                        $matchingBrandIds[] = (int) $id;
                    }
                }

                $query->where(function ($q) use ($search, $matchingBrandIds) {
                    $q->where('document_number', 'LIKE', "%{$search}%")
                        ->orWhere('work_order_number', 'LIKE', "%{$search}%")
                        ->orWhere('observations', 'LIKE', "%{$search}%")
                        ->orWhereHas('client', function ($cq) use ($search) {
                            $cq->where('name', 'LIKE', "%{$search}%")
                                ->orWhere('surname', 'LIKE', "%{$search}%")
                                ->orWhere('full_name', 'LIKE', "%{$search}%")
                                ->orWhere('n_document', 'LIKE', "%{$search}%")
                                ->orWhere('phone', 'LIKE', "%{$search}%");
                        })
                        ->orWhereHas('vehicle', function ($vq) use ($search, $matchingBrandIds) {
                            $vq->where('license_plate', 'LIKE', "%{$search}%")
                                ->orWhere('brand', 'LIKE', "%{$search}%")
                                ->orWhere('model', 'LIKE', "%{$search}%");
                            if (!empty($matchingBrandIds)) {
                                $vq->orWhereIn('brand', array_unique($matchingBrandIds));
                            }
                        })
                        ->orWhereHas('details', function ($dq) use ($search) {
                            $dq->where('description', 'LIKE', "%{$search}%");
                        });
                });
            }

            $allSales = $query->orderByRaw('COALESCE(service_date, created_at) DESC')
                ->orderByDesc('id')
                ->get();

            $calculateSalePayment = function ($sale) {
                $saleTotal = (float) $sale->total;

                if ($sale->payment_status === 'paid') {
                    return [
                        'paid' => $saleTotal,
                        'due' => 0.0,
                    ];
                }

                $paid = 0.0;
                if ($sale->financeRecord) {
                    if ($sale->financeRecord->paymentDistributions && $sale->financeRecord->paymentDistributions->isNotEmpty()) {
                        $paid = (float) $sale->financeRecord->paymentDistributions->sum('amount');
                    } elseif ($sale->financeRecord->amount !== null && (float)$sale->financeRecord->amount > 0) {
                        $paid = (float) $sale->financeRecord->amount;
                    }
                }

                $due = max(0.0, $saleTotal - $paid);
                return [
                    'paid' => $paid,
                    'due' => $due,
                ];
            };

            $totalFacturado = 0.0;
            $totalPagado = 0.0;
            $saldoPendiente = 0.0;
            $totalTransacciones = $allSales->count();

            $totalRepuestos = 0.0;
            $totalServicios = 0.0;
            $maxMileage = null;

            $vehicleBrands = config('vehicle_brands', []);
            $resolveBrand = function ($brandVal) use ($vehicleBrands) {
                if ($brandVal !== null && isset($vehicleBrands[$brandVal])) {
                    return $vehicleBrands[$brandVal];
                }
                return $brandVal ?: '';
            };

            foreach ($allSales as $sale) {
                $pInfo = $calculateSalePayment($sale);
                $totalFacturado += (float) $sale->total;
                $totalPagado += $pInfo['paid'];
                $saldoPendiente += $pInfo['due'];

                if ($sale->mileage !== null && ($maxMileage === null || (int)$sale->mileage > (int)$maxMileage)) {
                    $maxMileage = (int) $sale->mileage;
                }
                foreach ($sale->details as $detail) {
                    $isService = ($detail->product && $detail->product->item_type == 2) || (!$detail->product && (stripos($detail->description, 'servicio') !== false || stripos($detail->description, 'mano de obra') !== false || stripos($detail->description, 'alineacion') !== false || stripos($detail->description, 'balanceo') !== false));
                    if ($isService) {
                        $totalServicios += (float) $detail->total;
                    } else {
                        $totalRepuestos += (float) $detail->total;
                    }
                }
            }

            $selectedClient = null;
            if ($clientId) {
                $clientModel = \App\Models\Client\Client::find($clientId);
                if ($clientModel) {
                    $selectedClient = [
                        'full_name' => $clientModel->full_name ?: trim($clientModel->name . ' ' . $clientModel->surname),
                        'n_document' => $clientModel->n_document,
                        'phone' => $clientModel->phone,
                    ];
                }
            }

            $selectedVehicle = null;
            if ($vehicleId || $plate) {
                $vQuery = \App\Models\Vehicles\Vehicle::query();
                if ($vehicleId) $vQuery->where('id', $vehicleId);
                elseif ($plate) $vQuery->where('license_plate', $plate);
                $vehicleModel = $vQuery->first();
                if ($vehicleModel) {
                    $selectedVehicle = [
                        'license_plate' => $vehicleModel->license_plate,
                        'brand' => $resolveBrand($vehicleModel->brand),
                        'model' => $vehicleModel->model,
                        'year' => $vehicleModel->year,
                        'color' => $vehicleModel->color,
                        'last_mileage' => $maxMileage,
                    ];
                }
            }

            $transactions = $allSales->map(function ($sale) use ($resolveBrand, $calculateSalePayment) {
                $dateFormatted = $sale->service_date ? $sale->service_date->format('d/m/Y') : $sale->created_at->format('d/m/Y');
                $pInfo = $calculateSalePayment($sale);
                return [
                    'id' => $sale->id,
                    'document_type' => $sale->document_type,
                    'document_number' => $sale->document_number ?: ('#' . $sale->id),
                    'work_order_number' => $sale->work_order_number,
                    'date_formatted' => $dateFormatted,
                    'mileage' => $sale->mileage,
                    'total' => (float) $sale->total,
                    'paid_amount' => $pInfo['paid'],
                    'due_amount' => $pInfo['due'],
                    'payment_status' => $sale->payment_status,
                    'client' => $sale->client ? [
                        'full_name' => $sale->client->full_name ?: trim($sale->client->name . ' ' . $sale->client->surname),
                        'n_document' => $sale->client->n_document,
                    ] : null,
                    'vehicle' => $sale->vehicle ? [
                        'license_plate' => $sale->vehicle->license_plate,
                        'brand' => $resolveBrand($sale->vehicle->brand),
                        'model' => $sale->vehicle->model,
                    ] : null,
                    'details' => $sale->details->map(function ($detail) {
                        $isService = ($detail->product && $detail->product->item_type == 2) || (!$detail->product && (stripos($detail->description, 'servicio') !== false || stripos($detail->description, 'mano de obra') !== false || stripos($detail->description, 'alineacion') !== false || stripos($detail->description, 'balanceo') !== false));
                        $quantity = (float) $detail->quantity;
                        $unitPrice = (float) ($detail->price ?? $detail->unit_price ?? ($quantity > 0 ? $detail->total / $quantity : 0));
                        $subtotal = (float) ($detail->subtotal ?? ($unitPrice * $quantity));
                        return [
                            'description' => $detail->description,
                            'tipo' => $isService ? 'servicio' : 'repuesto',
                            'quantity' => $quantity,
                            'unit_price' => $unitPrice,
                            'total' => (float) $detail->total,
                        ];
                    }),
                ];
            });

            $metrics = [
                'total_facturado' => $totalFacturado,
                'total_pagado' => $totalPagado,
                'saldo_pendiente' => $saldoPendiente,
                'total_transacciones' => $totalTransacciones,
                'total_repuestos' => $totalRepuestos,
                'total_servicios' => $totalServicios,
            ];

            $sucursal = \App\Models\Config\Sucursale::find(auth()->user()->sucursale_id ?? 1) ?? \App\Models\Config\Sucursale::first();
            $logoBase64 = '';
            $logoPath = null;
            if ($sucursal && $sucursal->logo) {
                $tempPath = public_path($sucursal->logo);
                if (file_exists($tempPath)) {
                    $logoPath = $tempPath;
                } else {
                    $cleanLogo = str_replace('storage/', '', $sucursal->logo);
                    $tempPath = storage_path('app/public/' . $cleanLogo);
                    if (file_exists($tempPath)) {
                        $logoPath = $tempPath;
                    }
                }
            }

            if (!$logoPath || !file_exists($logoPath)) {
                $candidates = [
                    public_path('assets/img/brand/logo.png'),
                    public_path('assets/img/brand/logo.jpeg'),
                    public_path('assets/img/brand/logo_e.png'),
                ];
                foreach ($candidates as $candidate) {
                    if (file_exists($candidate)) {
                        $logoPath = $candidate;
                        break;
                    }
                }
            }

            if ($logoPath && file_exists($logoPath)) {
                $logoData = file_get_contents($logoPath);
                $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
                $logoMime = ($ext === 'png') ? 'image/png' : (($ext === 'svg') ? 'image/svg+xml' : 'image/jpeg');
                $logoBase64 = 'data:' . $logoMime . ';base64,' . base64_encode($logoData);
            }

            $pdf = Pdf::loadView('kardex.pdf_kardex_client_vehicle', compact(
                'transactions',
                'metrics',
                'selectedClient',
                'selectedVehicle',
                'dateRangeText',
                'sucursal',
                'logoBase64'
            ))->setPaper('a4', 'landscape');

            return $pdf->stream('Kardex_Cliente_Vehiculo_' . date('Ymd_His') . '.pdf');
        } catch (\Throwable $e) {
            \Log::error('Error al generar PDF de Kardex: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json(['status' => 'error', 'message' => 'Error al generar el PDF de Kardex: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Selector de Clientes con autocompletado y conteo de vehículos/compras
     */
    public function clientsSelector(Request $request)
    {
        try {
            $search = $request->get('search', '');

            $clients = \App\Models\Client\Client::select(['id', 'full_name', 'name', 'surname', 'n_document', 'phone', 'email'])
                ->withCount(['directVehicles', 'sales'])
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('name', 'LIKE', "%{$search}%")
                            ->orWhere('surname', 'LIKE', "%{$search}%")
                            ->orWhere('full_name', 'LIKE', "%{$search}%")
                            ->orWhere('n_document', 'LIKE', "%{$search}%")
                            ->orWhere('phone', 'LIKE', "%{$search}%")
                            ->orWhere('email', 'LIKE', "%{$search}%");
                    });
                })
                ->orderBy('name')
                ->limit(40)
                ->get()
                ->map(function ($client) {
                    return [
                        'id' => $client->id,
                        'full_name' => $client->full_name ?: trim($client->name . ' ' . $client->surname),
                        'name' => $client->name,
                        'surname' => $client->surname,
                        'n_document' => $client->n_document,
                        'phone' => $client->phone,
                        'email' => $client->email,
                        'vehicles_count' => $client->direct_vehicles_count ?? 0,
                    ];
                });

            return response()->json([
                'status' => 'success',
                'clients' => $clients,
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('Error en clientsSelector: ' . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Selector de Vehículos / Placas con autocompletado y dueño
     */
    public function vehiclesSelector(Request $request)
    {
        try {
            $search = $request->get('search', '');
            $vehicleBrands = config('vehicle_brands', []);

            $vehicles = \App\Models\Vehicles\Vehicle::select(['id', 'client_id', 'license_plate', 'brand', 'model', 'year', 'color'])
                ->with(['client:id,full_name,name,surname,n_document,phone'])
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('license_plate', 'LIKE', "%{$search}%")
                            ->orWhere('brand', 'LIKE', "%{$search}%")
                            ->orWhere('model', 'LIKE', "%{$search}%")
                            ->orWhere('color', 'LIKE', "%{$search}%")
                            ->orWhereHas('client', function ($cq) use ($search) {
                                $cq->where('name', 'LIKE', "%{$search}%")
                                    ->orWhere('surname', 'LIKE', "%{$search}%")
                                    ->orWhere('full_name', 'LIKE', "%{$search}%")
                                    ->orWhere('n_document', 'LIKE', "%{$search}%");
                            });
                    });
                })
                ->orderBy('license_plate')
                ->limit(40)
                ->get()
                ->map(function ($v) use ($vehicleBrands) {
                    $brandName = (isset($vehicleBrands[$v->brand])) ? $vehicleBrands[$v->brand] : $v->brand;
                    return [
                        'id' => $v->id,
                        'license_plate' => $v->license_plate,
                        'brand' => $brandName,
                        'model' => $v->model,
                        'year' => $v->year,
                        'color' => $v->color,
                        'client' => $v->client ? [
                            'id' => $v->client->id,
                            'full_name' => $v->client->full_name ?: trim($v->client->name . ' ' . $v->client->surname),
                            'n_document' => $v->client->n_document,
                            'phone' => $v->client->phone,
                        ] : null,
                    ];
                });

            return response()->json([
                'status' => 'success',
                'vehicles' => $vehicles,
            ], 200);
        } catch (\Throwable $e) {
            \Log::error('Error en vehiclesSelector: ' . $e->getMessage());
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Exportar Reporte General de Kardex en PDF
     */
    public function generateGeneralKardexPDF(Request $request)
    {
        try {
            $search = $request->get('search', '');
            $movimientoTipo = $request->get('movimiento_tipo');
            $startDate = $request->get('start_date');
            $endDate = $request->get('end_date');

            if (!$startDate || !$endDate) {
                $startDate = now()->startOfMonth()->format('Y-m-d');
                $endDate = now()->endOfMonth()->format('Y-m-d');
            }

            $dateRangeText = date('d/m/Y', strtotime($startDate)) . ' al ' . date('d/m/Y', strtotime($endDate));

            $query = FinancialMovement::with(['movable', 'account'])
                ->whereBetween('entry_date', [$startDate, $endDate])
                ->orderBy('entry_date', 'asc')
                ->orderBy('created_at', 'asc');

            if ($movimientoTipo && in_array($movimientoTipo, ['income', 'expense', 'transfer'])) {
                $query->where('type', $movimientoTipo);
            }

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('description', 'LIKE', '%' . $search . '%')
                        ->orWhere(function ($subQuery) use ($search) {
                            $subQuery->whereHasMorph('movable', ['App\Models\Sales\Sale', 'App\Models\Sale\Sale'], function ($saleQuery) use ($search) {
                                $saleQuery->where('document_number', 'LIKE', '%' . $search . '%')
                                    ->orWhere('work_order_number', 'LIKE', '%' . $search . '%')
                                    ->orWhereHas('details', function ($detailQuery) use ($search) {
                                        $detailQuery->where('description', 'LIKE', '%' . $search . '%')
                                            ->orWhereHas('product', function ($prodQuery) use ($search) {
                                                $prodQuery->where('sku', 'LIKE', '%' . $search . '%')
                                                    ->orWhere('code_aux', 'LIKE', '%' . $search . '%')
                                                    ->orWhere('description', 'LIKE', '%' . $search . '%');
                                            });
                                    });
                            });
                        })
                        ->orWhere(function ($subQuery) use ($search) {
                            $subQuery->whereHasMorph('movable', ['App\Models\Finance\PaymentDistribution', 'App\Models\PaymentDistribution'], function ($distQuery) use ($search) {
                                $distQuery->where('voucher_number', 'LIKE', '%' . $search . '%')
                                    ->orWhereHas('financeRecord', function ($recordQuery) use ($search) {
                                        $recordQuery->where('invoice_number', 'LIKE', '%' . $search . '%')
                                            ->orWhereIn('invoice_number', function ($invoiceQuery) use ($search) {
                                                $invoiceQuery->select('invoice_number')
                                                    ->from('invoices')
                                                    ->whereIn('id', function ($itemSubQuery) use ($search) {
                                                        $itemSubQuery->select('invoice_id')
                                                            ->from('invoice_items')
                                                            ->where('description', 'LIKE', '%' . $search . '%')
                                                            ->orWhere('code', 'LIKE', '%' . $search . '%');
                                                    });
                                            });
                                    });
                            });
                        });
                });
            }

            $movimientos = $query->get();

            $movimientos->loadMorph('movable', [
                'App\Models\Sales\Sale' => ['details.product'],
                'App\Models\Sale\Sale' => ['details.product'],
                'App\Models\Finance\PaymentDistribution' => ['financeRecord']
            ]);

            $invoiceNumbers = [];
            foreach ($movimientos as $m) {
                if ($m->movable_type === 'App\Models\Finance\PaymentDistribution') {
                    $dist = $m->movable;
                    if ($dist && $dist->financeRecord) {
                        $invoiceNumbers[] = $dist->financeRecord->invoice_number;
                    }
                }
            }
            $invoiceNumbers = array_unique(array_filter($invoiceNumbers));

            $earliestMovementsMap = [];
            if (!empty($invoiceNumbers)) {
                $allMovementsForInvoices = FinancialMovement::select(['id', 'movable_type', 'movable_id', 'entry_date'])
                    ->with(['movable'])
                    ->whereHasMorph(
                        'movable',
                        ['App\Models\Finance\PaymentDistribution', 'App\Models\PaymentDistribution'],
                        function ($q) use ($invoiceNumbers) {
                            $q->whereHas('financeRecord', function ($subQ) use ($invoiceNumbers) {
                                $subQ->whereIn('invoice_number', $invoiceNumbers);
                            });
                        }
                    )->get();

                $allMovementsForInvoices->loadMorph('movable', [
                    'App\Models\Finance\PaymentDistribution' => ['financeRecord:id,invoice_number'],
                    'App\Models\PaymentDistribution' => ['financeRecord:id,invoice_number'],
                ]);

                $groupedMovements = [];
                foreach ($allMovementsForInvoices as $m) {
                    $dist = $m->movable;
                    if ($dist && $dist->financeRecord) {
                        $invNum = $dist->financeRecord->invoice_number;
                        $groupedMovements[$invNum][] = $m;
                    }
                }

                foreach ($groupedMovements as $invNum => $movs) {
                    usort($movs, function ($a, $b) {
                        $dateA = $a->entry_date->format('Y-m-d');
                        $dateB = $b->entry_date->format('Y-m-d');
                        if ($dateA === $dateB) {
                            return $a->id <=> $b->id;
                        }
                        return strcmp($dateA, $dateB);
                    });
                    $earliestMovementsMap[$invNum] = $movs[0]->id;
                }
            }

            $movimientosFormateados = [];
            foreach ($movimientos as $movimiento) {
                $conceptoTipo = $this->getConceptoTipo($movimiento->movable_type);

                if ($movimiento->movable_type === 'App\Models\Sales\Sale' || $movimiento->movable_type === 'App\Models\Sale\Sale') {
                    $sale = $movimiento->movable;
                    if ($sale && $sale->relationLoaded('details') && $sale->details->isNotEmpty()) {
                        foreach ($sale->details as $detail) {
                            if ($search) {
                                $matchesSearch = stripos($detail->description, $search) !== false ||
                                    ($detail->product && (
                                        stripos($detail->product->sku, $search) !== false ||
                                        stripos($detail->product->code_aux, $search) !== false ||
                                        stripos($detail->product->description, $search) !== false
                                    ));
                                $matchesGeneral = stripos($movimiento->description, $search) !== false;
                                if (!$matchesSearch && !$matchesGeneral) {
                                    continue;
                                }
                            }

                            $codigo = null;
                            if ($detail->product) {
                                $codigo = $detail->product->sku ?: $detail->product->code_aux;
                            }
                            $concepto = $codigo ?: 'VENTA';

                            $movimientosFormateados[] = [
                                'fecha' => $movimiento->entry_date->format('d/m/Y'),
                                'movimiento_tipo' => 'entrada',
                                'concepto' => $concepto,
                                'descripcion' => $detail->description,
                                'cantidad' => (float) $detail->quantity,
                                'precio_unitario' => (float) $detail->price,
                                'monto_financiero' => (float) $detail->total,
                                'account_name' => $movimiento->account ? $movimiento->account->name : 'N/A',
                            ];
                        }
                        continue;
                    }
                }

                if ($movimiento->movable_type === 'App\Models\Finance\PaymentDistribution') {
                    $distribution = $movimiento->movable;
                    if ($distribution && $distribution->financeRecord) {
                        $invoiceNumber = $distribution->financeRecord->invoice_number;
                        $isEarliest = isset($earliestMovementsMap[$invoiceNumber]) && $earliestMovementsMap[$invoiceNumber] == $movimiento->id;

                        if ($isEarliest) {
                            $invoice = \App\Models\Invoice\Invoice::with('invoice_items')
                                ->where('invoice_number', $invoiceNumber)
                                ->first();

                            if ($invoice && $invoice->invoice_items->isNotEmpty()) {
                                $paymentAmount = (float) $movimiento->amount;
                                $invoiceTotal = (float) $invoice->total;
                                $scaleFactor = $invoiceTotal > 0 ? ($paymentAmount / $invoiceTotal) : 1.0;

                                foreach ($invoice->invoice_items as $item) {
                                    if ($search) {
                                        $matchesSearch = stripos($item->description, $search) !== false ||
                                            stripos($item->code, $search) !== false;
                                        $matchesGeneral = stripos($movimiento->description, $search) !== false;
                                        if (!$matchesSearch && !$matchesGeneral) {
                                            continue;
                                        }
                                    }

                                    $codigo = $item->code;
                                    $concepto = $codigo ?: 'COMPRA';
                                    $scaledAmount = (float) ($item->total * $scaleFactor);

                                    $movimientosFormateados[] = [
                                        'fecha' => $movimiento->entry_date->format('d/m/Y'),
                                        'movimiento_tipo' => 'salida',
                                        'concepto' => $concepto,
                                        'descripcion' => $item->description,
                                        'cantidad' => (float) $item->quantity,
                                        'precio_unitario' => (float) $item->unit_price,
                                        'monto_financiero' => $scaledAmount,
                                        'account_name' => $movimiento->account ? $movimiento->account->name : 'N/A',
                                    ];
                                }
                                continue;
                            }
                        } else {
                            if ($search) {
                                $matchesSearch = stripos($movimiento->description, $search) !== false ||
                                    stripos($invoiceNumber, $search) !== false;
                                if (!$matchesSearch) {
                                    continue;
                                }
                            }

                            $movimientosFormateados[] = [
                                'fecha' => $movimiento->entry_date->format('d/m/Y'),
                                'movimiento_tipo' => 'salida',
                                'concepto' => 'PAGO COMPRA',
                                'descripcion' => $movimiento->description ?: ('Pago de factura de compra #' . $invoiceNumber),
                                'cantidad' => null,
                                'precio_unitario' => null,
                                'monto_financiero' => (float) $movimiento->amount,
                                'account_name' => $movimiento->account ? $movimiento->account->name : 'N/A',
                            ];
                            continue;
                        }
                    }
                }

                $concepto = $this->getConceptoDisplay($movimiento->movable_type, $movimiento->description);

                if ($movimiento->type === 'transfer' || $movimiento->movable_type === 'App\Models\Finance\InternalTransfer') {
                    $toAccountId = $movimiento->metadata['to_account'] ?? null;
                    $toAccountName = null;
                    if ($toAccountId) {
                        $toAccount = \App\Models\Finance\Account::find($toAccountId);
                        $toAccountName = $toAccount ? $toAccount->name : 'Cuenta Destino';
                    }

                    $movimientosFormateados[] = [
                        'fecha' => $movimiento->entry_date->format('d/m/Y'),
                        'movimiento_tipo' => 'salida',
                        'concepto' => 'TRANSFERENCIA (SALIDA)',
                        'descripcion' => $movimiento->description . ' (Hacia: ' . $toAccountName . ')',
                        'cantidad' => null,
                        'precio_unitario' => null,
                        'monto_financiero' => (float) $movimiento->amount,
                        'account_name' => $movimiento->account ? $movimiento->account->name : 'N/A',
                    ];

                    $movimientosFormateados[] = [
                        'fecha' => $movimiento->entry_date->format('d/m/Y'),
                        'movimiento_tipo' => 'entrada',
                        'concepto' => 'TRANSFERENCIA (INGRESO)',
                        'descripcion' => $movimiento->description . ' (Desde: ' . ($movimiento->account ? $movimiento->account->name : 'Desconocido') . ')',
                        'cantidad' => null,
                        'precio_unitario' => null,
                        'monto_financiero' => (float) $movimiento->amount,
                        'account_name' => $toAccountName ?: 'N/A',
                    ];
                    continue;
                }

                $movimientosFormateados[] = [
                    'fecha' => $movimiento->entry_date->format('d/m/Y'),
                    'movimiento_tipo' => $movimiento->type === 'income' ? 'entrada' : 'salida',
                    'concepto' => $concepto,
                    'descripcion' => $movimiento->description,
                    'cantidad' => null,
                    'precio_unitario' => null,
                    'monto_financiero' => (float) $movimiento->amount,
                    'account_name' => $movimiento->account ? $movimiento->account->name : 'N/A',
                ];
            }

            // Calcular saldos acumulados
            $saldoAcum = 0.0;
            $totalIngresos = 0.0;
            $totalEgresos = 0.0;

            foreach ($movimientosFormateados as &$item) {
                $monto = (float) ($item['monto_financiero'] ?? 0);
                if ($item['movimiento_tipo'] === 'entrada') {
                    $totalIngresos += $monto;
                    $saldoAcum += $monto;
                } else {
                    $totalEgresos += $monto;
                    $saldoAcum -= $monto;
                }
                $item['saldo_acumulado'] = $saldoAcum;
            }
            unset($item);

            $metrics = [
                'total_ingresos' => $totalIngresos,
                'total_egresos' => $totalEgresos,
                'saldo_neto' => $totalIngresos - $totalEgresos,
                'total_movimientos' => count($movimientosFormateados),
            ];

            $sucursal = \App\Models\Config\Sucursale::find(auth()->user()->sucursale_id ?? 1) ?? \App\Models\Config\Sucursale::first();
            $logoBase64 = '';
            $logoPath = null;
            if ($sucursal && $sucursal->logo) {
                $tempPath = public_path($sucursal->logo);
                if (file_exists($tempPath)) {
                    $logoPath = $tempPath;
                } else {
                    $cleanLogo = str_replace('storage/', '', $sucursal->logo);
                    $tempPath = storage_path('app/public/' . $cleanLogo);
                    if (file_exists($tempPath)) {
                        $logoPath = $tempPath;
                    }
                }
            }

            if (!$logoPath || !file_exists($logoPath)) {
                $candidates = [
                    public_path('assets/img/brand/logo.png'),
                    public_path('assets/img/brand/logo.jpeg'),
                    public_path('assets/img/brand/logo_e.png'),
                ];
                foreach ($candidates as $candidate) {
                    if (file_exists($candidate)) {
                        $logoPath = $candidate;
                        break;
                    }
                }
            }

            if ($logoPath && file_exists($logoPath)) {
                $logoData = file_get_contents($logoPath);
                $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
                $logoMime = ($ext === 'png') ? 'image/png' : (($ext === 'svg') ? 'image/svg+xml' : 'image/jpeg');
                $logoBase64 = 'data:' . $logoMime . ';base64,' . base64_encode($logoData);
            }

            $pdf = Pdf::loadView('kardex.pdf_kardex_general', compact(
                'movimientosFormateados',
                'metrics',
                'dateRangeText',
                'sucursal',
                'logoBase64'
            ))->setPaper('a4', 'landscape');

            return $pdf->stream('Kardex_General_' . date('Ymd_His') . '.pdf');
        } catch (\Throwable $e) {
            \Log::error('Error al generar PDF de Kardex General: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json(['status' => 'error', 'message' => 'Error al generar el PDF de Kardex General: ' . $e->getMessage()], 500);
        }
    }
}
