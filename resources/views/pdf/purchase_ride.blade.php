<!doctype html>
<html lang="es">

<head>
    <meta charset="utf-8">
    <title>{{ $docTypeLabel }} {{ $sriMeta['numero_formateado'] }}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <style>
        @page {
            size: letter portrait;
            margin: 10mm 14mm 18mm 14mm;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: Helvetica, Arial, sans-serif;
            font-size: 9.5px;
            color: #0f172a;
            line-height: 1.2;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        table tr td {
            padding: 0;
        }

        .bold {
            font-weight: bold;
        }

        .semibold {
            font-weight: 600;
        }

        .right {
            text-align: right;
        }

        .center {
            text-align: center;
        }

        .uppercase {
            text-transform: uppercase;
        }

        .valign-top {
            vertical-align: top;
        }

        /* ── CABECERA SRI OFICIAL (2 COLUMNAS) ── */
        .sri-header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
        }

        .sri-header-left {
            width: 48%;
            vertical-align: top;
            padding-right: 6px;
            text-align: left;
        }

        .sri-header-spacer {
            width: 2.5%;
        }

        .sri-header-right {
            width: 49.5%;
            vertical-align: top;
            text-align: left;
        }

        .sri-box {
            border: 1.2px solid #111111;
            border-radius: 8px;
            padding: 10px 13px;
            background: #ffffff;
        }

        .emitter-badge {
            display: inline-block;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            color: #334155;
            font-size: 7.5px;
            font-weight: bold;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            padding: 2px 7px;
            border-radius: 4px;
            margin-bottom: 6px;
        }

        .company-name {
            font-size: 11.5px;
            font-weight: bold;
            color: #0f172a;
            text-transform: uppercase;
            line-height: 1.3;
            margin-bottom: 4px;
        }

        .company-trade-name {
            font-size: 9px;
            font-weight: bold;
            color: #475569;
            text-transform: uppercase;
            margin-bottom: 7px;
        }

        .company-details-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.8px;
            line-height: 1.35;
            margin-top: 4px;
            margin-bottom: 6px;
        }

        .comp-label {
            width: 35%;
            font-weight: bold;
            vertical-align: top;
            color: #1e293b;
            padding: 2px 0;
        }

        .comp-val {
            width: 65%;
            vertical-align: top;
            color: #334155;
            padding: 2px 0;
            word-wrap: break-word;
        }

        .company-tax-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.8px;
            margin-top: 6px;
            border-top: 1px solid #e2e8f0;
            padding-top: 4px;
        }

        .tax-label {
            font-weight: bold;
            color: #1e293b;
            padding: 3px 0 1px 0;
        }

        .tax-val {
            font-weight: bold;
            color: #0f172a;
            text-align: right;
            padding: 3px 0 1px 0;
        }

        /* ── DERECHA: DATOS TRIBUTARIOS SRI ── */
        .fiscal-ruc {
            font-size: 16px;
            font-weight: bold;
            color: #0f172a;
            letter-spacing: 0.4px;
            border-bottom: 1px solid #cbd5e1;
            padding-bottom: 5px;
            margin-bottom: 6px;
        }

        .fiscal-doc-type {
            font-size: 13.5px;
            font-weight: bold;
            color: #0f172a;
            letter-spacing: 0.5px;
            margin-bottom: 5px;
        }

        .fiscal-doc-number {
            font-size: 9.5px;
            color: #1e293b;
            margin-bottom: 7px;
        }

        .doc-num-label {
            font-weight: bold;
        }

        .doc-num-value {
            font-weight: bold;
            font-size: 11px;
            color: #0f172a;
            letter-spacing: 0.3px;
        }

        .auth-label {
            font-size: 8.2px;
            font-weight: bold;
            color: #1e293b;
            text-transform: uppercase;
            margin-bottom: 2px;
        }

        .auth-number {
            font-size: 8.2px;
            font-family: 'Courier New', Courier, monospace;
            color: #0f172a;
            word-break: break-all;
            margin-bottom: 7px;
            letter-spacing: 0.2px;
            line-height: 1.2;
        }

        .fiscal-meta-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.5px;
            margin-bottom: 7px;
        }

        .meta-label {
            font-weight: bold;
            color: #1e293b;
            padding: 1.5px 0;
            width: 52%;
        }

        .meta-val {
            color: #0f172a;
            padding: 1.5px 0;
            width: 48%;
        }

        .access-key-container {
            margin-top: 4px;
        }

        .access-key-label {
            font-size: 8.2px;
            font-weight: bold;
            color: #1e293b;
            margin-bottom: 3px;
        }

        .barcode-box {
            text-align: center;
            margin: 2px 0;
        }

        .access-key-digits {
            text-align: center;
            font-family: 'Courier New', Courier, monospace;
            font-size: 7.8px;
            color: #0f172a;
            letter-spacing: 0.2px;
            margin-top: 2px;
        }

        .access-key-empty {
            text-align: center;
            color: #64748b;
            font-size: 8px;
            padding: 6px 0;
            border: 1px dashed #cbd5e1;
            border-radius: 4px;
        }

        /* ── CARD BOXES (COMPRADOR, INFO ADICIONAL, FORMAS DE PAGO) ── */
        .card-box {
            border: 1.1px solid #334155;
            border-radius: 6px;
            margin-bottom: 10px;
            overflow: hidden;
            background: #ffffff;
        }

        .card-header {
            background: #f1f5f9;
            color: #0f172a;
            padding: 4px 9px;
            font-size: 8.8px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-bottom: 1px solid #cbd5e1;
        }

        .card-body {
            padding: 5px 9px;
        }

        .buyer-table {
            width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
        }

        .buyer-table td {
            padding: 2px 2px;
            font-size: 8.8px;
            vertical-align: top;
            line-height: 1.25;
        }

        .b-label-w22 {
            width: 22%;
            font-weight: bold;
            color: #334155;
        }

        .b-val-w34 {
            width: 34%;
            color: #0f172a;
            word-wrap: break-word;
        }

        .b-label-w18 {
            width: 18%;
            font-weight: bold;
            color: #334155;
        }

        .b-val-w26 {
            width: 26%;
            color: #0f172a;
            word-wrap: break-word;
        }

        /* ── BANNER INFORMATIVO CUANDO ES FACTURA COMPARTIDA FILTRADA ── */
        .workshop-filter-note {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 5px;
            padding: 4px 8px;
            font-size: 8px;
            margin-bottom: 8px;
        }

        /* ── TABLA DE DETALLES SRI ── */
        .line-items-container {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin: 4px 0 10px 0;
            font-size: 8.5px;
            border: 1px solid #334155;
        }

        .line-items-container th {
            background: #f1f5f9;
            color: #0f172a;
            border-bottom: 1.5px solid #0f172a;
            border-right: 1px solid #cbd5e1;
            padding: 5px 4px;
            font-size: 7.5px;
            text-transform: uppercase;
            font-weight: bold;
            vertical-align: middle;
        }

        .line-items-container th:last-child {
            border-right: none;
        }

        .line-items-container td {
            padding: 4px 4px;
            border-bottom: 1px solid #e2e8f0;
            border-right: 1px solid #f1f5f9;
            font-size: 8.3px;
            color: #0f172a;
            vertical-align: middle;
        }

        .line-items-container td:last-child {
            border-right: none;
        }

        .line-items-container tbody tr:last-child td {
            border-bottom: none;
        }

        .th-subtext {
            font-size: 6.2px;
            font-weight: normal;
            color: #64748b;
            display: block;
        }

        .td-code {
            color: #334155;
            font-family: 'Courier New', Courier, monospace;
            font-size: 7.8px !important;
            word-break: break-all;
        }

        .td-desc {
            word-wrap: break-word;
            line-height: 1.25;
        }

        /* ── SECCIÓN INFERIOR (2 COLUMNAS OFICIALES SRI) ── */
        .bottom-layout-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
        }

        .bottom-left-col {
            width: 52%;
            vertical-align: top;
        }

        .bottom-spacer-col {
            width: 2.5%;
        }

        .bottom-right-col {
            width: 45.5%;
            vertical-align: top;
        }

        .info-table {
            width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
        }

        .info-table td {
            padding: 2px 2px;
            font-size: 8.3px;
            vertical-align: top;
        }

        .info-label {
            font-weight: bold;
            color: #334155;
            width: 36%;
        }

        .info-val {
            color: #0f172a;
            width: 64%;
            word-wrap: break-word;
        }

        .payment-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8px;
        }

        .payment-table th {
            background: #f8fafc;
            border-bottom: 1px solid #cbd5e1;
            padding: 3px 4px;
            font-size: 7.4px;
            font-weight: bold;
            color: #334155;
            text-transform: uppercase;
            text-align: left;
        }

        .payment-table td {
            padding: 3px 4px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 7.8px;
            color: #0f172a;
        }

        .payment-table tbody tr:last-child td {
            border-bottom: none;
        }

        /* ── TABLA DE TOTALES OFICIAL SRI ── */
        .totals-box {
            border: 1.1px solid #334155;
            border-radius: 6px;
            overflow: hidden;
            background: #ffffff;
        }

        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }

        .totals-table td {
            padding: 3.5px 8px;
            font-size: 8.5px;
            border-bottom: 1px solid #e2e8f0;
        }

        .totals-table tr:last-child td {
            border-bottom: none;
        }

        .tot-label {
            font-weight: bold;
            color: #1e293b;
            text-align: left;
            width: 66%;
        }

        .tot-val {
            font-weight: normal;
            color: #0f172a;
            text-align: right;
            width: 34%;
            font-family: 'Courier New', Courier, monospace;
            font-size: 8.8px;
        }

        .tot-highlight td {
            background: #0f172a;
            color: #ffffff !important;
            font-weight: bold !important;
            font-size: 9.8px !important;
            padding: 5.5px 8px !important;
        }

        /* ── PIE DE PÁGINA FIJO ── */
        .footer {
            position: fixed;
            bottom: -10mm;
            left: 0;
            right: 0;
            border-top: 1px solid #cbd5e1;
            padding-top: 4px;
            font-size: 7.2px;
            color: #64748b;
        }
    </style>
