<?php

namespace App\Services\SRI;

use App\Models\Sales\Sale;
use App\Models\Sales\CreditNote;
use App\Models\Config\Sucursale;
use App\Mail\SRI\InvoiceElectronicMail;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Orquestador principal del flujo de Facturación Electrónica SRI Ecuador.
 *
 * Flujo:
 *  1. Calcular subtotales por tarifa IVA
 *  2. Generar XML  (XmlGeneratorService)
 *  3. Firmar XML   (FirmaElectronicaService)
 *  4. Guardar XML  en storage/app/xmls/
 *  5. Enviar al SRI (SriWebServiceService::enviarComprobante)
 *  6. Si RECIBIDA → consultar autorización
 *  7. Si AUTORIZADA → generar RIDE PDF y guardar
 *  8. Actualizar registro en BD
 */
class ElectronicInvoiceService
{
    public function __construct(
        private XmlGeneratorService    $xmlGenerator,
        private FirmaElectronicaService $firmaService,
        private SriWebServiceService   $sriWs
    ) {}

    /**
     * Punto de entrada principal. Procesa una venta como factura electrónica.
     *
     * @throws Exception
     */
    public function procesar(Sale $sale): void
    {
        if ($sale->document_type !== 'invoice') {
            throw new Exception("El documento #{$sale->document_number} no es una factura electrónica.");
        }

        if (in_array($sale->status, ['draft', 'canceled'], true)) {
            throw new Exception("No se puede emitir al SRI un comprobante en estado '{$sale->status}'.");
        }

        // Cargar relaciones necesarias
        $sale->load(['details.product', 'client', 'vehicle', 'user']);

        $sucursal = $this->obtenerSucursal($sale);
        if (!empty($sucursal->ambiente)) {
            $this->sriWs->setAmbiente((int) $sucursal->ambiente);
        }

        // ── Paso 1: Calcular subtotales por tarifa ───────────────────────
        $subtotales = $this->calcularSubtotalesPorTarifa($sale);
        $sale->update($subtotales);

        // ── Paso 2: Generar XML ──────────────────────────────────────────
        $xmlString = $this->xmlGenerator->generar($sale, $sucursal);
        $sale->refresh();
        Log::info("[SRI] XML generado para venta #{$sale->id}, Clave: {$sale->sri_access_key}");

        // ── Paso 3: Firmar XML ───────────────────────────────────────────
        $relPath = ltrim($sucursal->firma_electronica, '/');
        $candidates = [
            storage_path('app/' . $relPath),
            storage_path('app/private/' . $relPath),
            storage_path('app/public/' . $relPath),
            storage_path($relPath),
            public_path('storage/' . $relPath),
        ];

        $p12Path = null;
        foreach ($candidates as $cand) {
            if (file_exists($cand)) {
                $p12Path = $cand;
                break;
            }
        }

        if (!$p12Path) {
            throw new Exception("Archivo de firma electrónica (.p12) no encontrado en: " . storage_path('app/' . $relPath));
        }

        $xmlFirmado = $this->firmaService->firmar($xmlString, $p12Path, $sucursal->password_firma ?? '');
        Log::info("[SRI] XML firmado para venta #{$sale->id}");

        // ── Paso 4: Guardar XML firmado ──────────────────────────────────
        $fileKey = $sale->sri_access_key ?: ($sale->document_number ?: 'factura_' . $sale->id);
        $xmlPath = $this->guardarArchivo($xmlFirmado, $fileKey, 'xmls', 'xml');
        $sale->update([
            'xml_path'   => $xmlPath,
            'sri_status' => 'FIRMADA',
        ]);

        // ── Paso 5: Enviar al SRI ────────────────────────────────────────
        $sale->update(['sri_status' => 'ENVIADA']);
        $recepcion = $this->sriWs->enviarComprobante($xmlFirmado);
        Log::info("[SRI] Respuesta recepción venta #{$sale->id}: " . $recepcion['estado']);

        if ($recepcion['estado'] !== 'RECIBIDA') {
            $errores = implode(' | ', $recepcion['errores']);
            if (str_contains(strtoupper($errores), 'CLAVE ACCESO REGISTRADA') || str_contains(strtoupper($errores), 'CLAVE CONSULTADA')) {
                Log::info("[SRI] Clave ya registrada en SRI para venta #{$sale->id}, consultando autorización existente.");
            } else {
                $sale->update([
                    'sri_status' => 'DEVUELTA',
                    'sri_error'  => $errores,
                ]);
                throw new Exception("SRI devolvió el comprobante: {$errores}");
            }
        }

        // ── Paso 6: Consultar autorización (esperar 3 segundos) ──────────
        sleep(3);
        $autorizacion = $this->sriWs->autorizarComprobante($sale->sri_access_key);
        $estadoAut = strtoupper($autorizacion['estado'] ?? '');

        if ($estadoAut === 'AUTORIZADO' || $estadoAut === 'AUTORIZADA') {
            // ── Paso 7: Generar RIDE PDF ─────────────────────────────────
            $ridePath = $this->generarRide($sale->fresh(['details', 'client', 'vehicle', 'workOrder']), $sucursal, $autorizacion);

            $sale->update([
                'sri_status'             => 'AUTORIZADA',
                'sri_authorization_date' => $autorizacion['fechaAutorizacion'],
                'sri_error'              => null,
                'pdf_path'               => $ridePath,
            ]);

            Log::info("[SRI] Factura #{$sale->id} AUTORIZADA. Clave: {$sale->sri_access_key}");

            // ── Paso 8: Enviar documentos por correo al cliente ──────────
            $this->enviarPorCorreo($sale->fresh(['details', 'client', 'vehicle', 'workOrder']));

        } elseif (str_contains($estadoAut, 'PROCESO')) {
            // El SRI puede demorar; dejar en ENVIADA para reintentar luego
            Log::warning("[SRI] Venta #{$sale->id} aún EN_PROCESO en el SRI.");
            $sale->update(['sri_status' => 'ENVIADA']);

        } else {
            $errores = implode(' | ', $autorizacion['errores']);
            $sale->update([
                'sri_status' => 'RECHAZADA',
                'sri_error'  => $errores,
            ]);
            throw new Exception("SRI rechazó el comprobante: {$errores}");
        }
    }

