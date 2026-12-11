<?php

namespace App\Services\Finance;

use App\Models\Attachment;
use App\Models\Finance\Account;
use App\Models\Finance\FinancialMovement;
use App\Models\Sales\Sale;
use Illuminate\Support\Collection;

class MovementConsolidationService
{
    /**
     * Consolida una colección de FinancialMovement agrupando en 1 sola fila
     * los múltiples tramos de pago de una misma venta/factura (pago mixto),
     * preservando el desglose exacto por cuenta (`payment_breakdown`) y los
     * IDs originales (`consolidated_movement_ids`).
     *
     * Nota: Las filas por cuenta permanecen intactas en `financial_movements`,
     * de modo que `accounts.saldo_actual` y los arqueos diarios por cuenta
     * (`DailyCashCountController`) siguen cuadrando exactamente.
     */
    public function consolidateCollection(Collection $movements, ?Collection $accountsById = null): Collection
    {
        if ($movements->isEmpty()) {
            return collect();
        }

        $accounts = $accountsById ?? Account::all()->keyBy('id');

        // Agrupar manteniendo el orden cronológico original del primer tramo encontrado
        $buckets = [];
        $orderKeys = [];

        foreach ($movements as $movement) {
            $groupKey = $this->resolveGroupKey($movement);

            if (!isset($buckets[$groupKey])) {
                $buckets[$groupKey] = [];
                $orderKeys[] = $groupKey;
            }
            $buckets[$groupKey][] = $movement;
        }

        $consolidated = collect();

        foreach ($orderKeys as $key) {
            $group = collect($buckets[$key]);
            if ($group->count() === 1) {
                $single = $group->first();
                $single->is_mixed_payment = false;
                $single->accounts_count = 1;
                $single->consolidated_movement_ids = [$single->id];
                $single->payment_breakdown = [$this->formatLeg($single, $accounts)];
                $consolidated->push($single);
                continue;
            }

            $consolidated->push($this->mergeSaleLegs($group, $accounts));
        }

        return $consolidated;
    }

    /**
     * Para un movimiento puntual (por ejemplo al abrir el modal detalle o PDF individual),
     * busca todos los tramos hermanos de esa misma venta y devuelve el resumen consolidado.
     */
    public function resolveConsolidatedDetail(FinancialMovement $movement, ?Collection $accountsById = null): array
    {
        $accounts = $accountsById ?? Account::all()->keyBy('id');
        $legs = $this->findSiblingLegs($movement);

        if ($legs->count() <= 1) {
            $singleLeg = $this->formatLeg($movement, $accounts);
            return [
                'is_mixed_payment' => false,
                'accounts_count' => 1,
                'total_amount' => round((float) $movement->amount, 2),
                'consolidated_movement_ids' => [$movement->id],
                'payment_breakdown' => [$singleLeg],
                'legs' => collect([$movement]),
            ];
        }

        $breakdown = $legs->map(fn (FinancialMovement $leg) => $this->formatLeg($leg, $accounts))->values()->all();
        $totalAmount = round((float) $legs->sum('amount'), 2);
        $distinctAccounts = collect($breakdown)->pluck('account_id')->filter()->unique()->count();

        return [
            'is_mixed_payment' => true,
            'accounts_count' => max($distinctAccounts, count($breakdown)),
            'total_amount' => $totalAmount,
            'consolidated_movement_ids' => $legs->pluck('id')->values()->all(),
            'payment_breakdown' => $breakdown,
            'legs' => $legs,
        ];
    }

    /**
     * Encuentra todos los FinancialMovement hermanos de la misma venta (pago mixto).
     */
    public function findSiblingLegs(FinancialMovement $movement): Collection
    {
        if (!$this->isConsolidatableSaleIncome($movement)) {
            return collect([$movement]);
        }

        $query = FinancialMovement::with(['account', 'attachments'])
            ->where('type', 'income')
            ->where('movable_type', $movement->movable_type)
            ->where('movable_id', $movement->movable_id)
            ->orderBy('id', 'asc');

        $legs = $query->get();

        // Asegurar que al menos esté el movimiento actual
        if ($legs->isEmpty()) {
            return collect([$movement]);
        }

        return $legs;
    }

    /**
     * Determina la clave de agrupación: solo agrupa ingresos de una misma venta (Sale).
     * Los demás movimientos (egresos, transferencias, anticipos OT, aportes, etc.)
     * conservan su clave única por ID.
     */
    protected function resolveGroupKey(FinancialMovement $movement): string
    {
        if ($this->isConsolidatableSaleIncome($movement)) {
            return 'sale_income_' . (int) $movement->movable_id;
        }

        return 'single_' . (int) $movement->id;
    }

    public function isConsolidatableSaleIncome(FinancialMovement $movement): bool
    {
        if ($movement->type !== 'income') {
            return false;
        }

        $movableType = (string) $movement->movable_type;
        $isSale = $movableType === Sale::class
            || $movableType === 'App\\Models\\Sale'
            || str_ends_with($movableType, '\\Sale');

        return $isSale && !empty($movement->movable_id);
    }

