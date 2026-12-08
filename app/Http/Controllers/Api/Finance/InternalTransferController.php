<?php

namespace App\Http\Controllers\Api\Finance;

use App\Http\Controllers\Controller;
use App\Models\Finance\InternalTransfer;
use App\Models\Finance\Account;
use App\Models\Finance\FinanceRecord;
use App\Models\Finance\PaymentDistribution;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class InternalTransferController extends Controller
{
    /**
     * Display a listing of the transfers.
     */
    public function index(Request $request): JsonResponse
    {
        // Obtener transferencias con sus relaciones
        $transfers = InternalTransfer::with(['sourceAccount', 'destinationAccount', 'user', 'attachments'])
            ->orderBy('transfer_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        foreach ($transfers as $transfer) {
            $transfer->resolved_attachments = $transfer->attachments ? $transfer->attachments->map(function ($att) {
                return [
                    'id' => $att->id,
                    'file_name' => $att->file_name,
                    'original_name' => $att->original_name,
                    'file_path' => $att->file_path,
                    'url' => $att->url,
                    'download_url' => url("api/attachments/{$att->id}/download"),
                    'is_image' => str_starts_with($att->mime_type ?? '', 'image/'),
                    'is_pdf' => ($att->mime_type === 'application/pdf'),
                    'mime_type' => $att->mime_type,
                    'file_size' => $att->file_size,
                    'type' => $att->type,
                ];
            })->values() : [];
        }

        // Calcular resúmenes (Total hoy, Total mes, Total histórico)
        $today = Carbon::now('America/Guayaquil')->toDateString();
        $currentMonth = Carbon::now('America/Guayaquil')->format('Y-m');

        $resumen = [
            'total_hoy' => (float) $transfers->filter(function ($transfer) use ($today) {
                $date = $transfer->transfer_date
                    ? Carbon::parse($transfer->transfer_date)->format('Y-m-d')
                    : Carbon::parse($transfer->created_at)->setTimezone('America/Guayaquil')->format('Y-m-d');
                return $date === $today;
            })->sum('amount'),
            'total_mes' => (float) $transfers->filter(function ($transfer) use ($currentMonth) {
                $date = $transfer->transfer_date
                    ? Carbon::parse($transfer->transfer_date)->format('Y-m')
                    : Carbon::parse($transfer->created_at)->setTimezone('America/Guayaquil')->format('Y-m');
                return $date === $currentMonth;
            })->sum('amount'),
            'total_general' => (float) $transfers->sum('amount'),
        ];

        // Agrupar por fecha
        $agrupados = $transfers->groupBy(function ($transfer) {
            $timezone = 'America/Guayaquil';
            
            if ($transfer->transfer_date) {
                // Extraer Y-m-d estrictamente para ignorar el desfase de la hora UTC
                $fechaFormat = Carbon::parse($transfer->transfer_date)->format('Y-m-d');
                $fecha = Carbon::parse($fechaFormat, $timezone);
            } else {
                $fecha = Carbon::parse($transfer->created_at)->setTimezone($timezone);
                $fechaFormat = $fecha->format('Y-m-d');
            }

            $hoy = Carbon::now($timezone)->format('Y-m-d');
            $ayer = Carbon::now($timezone)->subDay()->format('Y-m-d');

            if ($fechaFormat === $hoy) {
                return 'Hoy';
            } elseif ($fechaFormat === $ayer) {
                return 'Ayer';
            } else {
                return ucfirst($fecha->locale('es')->translatedFormat('l, d F Y'));
            }
        });

        $data = [];
        foreach ($agrupados as $label => $transfersDia) {
            $data[] = [
                'label' => $label,
                'transfers' => $transfersDia->values()
            ];
        }

        return response()->json([
            'data' => $data,
            'resumen' => $resumen
        ]);
    }

    /**
     * Store a newly created transfer in storage.
     */
    public function store(Request $request): JsonResponse 
    {
            $validated = $request->validate([
                'from_account_id' => 'required|exists:accounts,id',
                'to_account_id'   => 'required|exists:accounts,id|different:from_account_id',
                'amount'          => 'required|numeric|min:0.01',
                'description'     => 'nullable|string|max:1000',
                'reference_number' => 'nullable|string|max:255',
                'transfer_date'   => 'nullable|date',
                'receipts'        => 'nullable|array',
                'receipts.*'      => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:15360',
            ], [
                'to_account_id.different' => 'La cuenta de destino debe ser diferente a la cuenta de origen.',
                'receipts.*.file' => 'El archivo del comprobante no es válido.',
                'receipts.*.mimes' => 'El comprobante debe ser una imagen (JPG, PNG, WEBP) o un PDF.',
            ]);

            // 2. Ejecutar dentro de una transacción
            return DB::transaction(function () use ($validated, $request) {

                // Obtener las cuentas involucradas
                $fromAccount = Account::findOrFail($validated['from_account_id']);
                $toAccount = Account::findOrFail($validated['to_account_id']);

            // Crear el registro de la transferencia
            $transfer = InternalTransfer::create($validated);

                // --- REGISTRO DE MOVIMIENTOS FINANCIEROS (TRAIT) ---

                $entryDate = $validated['transfer_date'] ?? now();

                // Registrar un único movimiento de tipo 'transfer'
                $transfer->registerMovement(
                    $fromAccount->id,
                    'transfer',
                    $validated['amount'],
                    "Transferencia interna: " . ($validated['description'] ?? 'Sin descripción'),
                    $entryDate,
                    [
                        'type' => 'internal_transfer', 
                        'from_account' => $fromAccount->id, 
                        'to_account' => $toAccount->id,
                        'from_account_name' => $fromAccount->name,
                        'to_account_name' => $toAccount->name,
                        'reference' => $validated['reference_number'] ?? null,
                    ]
                );

                // Registrar en la tabla movimientos_cuentas para ambas cuentas
                if (DB::getSchemaBuilder()->hasTable('movimientos_cuentas')) {
                    DB::table('movimientos_cuentas')->insert([
                        [
                            'cuenta_id' => $fromAccount->id,
                            'tipo' => 'EGRESO',
                            'monto' => $validated['amount'],
                            'descripcion' => "Transferencia interna enviada a {$toAccount->name}: " . ($validated['description'] ?? 'Sin descripción'),
                            'referencia' => 'internal_transfer',
                            'referencia_id' => $transfer->id,
                            'fecha' => $entryDate instanceof \Carbon\Carbon ? $entryDate->toDateString() : substr($entryDate, 0, 10),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ],
                        [
                            'cuenta_id' => $toAccount->id,
                            'tipo' => 'INGRESO',
                            'monto' => $validated['amount'],
                            'descripcion' => "Transferencia interna recibida de {$fromAccount->name}: " . ($validated['description'] ?? 'Sin descripción'),
                            'referencia' => 'internal_transfer',
                            'referencia_id' => $transfer->id,
                            'fecha' => $entryDate instanceof \Carbon\Carbon ? $entryDate->toDateString() : substr($entryDate, 0, 10),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]
                    ]);
                }

                // 3. Actualizar saldos
                $fromAccount->updateBalance($validated['amount'], 1); // 1 = Egreso
                $toAccount->updateBalance($validated['amount'], 0);   // 0 = Ingreso

                $userId = auth('api')->id() ?? auth()->id() ?? \App\Models\User::first()?->id ?? 1;
                $fromPaymentMethod = ($fromAccount->type === 'cash' || strtolower((string) $fromAccount->code) === 'caja_chica') ? 'cash' : 'transfer';
                $toPaymentMethod = ($toAccount->type === 'cash' || strtolower((string) $toAccount->code) === 'caja_chica') ? 'cash' : 'transfer';

                // Crear FinanceRecord para la cuenta de origen (Egreso)
                $financeRecordFrom = FinanceRecord::create([
                    'type' => FinanceRecord::TYPE_EXPENSE,
                    'account_id' => $fromAccount->id,
                    'payment_method' => $fromPaymentMethod,
                    'amount' => $validated['amount'],
                    'description' => "Transferencia interna enviada a {$toAccount->name}: " . ($validated['description'] ?? 'Sin descripción'),
                    'entry_date' => $entryDate,
                    'user_id' => $userId,
                    'invoice_number' => 'TRANSFER-OUT-' . $transfer->id,
                ]);

                PaymentDistribution::create([
                    'finance_record_id' => $financeRecordFrom->id,
                    'account_id' => $fromAccount->id,
                    'amount' => $validated['amount'],
                    'payment_method' => $fromPaymentMethod,
                ]);

                // Crear FinanceRecord para la cuenta de destino (Ingreso)
                $financeRecordTo = FinanceRecord::create([
                    'type' => FinanceRecord::TYPE_INCOME,
                    'account_id' => $toAccount->id,
                    'payment_method' => $toPaymentMethod,
                    'amount' => $validated['amount'],
                    'description' => "Transferencia interna recibida de {$fromAccount->name}: " . ($validated['description'] ?? 'Sin descripción'),
                    'entry_date' => $entryDate,
                    'user_id' => $userId,
                    'invoice_number' => 'TRANSFER-IN-' . $transfer->id,
                ]);

                PaymentDistribution::create([
                    'finance_record_id' => $financeRecordTo->id,
                    'account_id' => $toAccount->id,
                    'amount' => $validated['amount'],
                    'payment_method' => $toPaymentMethod,
                ]);

                // Guardar comprobantes adjuntos si fueron enviados
                if ($request->hasFile('receipts')) {
                    try {
                        $storageService = app(\App\Services\InvoiceStorageService::class);
                        $identifier = $transfer->reference_number ?: ('TRANS-' . $transfer->id);
                        $partyName = "DE {$fromAccount->name} A {$toAccount->name}";
                        $storageService->attachReceiptsToModel(
                            $transfer,
                            $identifier,
                            $partyName,
                            $request->file('receipts'),
                            $transfer->transfer_date ? Carbon::parse($transfer->transfer_date) : now()
                        );
                    } catch (\Exception $attErr) {
                        \Log::warning('Error al adjuntar comprobantes a transferencia:', ['error' => $attErr->getMessage()]);
                    }
                }

            return response()->json([
                'message' => 'Transferencia realizada con éxito y movimientos registrados.',
                'data' => $transfer->load(['sourceAccount', 'destinationAccount', 'attachments'])
            ], 201);
        });
    }

    /**
     * Update the specified transfer in storage.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'from_account_id' => 'required|exists:accounts,id',
            'to_account_id'   => 'required|exists:accounts,id|different:from_account_id',
            'amount'          => 'required|numeric|min:0.01',
            'description'     => 'nullable|string|max:1000',
            'reference_number' => 'nullable|string|max:255',
            'transfer_date'   => 'nullable|date',
        ], [
            'to_account_id.different' => 'La cuenta de destino debe ser diferente a la cuenta de origen.',
        ]);

        return DB::transaction(function () use ($validated, $id, $request) {
            $transfer = InternalTransfer::findOrFail($id);

            // 1. Revertir saldos anteriores (Lógica contable pura)
            $oldFromAccount = Account::findOrFail($transfer->from_account_id);
            $oldToAccount = Account::findOrFail($transfer->to_account_id);

            $oldFromAccount->updateBalance($transfer->amount, 0); // Devuelve el dinero al origen
            $oldToAccount->updateBalance($transfer->amount, 1);   // Resta el dinero del destino

            // 2. Actualizar el registro de la transferencia
            $transfer->update($validated);

            $entryDate = $validated['transfer_date'] ?? $transfer->created_at;

            // 3. Obtener cuentas y aplicar nuevos saldos
            $newFromAccount = Account::findOrFail($validated['from_account_id']);
            $newToAccount = Account::findOrFail($validated['to_account_id']);

            $newFromAccount->updateBalance($validated['amount'], 1); // Resta del nuevo origen
            $newToAccount->updateBalance($validated['amount'], 0);   // Sumar al nuevo destino

            // Actualizar el único movimiento de tipo 'transfer' sin duplicar registros
            $transfer->updateMovement(
                $validated['from_account_id'],
                'transfer',
                $validated['amount'],
                "Transferencia interna: " . ($validated['description'] ?? 'Sin descripción'),
                $entryDate,
                [
                    'type' => 'internal_transfer', 
                    'from_account' => $validated['from_account_id'], 
                    'to_account' => $validated['to_account_id'], 
                    'from_account_name' => $newFromAccount->name,
                    'to_account_name' => $newToAccount->name,
                    'reference' => $validated['reference_number'] ?? null
                ]
            );

            $newFromPaymentMethod = ($newFromAccount->type === 'cash' || strtolower((string) $newFromAccount->code) === 'caja_chica') ? 'cash' : 'transfer';
            $newToPaymentMethod = ($newToAccount->type === 'cash' || strtolower((string) $newToAccount->code) === 'caja_chica') ? 'cash' : 'transfer';

            // Actualizar FinanceRecord de Origen (Egreso)
            $financeRecordFrom = FinanceRecord::where('invoice_number', 'TRANSFER-OUT-' . $transfer->id)->first();
            if ($financeRecordFrom) {
                $financeRecordFrom->update([
                    'account_id' => $newFromAccount->id,
                    'payment_method' => $newFromPaymentMethod,
                    'amount' => $validated['amount'],
                    'description' => "Transferencia interna enviada a {$newToAccount->name}: " . ($validated['description'] ?? 'Sin descripción'),
                    'entry_date' => $entryDate,
                ]);
                
                $financeRecordFrom->paymentDistributions()->delete();
                PaymentDistribution::create([
                    'finance_record_id' => $financeRecordFrom->id,
                    'account_id' => $newFromAccount->id,
                    'amount' => $validated['amount'],
                    'payment_method' => $newFromPaymentMethod,
                ]);
            }

            // Actualizar FinanceRecord de Destino (Ingreso)
            $financeRecordTo = FinanceRecord::where('invoice_number', 'TRANSFER-IN-' . $transfer->id)->first();
            if ($financeRecordTo) {
                $financeRecordTo->update([
                    'account_id' => $newToAccount->id,
                    'payment_method' => $newToPaymentMethod,
                    'amount' => $validated['amount'],
                    'description' => "Transferencia interna recibida de {$newFromAccount->name}: " . ($validated['description'] ?? 'Sin descripción'),
                    'entry_date' => $entryDate,
                ]);
                
                $financeRecordTo->paymentDistributions()->delete();
                PaymentDistribution::create([
                    'finance_record_id' => $financeRecordTo->id,
                    'account_id' => $newToAccount->id,
                    'amount' => $validated['amount'],
                    'payment_method' => $newToPaymentMethod,
                ]);
            }

            // Guardar nuevos comprobantes adjuntos si fueron enviados
            if ($request->hasFile('receipts')) {
                try {
                    $storageService = app(\App\Services\InvoiceStorageService::class);
                    $identifier = $transfer->reference_number ?: ('TRANS-' . $transfer->id);
                    $partyName = "DE {$newFromAccount->name} A {$newToAccount->name}";
                    $storageService->attachReceiptsToModel(
                        $transfer,
                        $identifier,
                        $partyName,
                        $request->file('receipts'),
                        $transfer->transfer_date ? Carbon::parse($transfer->transfer_date) : now()
                    );
                } catch (\Exception $attErr) {
                    \Log::warning('Error al adjuntar comprobantes a transferencia:', ['error' => $attErr->getMessage()]);
                }
            }

            return response()->json([
                'message' => 'Transferencia actualizada con éxito',
                'data' => $transfer->load(['sourceAccount', 'destinationAccount', 'attachments'])
            ]);
        });
    }
    /**
     * Remove the specified transfer from storage (Revertir).
     */
    public function destroy(int $id): JsonResponse
    {
        return DB::transaction(function () use ($id) {

            $internalTransfer = InternalTransfer::findOrFail($id);

            // 1. Identificar las cuentas para revertir saldos
            $fromAccount = Account::findOrFail($internalTransfer->from_account_id);
            $toAccount = Account::findOrFail($internalTransfer->to_account_id);

            // 2. Revertir saldos
            // Tipo 0 = Ingreso (devolvemos el dinero al origen)
            $fromAccount->updateBalance($internalTransfer->amount, 0);
            // Tipo 1 = Egreso (quitamos el dinero que llegó al destino)
            $toAccount->updateBalance($internalTransfer->amount, 1);

            // --- INTEGRACIÓN CON EL TRAIT / MOVIMIENTOS ---
            // Eliminamos los movimientos financieros relacionados antes de borrar la transferencia.
            // Asumiendo que la relación en tu modelo se llama financialMovement()
            $internalTransfer->financialMovement()->delete();

            // Eliminar FinanceRecords
            $financeRecordFrom = FinanceRecord::where('invoice_number', 'TRANSFER-OUT-' . $internalTransfer->id)->first();
            if ($financeRecordFrom) {
                $financeRecordFrom->paymentDistributions()->delete();
                $financeRecordFrom->delete();
            }

            $financeRecordTo = FinanceRecord::where('invoice_number', 'TRANSFER-IN-' . $internalTransfer->id)->first();
            if ($financeRecordTo) {
                $financeRecordTo->paymentDistributions()->delete();
                $financeRecordTo->delete();
            }

            // 3. Eliminar el registro de la transferencia
            $internalTransfer->delete();

            return response()->json([
                'status' => 'success',
                'message' => 'Transferencia revertida y eliminada exitosamente'
            ]);
        });
    }
}