    /**
     * Procesa una Nota de Crédito electrónica (Comprobante 04).
     *
     * @throws Exception
     */
    public function procesarNotaCredito(CreditNote $creditNote): void
    {
        $sale = $creditNote->sale;
        $sale->load(['details.product', 'client', 'vehicle', 'user']);

        $sucursal = $this->obtenerSucursal($sale);
        if (!empty($sucursal->ambiente)) {
            $this->sriWs->setAmbiente((int) $sucursal->ambiente);
        }

        // Subtotales de la factura original para la NC
        $subtotales = $this->calcularSubtotalesPorTarifa($sale);
        $creditNote->update([
            'subtotal_iva_15' => $subtotales['subtotal_iva_15'],
            'subtotal_iva_0'  => $subtotales['subtotal_iva_0'],
        ]);

        // 1. Generar XML Nota de Crédito
        $xmlString = $this->xmlGenerator->generarNotaCredito($creditNote, $sucursal);
        $creditNote->refresh();
        Log::info("[SRI-NC] XML generado para NC #{$creditNote->id}, Clave: {$creditNote->sri_access_key}");

        // 2. Firmar XML
        $relPath = ltrim($sucursal->firma_electronica, '/');
        $candidates = [
            storage_path('app/' . $relPath),
            storage_path('app/private/' . $relPath),
            storage_path('app/public/' . $relPath),
            storage_path($relPath),
            public_path('storage/' . $relPath),
        ];

        $p12Path = null;
        foreach ($candidates as $cand) {
            if (file_exists($cand)) {
                $p12Path = $cand;
                break;
            }
        }

        if (!$p12Path) {
            throw new Exception("Archivo de firma electrónica (.p12) no encontrado en: " . storage_path('app/' . $relPath));
        }

        $xmlFirmado = $this->firmaService->firmar($xmlString, $p12Path, $sucursal->password_firma ?? '');
        Log::info("[SRI-NC] XML firmado para NC #{$creditNote->id}");

        // 3. Guardar XML firmado
        $fileKey = $creditNote->sri_access_key ?: ($creditNote->document_number ?: 'nc_' . $creditNote->id);
        $xmlPath = $this->guardarArchivo($xmlFirmado, $fileKey, 'xmls', 'xml');
        $creditNote->update([
            'xml_path'   => $xmlPath,
            'sri_status' => 'FIRMADA',
        ]);

        // 4. Enviar al SRI
        $creditNote->update(['sri_status' => 'ENVIADA']);
        $recepcion = $this->sriWs->enviarComprobante($xmlFirmado);
        Log::info("[SRI-NC] Respuesta recepción NC #{$creditNote->id}: " . $recepcion['estado']);

        if ($recepcion['estado'] !== 'RECIBIDA') {
            $errores = implode(' | ', $recepcion['errores']);
            if (str_contains(strtoupper($errores), 'CLAVE ACCESO REGISTRADA') || str_contains(strtoupper($errores), 'CLAVE CONSULTADA')) {
                Log::info("[SRI-NC] Clave ya registrada en SRI para NC #{$creditNote->id}, consultando autorización existente.");
            } else {
                $creditNote->update([
                    'sri_status' => 'DEVUELTA',
                    'sri_error'  => $errores,
                ]);
                throw new Exception("SRI devolvió la Nota de Crédito: {$errores}");
            }
        }

        // 5. Consultar autorización
        sleep(3);
        $autorizacion = $this->sriWs->autorizarComprobante($creditNote->sri_access_key);
        $estadoAut = strtoupper($autorizacion['estado'] ?? '');

        if ($estadoAut === 'AUTORIZADO' || $estadoAut === 'AUTORIZADA') {
            $ridePath = $this->generarRideNotaCredito($creditNote, $sucursal, $autorizacion);

            $creditNote->update([
                'sri_status'             => 'AUTORIZADA',
                'sri_authorization_date' => $autorizacion['fechaAutorizacion'],
                'sri_error'              => null,
                'pdf_path'               => $ridePath,
            ]);

            // Marcar factura original como ANULADA formalmente
            $sale->update(['status' => 'canceled', 'payment_status' => 'canceled']);

            Log::info("[SRI-NC] Nota de Crédito #{$creditNote->id} AUTORIZADA. Clave: {$creditNote->sri_access_key}");

        } elseif (str_contains($estadoAut, 'PROCESO')) {
            Log::warning("[SRI-NC] NC #{$creditNote->id} aún EN_PROCESO en el SRI.");
            $creditNote->update(['sri_status' => 'ENVIADA']);
        } else {
            $errores = implode(' | ', $autorizacion['errores']);
            $creditNote->update([
                'sri_status' => 'RECHAZADA',
                'sri_error'  => $errores,
            ]);
            throw new Exception("SRI rechazó la Nota de Crédito: {$errores}");
        }
    }