    /**
     * Fusiona 2+ tramos de la misma venta en 1 solo objeto FinancialMovement enriquecido.
     */
    protected function mergeSaleLegs(Collection $legs, Collection $accounts): FinancialMovement
    {
        /** @var FinancialMovement $primary */
        $primary = clone $legs->first();

        $totalAmount = round((float) $legs->sum('amount'), 2);
        $breakdown = $legs->map(fn (FinancialMovement $leg) => $this->formatLeg($leg, $accounts))->values()->all();
        $distinctAccountsCount = collect($breakdown)->pluck('account_id')->filter()->unique()->count();

        // Consolidar adjuntos de todos los tramos sin duplicados
        $allResolvedAttachments = collect();
        foreach ($legs as $leg) {
            if (!empty($leg->resolved_attachments)) {
                $allResolvedAttachments = $allResolvedAttachments->concat(collect($leg->resolved_attachments));
            } elseif ($leg->relationLoaded('attachments') && $leg->attachments->isNotEmpty()) {
                $allResolvedAttachments = $allResolvedAttachments->concat(
                    $leg->attachments->map(fn ($att) => $this->normalizeAttachment($att))
                );
            }
        }
        $mergedAttachments = $allResolvedAttachments->unique('id')->values()->all();

        // Unificar descripción sin perder el tipo/número de factura ni el aviso de anticipo si aplica
        $baseDesc = (string) ($primary->description ?? '');
        $cleanBaseDesc = preg_replace('/\s*-\s*(Transferencia|Efectivo|Transfer|Cash|Tarjeta|Dep[oó]sito|Cheque)(?=\s*(\(|$))/iu', '', $baseDesc);
        $cleanBaseDesc = trim((string) $cleanBaseDesc);
        if (!str_contains(mb_strtolower($cleanBaseDesc, 'UTF-8'), 'mixto')) {
            if (preg_match('/^(.*?)(\s*\(Saldo tras anticipo.*\))$/iu', $cleanBaseDesc, $m)) {
                $cleanBaseDesc = trim($m[1]) . ' - Pago Mixto' . $m[2];
            } else {
                $cleanBaseDesc = $cleanBaseDesc . ' - Pago Mixto';
            }
        }

        $meta = is_array($primary->metadata) ? $primary->metadata : [];
        $meta['is_mixed_payment'] = true;
        $meta['payment_method'] = 'Pago Mixto';
        $meta['payment_methods'] = collect($breakdown)->pluck('payment_method')->unique()->values()->all();
        $meta['accounts_count'] = max($distinctAccountsCount, count($breakdown));

        $primary->amount = $totalAmount;
        $primary->description = $cleanBaseDesc;
        $primary->metadata = $meta;
        $primary->is_mixed_payment = true;
        $primary->accounts_count = max($distinctAccountsCount, count($breakdown));
        $primary->consolidated_movement_ids = $legs->pluck('id')->values()->all();
        $primary->payment_breakdown = $breakdown;

        if (!empty($mergedAttachments)) {
            $primary->resolved_attachments = $mergedAttachments;
        }

        return $primary;
    }

    /**
     * Formatea un tramo individual de pago con cuenta, método, monto y comprobante(s).
     */
    protected function formatLeg(FinancialMovement $leg, Collection $accounts): array
    {
        $meta = is_array($leg->metadata) ? $leg->metadata : [];
        $account = $leg->account ?? ($leg->account_id ? $accounts->get($leg->account_id) : null);

        $rawAccountName = trim((string) ($account?->bank_name ?? ''));
        if ($rawAccountName === '') {
            $rawAccountName = trim((string) ($account?->name ?? $meta['account_name'] ?? ''));
        }
        $accountName = trim((string) preg_replace('/\((?:EFECTIVO|TRANSFERENCIA)\)/i', '', $rawAccountName));
        if ($accountName === '') {
            $accountName = 'Cuenta Principal';
        }

        $accountType = $account?->type ?? 'cash';

        $rawMethod = $meta['payment_method']
            ?? $meta['metodo']
            ?? null;

        if (empty($rawMethod)) {
            $desc = (string) ($leg->description ?? '');
            if (preg_match('/\b(Transferencia|Efectivo|Tarjeta|Dep[oó]sito|Cheque)\b/iu', $desc, $m)) {
                $rawMethod = ucfirst(mb_strtolower($m[1], 'UTF-8'));
            } else {
                $rawMethod = $accountType === 'bank' ? 'Transferencia' : 'Efectivo';
            }
        }

        // Comprobantes específicos del tramo (si existen) o de la venta
        $legAttachments = collect();
        if ($leg->relationLoaded('attachments') && $leg->attachments && $leg->attachments->isNotEmpty()) {
            $legAttachments = $legAttachments->concat(
                $leg->attachments->map(fn ($att) => $this->normalizeAttachment($att))
            );
        } elseif (!empty($leg->resolved_attachments)) {
            $legAttachments = $legAttachments->concat(collect($leg->resolved_attachments));
        }

        $legAttachments = $legAttachments->unique('id')->values()->all();

        return [
            'movement_id' => $leg->id,
            'account_id' => $leg->account_id,
            'account_name' => $accountName,
            'account_type' => $accountType,
            'payment_method' => $rawMethod,
            'amount' => round((float) $leg->amount, 2),
            'entry_date' => $leg->entry_date ? substr((string) $leg->entry_date, 0, 10) : null,
            'voucher' => [
                'count' => count($legAttachments),
                'attachments' => $legAttachments,
            ],
        ];
    }

    protected function normalizeAttachment($att): array
    {
        if (is_array($att)) {
            return $att;
        }

        $cleanPath = ltrim(str_replace('storage/', '', (string) ($att->file_path ?? '')), '/');
        $urlPath = implode('/', array_map('rawurlencode', explode('/', $cleanPath)));
        $scheme = request() ? request()->getScheme() : 'http';
        $host = request() ? request()->getHttpHost() : '127.0.0.1:8000';
        $fullUrl = $cleanPath !== '' ? "{$scheme}://{$host}/storage/{$urlPath}" : '';

        return [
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
        ];
    }
}