</head>

<body>
    {{-- ═══ CABECERA SRI OFICIAL (EMISOR PROVEEDOR + DATOS TRIBUTARIOS) ═══ --}}
    <table class="sri-header-table">
        <tr>
            {{-- COLUMNA IZQUIERDA: DATOS DEL PROVEEDOR EMISOR --}}
            <td class="sri-header-left">
                <div class="sri-box">
                    <div class="emitter-badge">EMISOR / PROVEEDOR</div>
                    <div class="company-name">{{ $emitter['name'] }}</div>
                    @if (!empty($emitter['trade_name']) && strtoupper($emitter['trade_name']) !== strtoupper($emitter['name']))
                        <div class="company-trade-name">{{ $emitter['trade_name'] }}</div>
                    @endif

                    <table class="company-details-table">
                        <tr>
                            <td class="comp-label">Dirección Matriz:</td>
                            <td class="comp-val">{{ $emitter['address'] }}</td>
                        </tr>
                        <tr>
                            <td class="comp-label">Dirección Sucursal:</td>
                            <td class="comp-val">{{ $emitter['address'] }}</td>
                        </tr>
                        @if (!empty($emitter['phone']))
                            <tr>
                                <td class="comp-label">Teléfono:</td>
                                <td class="comp-val">{{ $emitter['phone'] }}</td>
                            </tr>
                        @endif
                        @if (!empty($emitter['email']))
                            <tr>
                                <td class="comp-label">Correo:</td>
                                <td class="comp-val">{{ $emitter['email'] }}</td>
                            </tr>
                        @endif
                    </table>

                    <table class="company-tax-table">
                        <tr>
                            <td class="tax-label">OBLIGADO A LLEVAR CONTABILIDAD:</td>
                            <td class="tax-val">{{ $emitter['obligado_contabilidad'] }}</td>
                        </tr>
                    </table>
                </div>
            </td>

            <td class="sri-header-spacer"></td>

            {{-- COLUMNA DERECHA: DATOS TRIBUTARIOS SRI --}}
            <td class="sri-header-right">
                <div class="sri-box">
                    <div class="fiscal-ruc">R.U.C.: &nbsp;{{ $emitter['ruc'] }}</div>

                    <div class="fiscal-doc-type">{{ $docTypeLabel }}</div>

                    <div class="fiscal-doc-number">
                        <span class="doc-num-label">No.</span>
                        &nbsp;&nbsp;
                        <span class="doc-num-value">{{ $sriMeta['numero_formateado'] }}</span>
                    </div>

                    <div class="auth-label">NÚMERO DE AUTORIZACIÓN</div>
                    <div class="auth-number">{{ $sriMeta['numero_autorizacion'] }}</div>

                    <table class="fiscal-meta-table">
                        <tr>
                            <td class="meta-label">FECHA DE EMISIÓN / AUT.:</td>
                            <td class="meta-val">{{ $sriMeta['fecha_autorizacion'] }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">AMBIENTE:</td>
                            <td class="meta-val">{{ $sriMeta['ambiente'] }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">EMISIÓN:</td>
                            <td class="meta-val">{{ $sriMeta['emision'] }}</td>
                        </tr>
                    </table>

                    <div class="access-key-container">
                        <div class="access-key-label">CLAVE DE ACCESO</div>
                        @if ($sriMeta['has_sri_key'] && !empty($sriMeta['clave_acceso']))
                            <div class="barcode-box">
                                {!! \App\Helpers\PdfHelper::generateBarcodeHTML($sriMeta['clave_acceso'], 34) !!}
                            </div>
                            <div class="access-key-digits">{{ $sriMeta['clave_acceso'] }}</div>
                        @else
                            <div class="access-key-empty">DOCUMENTO SIN CLAVE DE ACCESO ELECTRÓNICA SRI</div>
                        @endif
                    </div>
                </div>
            </td>
        </tr>
    </table>

    {{-- ═══ DATOS DEL COMPRADOR / ADQUIRIENTE (TALLER) ═══ --}}
    <div class="card-box">
        <div class="card-header">Información del Comprador / Adquiriente</div>
        <div class="card-body">
            <table class="buyer-table">
                <tr>
                    <td class="b-label-w22">Razón Social / Nombres:</td>
                    <td class="b-val-w34 bold">{{ $buyer['name'] }}</td>
                    <td class="b-label-w18">Identificación:</td>
                    <td class="b-val-w26 bold">{{ $buyer['ruc'] }}</td>
                </tr>
                <tr>
                    <td class="b-label-w22">Fecha Emisión:</td>
                    <td class="b-val-w34">{{ $fechaEmision }}</td>
                    <td class="b-label-w18">Teléfono:</td>
                    <td class="b-val-w26">{{ $buyer['phone'] ?: 'Sin información' }}</td>
                </tr>
                <tr>
                    <td class="b-label-w22">Dirección:</td>
                    <td colspan="3" style="color: #0f172a;">{{ $buyer['address'] }}</td>
                </tr>
            </table>
        </div>
    </div>

    @if ($isSharedFiltered)
        <div class="workshop-filter-note">
            <strong>Detalle Exclusivo del Taller:</strong>
            @if ($excludedThirdPartyCount > 0)
                Este comprobante muestra únicamente los rubros correspondientes a los gastos y adquisiciones del taller (se excluyeron {{ $excludedThirdPartyCount }} ítem(s) de terceros) con Subtotal, IVA y Total recalculados exactamente sobre los rubros incluidos.
            @else
                Comprobante compartido: Subtotal, IVA y Total reflejan únicamente el monto correspondiente a los gastos asumidos por el taller.
            @endif
        </div>
    @endif

    {{-- ═══ TABLA DE DETALLES (RUBROS DEL TALLER) ═══ --}}
    @php
        $descWidth = $hasAnyDiscount ? '38%' : '45%';
    @endphp
    <table class="line-items-container">
        <thead>
            <tr>
                <th style="width: 12%; text-align: left;">Cód. Principal</th>
                <th style="width: 6%; text-align: center;">Cant.</th>
                <th style="width: {{ $descWidth }}; text-align: left;">Descripción</th>
                <th style="width: 10%; text-align: right;">
                    P. Unitario<span class="th-subtext">(Sin IVA)</span>
                </th>
                @if ($hasAnyDiscount)
                    <th style="width: 7%; text-align: right;">Desc.</th>
                @endif
                <th style="width: 10%; text-align: right;">
                    Subtotal<span class="th-subtext">(Sin IVA)</span>
                </th>
                <th style="width: 8%; text-align: right;">
                    IVA<span class="th-subtext">({{ $totals['iva_percentage'] }}%)</span>
                </th>
                <th style="width: 9%; text-align: right;">
                    Total<span class="th-subtext">(Con IVA)</span>
                </th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td class="td-code">{{ $line['code'] }}</td>
                    <td class="center">{{ fmod($line['quantity'], 1) == 0.0 ? number_format($line['quantity'], 0) : number_format($line['quantity'], 2) }}</td>
                    <td class="td-desc">{{ $line['description'] }}</td>
                    <td class="right">${{ number_format($line['unit_price'], 2) }}</td>
                    @if ($hasAnyDiscount)
                        <td class="right">${{ number_format($line['discount'], 2) }}</td>
                    @endif
                    <td class="right">${{ number_format($line['subtotal'], 2) }}</td>
                    <td class="right">${{ number_format($line['tax'], 2) }}</td>
                    <td class="right bold">${{ number_format($line['total'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- ═══ SECCIÓN INFERIOR: INFORMACIÓN ADICIONAL + FORMAS DE PAGO + TOTALES SRI ═══ --}}
    <table class="bottom-layout-table">
        <tr>
            <td class="bottom-left-col">
                <div class="card-box">
                    <div class="card-header">Información Adicional</div>
                    <div class="card-body">
                        <table class="info-table">
                            <tr>
                                <td class="info-label">Alcance del Reporte:</td>
                                <td class="info-val bold">Rubros y Gastos del Taller ({{ count($lines) }} ítem{{ count($lines) === 1 ? '' : 's' }})</td>
                            </tr>
                            <tr>
                                <td class="info-label">Estado de Registro:</td>
                                <td class="info-val">{{ $invoice->invoice_process === 1 ? 'Procesada en Sistema' : 'Pendiente de Procesar' }}</td>
                            </tr>
                            @if (!empty($buyer['email']))
                                <tr>
                                    <td class="info-label">Correo Adquiriente:</td>
                                    <td class="info-val">{{ $buyer['email'] }}</td>
                                </tr>
                            @endif
                            @if (!empty($emitter['email']))
                                <tr>
                                    <td class="info-label">Correo Emisor:</td>
                                    <td class="info-val">{{ $emitter['email'] }}</td>
                                </tr>
                            @endif
                            @if ($isSharedFiltered)
                                <tr>
                                    <td class="info-label">Nota Contable:</td>
                                    <td class="info-val">
                                        @if ($excludedThirdPartyCount > 0)
                                            Factura compartida: excluye {{ $excludedThirdPartyCount }} rubro(s) asumido(s) por terceros.
                                        @else
                                            Factura compartida: refleja únicamente los valores asumidos por el taller.
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        </table>
                    </div>
                </div>

                <div class="card-box" style="margin-bottom: 0;">
                    <div class="card-header">Formas de Pago</div>
                    <div class="card-body" style="padding: 4px 6px;">
                        <table class="payment-table">
                            <thead>
                                <tr>
                                    <th style="width: 56%;">Forma de Pago</th>
                                    <th class="right" style="width: 20%;">Valor</th>
                                    <th class="center" style="width: 11%;">Plazo</th>
                                    <th class="center" style="width: 13%;">Tiempo</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($formasPago as $fp)
                                    <tr>
                                        <td>{{ $fp['descripcion'] }}</td>
                                        <td class="right bold">${{ number_format($fp['total'], 2) }}</td>
                                        <td class="center">{{ $fp['plazo'] }}</td>
                                        <td class="center">{{ $fp['tiempo'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </td>

            <td class="bottom-spacer-col"></td>

            <td class="bottom-right-col">
                <div class="totals-box">
                    <table class="totals-table">
                        <tr>
                            <td class="tot-label">SUBTOTAL {{ $totals['iva_percentage'] }}%</td>
                            <td class="tot-val">${{ number_format($totals['subtotal_iva'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">SUBTOTAL 0%</td>
                            <td class="tot-val">${{ number_format($totals['subtotal_0'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">SUBTOTAL NO OBJETO DE IVA</td>
                            <td class="tot-val">${{ number_format($totals['subtotal_no_objeto'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">SUBTOTAL EXENTO DE IVA</td>
                            <td class="tot-val">${{ number_format($totals['subtotal_exento'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">SUBTOTAL SIN IMPUESTOS</td>
                            <td class="tot-val bold">${{ number_format($totals['subtotal_sin_impuestos'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">TOTAL DESCUENTO</td>
                            <td class="tot-val">${{ number_format($totals['total_descuento'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">IVA {{ $totals['iva_percentage'] }}%</td>
                            <td class="tot-val bold">${{ number_format($totals['total_iva'], 2) }}</td>
                        </tr>
                        <tr>
                            <td class="tot-label">PROPINA</td>
                            <td class="tot-val">${{ number_format($totals['propina'], 2) }}</td>
                        </tr>
                        <tr class="tot-highlight">
                            <td class="tot-label">VALOR TOTAL</td>
                            <td class="tot-val">${{ number_format($totals['valor_total'], 2) }}</td>
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    {{-- ═══ PIE DE PÁGINA FIJO ═══ --}}
    <div class="footer">
        Representación impresa de Comprobante de Compra (Formato RIDE - SRI Ecuador) — Valores correspondientes exclusivamente a los rubros del taller.
        @if ($sriMeta['has_sri_key'])
            Verificable en <strong>https://sri.gob.ec</strong>.
        @endif
    </div>

    <script type="text/php">
        if (isset($pdf)) {
            $font = $fontMetrics->getFont("Helvetica", "bold");
            $size = 7;
            $color = [0.39, 0.45, 0.55];
            $text = "Página {PAGE_NUM} de {PAGE_COUNT}";
            $pdf->page_text(505, 765, $text, $font, $size, $color);
        }
    </script>
</body>

</html>
