<?php

namespace App\Http\Controllers\Api\Finance;

use App\Http\Controllers\Controller;
use App\Models\Finance\Account;
use App\Models\Finance\FinanceRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountController extends Controller
{
    public function index()
    {
        $accounts = Account::all();

        return response()->json($accounts);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:accounts,code',
            'name' => 'required|string',
            'type' => 'required|in:cash,bank',
            'bank_name' => 'nullable|string',
            'initial_balance' => 'nullable|numeric',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ]);

        $validated['saldo_actual'] = $validated['initial_balance'] ?? 0;

        $account = Account::create($validated);

        return response()->json($account, 201);
    }

    public function show(Account $account)
    {
        return response()->json([
            'account' => $account,
            'balance' => $account->current_balance,
        ]);
    }

    public function update(Request $request, Account $account)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:accounts,code,' . $account->id,
            'name' => 'required|string',
            'type' => 'required|in:cash,bank',
            'bank_name' => 'nullable|string',
            'initial_balance' => 'nullable|numeric',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ]);

        return DB::transaction(function () use ($account, $validated) {
            $oldInitial = (float) ($account->initial_balance ?? 0);
            $newInitial = array_key_exists('initial_balance', $validated) && $validated['initial_balance'] !== null
                ? (float) $validated['initial_balance']
                : $oldInitial;

            $account->update($validated);

            $delta = round($newInitial - $oldInitial, 2);
            if (abs($delta) > 0.001) {
                $account->increment('saldo_actual', $delta);
            }

            return response()->json($account->fresh());
        });
    }

    public function destroy(Account $account)
    {
        return DB::transaction(function () use ($account) {
            // Verificar si hay movimientos asociados
            $movimientosCount = FinanceRecord::where('account_id', $account->id)->count();

            if ($movimientosCount > 0) {
                return response()->json([
                    'message' => 'No se puede eliminar la cuenta porque tiene movimientos asociados',
                    'movimientos_count' => $movimientosCount
                ], 422);
            }

            // Verificar si es una cuenta de sistema
            if ($account->is_system) {
                return response()->json([
                    'message' => 'No se puede eliminar una cuenta del sistema'
                ], 422);
            }

            // Verificar si tiene saldo diferente de cero
            if ($account->current_balance != 0) {
                return response()->json([
                    'message' => 'No se puede eliminar una cuenta con saldo diferente de cero',
                    'current_balance' => $account->current_balance
                ], 422);
            }

            // Eliminar la cuenta
            $account->delete();

            return response()->json(['message' => 'Cuenta eliminada exitosamente']);
        });
    }
}
