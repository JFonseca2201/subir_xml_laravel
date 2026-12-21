<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Sales\Sale;
use App\Models\Sales\ProductReturn;
use App\Models\Product\Product as ModelsProduct;
use App\Models\Finance\FinanceRecord;
use App\Models\Finance\PaymentDistribution;
use App\Models\Finance\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class ProductReturnController extends Controller
{
    /**
     * Display a listing of returns.
     */
    public function index(Request $request)
    {
        try {
            $query = ProductReturn::with(['sale', 'user']);

            if ($request->has('search') && $request->search != '') {
                $searchTerm = $request->search;
                $query->where(function ($q) use ($searchTerm) {
                    $q->where('return_number', 'like', "%{$searchTerm}%")
                        ->orWhere('reason', 'like', "%{$searchTerm}%")
                        ->orWhereHas('sale', function ($subQ) use ($searchTerm) {
                            $subQ->where('document_number', 'like', "%{$searchTerm}%")
                                ->orWhereHas('client', function ($clientQ) use ($searchTerm) {
                                    $clientQ->where('name', 'like', "%{$searchTerm}%")
                                        ->orWhere('surname', 'like', "%{$searchTerm}%")
                                        ->orWhere('n_document', 'like', "%{$searchTerm}%");
                                });
                        });
                });
            }

            // Filtro por tipo de devolución (total / parcial)
            if ($request->filled('type') && $request->type !== 'all') {
                $query->where('type', $request->type);
            }

            // Filtro por rango de fechas
            if ($request->filled('start_date') && $request->filled('end_date')) {
                $query->whereBetween('created_at', [$request->start_date . ' 00:00:00', $request->end_date . ' 23:59:59']);
            } elseif ($request->filled('start_date')) {
                $query->where('created_at', '>=', $request->start_date . ' 00:00:00');
            } elseif ($request->filled('end_date')) {
                $query->where('created_at', '<=', $request->end_date . ' 23:59:59');
            }

            $returns = $query->orderBy('created_at', 'desc')->paginate((int) $request->get('per_page', 15));

            return response()->json([
                'success' => true,
                'data' => $returns
            ], 200);
        } catch (Exception $e) {
            Log::error('Error al obtener devoluciones: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener las devoluciones.',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Store a newly created return in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'sale_id' => 'required|exists:sales,id',
            'type' => 'required|in:total,partial',
            'reason' => 'required|string',
            'refund_amount' => 'required|numeric|min:0',
            'account_id' => 'nullable|exists:accounts,id', // Cuenta de donde sale el dinero si se devuelve en efectivo
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.price' => 'required|numeric',
        ]);

        $userId = auth()->id() ?? auth('sanctum')->id();
        if (!$userId) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado. Debe iniciar sesión para procesar devoluciones.',
            ], 401);
        }

        try {
            $sale = Sale::with('details')->findOrFail($request->sale_id);

            // Validar que no se devuelvan más items de los vendidos originalmente
            foreach ($request->items as $item) {
                // Buscar el item original por product_id y description
                $originalItem = $sale->details->first(function ($detail) use ($item) {
                    if (isset($item['product_id']) && $item['product_id']) {
                        return $detail->product_id == $item['product_id'];
                    }
                    return $detail->description == $item['description'];
                });

                if (!$originalItem) {
                    return response()->json([
                        'success' => false,
                        'message' => "El producto '{$item['description']}' no pertenece a esta venta."
                    ], 400);
                }

                if ($item['quantity'] > $originalItem->quantity) {
                    return response()->json([
                        'success' => false,
                        'message' => "La cantidad a devolver de '{$item['description']}' ({$item['quantity']}) excede la cantidad vendida ({$originalItem->quantity})."
                    ], 400);
                }
            }

            $productReturn = DB::transaction(function () use ($request, $sale, $userId) {

                // 1. Crear la Devolución con lock pesimista para evitar colisiones
                $lastReturn = ProductReturn::lockForUpdate()->latest('id')->first();
                $nextId = $lastReturn ? $lastReturn->id + 1 : 1;
                $returnNumber = 'DEV-' . str_pad($nextId, 4, '0', STR_PAD_LEFT);

                $return = ProductReturn::create([
                    'return_number' => $returnNumber,
                    'sale_id' => $sale->id,
                    'user_id' => $userId,
                    'type' => $request->type,
                    'refund_amount' => $request->refund_amount,
                    'reason' => $request->reason,
                ]);

                // 2. Registrar Detalles y Devolver Stock
                foreach ($request->items as $item) {
                    $itemTotal = $item['quantity'] * $item['price'];

                    $return->details()->create([
                        'product_id' => $item['product_id'] ?? null,
                        'description' => $item['description'] ?? 'Producto devuelto',
                        'quantity' => $item['quantity'],
                        'price' => $item['price'],
                        'total' => $itemTotal,
                    ]);

                    // Reincorporar stock al inventario de forma atómica
                    if (isset($item['product_id']) && $item['product_id']) {
                        ModelsProduct::where('id', $item['product_id'])->increment('stock', $item['quantity']);
                    }

                    // Remover o reducir el item de la venta original
                    $originalItem = $sale->details->first(function ($detail) use ($item) {
                        if (isset($item['product_id']) && $item['product_id']) {
                            return $detail->product_id == $item['product_id'];
                        }
                        return $detail->description == $item['description'];
                    });

                    if ($originalItem) {
                        // Calcular descuento proporcional a la cantidad que queda
                        $oldQuantity = $originalItem->quantity;
                        $newQuantity = $oldQuantity - $item['quantity'];

                        if ($newQuantity <= 0) {
                            $originalItem->delete();
                        } else {
                            $discountPerUnit = $originalItem->discount / $oldQuantity;
                            $originalItem->quantity = $newQuantity;
                            $originalItem->discount = $discountPerUnit * $newQuantity;
                            $originalItem->total = ($newQuantity * $originalItem->price) - $originalItem->discount;
                            $originalItem->save();
                        }
                    }
                }

                // Recalcular los totales de la venta original
                // Necesitamos volver a cargar los detalles frescos desde la BD porque algunos fueron borrados o actualizados
                $sale->load('details');

                $calculatedSubtotal = 0;
                $calculatedTax = 0;
                $calculatedTotal = 0;

                foreach ($sale->details as $detail) {
                    $itemGross = (float)$detail->total;
                    $rate = (float)($detail->tax_rate ?? 15.0);
                    if ($sale->document_type === 'invoice' && $rate > 0) {
                        $base = round($itemGross / (1 + ($rate / 100)), 2);
                        $tax = round($itemGross - $base, 2);
                    } else {
                        $base = $itemGross;
                        $tax = 0.00;
                    }
                    $calculatedSubtotal += $base;
                    $calculatedTax += $tax;
                    $calculatedTotal += $itemGross;
                }

                $sale->subtotal = round($calculatedSubtotal, 2);
                $sale->tax_amount = round($calculatedTax, 2);
                $sale->total = round($calculatedTotal, 2);

                // 3. Lógica Financiera atómica (Caja / Cuentas — soporta devoluciones de ventas con pago mixto)
                if ($request->refund_amount > 0) {
                    // Si la venta fue pagada o tiene abonos, retiramos el dinero de la(s) cuenta(s) correspondiente(s)
                    if (in_array($sale->payment_status, ['paid', 'partial'])) {
                        $refundRemaining = round((float) $request->refund_amount, 2);
                        $refundLegs = [];

                        if ($request->filled('account_id')) {
                            $acc = Account::lockForUpdate()->find($request->account_id);
                            $accId = $acc?->id ?? (Account::where('type', 'cash')->value('id') ?? Account::value('id') ?? 1);
                            $refundLegs[] = [
                                'account_id' => $accId,
                                'amount' => $refundRemaining,
                                'payment_method' => ($acc && $acc->type === 'cash') ? 'cash' : 'transfer',
                            ];
                        } else {
                            // Si no se especificó cuenta, distribuir la devolución sobre las cuentas originales de la venta
                            $saleDists = $sale->financeRecord?->paymentDistributions ?? collect();
                            if ($saleDists->count() > 0) {
                                foreach ($saleDists as $dist) {
                                    if ($refundRemaining <= 0) {
                                        break;
                                    }
                                    $take = min($refundRemaining, round((float) $dist->amount, 2));
                                    if ($take > 0) {
                                        $refundLegs[] = [
                                            'account_id' => $dist->account_id,
                                            'amount' => $take,
                                            'payment_method' => $dist->payment_method ?: 'cash',
                                        ];
                                        $refundRemaining = round($refundRemaining - $take, 2);
                                    }
                                }
                            }

                            if ($refundRemaining > 0) {
                                $defaultCashAccount = Account::lockForUpdate()->where('type', 'cash')->first() ?? Account::lockForUpdate()->first();
                                $refundLegs[] = [
                                    'account_id' => $defaultCashAccount?->id ?? 1,
                                    'amount' => $refundRemaining,
                                    'payment_method' => ($defaultCashAccount && $defaultCashAccount->type === 'cash') ? 'cash' : 'transfer',
                                ];
                            }
                        }

                        $primaryLeg = $refundLegs[0];

                        // Crear el registro de egreso (EXPENSE)
                        $financeRecord = FinanceRecord::create([
                            'entry_date' => now()->format('Y-m-d'),
                            'type' => FinanceRecord::TYPE_EXPENSE,
                            'account_id' => $primaryLeg['account_id'],
                            'payment_method' => count($refundLegs) > 1 ? 'mixto' : $primaryLeg['payment_method'],
                            'amount' => $request->refund_amount,
                            'work_order_number' => $sale->document_number,
                            'invoice_number' => $returnNumber,
                            'description' => 'Devolución de Venta: ' . $sale->document_number . ' - ' . $request->reason,
                            'user_id' => $userId,
                        ]);

                        foreach ($refundLegs as $leg) {
                            PaymentDistribution::create([
                                'finance_record_id' => $financeRecord->id,
                                'account_id' => $leg['account_id'],
                                'amount' => $leg['amount'],
                                'payment_method' => $leg['payment_method'],
                            ]);

                            $account = Account::lockForUpdate()->find($leg['account_id']);
                            if ($account) {
                                $account->updateBalance($leg['amount'], FinanceRecord::TYPE_EXPENSE);
                            }

                            if (method_exists($return, 'registerMovement')) {
                                $return->registerMovement(
                                    $leg['account_id'],
                                    'expense',
                                    $leg['amount'],
                                    'Devolución de Venta: ' . $sale->document_number,
                                    now()->format('Y-m-d'),
                                    [
                                        'document_number' => $returnNumber,
                                        'invoice_number' => $sale->document_number,
                                        'sale_id' => $sale->id,
                                        'finance_record_id' => $financeRecord->id,
                                        'payment_method' => $leg['payment_method'],
                                    ]
                                );
                            }
                        }
                    }
                }

                // 4. Marcar la venta como que tiene devoluciones
                $sale->has_returns = true;
                $sale->save();

                return $return;
            });

            return response()->json([
                'success' => true,
                'message' => 'La devolución se ha procesado correctamente.',
                'data' => $productReturn->load('details')
            ], 201);

        } catch (Exception $e) {
            Log::error('Error al procesar devolución: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar la devolución.',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Display the specified return.
     */
    public function show($id)
    {
        try {
            $return = ProductReturn::with(['details.product', 'sale', 'user'])->find((int) $id);

            if (!$return) {
                return response()->json([
                    'success' => false,
                    'message' => 'El registro de devolución no existe.'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $return
            ], 200);
        } catch (Exception $e) {
            Log::error('Error al obtener detalle de devolución: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener el detalle de la devolución.',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Remove the specified return from storage.
     */
    public function destroy($id)
    {
        try {
            $return = ProductReturn::findOrFail((int) $id);
            $return->delete();

            return response()->json([
                'success' => true,
                'message' => 'Devolución eliminada exitosamente.'
            ], 200);
        } catch (Exception $e) {
            Log::error('Error al eliminar devolución: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar la devolución.',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }
}
