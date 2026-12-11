<?php

namespace App\Http\Controllers\Api\Finance;

use App\Http\Controllers\Controller;
use App\Models\Finance\FinancialMovement;
use App\Models\Finance\Account;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\Config\Sucursale;

use App\Models\WorkOrder\WorkOrder;
use App\Services\Finance\MovementConsolidationService;

class FinanzasController extends Controller
{
    //
    public function getDashboardData(Request $request)
    {
        // 0. Obtener lista completa de meses disponibles en la base de datos (solo en carga inicial completa)
        $availableMonths = [];
        if (!$request->boolean('only_movements')) {
            try {
                $availableMonths = FinancialMovement::selectRaw("DISTINCT SUBSTRING(COALESCE(entry_date, created_at), 1, 7) as ym")
                    ->whereNotNull('entry_date')
                    ->orWhereNotNull('created_at')
                    ->orderBy('ym', 'desc')
                    ->pluck('ym')
                    ->filter(function ($val) {
                        return !empty($val) && preg_match('/^\d{4}-\d{2}$/', $val);
                    })
                    ->values()
                    ->toArray();
            } catch (\Exception $e) {
                Log::warning("Error obteniendo available_months en dashboard: " . $e->getMessage());
            }
        }

        // 1. Query base de movimientos con relaciones completas
        $query = FinancialMovement::with([
            'account',
            'attachments',
            'movable' => function ($morphTo) {
                $morphTo->morphWith([
                    \App\Models\Sales\Sale::class => ['client', 'vehicle', 'workOrder', 'attachments', 'details.product'],
                    \App\Models\Finance\PaymentDistribution::class => ['financeRecord.attachments', 'account'],
                    \App\Models\Finance\FinanceRecord::class => ['user', 'attachments'],
                    \App\Models\Finance\InternalTransfer::class => ['attachments', 'sourceAccount', 'destinationAccount'],
                    \App\Models\Partner\AporteCapital::class => ['attachments', 'partner'],
                    \App\Models\WorkOrder\WorkOrder::class => ['attachments', 'client', 'vehicle', 'items.product'],
                    \App\Models\Employee\EmployeePayment::class => ['attachments'],
                    \App\Models\Employee\EmployeeAdvance::class => ['attachments'],
                ]);
            }
        ])
            ->where(function ($q) {
                $q->where('type', '!=', 'transfer')
                  ->orWhere(function ($tq) {
                      $tq->where('type', 'transfer')
                         ->where(function ($subQ) {
                             $subQ->whereNull('metadata->direction')
                                  ->orWhere('metadata->direction', '!=', 'in');
                         })
                         ->where(function ($subQ) {
                             $subQ->whereNull('metadata->type')
                                  ->orWhere('metadata->type', '!=', 'internal_transfer_in');
                         });
                  });
            })
            ->orderBy('entry_date', 'desc')
            ->orderBy('created_at', 'desc');

        // Filtrar por búsqueda universal si se especifica
        $hasSearch = $request->filled('search') && trim((string) $request->search) !== '';
        $queryBeforeType = clone $query;

        if ($hasSearch) {
            $this->applyUniversalMovementSearch($query, (string) $request->search);
            $this->applyUniversalMovementSearch($queryBeforeType, (string) $request->search);
        }

        // Filtrar por tipo si se especifica y no es 'all'
        $isFilteringByType = $request->filled('type') && $request->type !== 'all';
        if ($isFilteringByType) {
            $query->where('type', $request->type);
        }

        // Guardar copia antes del filtro por mes para detectar coincidencias en otros meses
        $queryBeforeMonth = clone $query;

        // Filtro por mes (ej. '2026-05', '2026-10')
        $month = $request->input('month');
        $isFilteringByMonth = !empty($month) && $month !== 'all';

        if ($isFilteringByMonth) {
            $year = substr($month, 0, 4);
            $m = substr($month, 5, 2);
            $query->where(function ($q) use ($year, $m) {
                $q->where(function ($sub) use ($year, $m) {
                    $sub->whereYear('entry_date', $year)
                        ->whereMonth('entry_date', $m);
                })->orWhere(function ($sub) use ($year, $m) {
                    $sub->whereNull('entry_date')
                        ->whereYear('created_at', $year)
                        ->whereMonth('created_at', $m);
                });
            });
        }

        $perPage = max(1, min((int) $request->input('per_page', 25), 100));
        $currentPage = max(1, (int) $request->input('page', 1));

        // Consolidar pagos mixtos de ventas (1 fila por factura) antes de paginar para que nunca se partan tramos entre páginas
        $consolidationService = app(MovementConsolidationService::class);
        $lightRows = (clone $query)->select(['id', 'movable_type', 'movable_id', 'type'])->get();

        $groupedIds = [];
        $groupOrder = [];
        foreach ($lightRows as $row) {
            $gKey = $consolidationService->isConsolidatableSaleIncome($row)
                ? 'sale_income_' . (int) $row->movable_id
                : 'single_' . (int) $row->id;
            if (!isset($groupedIds[$gKey])) {
                $groupedIds[$gKey] = [];
                $groupOrder[] = $gKey;
            }
            $groupedIds[$gKey][] = (int) $row->id;
        }

        $total = count($groupOrder);
        $matchesOtherMonths = 0;
        $matchesOtherTypes = 0;

        if ($hasSearch && $total === 0) {
            if ($isFilteringByMonth) {
                $matchesOtherMonths = (clone $queryBeforeMonth)->count();
            }
            if ($isFilteringByType) {
                $matchesOtherTypes = (clone $queryBeforeType)->count();
            }
        }

        $lastPage = max(1, (int) ceil($total / $perPage));
        $pageKeys = array_slice($groupOrder, ($currentPage - 1) * $perPage, $perPage);

        $pageMovementIds = [];
        foreach ($pageKeys as $k) {
            foreach ($groupedIds[$k] as $mid) {
                $pageMovementIds[] = $mid;
            }
        }

        $movements = collect();
        if (!empty($pageMovementIds)) {
            $rawPageMovements = (clone $query)
                ->whereIn('id', $pageMovementIds)
                ->get();

            $allAccounts = Account::all()->keyBy('id');
            $movements = $consolidationService->consolidateCollection($rawPageMovements, $allAccounts)->values();
        }

        $hasMore = $currentPage < $lastPage;

        $pagination = [
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'has_more' => $hasMore,
            'is_paginated' => true,
            'matches_other_months' => $matchesOtherMonths,
            'matches_other_types' => $matchesOtherTypes,
        ];

        // Si solo se solicitan los movimientos (para paginación o filtros dinámicos)
        if ($request->boolean('only_movements')) {
            return response()->json([
                'movements' => $movements,
                'pagination' => $pagination,
            ]);
        }

        // 2. Calcular resumen del mes actual (zona horaria Ecuador)
        $nowEc = \Carbon\Carbon::now('America/Guayaquil');
        $startOfMonth = $nowEc->copy()->startOfMonth()->toDateString();
        $endOfMonth = $nowEc->copy()->endOfMonth()->toDateString();

        $monthlyIncome = (float) FinancialMovement::where('type', 'income')
            ->whereBetween('entry_date', [$startOfMonth, $endOfMonth])
            ->sum('amount');

        $monthlyExpense = (float) FinancialMovement::where('type', 'expense')
            ->whereBetween('entry_date', [$startOfMonth, $endOfMonth])
            ->sum('amount');

        // Balance neto actual consolidado desde los saldos reales de tesorería (cuentas activas)
        $currentBalance = (float) Account::where('is_active', true)->sum('saldo_actual');

        $summary = [
            'monthlyIncome' => round($monthlyIncome, 2),
            'monthlyExpense' => round($monthlyExpense, 2),
            'currentBalance' => round($currentBalance, 2),
            'incomeCount' => FinancialMovement::where('type', 'income')->whereBetween('entry_date', [$startOfMonth, $endOfMonth])->count(),
            'expenseCount' => FinancialMovement::where('type', 'expense')->whereBetween('entry_date', [$startOfMonth, $endOfMonth])->count(),
        ];

        // 3. Resumen y métricas de Órdenes de Trabajo (Work Orders)
        $workOrdersStats = [
            'in_progress' => WorkOrder::whereIn('status', ['received', 'in_progress', 'diagnosis'])->count(),
            'ready_to_invoice' => WorkOrder::whereIn('status', ['ready', 'delivered'])
                ->whereDoesntHave('sale', function ($q) {
                    $q->where('status', '!=', 'canceled');
                })->count(),
            'total_month' => WorkOrder::whereBetween('created_at', [$startOfMonth, $endOfMonth])->count(),
        ];

        // 4. Lista de órdenes de trabajo activas / en proceso / listas
        $activeWorkOrders = WorkOrder::with(['client', 'vehicle', 'items', 'sale'])
            ->whereIn('status', ['received', 'in_progress', 'diagnosis', 'ready'])
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get()
            ->map(function ($wo) {
                $total = $wo->items->sum(function ($item) {
                    return ($item->quantity * $item->unit_price) - ($item->discount ?? 0);
                });
                $wo->calculated_total = $total;
                return $wo;
            });

        // 5. Resumen de Cuentas / Cajas
        $accountsSummary = Account::where('is_active', true)
            ->orderBy('type', 'desc')
            ->get();

        return response()->json([
            'movements' => $movements,
            'pagination' => $pagination,
            'available_months' => $availableMonths,
            'summary' => $summary,
            'workOrdersStats' => $workOrdersStats,
            'activeWorkOrders' => $activeWorkOrders,
            'accountsSummary' => $accountsSummary,
        ]);
    }

