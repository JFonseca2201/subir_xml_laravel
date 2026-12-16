<?php

namespace App\Http\Controllers\Api\Finance\CajaDiaria;

use App\Http\Controllers\Controller;
use App\Models\Finance\Account;
use App\Models\Finance\CajaDiaria\DailyCashCount;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DailyCashCountController extends Controller
{
    private const BILL_DENOMINATIONS = ['100', '50', '20', '10', '5', '1'];
    private const COIN_DENOMINATIONS = ['1.00', '0.50', '0.25', '0.10', '0.05', '0.01'];

    /**
     * Convierte un monto monetario a centavos enteros para evitar imprecisiones de punto flotante.
     */
    private function toCents($value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    /**
     * Convierte centavos enteros de vuelta a número decimal exacto a 2 decimales.
     */
    private function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /**
     * Normaliza el desglose de billetes y monedas asegurando claves consistentes y cantidades enteras >= 0.
     */
    private function normalizeCashDetails(?array $details): ?array
    {
        if (!is_array($details)) {
            return null;
        }

        $rawBills = is_array($details['bills'] ?? null) ? $details['bills'] : [];
        $rawCoins = is_array($details['coins'] ?? null) ? $details['coins'] : [];

        $bills = [];
        foreach (self::BILL_DENOMINATIONS as $denom) {
            $qty = $rawBills[$denom] ?? $rawBills[(int) $denom] ?? 0;
            $bills[$denom] = max(0, (int) $qty);
        }

        $coins = [];
        foreach (self::COIN_DENOMINATIONS as $denom) {
            $floatKey = (string) ((float) $denom); // ej. '1.00' -> '1', '0.50' -> '0.5', '0.10' -> '0.1'
            $qty = $rawCoins[$denom] ?? $rawCoins[$floatKey] ?? 0;
            $coins[$denom] = max(0, (int) $qty);
        }

        return [
            'bills' => $bills,
            'coins' => $coins,
        ];
    }

    /**
     * Calcula el total en centavos enteros de un desglose de billetes y monedas.
     */
    private function calculateCashDetailsCents(?array $details): int
    {
        if (!is_array($details)) {
            return 0;
        }

        $totalCents = 0;

        if (isset($details['bills']) && is_array($details['bills'])) {
            foreach ($details['bills'] as $denomination => $quantity) {
                $qty = max(0, (int) $quantity);
                $totalCents += $this->toCents($denomination) * $qty;
            }
        }

        if (isset($details['coins']) && is_array($details['coins'])) {
            foreach ($details['coins'] as $denomination => $quantity) {
                $qty = max(0, (int) $quantity);
                $totalCents += $this->toCents($denomination) * $qty;
            }
        }

        return $totalCents;
    }

    /**
     * Obtener el estado del día actual y el arrastre del día anterior
     */
    public function getStatusByDate(Request $request)
    {
        $date = $request->query('date', Carbon::today()->format('Y-m-d'));
        $carbonDate = Carbon::parse($date);

        // 1. Buscamos si ya se registró el conteo de esta fecha
        $currentCount = DailyCashCount::where('count_date', $date)->first();

        // 2. Buscamos el conteo inmediatamente anterior para heredar los saldos iniciales (arrastre real)
        $previousCount = DailyCashCount::where('count_date', '<', $date)
            ->orderBy('count_date', 'desc')
            ->first();

        // 3. Buscamos el último conteo absoluto registrado en el sistema
        $latestOverallCount = DailyCashCount::with('user:id,name')
            ->orderBy('count_date', 'desc')
            ->first();

        // Traer los balances teóricos actuales de las cuentas correspondientes de forma resiliente y precisa
        $acc1 = Account::where('id', 1)->first()
            ?: Account::where('code', 'CAJA_CHICA')->first()
            ?: Account::where('type', 'cash')->first()
            ?: Account::where('name', 'like', '%caja%')->first();

        $acc2 = Account::where('id', 2)->first()
            ?: Account::where('code', 'BPICH')->first()
            ?: Account::where('name', 'like', '%pichincha%')->first()
            ?: Account::where('bank_name', 'like', '%pichincha%')->first();

        $acc3 = Account::where('id', 3)->first()
            ?: Account::where('code', 'BGA')->first()
            ?: Account::where('name', 'like', '%guayaquil%')->first()
            ?: Account::where('bank_name', 'like', '%guayaquil%')->first();

        $sysCashCents = $this->toCents($acc1 ? ($acc1->fresh()->saldo_actual ?? $acc1->current_balance) : 0);
        $sysPichCents = $this->toCents($acc2 ? ($acc2->fresh()->saldo_actual ?? $acc2->current_balance) : 0);
        $sysGuayCents = $this->toCents($acc3 ? ($acc3->fresh()->saldo_actual ?? $acc3->current_balance) : 0);
        $sysTotalCents = $sysCashCents + $sysPichCents + $sysGuayCents;

        // Arrastre real del cierre anterior (en centavos enteros, respetando centavos contados)
        $prevCashDetails = $previousCount ? $this->normalizeCashDetails($previousCount->cash_details) : null;
        $initCashCents = $previousCount ? $this->toCents($previousCount->cash_total) : 0;
        if ($previousCount && $prevCashDetails !== null) {
            $detailsCents = $this->calculateCashDetailsCents($prevCashDetails);
            // Si el desglose tiene monedas/billetes reales y existió deriva flotante de centavo en cash_total, prevalece el conteo físico real
            if ($detailsCents > 0 && $initCashCents === 0) {
                $initCashCents = $detailsCents;
            }
        }
        $initPichCents = $previousCount ? $this->toCents($previousCount->pichincha_total) : 0;
        $initGuayCents = $previousCount ? $this->toCents($previousCount->guayaquil_total) : 0;
        $initTotalCents = $initCashCents + $initPichCents + $initGuayCents;

        // Calcular flujos del día específico (Ingresos y Egresos) registrados en el sistema en centavos
        $acc1Id = $acc1 ? $acc1->id : 1;
        $acc2Id = $acc2 ? $acc2->id : 2;
        $acc3Id = $acc3 ? $acc3->id : 3;

        $cashInCents = $this->toCents(DB::table('financial_movements')->where('account_id', $acc1Id)->where('type', 'income')->whereDate('entry_date', $date)->sum('amount'));
        $cashOutCents = $this->toCents(DB::table('financial_movements')->where('account_id', $acc1Id)->where('type', 'expense')->whereDate('entry_date', $date)->sum('amount'));

        $pichInCents = $this->toCents(DB::table('financial_movements')->where('account_id', $acc2Id)->where('type', 'income')->whereDate('entry_date', $date)->sum('amount'));
        $pichOutCents = $this->toCents(DB::table('financial_movements')->where('account_id', $acc2Id)->where('type', 'expense')->whereDate('entry_date', $date)->sum('amount'));

        $guayInCents = $this->toCents(DB::table('financial_movements')->where('account_id', $acc3Id)->where('type', 'income')->whereDate('entry_date', $date)->sum('amount'));
        $guayOutCents = $this->toCents(DB::table('financial_movements')->where('account_id', $acc3Id)->where('type', 'expense')->whereDate('entry_date', $date)->sum('amount'));

        // Función para calcular transferencias del día contemplando transfer_date y created_at
        $calcTransCents = function ($accountId, $isFrom) use ($date): int {
            $col = $isFrom ? 'from_account_id' : 'to_account_id';
            $sum = DB::table('internal_transfers')
                ->where($col, $accountId)
                ->where(function ($q) use ($date) {
                    $q->whereDate('transfer_date', $date)
                        ->orWhere(function ($sub) use ($date) {
                            $sub->whereNull('transfer_date')->whereDate('created_at', $date);
                        });
                })->sum('amount');

            return $this->toCents($sum);
        };

        $totCashInCents = $cashInCents + $calcTransCents($acc1Id, false);
        $totCashOutCents = $cashOutCents + $calcTransCents($acc1Id, true);

        $totPichInCents = $pichInCents + $calcTransCents($acc2Id, false);
        $totPichOutCents = $pichOutCents + $calcTransCents($acc2Id, true);

        $totGuayInCents = $guayInCents + $calcTransCents($acc3Id, false);
        $totGuayOutCents = $guayOutCents + $calcTransCents($acc3Id, true);

        // Saldos Teóricos esperados al cierre de esa fecha = Saldo Inicial + Ingresos - Egresos (en centavos exactos)
        $expCashCents = $initCashCents + $totCashInCents - $totCashOutCents;
        $expPichCents = $initPichCents + $totPichInCents - $totPichOutCents;
        $expGuayCents = $initGuayCents + $totGuayInCents - $totGuayOutCents;
        $expTotalCents = $expCashCents + $expPichCents + $expGuayCents;

        // Normalizar cash_details del registro actual si existe
        if ($currentCount && $currentCount->cash_details) {
            $currentCount->cash_details = $this->normalizeCashDetails($currentCount->cash_details);
        }

        // Traer todas las cuentas activas para sincronización completa
        $allAccounts = Account::where('is_active', true)->get()->map(function ($acc) {
            return [
                'id' => $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'type' => $acc->type,
                'bank_name' => $acc->bank_name,
                'saldo_actual' => $this->fromCents($this->toCents($acc->fresh()->saldo_actual ?? $acc->current_balance ?? 0)),
            ];
        });

        return response()->json([
            'success' => true,
            'date_formatted' => ucfirst($carbonDate->locale('es')->isoFormat('dddd DD [de] MMMM YYYY')),
            'already_counted' => !is_null($currentCount),
            'is_sealed' => $currentCount ? (bool) $currentCount->is_sealed : false,
            'current_data' => $currentCount,
            'initial_balances' => $previousCount ? [
                'cash' => $this->fromCents($initCashCents),
                'pichincha' => $this->fromCents($initPichCents),
                'guayaquil' => $this->fromCents($initGuayCents),
                'total' => $this->fromCents($initTotalCents),
                'origin_date' => $previousCount->count_date ? $previousCount->count_date->format('Y-m-d') : null,
                'cash_details' => $prevCashDetails,
            ] : [
                'cash' => 0.00,
                'pichincha' => 0.00,
                'guayaquil' => 0.00,
                'total' => 0.00,
                'origin_date' => null,
                'cash_details' => null,
            ],
            'daily_movements' => [
                'cash' => [
                    'income' => $this->fromCents($totCashInCents),
                    'expense' => $this->fromCents($totCashOutCents),
                    'net' => $this->fromCents($totCashInCents - $totCashOutCents),
                ],
                'pichincha' => [
                    'income' => $this->fromCents($totPichInCents),
                    'expense' => $this->fromCents($totPichOutCents),
                    'net' => $this->fromCents($totPichInCents - $totPichOutCents),
                ],
                'guayaquil' => [
                    'income' => $this->fromCents($totGuayInCents),
                    'expense' => $this->fromCents($totGuayOutCents),
                    'net' => $this->fromCents($totGuayInCents - $totGuayOutCents),
                ],
            ],
            'expected_balances' => [
                'cash' => $this->fromCents($expCashCents),
                'pichincha' => $this->fromCents($expPichCents),
                'guayaquil' => $this->fromCents($expGuayCents),
                'total' => $this->fromCents($expTotalCents),
            ],
            'latest_overall_count' => $latestOverallCount ? [
                'id' => $latestOverallCount->id,
                'count_date' => $latestOverallCount->count_date ? $latestOverallCount->count_date->format('Y-m-d') : null,
                'date_formatted' => $latestOverallCount->count_date ? ucfirst($latestOverallCount->count_date->locale('es')->isoFormat('dddd DD [de] MMMM YYYY')) : null,
                'cash_total' => $this->fromCents($this->toCents($latestOverallCount->cash_total)),
                'pichincha_total' => $this->fromCents($this->toCents($latestOverallCount->pichincha_total)),
                'guayaquil_total' => $this->fromCents($this->toCents($latestOverallCount->guayaquil_total)),
                'grand_total' => $this->fromCents($this->toCents($latestOverallCount->grand_total)),
                'is_sealed' => (bool) $latestOverallCount->is_sealed,
                'observations' => $latestOverallCount->observations,
                'user_name' => $latestOverallCount->user ? $latestOverallCount->user->name : 'N/A',
                'created_at' => $latestOverallCount->created_at ? $latestOverallCount->created_at->format('d/m/Y H:i') : null,
            ] : null,
            'system_balances' => [
                'cash' => $this->fromCents($sysCashCents),
                'pichincha' => $this->fromCents($sysPichCents),
                'guayaquil' => $this->fromCents($sysGuayCents),
                'total' => $this->fromCents($sysTotalCents),
            ],
            'accounts' => $allAccounts,
        ])
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Listado histórico y búsqueda de arqueos/cuadres realizados
     */
    public function history(Request $request)
    {
        $query = DailyCashCount::with('user:id,name')->orderBy('count_date', 'desc');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('count_date', 'like', "%{$search}%")
                    ->orWhere('observations', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($u) use ($search) {
                        $u->where('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('start_date')) {
            $query->where('count_date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->where('count_date', '<=', $request->end_date);
        }

        $perPage = $request->input('per_page', 20);
        $counts = $query->paginate($perPage);

        $counts->getCollection()->transform(function ($item) {
            $rawDate = $item->count_date ? (is_string($item->count_date) ? substr($item->count_date, 0, 10) : $item->count_date->format('Y-m-d')) : null;
            $item->raw_date = $rawDate;
            $item->date_formatted = $rawDate ? Carbon::parse($rawDate)->format('d/m/Y') : '';
            if ($item->cash_details) {
                $item->cash_details = $this->normalizeCashDetails($item->cash_details);
            }
            return $item;
        });

        return response()->json([
            'success' => true,
            'data' => $counts,
        ]);
    }

    /**
     * Guardar o actualizar el arqueo del día con precisión exacta a centavos enteros
     */
    public function store(Request $request)
    {
        $request->validate([
            'count_date'      => 'required|date',
            'pichincha_total' => 'required|numeric|min:0',
            'guayaquil_total' => 'required|numeric|min:0',
            'cash_details'    => 'required|array',
            'observations'    => 'nullable|string',
        ]);

        $existingCount = DailyCashCount::where('count_date', $request->count_date)->first();
        if ($existingCount && $existingCount->is_sealed) {
            return response()->json([
                'success' => false,
                'message' => 'El día ya está sellado y no puede ser modificado.',
            ], 422);
        }

        // Normalizamos y calculamos el total de efectivo estrictamente en centavos enteros
        $normalizedDetails = $this->normalizeCashDetails($request->cash_details);
        $cashCents = $this->calculateCashDetailsCents($normalizedDetails);
        $pichCents = $this->toCents($request->pichincha_total);
        $guayCents = $this->toCents($request->guayaquil_total);
        $grandCents = $cashCents + $pichCents + $guayCents;

        $count = DailyCashCount::updateOrCreate(
            ['count_date' => $request->count_date],
            [
                'cash_total'      => $this->fromCents($cashCents),
                'pichincha_total' => $this->fromCents($pichCents),
                'guayaquil_total' => $this->fromCents($guayCents),
                'grand_total'     => $this->fromCents($grandCents),
                'cash_details'    => $normalizedDetails,
                'observations'    => $request->observations,
                'user_id'         => auth('api')->id() ?? auth()->id() ?? $request->user_id ?? \App\Models\User::first()?->id ?? 1,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Cuadrante de caja diario guardado con éxito!.',
            'data' => $count,
        ]);
    }

    /**
     * Sellar el día para evitar modificaciones
     */
    public function seal(Request $request)
    {
        $request->validate([
            'count_date' => 'required|date',
        ]);

        $count = DailyCashCount::where('count_date', $request->count_date)->first();

        if (!$count) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede sellar el día porque no existe un arqueo guardado.',
            ], 404);
        }

        if ($count->is_sealed) {
            return response()->json([
                'success' => false,
                'message' => 'El día ya se encuentra sellado.',
            ], 422);
        }

        $count->update(['is_sealed' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Día sellado correctamente. Ya no se permiten modificaciones.',
        ]);
    }
}