    /**
     * Genera el RIDE (PDF) de la Nota de Crédito electrónica.
     */
    public function generarRideNotaCredito(CreditNote $creditNote, Sucursale $sucursal, array $autorizacion): string
    {
        $creditNote->loadMissing(['sale.details.product', 'sale.client', 'sale.vehicle']);

        $pdf = Pdf::loadView('pdf.ride_nc', [
            'creditNote'   => $creditNote,
            'sucursal'     => $sucursal,
            'autorizacion' => $autorizacion,
        ])->setPaper('A4', 'portrait');

        $content = $pdf->output();
        $fileKey = $creditNote->sri_access_key ?: ($creditNote->document_number ?: 'nc_' . $creditNote->id);
        return $this->guardarArchivo($content, $fileKey, 'rides', 'pdf');
    }

    /**
     * Calcula los subtotales por tarifa de IVA desde los detalles de la venta.
     */
    public function calcularSubtotalesPorTarifa(Sale $sale): array
    {
        $subtotals = [
            'subtotal_iva_15'    => 0.0,
            'subtotal_iva_0'     => 0.0,
            'subtotal_no_objeto' => 0.0,
            'subtotal_exento'    => 0.0,
        ];

        foreach ($sale->details as $detalle) {
            $base = ((float)$detalle->quantity * (float)$detalle->price) - (float)$detalle->discount;
            $rate = (float)$detalle->tax_rate;

            if ($rate == 15) {
                $subtotals['subtotal_iva_15'] += $base;
            } elseif ($rate == 0) {
                $subtotals['subtotal_iva_0'] += $base;
            } elseif ($rate < 0) { // Códigos especiales como -1 para 'No Objeto'
                $subtotals['subtotal_no_objeto'] += $base;
            } else {
                // Agrupar otras tarifas de IVA (ej. 12%) en el subtotal 0 por simplicidad,
                // aunque el XML las separará correctamente. O podrías añadir más campos si es necesario.
                // Para la mayoría de casos actuales (0 y 15), esto es suficiente.
            }
        }

        return array_map(fn($value) => round($value, 2), $subtotals);
    }