    public function generatePDF(Request $request)
    {
        try {
            $query = FinancialMovement::with(['movable', 'account'])
                ->orderBy('entry_date', 'desc')
                ->orderBy('created_at', 'desc');

            // Filtrar por tipo (income, expense, transfer)
            if ($request->has('type') && !empty($request->type)) {
                $query->where('type', $request->type);
            }

            // Asegurar que cada transferencia se muestre en una sola línea (excluir duplicados entrantes si existieran)
            $query->where(function ($q) {
                $q->where('type', '!=', 'transfer')
                  ->orWhere(function ($tq) {
                      $tq->where('type', 'transfer')
                         ->where(function ($subQ) {
                             $subQ->whereNull('metadata->direction')
                                  ->orWhere('metadata->direction', '!=', 'in');
                         })
                         ->where(function ($subQ) {
                             $subQ->whereNull('metadata->type')
                                  ->orWhere('metadata->type', '!=', 'internal_transfer_in');
                         });
                  });
            });

            // Filtrar por mes (formato Y-m, ej. '2026-07')
            if ($request->has('month') && !empty($request->month)) {
                $month = $request->month;
                $query->whereYear('entry_date', substr($month, 0, 4))
                      ->whereMonth('entry_date', substr($month, 5, 2));
            }

            // Búsqueda universal (OT, Factura, Cliente, Cédula/RUC, Placa, Repuesto, Cuenta, Descripción)
            if ($request->filled('search') && trim((string) $request->search) !== '') {
                $this->applyUniversalMovementSearch($query, (string) $request->search);
            }

            // Filtro por fecha específica ("Solo por el día")
            if ($request->has('specific_date') && !empty($request->specific_date)) {
                $query->whereDate('entry_date', $request->specific_date);
            } else {
                // Rango de fechas
                if ($request->has('start_date') && !empty($request->start_date)) {
                    $query->whereDate('entry_date', '>=', $request->start_date);
                }
                if ($request->has('end_date') && !empty($request->end_date)) {
                    $query->whereDate('entry_date', '<=', $request->end_date);
                }
            }

            $movements = $query->get();
            $movements->loadMorph('movable', [
                \App\Models\Finance\PaymentDistribution::class => ['financeRecord']
            ]);

            Log::info('Total movements for PDF: ' . $movements->count());

            // Cargar nombres de cuentas para transferencias
            $allAccounts = Account::all()->keyBy('id');
            Log::info('Available accounts: ' . json_encode($allAccounts->pluck('name', 'id')));

            foreach ($movements as $movement) {
                try {
                    if ($movement->type === 'transfer' && is_array($movement->metadata)) {
                        Log::info('Processing transfer movement ID: ' . $movement->id . ', metadata: ' . json_encode($movement->metadata));

                        $fromAccountId = $movement->metadata['from_account'] ?? null;
                        $toAccountId = $movement->metadata['to_account'] ?? null;

                        Log::info('Looking for from_account_id: ' . $fromAccountId . ', to_account_id: ' . $toAccountId);
                        Log::info('from_account_id exists in array: ' . (isset($allAccounts[$fromAccountId]) ? 'YES' : 'NO'));
                        Log::info('to_account_id exists in array: ' . (isset($allAccounts[$toAccountId]) ? 'YES' : 'NO'));

                        // Obtener metadata como array, modificarlo y asignarlo de vuelta
                        $metadata = $movement->metadata;

                        if ($fromAccountId && isset($allAccounts[$fromAccountId])) {
                            $metadata['from_account_name'] = $allAccounts[$fromAccountId]->name;
                            Log::info('Set from_account_name to: ' . $allAccounts[$fromAccountId]->name);
                        } else {
                            Log::warning('from_account_id ' . $fromAccountId . ' not found in accounts array');
                        }

                        if ($toAccountId && isset($allAccounts[$toAccountId])) {
                            $metadata['to_account_name'] = $allAccounts[$toAccountId]->name;
                            Log::info('Set to_account_name to: ' . $allAccounts[$toAccountId]->name);
                        } else {
                            Log::warning('to_account_id ' . $toAccountId . ' not found in accounts array');
                        }

                        $movement->metadata = $metadata;
                        Log::info('Updated metadata: ' . json_encode($movement->metadata));
                    }
                } catch (\Exception $e) {
                    // Continuar con el siguiente movimiento si hay error
                    Log::warning('Error loading account names for movement: ' . $e->getMessage());
                }
            }

            // Consolidar ventas con pago mixto en 1 sola fila con desglose por cuenta para el PDF listado
            $consolidationService = app(MovementConsolidationService::class);
            $movements = $consolidationService->consolidateCollection($movements, $allAccounts)->values();

            // Calcular resumen general de todos los movimientos
            $summary = [
                'totalIncome' => (float) $movements->where('type', 'income')->sum('amount'),
                'totalExpense' => (float) $movements->where('type', 'expense')->sum('amount'),
                'balance' => (float) $movements->where('type', 'income')->sum('amount') -
                    $movements->where('type', 'expense')->sum('amount'),
                'totalCount' => $movements->count()
            ];

            // Generar un solo PDF con todos los movimientos
            $pdf = Pdf::loadView('movimientos.pdf', [
                'movements' => $movements,
                'summary' => $summary
            ]);

            return $pdf->download('reporte_financiero_' . date('Y-m-d') . '.pdf');
        } catch (\Exception $e) {
            Log::error('Error generating PDF: ' . $e->getMessage());
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Obtiene el detalle completo y normalizado de un movimiento financiero,
     * incluyendo los productos/servicios asignados (Venta, Compra, OT o Transferencia).
     */
    public function getMovementDetail(int $id)
    {
        try {
            $movement = FinancialMovement::with([
                'account',
                'attachments',
                'movable',
            ])->findOrFail($id);

            $items = [];
            $sourceType = null;
            $sourceId = null;
            $sourceData = null;
            $party = null;
            $vehicle = null;
            $transferInfo = null;
            $totals = [
                'subtotal' => 0,
                'discount' => 0,
                'tax' => 0,
                'total' => (float)$movement->amount,
            ];

            $movable = $movement->movable;
            $movableType = (string)$movement->movable_type;
            $meta = is_array($movement->metadata) ? $movement->metadata : [];

            // 1. Venta (Sale)
            if ($movable instanceof \App\Models\Sales\Sale || str_contains($movableType, 'Sale')) {
                $sale = $movable ?: \App\Models\Sales\Sale::find($movement->movable_id);
                if ($sale) {
                    $sale->load(['details.product', 'client', 'vehicle', 'workOrder', 'attachments']);
                    $sourceType = 'sale';
                    $sourceId = $sale->id;
                    $sourceData = $sale;
                    $party = [
                        'type' => 'client',
                        'name' => $sale->client ? ($sale->client->full_name ?? trim(($sale->client->name ?? '') . ' ' . ($sale->client->surname ?? ''))) : 'Consumidor Final',
                        'document' => $sale->client?->n_document,
                        'phone' => $sale->client?->phone,
                        'email' => $sale->client?->email,
                    ];
                    if ($sale->vehicle) {
                        $vehicle = [
                            'license_plate' => $sale->vehicle->license_plate,
                            'brand' => $sale->vehicle->brand,
                            'model' => $sale->vehicle->model,
                            'year' => $sale->vehicle->year,
                        ];
                    }
                    $totals = [
                        'subtotal' => (float)($sale->subtotal ?? 0),
                        'discount' => (float)($sale->discount ?? 0),
                        'tax' => (float)($sale->tax ?? 0),
                        'total' => (float)($sale->total ?? $movement->amount),
                    ];
                    foreach ($sale->details as $d) {
                        $items[] = [
                            'id' => $d->id,
                            'code' => $d->product?->sku ?? '-',
                            'description' => $d->description ?: ($d->product?->description ?? 'Ítem de venta'),
                            'quantity' => (float)$d->quantity,
                            'unit_price' => (float)$d->price,
                            'discount' => (float)($d->discount ?? 0),
                            'tax_rate' => (float)($d->tax_rate ?? 0),
                            'tax_value' => (float)($d->tax_value ?? 0),
                            'total' => (float)$d->total,
                            'item_type' => (int)($d->product?->item_type ?? 1),
                            'is_service' => ((int)($d->product?->item_type ?? 1) === 2),
                        ];
                    }
                }
            }
            // 2. Compra / Gasto (PaymentDistribution o FinanceRecord o Invoice)
            else if ($movable instanceof \App\Models\Finance\PaymentDistribution || str_contains($movableType, 'PaymentDistribution') || $movable instanceof \App\Models\Finance\FinanceRecord || str_contains($movableType, 'FinanceRecord')) {
                $financeRecord = ($movable instanceof \App\Models\Finance\PaymentDistribution) ? $movable->financeRecord : $movable;
                $invNumber = $meta['invoice'] ?? $meta['invoice_number'] ?? $financeRecord?->invoice_number ?? null;
                $invId = $meta['invoice_id'] ?? null;

                $invoice = null;
                if ($invId) {
                    $invoice = \App\Models\Invoice\Invoice::with(['invoice_items', 'expenseDetails', 'supplier', 'attachments', 'financeRecords', 'accountPayable'])->find($invId);
                }
                if (!$invoice && $invNumber) {
                    $invoice = \App\Models\Invoice\Invoice::with(['invoice_items', 'expenseDetails', 'supplier', 'attachments', 'financeRecords', 'accountPayable'])->where('invoice_number', $invNumber)->first();
                }

                if ($invoice) {
                    $sourceType = 'invoice';
                    $sourceId = $invoice->id;
                    $sourceData = $invoice;
                    $party = [
                        'type' => 'supplier',
                        'name' => $invoice->supplier?->name ?? 'Proveedor',
                        'document' => $invoice->supplier?->ruc ?: ($invoice->supplier?->tax_id ?? '-'),
                        'phone' => $invoice->supplier?->phone ?? '-',
                        'email' => $invoice->supplier?->email ?? '-',
                    ];

                    // Usar PurchasePdfService como fuente única de verdad:
                    // - Excluye ítems de terceros en facturas compartidas
                    // - Evita duplicar invoice_items con expense_details (GASTO)
                    // - Recalcula Subtotal, IVA y Total exclusivamente del taller
                    $summary = app(\App\Services\Purchases\PurchasePdfService::class)->getWorkshopSummary($invoice);

                    $totals = [
                        'subtotal' => (float) $summary['workshop_subtotal'],
                        'discount' => round((float) collect($summary['lines'])->sum('discount'), 2),
                        'tax' => (float) $summary['workshop_tax'],
                        'total' => (float) $summary['workshop_total'],
                        'is_shared' => (bool) $summary['is_shared'],
                        'original_subtotal' => (float) $summary['original_subtotal'],
                        'original_tax' => (float) $summary['original_tax'],
                        'original_total' => (float) $summary['original_total'],
                        'excluded_items_count' => (int) $summary['excluded_count'],
                    ];

                    foreach ($summary['lines'] as $idx => $line) {
                        $items[] = [
                            'id' => 'inv_line_' . $invoice->id . '_' . $idx,
                            'code' => $line['code'] ?: '-',
                            'description' => $line['description'],
                            'quantity' => (float) $line['quantity'],
                            'unit_price' => (float) $line['unit_price'],
                            'discount' => (float) $line['discount'],
                            'tax' => (float) $line['tax'],
                            'total' => (float) $line['total'],
                            'item_type' => (int) ($line['item_type'] ?? 1),
                            'usage_type' => $line['usage_type'] ?: ((int) ($line['item_type'] ?? 1) === 2 ? 'workshop_consumable' : ((int) ($line['item_type'] ?? 1) === 3 ? 'workshop_stock_unit' : 'commercial_product')),
                            'is_service' => false,
                        ];
                    }
                } else if ($financeRecord) {
                    $sourceType = 'expense';
                    $sourceId = $financeRecord->id;
                    $sourceData = $financeRecord;
                    $items[] = [
                        'id' => 'fr_' . $financeRecord->id,
                        'code' => $financeRecord->invoice_number ?: 'EGRESO',
                        'description' => $financeRecord->description ?: 'Egreso general registrado',
                        'quantity' => 1,
                        'unit_price' => (float)$movement->amount,
                        'discount' => 0,
                        'tax' => 0,
                        'total' => (float)$movement->amount,
                        'item_type' => 2,
                        'usage_type' => 'expense',
                        'is_service' => true,
                    ];
                }
            }
            // 3. Orden de Trabajo / Anticipo de OT (WorkOrder)
            else if ($movable instanceof \App\Models\WorkOrder\WorkOrder || str_contains($movableType, 'WorkOrder')) {
                $wo = $movable ?: \App\Models\WorkOrder\WorkOrder::find($movement->movable_id);
                if ($wo) {
                    $wo->load(['items.product', 'client', 'vehicle', 'attachments']);
                    $sourceType = 'work_order';
                    $sourceId = $wo->id;
                    $sourceData = $wo;
                    $party = [
                        'type' => 'client',
                        'name' => $wo->client ? ($wo->client->full_name ?? trim(($wo->client->name ?? '') . ' ' . ($wo->client->surname ?? ''))) : 'Cliente',
                        'document' => $wo->client?->n_document,
                        'phone' => $wo->client?->phone,
                    ];
                    if ($wo->vehicle) {
                        $vehicle = [
                            'license_plate' => $wo->vehicle->license_plate,
                            'brand' => $wo->vehicle->brand,
                            'model' => $wo->vehicle->model,
                        ];
                    }
                    $subtotalSum = 0;
                    foreach ($wo->items as $it) {
                        $itemSubtotal = (float)($it->subtotal ?? ($it->quantity * $it->unit_price));
                        $subtotalSum += $itemSubtotal;
                        $items[] = [
                            'id' => $it->id,
                            'code' => $it->product?->sku ?? '-',
                            'description' => $it->description,
                            'quantity' => (float)$it->quantity,
                            'unit_price' => (float)$it->unit_price,
                            'discount' => (float)($it->discount ?? 0),
                            'total' => $itemSubtotal,
                            'item_type' => $it->type === 'service' ? 2 : 1,
                            'is_service' => ($it->type === 'service'),
                        ];
                    }
                    $totals['subtotal'] = $subtotalSum;
                }
            }
            // 4. Transferencia Interna (InternalTransfer)
            else if ($movable instanceof \App\Models\Finance\InternalTransfer || str_contains($movableType, 'InternalTransfer') || $movement->type === 'transfer') {
                $sourceType = 'internal_transfer';
                $transfer = $movable ?: \App\Models\Finance\InternalTransfer::find($movement->movable_id);
                if ($transfer) {
                    $transfer->load(['sourceAccount', 'destinationAccount', 'user', 'attachments']);
                    $sourceId = $transfer->id;
                    $sourceData = $transfer;
                    $transferInfo = [
                        'from_account' => $transfer->sourceAccount?->name ?? ($meta['from_account_name'] ?? 'Cuenta Origen'),
                        'to_account' => $transfer->destinationAccount?->name ?? ($meta['to_account_name'] ?? 'Cuenta Destino'),
                        'amount' => (float)$transfer->amount,
                        'reference_number' => $transfer->reference_number ?? ($meta['reference'] ?? null),
                        'user_name' => $transfer->user?->name ?? null,
                        'date' => $transfer->transfer_date ? $transfer->transfer_date->format('Y-m-d') : null,
                        'description' => $transfer->description,
                    ];
                }
            }
            // 5. Aporte de Capital
            else if ($movable instanceof \App\Models\Partner\AporteCapital || str_contains($movableType, 'AporteCapital')) {
                $aporte = $movable ?: \App\Models\Partner\AporteCapital::find($movement->movable_id);
                $sourceType = 'aporte';
                if ($aporte) {
                    $aporte->load(['partner', 'attachments']);
                    $sourceId = $aporte->id;
                    $sourceData = $aporte;
                    $party = [
                        'type' => 'partner',
                        'name' => $aporte->partner?->name ?? ($meta['partner_name'] ?? 'Socio'),
                        'document' => $aporte->partner?->cedula ?? null,
                    ];
                }
            }

            $consolidationService = app(MovementConsolidationService::class);
            $consolidatedInfo = $consolidationService->resolveConsolidatedDetail($movement);

            // Si corresponde a una venta con pago mixto, reflejar total consolidado y desglose por cuenta
            $movement->is_mixed_payment = $consolidatedInfo['is_mixed_payment'];
            $movement->accounts_count = $consolidatedInfo['accounts_count'];
            $movement->payment_breakdown = $consolidatedInfo['payment_breakdown'];
            $movement->consolidated_movement_ids = $consolidatedInfo['consolidated_movement_ids'];

            if ($consolidatedInfo['is_mixed_payment']) {
                $movement->amount = $consolidatedInfo['total_amount'];
                // Unificar adjuntos de todos los tramos + adjuntos de la venta en cada tramo si corresponde
                $saleLevelAttachments = collect();
                if ($sourceType === 'sale' && $sourceData && $sourceData->attachments) {
                    foreach ($sourceData->attachments as $att) {
                        $cleanPath = ltrim(str_replace('storage/', '', (string) ($att->file_path ?? '')), '/');
                        $urlPath = implode('/', array_map('rawurlencode', explode('/', $cleanPath)));
                        $fullUrl = $cleanPath !== '' ? (request()->getScheme() . '://' . request()->getHttpHost() . "/storage/{$urlPath}") : '';
                        $saleLevelAttachments->push([
                            'id' => $att->id,
                            'file_name' => $att->file_name ?? basename($cleanPath),
                            'original_name' => $att->original_name ?? $att->file_name ?? basename($cleanPath),
                            'file_path' => $att->file_path ?? '',
                            'mime_type' => $att->mime_type ?? '',
                            'file_size' => $att->file_size ?? 0,
                            'url' => $fullUrl,
                            'download_url' => $fullUrl,
                            'is_image' => str_starts_with((string) ($att->mime_type ?? ''), 'image/')
                                || (bool) preg_match('/\.(jpg|jpeg|png|webp|gif)$/i', (string) ($att->file_name ?? $cleanPath)),
                        ]);
                    }
                }

                $enrichedBreakdown = [];
                foreach ($consolidatedInfo['payment_breakdown'] as $leg) {
                    if (empty($leg['voucher']['attachments']) && $saleLevelAttachments->isNotEmpty()) {
                        $leg['voucher'] = [
                            'count' => $saleLevelAttachments->count(),
                            'attachments' => $saleLevelAttachments->values()->all(),
                            'shared_from_sale' => true,
                        ];
                    }
                    $enrichedBreakdown[] = $leg;
                }
                $consolidatedInfo['payment_breakdown'] = $enrichedBreakdown;
                $movement->payment_breakdown = $enrichedBreakdown;
            }

            return response()->json([
                'status' => 'success',
                'movement' => $movement,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_data' => $sourceData,
                'items' => $items,
                'party' => $party,
                'vehicle' => $vehicle,
                'transfer_info' => $transferInfo,
                'totals' => $totals,
                'is_mixed_payment' => $consolidatedInfo['is_mixed_payment'],
                'accounts_count' => $consolidatedInfo['accounts_count'],
                'payment_breakdown' => $consolidatedInfo['payment_breakdown'],
                'consolidated_movement_ids' => $consolidatedInfo['consolidated_movement_ids'],
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getMovementDetail: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
            return response()->json([
                'status' => 'error',
                'message' => 'Error al obtener detalle del movimiento: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function generateSinglePDF(int $id)
    {
        try {
            $movement = \App\Models\Finance\FinancialMovement::with(['movable', 'account'])->findOrFail($id);

            // Si es adelanto o pago de empleado, delegar al comprobante especializado de personal
            if ($movement->movable_type === \App\Models\Employee\EmployeeAdvance::class || str_contains((string)$movement->movable_type, 'EmployeeAdvance') || ($movement->referencia ?? null) === 'employee_advance') {
                $empController = app(\App\Http\Controllers\Api\Employee\EmployeeExpenseController::class);
                return $empController->generateSinglePDF('advance', $movement->movable_id ?: $movement->id);
            }
            if ($movement->movable_type === \App\Models\Employee\EmployeePayment::class || str_contains((string)$movement->movable_type, 'EmployeePayment') || ($movement->referencia ?? null) === 'employee_payment') {
                $empController = app(\App\Http\Controllers\Api\Employee\EmployeeExpenseController::class);
                return $empController->generateSinglePDF('payment', $movement->movable_id ?: $movement->id);
            }

            // Determinar tipo como string
            $movementType = $movement->type; // 'income', 'expense', 'transfer'
            $movement->type_string = $movementType;

            // Resolver consolidación de pagos mixtos para el comprobante individual
            $consolidationService = app(MovementConsolidationService::class);
            $consolidatedInfo = $consolidationService->resolveConsolidatedDetail($movement);

            // Determinar nombre de la cuenta o cuentas
            $accountName = 'N/A';
            if ($consolidatedInfo['is_mixed_payment']) {
                $movement->amount = $consolidatedInfo['total_amount'];
                $accountName = "Pago Mixto ({$consolidatedInfo['accounts_count']} cuentas)";
            } elseif ($movementType === 'transfer' && is_array($movement->metadata)) {
                $fromAcc = $movement->metadata['from_account_name'] ?? 'N/A';
                $toAcc = $movement->metadata['to_account_name'] ?? 'N/A';
                $accountName = "{$fromAcc} → {$toAcc}";
            } else if ($movement->account) {
                $accountName = $movement->account->name;
            } else if ($movement->movable_type === \App\Models\Finance\PaymentDistribution::class) {
                $movement->load('movable.financeRecord.paymentDistributions.account');
                $financeRecord = $movement->movable->financeRecord ?? null;
                if ($financeRecord && $financeRecord->paymentDistributions && $financeRecord->paymentDistributions->count() > 0) {
                    $accountName = $financeRecord->paymentDistributions->map(function ($pd) {
                        return $pd->account ? $pd->account->name : 'N/A';
                    })->implode(', ');
                }
            }

            // Mapear referencias para compatibilidad con la vista
            $movement->work_order_number = null;
            $movement->invoice_number = null;

            if (is_array($movement->metadata)) {
                $movement->work_order_number = $movement->metadata['work_order_number'] ?? null;
                $movement->invoice_number = $movement->metadata['invoice_number'] ?? null;
            }

            if (!$movement->work_order_number && !$movement->invoice_number && $movement->movable) {
                $movement->work_order_number = $movement->movable->work_order_number ?? null;
                $movement->invoice_number = $movement->movable->invoice_number ?? null;
            }

            // Preparar el logo
            $sucursal = Sucursale::query()->first();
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
                $logoPath = public_path('assets/img/brand/logo.jpeg');
            }
            if (file_exists($logoPath)) {
                $logoData = file_get_contents($logoPath);
                $logoMime = 'image/jpeg';
                $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
                if ($ext === 'png') $logoMime = 'image/png';
                elseif ($ext === 'gif') $logoMime = 'image/gif';
                elseif ($ext === 'svg') $logoMime = 'image/svg+xml';
                $logoBase64 = 'data:' . $logoMime . ';base64,' . base64_encode($logoData);
            }

            $pdf = Pdf::loadView('movimientos.single_pdf', [
                'movement' => $movement,
                'type_string' => $movementType,
                'account_name' => $accountName,
                'logoBase64' => $logoBase64,
                'is_mixed_payment' => $consolidatedInfo['is_mixed_payment'],
                'payment_breakdown' => $consolidatedInfo['payment_breakdown'],
            ]);

            return $pdf->download('comprobante_' . $movementType . '_' . $id . '.pdf');
        } catch (\Exception $e) {
            Log::error('Error generating single movement PDF: ' . $e->getMessage());
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function getMovements(Request $request)
    {
        try {
            $query = FinancialMovement::with(['account'])
                ->orderBy('entry_date', 'desc')
                ->orderBy('created_at', 'desc');

            // Filtrar por tipo (income, expense, transfer)
            if ($request->has('type') && !empty($request->type)) {
                $query->where('type', $request->type);
            }

            // Asegurar que cada transferencia se muestre en una sola línea (excluir duplicados entrantes si existieran)
            $query->where(function ($q) {
                $q->where('type', '!=', 'transfer')
                  ->orWhere(function ($tq) {
                      $tq->where('type', 'transfer')
                         ->where(function ($subQ) {
                             $subQ->whereNull('metadata->direction')
                                  ->orWhere('metadata->direction', '!=', 'in');
                         })
                         ->where(function ($subQ) {
                             $subQ->whereNull('metadata->type')
                                  ->orWhere('metadata->type', '!=', 'internal_transfer_in');
                         });
                  });
            });

            // Filtrar por mes (formato Y-m, ej. '2026-07')
            if ($request->has('month') && !empty($request->month)) {
                $month = $request->month;
                $query->whereYear('entry_date', substr($month, 0, 4))
                      ->whereMonth('entry_date', substr($month, 5, 2));
            }

            // Búsqueda universal (OT, Factura, Cliente, Cédula/RUC, Placa, Repuesto, Cuenta, Descripción)
            if ($request->filled('search') && trim((string) $request->search) !== '') {
                $this->applyUniversalMovementSearch($query, (string) $request->search);
            }

            // Filtro por fecha específica ("Solo por el día")
            if ($request->has('specific_date') && !empty($request->specific_date)) {
                $query->whereDate('entry_date', $request->specific_date);
            } else {
                // Rango de fechas
                if ($request->has('start_date') && !empty($request->start_date)) {
                    $query->whereDate('entry_date', '>=', $request->start_date);
                }
                if ($request->has('end_date') && !empty($request->end_date)) {
                    $query->whereDate('entry_date', '<=', $request->end_date);
                }
            }

            $movements = $query->get();
            $movements->load(['movable', 'attachments']);
            $movements->loadMorph('movable', [
                \App\Models\Finance\PaymentDistribution::class => ['financeRecord.attachments'],
                \App\Models\Finance\FinanceRecord::class => ['attachments'],
                \App\Models\Finance\InternalTransfer::class => ['attachments'],
                \App\Models\Sales\Sale::class => ['attachments'],
                \App\Models\WorkOrder\WorkOrder::class => ['attachments'],
                \App\Models\Employee\EmployeePayment::class => ['attachments'],
                \App\Models\Employee\EmployeeAdvance::class => ['attachments'],
                \App\Models\Partner\AporteCapital::class => ['attachments'],
            ]);

            // Cargar nombres de cuentas para transferencias y resolver attachments normalizados
            $allAccounts = Account::all()->keyBy('id');
            foreach ($movements as $movement) {
                try {
                    if ($movement->type === 'transfer' && is_array($movement->metadata)) {
                        $fromAccountId = $movement->metadata['from_account'] ?? null;
                        $toAccountId = $movement->metadata['to_account'] ?? null;

                        $metadata = $movement->metadata;

                        if ($fromAccountId && isset($allAccounts[$fromAccountId])) {
                            $metadata['from_account_name'] = $allAccounts[$fromAccountId]->name;
                        }

                        if ($toAccountId && isset($allAccounts[$toAccountId])) {
                            $metadata['to_account_name'] = $allAccounts[$toAccountId]->name;
                        }

                        $movement->metadata = $metadata;
                    }

                    // Resolver números de orden de trabajo y factura
                    $woNumber = null;
                    $invNumber = null;
                    if (is_array($movement->metadata)) {
                        $woNumber = $movement->metadata['work_order_number'] ?? $movement->metadata['work_order'] ?? null;
                        $invNumber = $movement->metadata['invoice_number'] ?? $movement->metadata['invoice'] ?? $movement->metadata['document_number'] ?? null;
                    }
                    if (!$woNumber && $movement->movable) {
                        $woNumber = $movement->movable->work_order_number ?? $movement->movable->financeRecord?->work_order_number ?? $movement->movable->finance_record?->work_order_number ?? null;
                    }
                    if (!$invNumber && $movement->movable) {
                        $invNumber = $movement->movable->invoice_number ?? $movement->movable->document_number ?? $movement->movable->financeRecord?->invoice_number ?? $movement->movable->finance_record?->invoice_number ?? null;
                    }
                    $movement->work_order_number = $woNumber;
                    $movement->invoice_number = $invNumber;

                    // Resolver lista de attachments consolidados
                    $rawAttachments = collect();
                    if ($movement->attachments && $movement->attachments->count() > 0) {
                        $rawAttachments = $rawAttachments->concat($movement->attachments);
                    }
                    if ($movement->movable) {
                        if (isset($movement->movable->attachments) && $movement->movable->attachments->count() > 0) {
                            $rawAttachments = $rawAttachments->concat($movement->movable->attachments);
                        }
                        if (isset($movement->movable->financeRecord->attachments) && $movement->movable->financeRecord->attachments->count() > 0) {
                            $rawAttachments = $rawAttachments->concat($movement->movable->financeRecord->attachments);
                        }
                    }

                    // Si está vinculado a FinanceRecord y aún no se cargaron adjuntos
                    $finRecordId = $movement->metadata['finance_record_id'] ?? null;
                    if (!$finRecordId && $movement->movable_type === \App\Models\Finance\PaymentDistribution::class) {
                        $finRecordId = $movement->movable?->finance_record_id;
                    }
                    if ($finRecordId && $rawAttachments->isEmpty()) {
                        $frAtts = \App\Models\Attachment::where('attachable_id', $finRecordId)
                            ->whereIn('attachable_type', [
                                \App\Models\Finance\FinanceRecord::class,
                                'App\Models\FinanceRecord',
                                'finance_record',
                                'expense'
                            ])->get();
                        $rawAttachments = $rawAttachments->concat($frAtts);
                    }

                    $movement->resolved_attachments = $rawAttachments->unique('id')->map(function ($att) {
                        $cleanPath = ltrim(str_replace('storage/', '', $att->file_path), '/');
                        $urlPath = implode('/', array_map('rawurlencode', explode('/', $cleanPath)));
                        $scheme = request()->getScheme();
                        $host = request()->getHttpHost();
                        $fullUrl = "{$scheme}://{$host}/storage/{$urlPath}";

                        return [
                            'id' => $att->id,
                            'file_name' => $att->file_name,
                            'original_name' => $att->original_name,
                            'file_path' => $att->file_path,
                            'url' => $fullUrl,
                            'download_url' => url("api/attachments/{$att->id}/download"),
                            'is_image' => str_starts_with($att->mime_type ?? '', 'image/'),
                            'is_pdf' => ($att->mime_type === 'application/pdf'),
                            'mime_type' => $att->mime_type,
                            'file_size' => $att->file_size,
                            'type' => $att->type,
                        ];
                    })->values();
                } catch (\Exception $e) {
                    // Ignorar errores al cargar
                }
            }

            // Calcular totales/resumen dinámicos
            // Resolver facturas de compra vinculadas en bloque (sin N+1) para abrir directamente el VDialog PDF SRI
            $expenseInvoiceNumbers = $movements
                ->filter(fn ($m) => $m->type === 'expense' && !empty($m->invoice_number))
                ->pluck('invoice_number')
                ->unique()
                ->values()
                ->all();

            $expenseInvoiceIds = $movements
                ->filter(fn ($m) => $m->type === 'expense' && is_array($m->metadata) && !empty($m->metadata['invoice_id']))
                ->map(fn ($m) => (int) $m->metadata['invoice_id'])
                ->unique()
                ->values()
                ->all();

            $invoicesByNumber = collect();
            $invoicesById = collect();
            if (!empty($expenseInvoiceNumbers) || !empty($expenseInvoiceIds)) {
                $matchedInvoices = \App\Models\Invoice\Invoice::with('supplier')
                    ->where(function ($q) use ($expenseInvoiceNumbers, $expenseInvoiceIds) {
                        if (!empty($expenseInvoiceNumbers)) {
                            $q->whereIn('invoice_number', $expenseInvoiceNumbers);
                        }
                        if (!empty($expenseInvoiceIds)) {
                            $q->orWhereIn('id', $expenseInvoiceIds);
                        }
                    })
                    ->get();

                $invoicesById = $matchedInvoices->keyBy('id');
                $invoicesByNumber = $matchedInvoices->keyBy('invoice_number');
            }

            foreach ($movements as $movement) {
                $linkedInvoice = null;
                if ($movement->type === 'expense') {
                    $metaInvId = is_array($movement->metadata) ? ($movement->metadata['invoice_id'] ?? null) : null;
                    if ($metaInvId && $invoicesById->has((int) $metaInvId)) {
                        $linkedInvoice = $invoicesById->get((int) $metaInvId);
                    } elseif (!empty($movement->invoice_number) && $invoicesByNumber->has($movement->invoice_number)) {
                        $linkedInvoice = $invoicesByNumber->get($movement->invoice_number);
                    }
                }

                $movement->purchase_invoice = $linkedInvoice ? [
                    'id' => $linkedInvoice->id,
                    'invoice_number' => $linkedInvoice->invoice_number,
                    'document_type' => $linkedInvoice->document_type ?: 'invoice',
                    'supplier' => $linkedInvoice->supplier ? [
                        'id' => $linkedInvoice->supplier->id,
                        'name' => $linkedInvoice->supplier->name,
                        'ruc' => $linkedInvoice->supplier->ruc ?: $linkedInvoice->supplier->tax_id,
                    ] : null,
                ] : null;
            }

            // Consolidar ventas con pago mixto en 1 sola fila con desglose detallado por cuenta
            $consolidationService = app(MovementConsolidationService::class);
            $movements = $consolidationService->consolidateCollection($movements, $allAccounts)->values();

            $totalIncome = round((float) $movements->where('type', 'income')->sum('amount'), 2);
            $totalExpense = round((float) $movements->where('type', 'expense')->sum('amount'), 2);
            $totalTransfer = round((float) $movements->where('type', 'transfer')->sum('amount'), 2);

            return response()->json([
                'movements' => $movements,
                'totals' => [
                    'income' => $totalIncome,
                    'expense' => $totalExpense,
                    'transfer' => $totalTransfer,
                    'balance' => round($totalIncome - $totalExpense, 2)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error loading movements: ' . $e->getMessage());
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function updateMovement(Request $request, int $id)
    {
        try {
            \Illuminate\Support\Facades\DB::beginTransaction();

            $movement = FinancialMovement::with(['movable'])->lockForUpdate()->findOrFail($id);
            $consolidationService = app(MovementConsolidationService::class);

            // Si corresponde a una venta con pago mixto (múltiples tramos), actualizar atómicamente todos los tramos
            if ($consolidationService->isConsolidatableSaleIncome($movement)) {
                $siblingLegs = FinancialMovement::where('type', 'income')
                    ->where('movable_type', $movement->movable_type)
                    ->where('movable_id', $movement->movable_id)
                    ->lockForUpdate()
                    ->get();

                if ($siblingLegs->count() > 1 || ($request->has('payments') && is_array($request->payments) && count($request->payments) > 1)) {
                    $sale = $movement->movable ?: \App\Models\Sales\Sale::find($movement->movable_id);
                    if ($sale && $request->has('payments') && is_array($request->payments) && count($request->payments) > 0) {
                        $normalizedDists = collect($request->payments)->map(function ($p) {
                            return [
                                'account_id' => (int) ($p['account_id'] ?? 1),
                                'amount' => round((float) ($p['amount'] ?? 0), 2),
                                'payment_method' => $p['payment_method'] ?? 'Efectivo',
                            ];
                        })->filter(fn ($d) => $d['amount'] > 0)->values()->all();

                        if (!empty($normalizedDists)) {
                            if ($request->filled('entry_date')) {
                                $sale->service_date = substr((string) $request->entry_date, 0, 10);
                                $sale->save();
                            }

                            $saleFinance = app(\App\Services\Sales\SaleFinanceService::class);
                            $saleFinance->processFinancialRecord($sale, [
                                'payment_distributions' => $normalizedDists,
                                'payment_method' => $saleFinance->resolveSalePaymentMethod(['payment_distributions' => $normalizedDists]),
                            ], auth()->id() ?? 1);

                            \Illuminate\Support\Facades\DB::commit();

                            return response()->json([
                                'status' => 200,
                                'message' => 'Movimiento mixto actualizado atómicamente',
                                'movement' => FinancialMovement::where('movable_type', get_class($sale))
                                    ->where('movable_id', $sale->id)
                                    ->first(),
                            ]);
                        }
                    } elseif ($siblingLegs->count() > 1) {
                        // Actualización de fecha / referencias sobre todos los tramos hermanos
                        foreach ($siblingLegs as $leg) {
                            if ($request->filled('entry_date')) {
                                $leg->entry_date = substr((string) $request->entry_date, 0, 10);
                            }
                            $legMeta = is_array($leg->metadata) ? $leg->metadata : [];
                            if ($request->has('work_order_number')) {
                                $legMeta['work_order_number'] = $request->work_order_number;
                                $legMeta['work_order'] = $request->work_order_number;
                            }
                            if ($request->has('invoice_number')) {
                                $legMeta['invoice_number'] = $request->invoice_number;
                                $legMeta['invoice'] = $request->invoice_number;
                            }
                            $leg->metadata = $legMeta;
                            $leg->save();
                        }

                        \Illuminate\Support\Facades\DB::commit();

                        return response()->json([
                            'status' => 200,
                            'message' => 'Movimiento consolidado actualizado correctamente',
                            'movement' => $movement->fresh(),
                        ]);
                    }
                }
            }

            $oldAccountId = $movement->account_id;
            $oldAmount = (float) $movement->amount;

            // Determinar monto
            $amount = $movement->amount;
            if ($request->has('payments') && is_array($request->payments) && count($request->payments) > 0) {
                $amount = collect($request->payments)->sum(function ($p) {
                    return (float) ($p['amount'] ?? 0);
                });
            } elseif ($request->has('amount')) {
                $amount = (float) $request->amount;
            }

            // Determinar cuenta
            $accountId = $movement->account_id;
            if ($request->has('payments') && is_array($request->payments) && count($request->payments) > 0) {
                $accountId = $request->payments[0]['account_id'] ?? $accountId;
            } elseif ($request->has('account_id') && !empty($request->account_id)) {
                $accountId = $request->account_id;
            }

            // Actualizar campos del FinancialMovement
            if ($request->has('description')) {
                $movement->description = $request->description;
            }
            if ($request->has('entry_date') && !empty($request->entry_date)) {
                $movement->entry_date = substr($request->entry_date, 0, 10);
            }
            $movement->amount = $amount;
            if ($accountId) {
                $movement->account_id = $accountId;
            }

            // Actualizar metadata
            $metadata = is_array($movement->metadata) ? $movement->metadata : [];
            if ($request->has('work_order_number')) {
                $metadata['work_order_number'] = $request->work_order_number;
                $metadata['work_order'] = $request->work_order_number;
            }
            if ($request->has('invoice_number')) {
                $metadata['invoice_number'] = $request->invoice_number;
                $metadata['invoice'] = $request->invoice_number;
            }
            $movement->metadata = $metadata;
            $movement->save();

            // Si cambió la cuenta o el monto, ajustar saldos de cuenta
            if ($oldAccountId != $movement->account_id || $oldAmount != (float) $movement->amount) {
                if ($movement->type === 'income') {
                    $oldAcc = Account::find($oldAccountId);
                    if ($oldAcc) $oldAcc->decrement('saldo_actual', $oldAmount);

                    $newAcc = Account::find($movement->account_id);
                    if ($newAcc) $newAcc->increment('saldo_actual', (float) $movement->amount);
                } elseif ($movement->type === 'expense') {
                    $oldAcc = Account::find($oldAccountId);
                    if ($oldAcc) $oldAcc->increment('saldo_actual', $oldAmount);

                    $newAcc = Account::find($movement->account_id);
                    if ($newAcc) $newAcc->decrement('saldo_actual', (float) $movement->amount);
                }
            }

            // Sincronizar con el modelo polimórfico de origen (movable)
            if ($movement->movable) {
                $movable = $movement->movable;
                
                // Caso 1: PaymentDistribution -> FinanceRecord
                if ($movement->movable_type === \App\Models\Finance\PaymentDistribution::class) {
                    $movable->amount = $amount;
                    if ($accountId) {
                        $movable->account_id = $accountId;
                    }
                    $movable->save();

                    if ($movable->financeRecord) {
                        $movable->financeRecord->update([
                            'description' => $movement->description,
                            'entry_date' => $movement->entry_date,
                            'amount' => $amount,
                            'work_order_number' => $request->work_order_number ?? $movable->financeRecord->work_order_number,
                            'invoice_number' => $request->invoice_number ?? $movable->financeRecord->invoice_number,
                        ]);
                    }
                }
                // Caso 2: FinanceRecord directo
                elseif ($movement->movable_type === \App\Models\Finance\FinanceRecord::class) {
                    $movable->update([
                        'description' => $movement->description,
                        'entry_date' => $movement->entry_date,
                        'amount' => $amount,
                        'account_id' => $accountId,
                        'work_order_number' => $request->work_order_number ?? $movable->work_order_number,
                        'invoice_number' => $request->invoice_number ?? $movable->invoice_number,
                    ]);
                }
                // Caso 3: Aporte de Capital
                elseif ($movement->movable_type === \App\Models\Partner\AporteCapital::class || $movement->movable_type === 'App\Models\AporteCapital') {
                    $movable->monto = $amount;
                    $movable->descripcion = $movement->description;
                    $movable->fecha_aporte = $movement->entry_date;
                    if ($accountId) {
                        $movable->cuenta_id = $accountId;
                    }
                    $movable->save();
                }
                // Caso 4: Pagos o Anticipos de Empleado
                elseif (str_contains((string)$movement->movable_type, 'EmployeePayment')) {
                    $movable->amount = $amount;
                    if (isset($movable->payment_date)) $movable->payment_date = $movement->entry_date;
                    if ($accountId) $movable->account_id = $accountId;
                    $movable->save();
                }
                elseif (str_contains((string)$movement->movable_type, 'EmployeeAdvance')) {
                    $movable->amount = $amount;
                    if (isset($movable->advance_date)) $movable->advance_date = $movement->entry_date;
                    if ($accountId) $movable->account_id = $accountId;
                    $movable->save();
                }
            }

            // Procesar adjuntos (comprobantes / recibos)
            if ($request->hasFile('receipts')) {
                foreach ($request->file('receipts') as $file) {
                    if ($file->isValid()) {
                        $path = $file->store('attachments/movements', 'public');
                        $movement->attachments()->create([
                            'file_name' => basename($path),
                            'original_name' => $file->getClientOriginalName(),
                            'file_path' => $path,
                            'mime_type' => $file->getMimeType(),
                            'file_size' => $file->getSize(),
                            'type' => 'receipt',
                        ]);
                    }
                }
            }

            \Illuminate\Support\Facades\DB::commit();

            return response()->json([
                'status' => 200,
                'message' => 'Movimiento actualizado correctamente',
                'movement' => $movement,
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            Log::error('Error actualizando movimiento: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => 'Error al actualizar el movimiento: ' . $e->getMessage()
            ], 500);
        }
    }

    public function deleteMovement(int $id)
    {
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
                $movement = FinancialMovement::with(['movable'])->lockForUpdate()->findOrFail($id);
                $consolidationService = app(MovementConsolidationService::class);

                // Si es una venta con pago mixto (múltiples tramos), revertir y eliminar TODOS los tramos atómicamente
                if ($consolidationService->isConsolidatableSaleIncome($movement)) {
                    $legs = FinancialMovement::where('type', 'income')
                        ->where('movable_type', $movement->movable_type)
                        ->where('movable_id', $movement->movable_id)
                        ->lockForUpdate()
                        ->get();

                    $financeRecordIds = [];
                    foreach ($legs as $leg) {
                        if ($leg->account_id) {
                            $acc = Account::lockForUpdate()->find($leg->account_id);
                            if ($acc) {
                                $acc->decrement('saldo_actual', (float) $leg->amount);
                            }
                        }
                        if (is_array($leg->metadata) && !empty($leg->metadata['finance_record_id'])) {
                            $financeRecordIds[] = (int) $leg->metadata['finance_record_id'];
                        }
                    }

                    $financeRecordIds = array_values(array_unique($financeRecordIds));
                    if (!empty($financeRecordIds)) {
                        \App\Models\Finance\PaymentDistribution::whereIn('finance_record_id', $financeRecordIds)
                            ->where(function ($q) {
                                $q->whereNull('is_advance')->orWhere('is_advance', false);
                            })
                            ->delete();
                        \App\Models\Finance\FinanceRecord::whereIn('id', $financeRecordIds)->delete();
                    }

                    FinancialMovement::whereIn('id', $legs->pluck('id')->all())->delete();

                    return;
                }

                $amount = (float) $movement->amount;

                // 1. Revertir impacto contable en accounts.saldo_actual
                if ($movement->type === 'income' && $movement->account_id) {
                    $acc = Account::lockForUpdate()->find($movement->account_id);
                    if ($acc) {
                        $acc->decrement('saldo_actual', $amount);
                    }
                } elseif ($movement->type === 'expense' && $movement->account_id) {
                    $acc = Account::lockForUpdate()->find($movement->account_id);
                    if ($acc) {
                        $acc->increment('saldo_actual', $amount);
                    }
                } elseif ($movement->type === 'transfer') {
                    $meta = is_array($movement->metadata) ? $movement->metadata : [];
                    $fromId = $movement->movable?->from_account_id ?? ($meta['from_account'] ?? $movement->account_id);
                    $toId = $movement->movable?->to_account_id ?? ($meta['to_account'] ?? $meta['to_account_id'] ?? null);

                    if ($fromId) {
                        $fromAcc = Account::lockForUpdate()->find($fromId);
                        if ($fromAcc) {
                            $fromAcc->increment('saldo_actual', $amount);
                        }
                    }
                    if ($toId) {
                        $toAcc = Account::lockForUpdate()->find($toId);
                        if ($toAcc) {
                            $toAcc->decrement('saldo_actual', $amount);
                        }
                    }
                }

                // 2. Eliminar o limpiar el modelo polimórfico de origen
                if ($movement->movable) {
                    $movable = $movement->movable;
                    if ($movement->movable_type === \App\Models\Finance\PaymentDistribution::class || str_contains((string) $movement->movable_type, 'PaymentDistribution')) {
                        $fr = $movable->financeRecord;
                        $movable->delete();
                        if ($fr) {
                            $remaining = $fr->paymentDistributions()->sum('amount');
                            if ($fr->paymentDistributions()->count() === 0) {
                                $fr->delete();
                            } else {
                                $fr->update(['amount' => $remaining]);
                            }
                        }
                    } elseif ($movement->movable_type === \App\Models\Finance\FinanceRecord::class || str_contains((string) $movement->movable_type, 'FinanceRecord')) {
                        $movable->paymentDistributions()->delete();
                        $movable->delete();
                    } elseif ($movement->movable_type === \App\Models\Partner\AporteCapital::class || $movement->movable_type === 'App\Models\AporteCapital') {
                        $movable->delete();
                    } elseif ($movement->movable_type === \App\Models\Finance\InternalTransfer::class || str_contains((string) $movement->movable_type, 'InternalTransfer')) {
                        $frOut = \App\Models\Finance\FinanceRecord::where('invoice_number', 'TRANSFER-OUT-' . $movable->id)->first();
                        if ($frOut) {
                            $frOut->paymentDistributions()->delete();
                            $frOut->delete();
                        }
                        $frIn = \App\Models\Finance\FinanceRecord::where('invoice_number', 'TRANSFER-IN-' . $movable->id)->first();
                        if ($frIn) {
                            $frIn->paymentDistributions()->delete();
                            $frIn->delete();
                        }
                        FinancialMovement::where('movable_type', $movement->movable_type)
                            ->where('movable_id', $movable->id)
                            ->where('id', '!=', $movement->id)
                            ->delete();
                        $movable->delete();
                    } elseif (str_contains((string) $movement->movable_type, 'EmployeePayment')) {
                        $frEmp = \App\Models\Finance\FinanceRecord::where('invoice_number', 'PAGO-EMP-' . $movable->id)->first();
                        if ($frEmp) {
                            $frEmp->paymentDistributions()->delete();
                            $frEmp->delete();
                        }
                        $movable->delete();
                    } elseif (str_contains((string) $movement->movable_type, 'EmployeeAdvance')) {
                        $frAdv = \App\Models\Finance\FinanceRecord::where('invoice_number', 'ADELANTO-EMP-' . $movable->id)->first();
                        if ($frAdv) {
                            $frAdv->paymentDistributions()->delete();
                            $frAdv->delete();
                        }
                        $movable->delete();
                    }
                }

                $movement->delete();
            });

            return response()->json([
                'status' => 200,
                'message' => 'Movimiento eliminado y saldo revertido correctamente'
            ]);
        } catch (\Exception $e) {
            Log::error('Error eliminando movimiento: ' . $e->getMessage());
            return response()->json([
                'status' => 500,
                'message' => 'Error al eliminar el movimiento: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Búsqueda universal de movimientos financieros por número de factura/nota de venta,
     * número de orden de trabajo (OT), clave SRI, cédula/RUC, nombre de cliente/proveedor/socio/técnico,
     * placa o datos del vehículo, repuestos/servicios, cuenta bancaria, monto o descripción.
     */
    protected function applyUniversalMovementSearch($query, string $rawSearch): void
    {
        $trimmed = trim($rawSearch);
        if ($trimmed === '') {
            return;
        }

        // Si el usuario escribe un prefijo como "OT #000001682", "OT-000001682", "Factura #000001698", normalizarlo a un término limpio
        $normalizedDoc = preg_replace('/^(?:OT|ORDEN(?:\s+DE\s+TRABAJO)?|FACTURA|FAC|NOTA\s+DE\s+VENTA|NV|COTIZACION|COTIZACIÓN|COT|TRANS)[\s#\-:]+/iu', '', $trimmed);
        $normalizedDoc = ltrim(trim((string) $normalizedDoc), '#');

        // Si tras quitar el prefijo queda un código sin espacios (ej. "000001682" o "001-001-000001698"), buscar como un único término
        if ($normalizedDoc !== '' && !preg_match('/\s/u', $normalizedDoc)) {
            $this->applySingleTermMovementSearch($query, $normalizedDoc, $trimmed);
            return;
        }

        // Búsqueda multi-palabra (ej. "Juan Perez", "Amortiguador Mazda", "Marco Chinche"): cada palabra debe coincidir en algún campo del movimiento
        $tokens = array_values(array_filter(preg_split('/\s+/u', $trimmed) ?: [], function ($t) {
            return mb_strlen(trim($t), 'UTF-8') >= 1;
        }));

        // Limitar a 4 palabras para mantener excelente rendimiento en SQL
        $tokens = array_slice($tokens, 0, 4);

        foreach ($tokens as $token) {
            $this->applySingleTermMovementSearch($query, $token, $trimmed);
        }
    }

    protected function applySingleTermMovementSearch($query, string $term, string $fullRaw): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        // Variantes inteligentes para códigos de documento, placas y montos
        $docVariants = [$term];

        $strippedPrefix = ltrim((string) preg_replace('/^(?:OT|FAC|NV|COT|TRANS)[\s#\-:]*/iu', '', $term), '#');
        if ($strippedPrefix !== '' && $strippedPrefix !== $term) {
            $docVariants[] = $strippedPrefix;
        }

        // Formato SRI completo "001-001-000001698" -> extraer secuencial "000001698"
        if (preg_match('/^\d{3}-\d{3}-(\d+)$/', $strippedPrefix, $m)) {
            $docVariants[] = $m[1];
        }

        $docVariants = array_values(array_unique(array_filter($docVariants)));

        $cleanPlate = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $term));
        $cleanAmount = str_replace(['$', ' '], '', str_replace(',', '.', $term));
        $isNumericLike = is_numeric($cleanAmount);

        $query->where(function ($q) use ($term, $docVariants, $cleanPlate, $cleanAmount, $isNumericLike) {
            // 1. Campos directos del movimiento y metadata JSON
            foreach ($docVariants as $variant) {
                $q->orWhere('description', 'like', "%{$variant}%")
                  ->orWhereRaw('CAST(metadata AS CHAR) LIKE ?', ["%{$variant}%"]);
            }

            if ($isNumericLike) {
                $q->orWhere('amount', 'like', "%{$cleanAmount}%");
            }

            // 2. Cuenta bancaria / caja asociada
            $q->orWhereHas('account', function ($accQ) use ($term) {
                $accQ->where('name', 'like', "%{$term}%")
                     ->orWhere('bank_name', 'like', "%{$term}%")
                     ->orWhere('code', 'like', "%{$term}%");
            });

            // 3. Ventas / Facturas / Notas de Venta
            $q->orWhereHasMorph('movable', [\App\Models\Sales\Sale::class], function ($sQ) use ($term, $docVariants, $cleanPlate) {
                $sQ->where(function ($inner) use ($term, $docVariants, $cleanPlate) {
                    foreach ($docVariants as $variant) {
                        $inner->orWhere('document_number', 'like', "%{$variant}%")
                              ->orWhere('work_order_number', 'like', "%{$variant}%")
                              ->orWhere('sri_access_key', 'like', "%{$variant}%");
                    }

                    $inner->orWhere('observations', 'like', "%{$term}%")
                          ->orWhere('payment_method', 'like', "%{$term}%")
                          ->orWhereHas('client', function ($cQ) use ($term) {
                              $cQ->where('name', 'like', "%{$term}%")
                                 ->orWhere('surname', 'like', "%{$term}%")
                                 ->orWhere('full_name', 'like', "%{$term}%")
                                 ->orWhereRaw("CONCAT_WS(' ', name, surname) LIKE ?", ["%{$term}%"])
                                 ->orWhere('n_document', 'like', "%{$term}%")
                                 ->orWhere('phone', 'like', "%{$term}%")
                                 ->orWhere('email', 'like', "%{$term}%");
                          })
                          ->orWhereHas('vehicle', function ($vQ) use ($term, $cleanPlate) {
                              $vQ->where('license_plate', 'like', "%{$term}%")
                                 ->orWhere('brand', 'like', "%{$term}%")
                                 ->orWhere('model', 'like', "%{$term}%")
                                 ->orWhere('year', 'like', "%{$term}%")
                                 ->orWhere('color', 'like', "%{$term}%")
                                 ->orWhere('description', 'like', "%{$term}%");
                              if ($cleanPlate !== '') {
                                  $vQ->orWhereRaw("REPLACE(REPLACE(license_plate, '-', ''), ' ', '') LIKE ?", ["%{$cleanPlate}%"]);
                              }
                          })
                          ->orWhereHas('workOrder', function ($woQ) use ($term, $docVariants) {
                              $woQ->where(function ($wSub) use ($term, $docVariants) {
                                  foreach ($docVariants as $variant) {
                                      $wSub->orWhere('number', 'like', "%{$variant}%");
                                  }
                                  $wSub->orWhere('observations', 'like', "%{$term}%")
                                       ->orWhere('diagnostic', 'like', "%{$term}%")
                                       ->orWhereHas('technicians', function ($tQ) use ($term) {
                                           $tQ->where('first_name', 'like', "%{$term}%")
                                              ->orWhere('last_name', 'like', "%{$term}%")
                                              ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"])
                                              ->orWhere('identification', 'like', "%{$term}%");
                                       })
                                       ->orWhereHas('items', function ($wiQ) use ($term) {
                                           $wiQ->where('description', 'like', "%{$term}%")
                                               ->orWhereHas('product', function ($pQ) use ($term) {
                                                   $pQ->where('description', 'like', "%{$term}%")
                                                      ->orWhere('sku', 'like', "%{$term}%")
                                                      ->orWhere('code_aux', 'like', "%{$term}%")
                                                      ->orWhere('brand', 'like', "%{$term}%");
                                               });
                                       });
                              });
                          })
                          ->orWhereHas('details', function ($dQ) use ($term) {
                              $dQ->where('description', 'like', "%{$term}%")
                                 ->orWhereHas('product', function ($pQ) use ($term) {
                                     $pQ->where('description', 'like', "%{$term}%")
                                        ->orWhere('sku', 'like', "%{$term}%")
                                        ->orWhere('code_aux', 'like', "%{$term}%")
                                        ->orWhere('brand', 'like', "%{$term}%")
                                        ->orWhere('uses', 'like', "%{$term}%");
                                 });
                          });
                });
            });

            // 4. Órdenes de Trabajo (Anticipos / Abonos OT)
            $q->orWhereHasMorph('movable', [\App\Models\WorkOrder\WorkOrder::class], function ($woQ) use ($term, $docVariants, $cleanPlate) {
                $woQ->where(function ($inner) use ($term, $docVariants, $cleanPlate) {
                    foreach ($docVariants as $variant) {
                        $inner->orWhere('number', 'like', "%{$variant}%");
                    }

                    $inner->orWhere('observations', 'like', "%{$term}%")
                          ->orWhere('diagnostic', 'like', "%{$term}%")
                          ->orWhereHas('sale', function ($sQ) use ($docVariants) {
                              $sQ->where(function ($sSub) use ($docVariants) {
                                  foreach ($docVariants as $variant) {
                                      $sSub->orWhere('document_number', 'like', "%{$variant}%")
                                           ->orWhere('sri_access_key', 'like', "%{$variant}%");
                                  }
                              });
                          })
                          ->orWhereHas('client', function ($cQ) use ($term) {
                              $cQ->where('name', 'like', "%{$term}%")
                                 ->orWhere('surname', 'like', "%{$term}%")
                                 ->orWhere('full_name', 'like', "%{$term}%")
                                 ->orWhereRaw("CONCAT_WS(' ', name, surname) LIKE ?", ["%{$term}%"])
                                 ->orWhere('n_document', 'like', "%{$term}%")
                                 ->orWhere('phone', 'like', "%{$term}%");
                          })
                          ->orWhereHas('vehicle', function ($vQ) use ($term, $cleanPlate) {
                              $vQ->where('license_plate', 'like', "%{$term}%")
                                 ->orWhere('brand', 'like', "%{$term}%")
                                 ->orWhere('model', 'like', "%{$term}%");
                              if ($cleanPlate !== '') {
                                  $vQ->orWhereRaw("REPLACE(REPLACE(license_plate, '-', ''), ' ', '') LIKE ?", ["%{$cleanPlate}%"]);
                              }
                          })
                          ->orWhereHas('items', function ($wiQ) use ($term) {
                              $wiQ->where('description', 'like', "%{$term}%")
                                  ->orWhereHas('product', function ($pQ) use ($term) {
                                      $pQ->where('description', 'like', "%{$term}%")
                                         ->orWhere('sku', 'like', "%{$term}%")
                                         ->orWhere('code_aux', 'like', "%{$term}%")
                                         ->orWhere('brand', 'like', "%{$term}%");
                                  });
                          })
                          ->orWhereHas('technicians', function ($tQ) use ($term) {
                              $tQ->where('first_name', 'like', "%{$term}%")
                                 ->orWhere('last_name', 'like', "%{$term}%")
                                 ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"])
                                 ->orWhere('identification', 'like', "%{$term}%");
                          });
                });
            });

            // 5. Distribuciones de Pago (Compras a Proveedores, Gastos, Ingresos manuales)
            $q->orWhereHasMorph('movable', [\App\Models\Finance\PaymentDistribution::class], function ($pdQ) use ($term, $docVariants, $cleanPlate) {
                $pdQ->whereHas('financeRecord', function ($frQ) use ($term, $docVariants, $cleanPlate) {
                    $this->applyFinanceRecordSearch($frQ, $term, $docVariants, $cleanPlate);
                });
            });

            // 6. Registros Financieros directos
            $q->orWhereHasMorph('movable', [\App\Models\Finance\FinanceRecord::class], function ($frQ) use ($term, $docVariants, $cleanPlate) {
                $this->applyFinanceRecordSearch($frQ, $term, $docVariants, $cleanPlate);
            });

            // 7. Devoluciones / Notas de Crédito
            $q->orWhereHasMorph('movable', [\App\Models\Sales\ProductReturn::class], function ($prQ) use ($term, $docVariants, $cleanPlate) {
                $prQ->where(function ($inner) use ($term, $docVariants, $cleanPlate) {
                    foreach ($docVariants as $variant) {
                        $inner->orWhere('return_number', 'like', "%{$variant}%");
                    }
                    $inner->orWhere('reason', 'like', "%{$term}%")
                          ->orWhereHas('sale', function ($sQ) use ($term, $docVariants, $cleanPlate) {
                              $sQ->where(function ($sSub) use ($term, $docVariants, $cleanPlate) {
                                  foreach ($docVariants as $variant) {
                                      $sSub->orWhere('document_number', 'like', "%{$variant}%")
                                           ->orWhere('work_order_number', 'like', "%{$variant}%");
                                  }
                                  $sSub->orWhereHas('client', function ($cQ) use ($term) {
                                      $cQ->where('name', 'like', "%{$term}%")
                                         ->orWhere('surname', 'like', "%{$term}%")
                                         ->orWhere('full_name', 'like', "%{$term}%")
                                         ->orWhere('n_document', 'like', "%{$term}%");
                                  })->orWhereHas('vehicle', function ($vQ) use ($term, $cleanPlate) {
                                      $vQ->where('license_plate', 'like', "%{$term}%");
                                      if ($cleanPlate !== '') {
                                          $vQ->orWhereRaw("REPLACE(REPLACE(license_plate, '-', ''), ' ', '') LIKE ?", ["%{$cleanPlate}%"]);
                                      }
                                  });
                              });
                          });
                });
            });

            // 8. Aportes de Socios
            $q->orWhereHasMorph('movable', [\App\Models\Partner\AporteCapital::class], function ($apQ) use ($term) {
                $apQ->where('descripcion', 'like', "%{$term}%")
                    ->orWhereHas('partner', function ($pQ) use ($term) {
                        $pQ->where('name', 'like', "%{$term}%")
                           ->orWhere('identification', 'like', "%{$term}%")
                           ->orWhere('phone', 'like', "%{$term}%");
                    });
            });

            // 9. Transferencias Internas
            $q->orWhereHasMorph('movable', [\App\Models\Finance\InternalTransfer::class], function ($trQ) use ($term, $docVariants) {
                $trQ->where(function ($inner) use ($term, $docVariants) {
                    foreach ($docVariants as $variant) {
                        $inner->orWhere('reference_number', 'like', "%{$variant}%");
                    }
                    $inner->orWhere('description', 'like', "%{$term}%")
                          ->orWhereHas('sourceAccount', fn ($a) => $a->where('name', 'like', "%{$term}%"))
                          ->orWhereHas('destinationAccount', fn ($a) => $a->where('name', 'like', "%{$term}%"));
                });
            });

            // 10. Pagos y Adelantos a Empleados
            $q->orWhereHasMorph('movable', [\App\Models\Employee\EmployeePayment::class], function ($epQ) use ($term) {
                $epQ->where('description', 'like', "%{$term}%")
                    ->orWhere('reference', 'like', "%{$term}%")
                    ->orWhereHas('employee', function ($eQ) use ($term) {
                        $eQ->where('first_name', 'like', "%{$term}%")
                           ->orWhere('last_name', 'like', "%{$term}%")
                           ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"])
                           ->orWhere('identification', 'like', "%{$term}%");
                    });
            });

            $q->orWhereHasMorph('movable', [\App\Models\Employee\EmployeeAdvance::class], function ($eaQ) use ($term) {
                $eaQ->where('description', 'like', "%{$term}%")
                    ->orWhere('reason', 'like', "%{$term}%")
                    ->orWhereHas('employee', function ($eQ) use ($term) {
                        $eQ->where('first_name', 'like', "%{$term}%")
                           ->orWhere('last_name', 'like', "%{$term}%")
                           ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$term}%"])
                           ->orWhere('identification', 'like', "%{$term}%");
                    });
            });
        });
    }

    /**
     * Sub-filtro para FinanceRecord incluyendo facturas de compra (proveedores, RUC, ítems/repuestos)
     * y órdenes de trabajo vinculadas por número.
     */
    protected function applyFinanceRecordSearch($frQ, string $term, array $docVariants, string $cleanPlate): void
    {
        $frQ->where(function ($inner) use ($term, $docVariants, $cleanPlate) {
            foreach ($docVariants as $variant) {
                $inner->orWhere('work_order_number', 'like', "%{$variant}%")
                      ->orWhere('invoice_number', 'like', "%{$variant}%");
            }
            $inner->orWhere('description', 'like', "%{$term}%");

            // Buscar en Facturas de Compra (proveedor, RUC, clave de acceso, repuestos/ítems)
            $inner->orWhereExists(function ($invSub) use ($term, $docVariants) {
                $invSub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('invoices')
                    ->leftJoin('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
                    ->leftJoin('invoice_items', 'invoice_items.invoice_id', '=', 'invoices.id')
                    ->whereColumn('invoices.invoice_number', 'finance_records.invoice_number')
                    ->where(function ($iq) use ($term, $docVariants) {
                        foreach ($docVariants as $variant) {
                            $iq->orWhere('invoices.invoice_number', 'like', "%{$variant}%")
                               ->orWhere('invoices.access_key', 'like', "%{$variant}%");
                        }
                        $iq->orWhere('suppliers.name', 'like', "%{$term}%")
                           ->orWhere('suppliers.ruc', 'like', "%{$term}%")
                           ->orWhere('suppliers.tax_id', 'like', "%{$term}%")
                           ->orWhere('invoice_items.description', 'like', "%{$term}%")
                           ->orWhere('invoice_items.code', 'like', "%{$term}%")
                           ->orWhere('invoice_items.brand', 'like', "%{$term}%");
                    });
            });

            // Buscar en Órdenes de Trabajo vinculadas por work_order_number (cliente, cédula, placa, vehículo)
            $inner->orWhereExists(function ($woSub) use ($term, $docVariants, $cleanPlate) {
                $woSub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('work_orders')
                    ->leftJoin('clients', 'clients.id', '=', 'work_orders.client_id')
                    ->leftJoin('vehicles', 'vehicles.id', '=', 'work_orders.vehicle_id')
                    ->whereColumn('work_orders.number', 'finance_records.work_order_number')
                    ->where(function ($wq) use ($term, $docVariants, $cleanPlate) {
                        foreach ($docVariants as $variant) {
                            $wq->orWhere('work_orders.number', 'like', "%{$variant}%");
                        }
                        $wq->orWhere('clients.name', 'like', "%{$term}%")
                           ->orWhere('clients.surname', 'like', "%{$term}%")
                           ->orWhere('clients.full_name', 'like', "%{$term}%")
                           ->orWhere('clients.n_document', 'like', "%{$term}%")
                           ->orWhere('vehicles.license_plate', 'like', "%{$term}%")
                           ->orWhere('vehicles.brand', 'like', "%{$term}%")
                           ->orWhere('vehicles.model', 'like', "%{$term}%");
                        if ($cleanPlate !== '') {
                            $wq->orWhereRaw("REPLACE(REPLACE(vehicles.license_plate, '-', ''), ' ', '') LIKE ?", ["%{$cleanPlate}%"]);
                        }
                    });
            });
        });
    }
}
