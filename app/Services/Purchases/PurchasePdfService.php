<?php

namespace App\Services\Purchases;

use App\Models\Config\Sucursale;
use App\Models\Invoice\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PurchasePdfService
{
    /**
     * Genera el PDF de compra en formato RIDE del SRI, incluyendo únicamente los rubros del taller
     * (excluyendo ítems de terceros en facturas compartidas) y recalculando Subtotal, IVA y Total.
     */
    public function generatePurchasePdf(Invoice $invoice, bool $download = false)
    {
        $data = $this->buildPdfData($invoice);

        $pdf = Pdf::loadView('pdf.purchase_ride', $data)
            ->setPaper('letter', 'portrait');

        $fileName = $this->buildFileName($invoice);

        return $download ? $pdf->download($fileName) : $pdf->stream($fileName);
    }

    /**
     * Calcula el resumen de si la factura es compartida y los montos del taller vs. originales.
     * Reutilizado tanto por el listado de compras (InvoiceResource) como por el generador PDF SRI.
     */
    public function getWorkshopSummary(Invoice $invoice): array
    {
        $invoice->loadMissing([
            'invoice_items',
            'expenseDetails',
            'financeRecords',
            'accountPayable',
        ]);

        $originalSubtotal = round((float) $invoice->subtotal, 2);
        $originalTax = round((float) $invoice->tax, 2);
        $originalTotal = round((float) $invoice->total, 2);

        $resolved = $this->resolveWorkshopLines($invoice);
        $lines = $resolved['lines'];
        $excludedCount = (int) $resolved['excluded_count'];
        $sharedTargetTotal = $resolved['shared_target_total'] ?? null;
        $sharedOriginalTotal = $resolved['shared_original_total'] ?? null;

        if ($sharedOriginalTotal !== null && $sharedOriginalTotal > $originalTotal) {
            $originalTotal = round((float) $sharedOriginalTotal, 2);
        }

        // Si hubo ítems de terceros excluidos explícitamente (is_for_colleague o detección exacta)
        if ($excludedCount > 0) {
            $subConIva = 0.0;
            $sub0 = 0.0;
            $totDisc = 0.0;
            $totIva = 0.0;

            foreach ($lines as $line) {
                if ((float) $line['tax'] > 0.001) {
                    $subConIva += (float) $line['subtotal'];
                } else {
                    $sub0 += (float) $line['subtotal'];
                }
                $totDisc += (float) $line['discount'];
                $totIva += (float) $line['tax'];
            }

            $workshopSubtotal = round($subConIva + $sub0, 2);
            $workshopTax = round($totIva, 2);
            $workshopTotal = round($workshopSubtotal + $workshopTax, 2);

            // Asegurar que original_* refleje el total completo de todos los ítems si la tabla invoices guardó menos
            $allItemsSub = round((float) $invoice->invoice_items->sum('subtotal'), 2);
            $allItemsTax = $invoice->document_type === Invoice::DOC_SALE_NOTE
                ? 0.00
                : round((float) $invoice->invoice_items->sum('tax'), 2);
            $allItemsTot = round($allItemsSub + $allItemsTax, 2);

            if ($allItemsTot > $originalTotal + 0.01) {
                $originalSubtotal = $allItemsSub;
                $originalTax = $allItemsTax;
                $originalTotal = $allItemsTot;
            }

            return [
                'is_shared' => true,
                'excluded_count' => $excludedCount,
                'workshop_subtotal' => $workshopSubtotal,
                'workshop_tax' => $workshopTax,
                'workshop_total' => $workshopTotal,
                'original_subtotal' => $originalSubtotal,
                'original_tax' => $originalTax,
                'original_total' => $originalTotal,
                'lines' => $lines,
            ];
        }

        // Caso factura compartida por monto fijo (sin ítems individuales desmarcados)
        if ($sharedTargetTotal !== null && ($originalTotal - $sharedTargetTotal) > 0.05) {
            $workshopTotal = round((float) $sharedTargetTotal, 2);
            $isTaxed = $invoice->document_type !== Invoice::DOC_SALE_NOTE
                && $originalTax > 0.001
                && $originalSubtotal > 0.001;

            if ($isTaxed) {
                $rate = $originalTax / $originalSubtotal;
                $workshopSubtotal = round($workshopTotal / (1 + $rate), 2);
                $workshopTax = round($workshopTotal - $workshopSubtotal, 2);
            } else {
                $workshopSubtotal = $workshopTotal;
                $workshopTax = 0.00;
            }

            return [
                'is_shared' => true,
                'excluded_count' => 0,
                'workshop_subtotal' => $workshopSubtotal,
                'workshop_tax' => $workshopTax,
                'workshop_total' => $workshopTotal,
                'original_subtotal' => $originalSubtotal,
                'original_tax' => $originalTax,
                'original_total' => $originalTotal,
                'lines' => $lines,
            ];
        }

        // Factura normal (100% del taller)
        return [
            'is_shared' => false,
            'excluded_count' => 0,
            'workshop_subtotal' => $originalSubtotal,
            'workshop_tax' => $originalTax,
            'workshop_total' => $originalTotal,
            'original_subtotal' => $originalSubtotal,
            'original_tax' => $originalTax,
            'original_total' => $originalTotal,
            'lines' => $lines,
        ];
    }

    /**
     * Construye todos los datos estructurados para el RIDE de compra del SRI.
     */
    public function buildPdfData(Invoice $invoice): array
    {
        $invoice->loadMissing([
            'supplier',
            'invoice_items',
            'expenseDetails',
            'sucursal',
            'financeRecords.paymentDistributions.account',
            'accountPayable',
        ]);

        $supplier = $invoice->supplier;
        $sucursal = $invoice->sucursal ?? Sucursale::first();

        // 1. Filtrar ítems que pertenecen exclusivamente al taller (excluir terceros)
        $summary = $this->getWorkshopSummary($invoice);
        $lines = $summary['lines'];
        $excludedThirdPartyCount = $summary['excluded_count'];
        $isSharedFiltered = $summary['is_shared'];

        // 2. Recalcular totales estrictamente a partir de las líneas incluidas del taller
        $subtotalConIva = 0.0;
        $subtotal0 = 0.0;
        $totalDescuento = 0.0;
        $totalIva = 0.0;

        foreach ($lines as $line) {
            $lineSub = (float) $line['subtotal'];
            $lineTax = (float) $line['tax'];
            $lineDisc = (float) $line['discount'];

            if ($lineTax > 0.001) {
                $subtotalConIva += $lineSub;
            } else {
                $subtotal0 += $lineSub;
            }

            $totalDescuento += $lineDisc;
            $totalIva += $lineTax;
        }

        $subtotalConIva = round($subtotalConIva, 2);
        $subtotal0 = round($subtotal0, 2);
        $subtotalSinImpuestos = round($subtotalConIva + $subtotal0, 2);
        $totalDescuento = round($totalDescuento, 2);
        $totalIva = round($totalIva, 2);
        $valorTotal = round($subtotalSinImpuestos + $totalIva, 2);

        // Si fue factura compartida por monto fijo sin ítems individuales excluidos, usar el cálculo del taller
        if ($isSharedFiltered && $excludedThirdPartyCount === 0) {
            $subtotalSinImpuestos = $summary['workshop_subtotal'];
            $totalIva = $summary['workshop_tax'];
            $valorTotal = $summary['workshop_total'];
            if ($totalIva > 0.001) {
                $subtotalConIva = $subtotalSinImpuestos;
                $subtotal0 = 0.00;
            } else {
                $subtotalConIva = 0.00;
                $subtotal0 = $subtotalSinImpuestos;
            }
        }

        // Detectar tarifa de IVA predominante (15%, 12%, 5%, etc.)
        $ivaPercentage = 15;
        if ($subtotalConIva > 0.001 && $totalIva > 0.001) {
            $detected = (int) round(($totalIva / $subtotalConIva) * 100);
            if (in_array($detected, [5, 8, 12, 13, 14, 15], true)) {
                $ivaPercentage = $detected;
            }
        }

        // 3. Parsear metadatos SRI desde la clave de acceso (49 dígitos oficiales)
        $sriMeta = $this->parseSriMetadata($invoice);

        // 4. Datos del Emisor (Proveedor)
        $supplierRuc = trim((string) ($supplier?->ruc ?: ($supplier?->tax_id ?: '9999999999001')));
        $supplierName = trim((string) ($supplier?->name ?: 'PROVEEDOR NO REGISTRADO'));
        $supplierTradeName = trim((string) ($supplier?->trade_name ?? ''));
        $supplierAddress = trim((string) ($supplier?->address ?: 'Sin dirección registrada'));

        $obligadoContabilidad = $this->inferObligadoContabilidad($supplierRuc, $supplierName);

        // 5. Datos del Comprador (Nuestro Taller / Sucursal)
        $buyerName = trim((string) ($sucursal?->name ?? ''));
        if ($buyerName === '' || strtolower($buyerName) === 'matriz principal') {
            $buyerName = 'COMPAÑÍA DE SERVICIOS Y MANTENIMIENTO AUTOMOTRIZ LUXURY-EVYS CIA. LTDA.';
        }
        $buyerRuc = trim((string) ($sucursal?->ruc ?: '1793192550001'));
        $buyerAddress = trim((string) ($sucursal?->address ?: 'Barrio: LA ARGENTINA Calle: E1C Numero: LOTE 56 Interseccion: S49B'));
        $buyerPhone = trim((string) ($sucursal?->phone ?: ''));
        $buyerEmail = trim((string) ($sucursal?->email ?: ''));

        // 6. Formas de Pago en formato SRI ajustadas al total del taller
        $formasPago = $this->buildFormasPago($invoice, $valorTotal);

        // 7. Fecha de emisión
        $fechaEmision = $invoice->issue_date
            ? Carbon::parse($invoice->issue_date)->format('d/m/Y')
            : ($invoice->created_at ? Carbon::parse($invoice->created_at)->format('d/m/Y') : now()->format('d/m/Y'));

        // 8. Tipo de documento legible
        $docTypeLabel = match ($invoice->document_type) {
            Invoice::DOC_SALE_NOTE => 'NOTA DE VENTA',
            Invoice::DOC_INTERNAL => 'COMPROBANTE INTERNO',
            default => 'FACTURA',
        };

        $hasAnyDiscount = collect($lines)->contains(fn ($l) => (float) $l['discount'] > 0.001);

        return [
            'invoice' => $invoice,
            'supplier' => $supplier,
            'sucursal' => $sucursal,
            'lines' => $lines,
            'hasAnyDiscount' => $hasAnyDiscount,
            'isSharedFiltered' => $isSharedFiltered,
            'excludedThirdPartyCount' => $excludedThirdPartyCount,
            'docTypeLabel' => $docTypeLabel,
            'fechaEmision' => $fechaEmision,
            'sriMeta' => $sriMeta,
            'emitter' => [
                'ruc' => $supplierRuc,
                'name' => $supplierName,
                'trade_name' => $supplierTradeName,
                'address' => $supplierAddress,
                'phone' => trim((string) ($supplier?->phone ?? '')),
                'email' => trim((string) ($supplier?->email ?? '')),
                'obligado_contabilidad' => $obligadoContabilidad,
            ],
            'buyer' => [
                'name' => $buyerName,
                'ruc' => $buyerRuc,
                'address' => $buyerAddress,
                'phone' => $buyerPhone,
                'email' => $buyerEmail,
            ],
            'totals' => [
                'iva_percentage' => $ivaPercentage,
                'subtotal_iva' => $subtotalConIva,
                'subtotal_0' => $subtotal0,
                'subtotal_no_objeto' => 0.00,
                'subtotal_exento' => 0.00,
                'subtotal_sin_impuestos' => $subtotalSinImpuestos,
                'total_descuento' => $totalDescuento,
                'total_iva' => $totalIva,
                'propina' => 0.00,
                'valor_total' => $valorTotal,
            ],
            'formasPago' => $formasPago,
        ];
    }

    /**
     * Obtiene las líneas de detalle correspondientes únicamente a los rubros del taller.
     */
    private function resolveWorkshopLines(Invoice $invoice): array
    {
        $allItems = $invoice->invoice_items ?? collect();

        if ($allItems->isNotEmpty()) {
            // 1) Excluir explícitamente ítems marcados como de terceros (is_for_colleague = true)
            $filtered = $allItems->filter(fn ($it) => !(bool) $it->is_for_colleague)->values();
            $excludedCount = $allItems->count() - $filtered->count();

            // 2) Respaldo para facturas compartidas registradas antes de activar is_for_colleague
            $sharedTargetTotal = null;
            $sharedOriginalTotal = null;
            if ($excludedCount === 0) {
                $sharedInfo = $this->detectSharedTargets($invoice);
                if ($sharedInfo !== null) {
                    $sharedTargetTotal = $sharedInfo['taller_target'];
                    $sharedOriginalTotal = $sharedInfo['full_total'];
                    $legacyExcludedIds = $this->detectLegacyThirdPartyItemIds($invoice, $filtered, $sharedInfo);
                    if (!empty($legacyExcludedIds)) {
                        $filtered = $filtered->reject(fn ($it) => in_array($it->id, $legacyExcludedIds, true))->values();
                        $excludedCount = count($legacyExcludedIds);
                    }
                }
            }

            $lines = $filtered->map(function ($item) use ($invoice) {
                $qty = (float) $item->quantity > 0 ? (float) $item->quantity : 1.0;
                $subtotal = round((float) $item->subtotal, 2);
                $discount = round((float) ($item->discount ?? 0), 2);
                $tax = $invoice->document_type === Invoice::DOC_SALE_NOTE
                    ? 0.00
                    : round((float) ($item->tax ?? 0), 2);

                $unitPrice = (float) $item->unit_price;
                if ($unitPrice <= 0 && $qty > 0) {
                    $unitPrice = round(($subtotal + $discount) / $qty, 4);
                }

                // En facturas del SRI, subtotal (precioTotalSinImpuesto) ya incluye el descuento aplicado.
                // Por ello el total real de la línea con impuestos es siempre subtotal + tax.
                $lineTotal = round($subtotal + $tax, 2);

                return [
                    'code' => trim((string) ($item->code ?: '-')),
                    'description' => trim((string) ($item->description ?: 'Ítem sin descripción')),
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                    'subtotal' => $subtotal,
                    'tax' => $tax,
                    'total' => $lineTotal,
                    'item_type' => (int) ($item->item_type ?? 1),
                    'usage_type' => (string) ($item->usage_type ?? ''),
                ];
            })->all();

            return [
                'lines' => $lines,
                'excluded_count' => $excludedCount,
                'shared_target_total' => $sharedTargetTotal,
                'shared_original_total' => $sharedOriginalTotal,
            ];
        }

        // Caso Gasto General sin invoice_items (guardado en expense_details)
        $expenseDetails = $invoice->expenseDetails ?? collect();
        if ($expenseDetails->isNotEmpty()) {
            $isTaxed = $invoice->document_type !== Invoice::DOC_SALE_NOTE
                && (float) $invoice->tax > 0.001
                && (float) $invoice->subtotal > 0.001;

            $effectiveRate = $isTaxed
                ? ((float) $invoice->tax / (float) $invoice->subtotal)
                : 0.0;

            $detailsCount = $expenseDetails->count();
            $runningSub = 0.0;
            $runningTax = 0.0;
            $targetSub = round((float) $invoice->subtotal, 2);
            $targetTax = round((float) $invoice->tax, 2);
            $detailsSum = round((float) $expenseDetails->sum('total'), 2);
            $matchesInvoiceTotal = abs($detailsSum - round((float) $invoice->total, 2)) <= 0.05;

            $lines = [];
            foreach ($expenseDetails->values() as $idx => $detail) {
                $tot = round((float) $detail->total, 2);

                if ($isTaxed) {
                    if ($matchesInvoiceTotal && $idx === $detailsCount - 1) {
                        $sub = round(max(0.0, $targetSub - $runningSub), 2);
                        $tax = round(max(0.0, $targetTax - $runningTax), 2);
                        if (abs(($sub + $tax) - $tot) > 0.03) {
                            $sub = round($tot / (1 + $effectiveRate), 2);
                            $tax = round($tot - $sub, 2);
                        }
                    } else {
                        $sub = round($tot / (1 + $effectiveRate), 2);
                        $tax = round($tot - $sub, 2);
                    }
                } else {
                    $sub = $tot;
                    $tax = 0.00;
                }

                $runningSub += $sub;
                $runningTax += $tax;

                $catLabel = trim((string) ($detail->category ?? ''));
                $desc = trim((string) ($detail->description ?: 'Gasto de Taller'));
                if ($catLabel !== '' && strtolower($catLabel) !== 'general' && stripos($desc, $catLabel) === false) {
                    $desc .= " ({$catLabel})";
                }

                $lines[] = [
                    'code' => 'GASTO-' . str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT),
                    'description' => $desc,
                    'quantity' => 1.0,
                    'unit_price' => $sub,
                    'discount' => 0.00,
                    'subtotal' => $sub,
                    'tax' => $tax,
                    'total' => round($sub + $tax, 2),
                    'item_type' => 2,
                    'usage_type' => 'workshop_consumable',
                ];
            }

            return [
                'lines' => $lines,
                'excluded_count' => 0,
            ];
        }

        // Respaldo final si una factura antigua no tiene detalle en ninguna tabla
        $sub = round((float) $invoice->subtotal, 2);
        $disc = round((float) ($invoice->discount ?? 0), 2);
        $tax = $invoice->document_type === Invoice::DOC_SALE_NOTE ? 0.00 : round((float) $invoice->tax, 2);
        $tot = round($sub + $tax, 2);

        return [
            'lines' => [
                [
                    'code' => 'COMP-001',
                    'description' => $invoice->is_expense ? 'Gasto Operativo de Taller' : 'Compra Registrada de Taller',
                    'quantity' => 1.0,
                    'unit_price' => $sub + $disc,
                    'discount' => $disc,
                    'subtotal' => $sub,
                    'tax' => $tax,
                    'total' => $tot,
                    'item_type' => $invoice->is_expense ? 2 : 1,
                    'usage_type' => $invoice->is_expense ? 'workshop_consumable' : 'commercial_product',
                ],
            ],
            'excluded_count' => 0,
        ];
    }

    /**
     * Detecta si existe información de factura compartida en FinanceRecord o AccountPayable.
     */
    private function detectSharedTargets(Invoice $invoice): ?array
    {
        $sharedRecord = ($invoice->financeRecords ?? collect())->first(function ($fr) {
            return is_string($fr->description) && stripos($fr->description, 'Comprobante Compartido:') !== false;
        });

        if ($sharedRecord && preg_match('/Comprobante Compartido:\s*Taller\s*\$([0-9.,]+)\s*\/\s*Total\s*\$([0-9.,]+)/i', $sharedRecord->description, $m)) {
            $tallerTarget = (float) str_replace(',', '', $m[1]);
            $fullTotal = (float) str_replace(',', '', $m[2]);
            if (($fullTotal - $tallerTarget) > 0.05) {
                return [
                    'taller_target' => round($tallerTarget, 2),
                    'full_total' => round($fullTotal, 2),
                ];
            }
        }

        // Factura compartida a crédito: AccountPayable guarda el monto asumido por el taller
        if ($invoice->accountPayable) {
            $payableAmt = round((float) $invoice->accountPayable->total_amount, 2);
            $invTotal = round((float) $invoice->total, 2);
            if ($payableAmt > 0 && ($invTotal - $payableAmt) > 0.05) {
                return [
                    'taller_target' => $payableAmt,
                    'full_total' => $invTotal,
                ];
            }
        }

        return null;
    }

    /**
     * Detecta ítems de terceros en facturas compartidas guardadas antes de activar la columna is_for_colleague.
     */
    private function detectLegacyThirdPartyItemIds(Invoice $invoice, Collection $items, ?array $sharedInfo = null): array
    {
        $sharedInfo = $sharedInfo ?? $this->detectSharedTargets($invoice);
        if ($sharedInfo === null) {
            return [];
        }

        $tallerTarget = $sharedInfo['taller_target'];
        $fullTotal = $sharedInfo['full_total'];
        $tercerosTarget = round($fullTotal - $tallerTarget, 2);

        if ($tercerosTarget <= 0.05) {
            return [];
        }

        // En el flujo manual anterior, los ítems desmarcados (terceros) se guardaban con item_type = 2
        $nonType2Total = round($items->filter(fn ($it) => (int) $it->item_type !== 2)
            ->sum(fn ($it) => round((float) $it->subtotal + (float) $it->tax, 2)), 2);

        $type2Items = $items->filter(fn ($it) => (int) $it->item_type === 2)->values();

        if ($type2Items->isNotEmpty() && abs($nonType2Total - $tallerTarget) <= 0.08) {
            return $type2Items->pluck('id')->all();
        }

        // Buscar subconjunto exacto entre los ítems item_type = 2 cuya suma coincida con tercerosTarget
        if ($type2Items->isNotEmpty() && $type2Items->count() <= 16) {
            $subsetIds = $this->findSubsetMatchingAmount($type2Items, $tercerosTarget, 0.08);
            if (!empty($subsetIds)) {
                return $subsetIds;
            }
        }

        return [];
    }

    /**
     * Busca un subconjunto de ítems cuya suma (subtotal + tax) coincida con un monto objetivo.
     */
    private function findSubsetMatchingAmount(Collection $candidates, float $target, float $tolerance = 0.08): array
    {
        $n = $candidates->count();
        $amounts = $candidates->map(fn ($it) => round((float) $it->subtotal + (float) $it->tax, 2))->all();
        $ids = $candidates->pluck('id')->all();

        $bestMatch = [];
        $bestDiff = $tolerance + 1.0;

        $limit = 1 << $n;
        for ($mask = 1; $mask < $limit; $mask++) {
            $sum = 0.0;
            for ($i = 0; $i < $n; $i++) {
                if (($mask & (1 << $i)) !== 0) {
                    $sum += $amounts[$i];
                }
            }
            $diff = abs($sum - $target);
            if ($diff <= $tolerance && $diff < $bestDiff) {
                $bestDiff = $diff;
                $match = [];
                for ($i = 0; $i < $n; $i++) {
                    if (($mask & (1 << $i)) !== 0) {
                        $match[] = $ids[$i];
                    }
                }
                $bestMatch = $match;
                if ($diff < 0.005) {
                    break;
                }
            }
        }

        return $bestMatch;
    }

    /**
     * Extrae estructura oficial SRI (No. documento, ambiente, emisión, clave de acceso) desde access_key.
     */
    private function parseSriMetadata(Invoice $invoice): array
    {
        $rawKey = preg_replace('/\D/', '', (string) ($invoice->access_key ?? ''));
        $isValidSriKey = strlen($rawKey) === 49;

        if ($isValidSriKey) {
            $estab = substr($rawKey, 24, 3);
            $ptoEmi = substr($rawKey, 27, 3);
            $secuencial = substr($rawKey, 30, 9);
            $ambienteCode = substr($rawKey, 23, 1);
            $emisionCode = substr($rawKey, 47, 1);

            $fechaAuth = $invoice->issue_date
                ? Carbon::parse($invoice->issue_date)->format('d/m/Y')
                : ($invoice->created_at ? Carbon::parse($invoice->created_at)->format('d/m/Y H:i:s') : '-');

            return [
                'has_sri_key' => true,
                'numero_formateado' => "{$estab}-{$ptoEmi}-{$secuencial}",
                'numero_autorizacion' => $rawKey,
                'clave_acceso' => $rawKey,
                'fecha_autorizacion' => $fechaAuth,
                'ambiente' => $ambienteCode === '1' ? 'PRUEBAS' : 'PRODUCCIÓN',
                'emision' => $emisionCode === '1' ? 'NORMAL' : 'CONTINGENCIA',
            ];
        }

        $num = trim((string) ($invoice->invoice_number ?: 'S/N'));

        return [
            'has_sri_key' => false,
            'numero_formateado' => $num,
            'numero_autorizacion' => 'COMPROBANTE FÍSICO / REGISTRO MANUAL',
            'clave_acceso' => '',
            'fecha_autorizacion' => $invoice->issue_date ? Carbon::parse($invoice->issue_date)->format('d/m/Y') : '-',
            'ambiente' => 'PRODUCCIÓN',
            'emision' => 'NORMAL',
        ];
    }

    /**
     * Infere "OBLIGADO A LLEVAR CONTABILIDAD" del proveedor según RUC/Razón Social.
     */
    private function inferObligadoContabilidad(string $ruc, string $name): string
    {
        $digits = preg_replace('/\D/', '', $ruc);
        if (strlen($digits) === 13 && in_array($digits[2], ['6', '9'], true)) {
            return 'SI';
        }
        if (preg_match('/\b(CIA\.?\s*LTDA\.?|S\.?\s*A\.?|S\.?\s*A\.?\s*S\.?|C\.?\s*A\.?|LTDA\.?)\b/i', $name)) {
            return 'SI';
        }

        return 'NO';
    }

    /**
     * Construye las formas de pago SRI a partir de los registros financieros / cuenta por pagar.
     */
    private function buildFormasPago(Invoice $invoice, float $valorTotal): array
    {
        $mapMethod = function (?string $method, $account = null): string {
            $m = strtolower(trim((string) $method));
            $accType = strtolower(trim((string) ($account?->type ?? '')));
            $accName = strtolower(trim((string) ($account?->name ?? '')));

            if (
                $m === '20' ||
                str_contains($m, 'transfer') ||
                str_contains($m, 'deposito') ||
                str_contains($m, 'depósito') ||
                str_contains($m, 'cheque') ||
                str_contains($m, 'banco') ||
                $accType === 'bank' ||
                str_contains($accName, 'banco') ||
                str_contains($accName, 'pichincha') ||
                str_contains($accName, 'guayaquil') ||
                str_contains($accName, 'produbanco')
            ) {
                return 'OTROS CON UTILIZACION DEL SISTEMA FINANCIERO';
            }

            if ($m === '16' || str_contains($m, 'debito') || str_contains($m, 'débito')) {
                return 'TARJETA DE DEBITO';
            }

            if ($m === '19' || str_contains($m, 'tarjeta')) {
                return 'TARJETA DE CREDITO';
            }

            return 'SIN UTILIZACION DEL SISTEMA FINANCIERO';
        };

        $grouped = [];

        if ($invoice->financeRecords && $invoice->financeRecords->isNotEmpty()) {
            foreach ($invoice->financeRecords as $fr) {
                if ($fr->paymentDistributions && $fr->paymentDistributions->isNotEmpty()) {
                    foreach ($fr->paymentDistributions as $pd) {
                        $label = $mapMethod($pd->payment_method ?? $fr->payment_method, $pd->account ?? null);
                        $grouped[$label] = ($grouped[$label] ?? 0.0) + (float) $pd->amount;
                    }
                } else {
                    $label = $mapMethod($fr->payment_method ?? 'cash');
                    $grouped[$label] = ($grouped[$label] ?? 0.0) + (float) $fr->amount;
                }
            }
        }

        $formasPago = [];

        if (!empty($grouped)) {
            $sumRecorded = array_sum($grouped);
            if (count($grouped) === 1) {
                $onlyLabel = array_key_first($grouped);
                $formasPago[] = [
                    'descripcion' => $onlyLabel,
                    'total' => $valorTotal,
                    'plazo' => '0',
                    'tiempo' => 'días',
                ];
            } else {
                $remaining = $valorTotal;
                $labels = array_keys($grouped);
                $lastIdx = count($labels) - 1;
                foreach ($labels as $idx => $label) {
                    if ($idx === $lastIdx) {
                        $amt = round(max(0.0, $remaining), 2);
                    } else {
                        $ratio = $sumRecorded > 0 ? ($grouped[$label] / $sumRecorded) : 0;
                        $amt = round($valorTotal * $ratio, 2);
                        $remaining -= $amt;
                    }
                    $formasPago[] = [
                        'descripcion' => $label,
                        'total' => $amt,
                        'plazo' => '0',
                        'tiempo' => 'días',
                    ];
                }
            }
        } elseif ($invoice->accountPayable) {
            $days = 30;
            if ($invoice->accountPayable->due_date && $invoice->issue_date) {
                $diff = Carbon::parse($invoice->issue_date)->diffInDays(Carbon::parse($invoice->accountPayable->due_date), false);
                if ($diff > 0) {
                    $days = (int) $diff;
                }
            }
            $formasPago[] = [
                'descripcion' => 'OTROS CON UTILIZACION DEL SISTEMA FINANCIERO',
                'total' => $valorTotal,
                'plazo' => (string) $days,
                'tiempo' => 'días',
            ];
        } else {
            $formasPago[] = [
                'descripcion' => 'SIN UTILIZACION DEL SISTEMA FINANCIERO',
                'total' => $valorTotal,
                'plazo' => '0',
                'tiempo' => 'días',
            ];
        }

        return $formasPago;
    }

    /**
     * Genera el nombre de archivo PDF limpio.
     */
    public function buildFileName(Invoice $invoice): string
    {
        $docPrefix = match ($invoice->document_type) {
            Invoice::DOC_SALE_NOTE => 'Nota_Venta_Compra',
            Invoice::DOC_INTERNAL => 'Comprobante_Compra',
            default => 'Factura_Compra',
        };

        $number = preg_replace('/[^A-Za-z0-9\-_]/', '', (string) ($invoice->invoice_number ?: $invoice->id));
        $supplierSlug = $invoice->supplier?->name
            ? Str::limit(Str::upper(Str::slug($invoice->supplier->name, '_')), 32, '')
            : 'PROVEEDOR';

        return "{$docPrefix}_{$number}_{$supplierSlug}.pdf";
    }
}