    /**
     * Genera el RIDE (PDF) de la factura electrónica.
     */
    public function generarRide(Sale $sale, Sucursale $sucursal, array $autorizacion): string
    {
        $pdf = Pdf::loadView('pdf.ride', [
            'sale'         => $sale,
            'sucursal'     => $sucursal,
            'autorizacion' => $autorizacion,
        ])->setPaper('A4', 'portrait');

        $content = $pdf->output();
        $fileKey = $sale->sri_access_key ?: ($sale->document_number ?: 'factura_' . $sale->id);
        return $this->guardarArchivo($content, $fileKey, 'rides', 'pdf');
    }

    /**
     * Guarda un archivo en storage/app/{directorio}/{año}/{mes}/{nombre}.{ext}
     * y retorna la ruta relativa.
     */
    private function guardarArchivo(string $contenido, string $nombre, string $directorio, string $ext): string
    {
        $año  = now()->format('Y');
        $mes  = now()->format('m');
        $path = "{$directorio}/{$año}/{$mes}/{$nombre}.{$ext}";

        Storage::put($path, $contenido);

        return $path;
    }

    /**
     * Obtiene la sucursal del emisor asociada a la venta.
     */
    private function obtenerSucursal(Sale $sale): Sucursale
    {
        // Intentar obtener sucursal del cliente o del usuario
        $sucursalId = $sale->client->sucursale_id
            ?? optional($sale->user)->sucursale_id
            ?? 1;

        $sucursal = Sucursale::find($sucursalId) ?? Sucursale::first();

        if (!$sucursal) {
            throw new Exception('No se encontró una sucursal configurada para emitir facturas electrónicas.');
        }

        if (empty($sucursal->ruc)) {
            throw new Exception('La sucursal no tiene RUC configurado.');
        }

        if (empty($sucursal->firma_electronica)) {
            throw new Exception('La sucursal no tiene firma electrónica (.p12) configurada.');
        }

        return $sucursal;
    }

    /**
     * Envía la factura electrónica (PDF y XML) al correo del cliente.
     */
    public function enviarPorCorreo(Sale $sale, ?string $destinatario = null): bool
    {
        try {
            $email = $destinatario ?: ($sale->client->email ?? null);

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Log::info("[SRI] No se envió correo para venta #{$sale->id}: Cliente sin email válido.");
                $sale->update([
                    'email_send_status' => 'failed',
                    'email_send_error'  => 'Cliente sin correo electrónico válido.',
                ]);
                return false;
            }

            Mail::to($email)->send(new InvoiceElectronicMail($sale));
            $sale->update([
                'email_sent_at'     => now(),
                'email_sent_to'     => $email,
                'email_send_status' => 'sent',
                'email_send_error'  => null,
            ]);
            Log::info("[SRI] Correo de Factura #{$sale->id} enviado exitosamente a: {$email}");
            return true;

        } catch (Exception $e) {
            Log::error("[SRI] Error al enviar correo de Factura #{$sale->id}: " . $e->getMessage());
            try {
                $sale->update([
                    'email_sent_to'     => $destinatario ?: ($sale->client->email ?? $sale->email_sent_to),
                    'email_send_status' => 'failed',
                    'email_send_error'  => mb_substr($e->getMessage(), 0, 500),
                ]);
            } catch (Exception $_) {}
            return false;
        }
    }
}