<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprobante de {{ ucfirst($type_string == 'income' ? 'Ingreso' : ($type_string == 'expense' ? 'Egreso' : 'Transferencia')) }}</title>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            font-size: 14px;
            margin: 0;
            padding: 40px;
            background-color: white;
            color: #333;
        }

        .container {
            max-width: 800px;
            margin: 0 auto;
            border: 1px solid #ddd;
            padding: 30px;
            border-radius: 8px;
        }

        .header {
            text-align: center;
            margin-bottom: 40px;
            padding-bottom: 20px;
            border-bottom: 2px solid #333;
        }

        .header .logo-container {
            margin-bottom: 15px;
        }

        .header .logo-container img {
            max-height: 80px;
            max-width: 250px;
        }

        .header h1 {
            font-size: 24px;
            margin: 0 0 10px 0;
            color: #333;
            font-weight: bold;
            text-transform: uppercase;
        }

        .header .subtitle {
            font-size: 14px;
            color: #666;
            margin: 0;
        }

        .info-grid {
            display: table;
            width: 100%;
            margin-bottom: 30px;
        }

        .info-row {
            display: table-row;
        }

        .info-label {
            display: table-cell;
            font-weight: bold;
            color: #666;
            padding: 10px 0;
            width: 150px;
            border-bottom: 1px solid #f0f0f0;
        }

        .info-value {
            display: table-cell;
            color: #333;
            padding: 10px 0;
            border-bottom: 1px solid #f0f0f0;
        }

        .amount-section {
            text-align: center;
            background-color: #f9f9f9;
            padding: 30px;
            border-radius: 8px;
            margin-bottom: 40px;
            border: 1px solid #eee;
        }

        .amount-label {
            font-size: 14px;
            color: #666;
            text-transform: uppercase;
            font-weight: bold;
            margin-bottom: 10px;
            display: block;
        }

        .amount-value {
            font-size: 36px;
            font-weight: bold;
            margin: 0;
        }

        .amount-income {
            color: #2e7d32;
        }

        .amount-expense {
            color: #c62828;
        }

        .amount-transfer {
            color: #f9a825;
        }

        .breakdown-section {
            margin-top: 24px;
            margin-bottom: 24px;
        }

        .breakdown-title {
            font-size: 12px;
            font-weight: bold;
            text-transform: uppercase;
            color: #334155;
            margin-bottom: 8px;
            letter-spacing: 0.4px;
        }

        table.breakdown-table {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #e2e8f0;
        }

        table.breakdown-table th {
            background-color: #f8fafc;
            color: #475569;
            font-size: 11px;
            text-transform: uppercase;
            text-align: left;
            padding: 8px 10px;
            border-bottom: 1px solid #cbd5e1;
        }

        table.breakdown-table td {
            padding: 8px 10px;
            font-size: 12px;
            color: #1e293b;
            border-bottom: 1px solid #f1f5f9;
        }

        table.breakdown-table tr.total-row td {
            background-color: #f8fafc;
            font-weight: bold;
            border-top: 2px solid #cbd5e1;
        }



        .footer {
            margin-top: 40px;
            text-align: center;
            font-size: 10px;
            color: #999;
            padding-top: 15px;
            border-top: 1px solid #eee;
        }

        @media print {
            body {
                padding: 0;
            }

            .container {
                border: none;
                padding: 0;
            }
        }
    </style>
</head>

<body>
    <div class="container">
        <div class="header">
            @if(isset($logoBase64) && $logoBase64)
            <div class="logo-container">
                <img src="{{ $logoBase64 }}" alt="Logo Empresa">
            </div>
            @endif
            @if(isset($custom_title))
            <h1>{{ $custom_title }}</h1>
            @else
            <h1>Comprobante de {{ $type_string == 'income' ? 'Ingreso' : ($type_string == 'expense' ? 'Egreso' : 'Transferencia') }}</h1>
            @endif
            <p class="subtitle">Sistema de Gestión Comercial</p>
            <p style="margin-top: 10px; font-size: 12px; color: #888;">Comprobante #{{ str_pad($movement->id, 6, '0', STR_PAD_LEFT) }}</p>
        </div>

        <div class="amount-section">
            <span class="amount-label">Monto Total</span>
            <p class="amount-value {{ $type_string == 'income' ? 'amount-income' : ($type_string == 'expense' ? 'amount-expense' : 'amount-transfer') }}">
                ${{ number_format($movement->amount, 2) }}
            </p>
        </div>

        <div class="info-grid">
            <div class="info-row">
                <div class="info-label">Fecha:</div>
                <div class="info-value">{{ \Carbon\Carbon::parse($movement->entry_date)->format('Y-m-d') }}</div>
            </div>

            <div class="info-row">
                <div class="info-label">Concepto:</div>
                <div class="info-value" style="text-transform: uppercase;">{{ $movement->description ?? ($movement->movable?->descripcion ?? 'N/A') }}</div>
            </div>

            <div class="info-row">
                <div class="info-label">
                    {{ $type_string == 'transfer' ? 'Cuentas:' : 'Cuenta:' }}
                </div>
                <div class="info-value">
                    {{ $account_name }}
                </div>
            </div>

            @if($movement->work_order_number || $movement->invoice_number)
            <div class="info-row">
                <div class="info-label">Referencia:</div>
                <div class="info-value">
                    {{ $movement->work_order_number ? 'O/T ' . $movement->work_order_number : '' }}
                    {{ $movement->work_order_number && $movement->invoice_number ? ' / ' : '' }}
                    {{ $movement->invoice_number ? $movement->invoice_number : '' }}
                </div>
            </div>
            @endif

            <div class="info-row">
                <div class="info-label">Registrado el:</div>
                <div class="info-value">{{ $movement->created_at->format('Y-m-d') }}</div>
            </div>
        </div>

        @if(!empty($is_mixed_payment) && !empty($payment_breakdown) && count($payment_breakdown) > 1)
        <div class="breakdown-section">
            <div class="breakdown-title">Desglose de Pago por Cuenta ({{ count($payment_breakdown) }} cuentas)</div>
            <table class="breakdown-table">
                <thead>
                    <tr>
                        <th>Cuenta</th>
                        <th>Método de Pago</th>
                        <th>Comprobante</th>
                        <th style="text-align: right;">Monto</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($payment_breakdown as $leg)
                    <tr>
                        <td style="font-weight: 600;">{{ $leg['account_name'] ?? 'N/A' }}</td>
                        <td>{{ $leg['payment_method'] ?? '-' }}</td>
                        <td>
                            @if(!empty($leg['voucher']['count']) && $leg['voucher']['count'] > 0)
                                {{ $leg['voucher']['count'] }} adjunto(s)
                            @else
                                Sin adjunto
                            @endif
                        </td>
                        <td style="text-align: right; font-weight: 700; color: #2e7d32;">
                            ${{ number_format((float)($leg['amount'] ?? 0), 2) }}
                        </td>
                    </tr>
                    @endforeach
                    <tr class="total-row">
                        <td colspan="3" style="text-align: right;">TOTAL CONSOLIDADO:</td>
                        <td style="text-align: right; color: #2e7d32;">${{ number_format((float)$movement->amount, 2) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        @endif

        <div class="footer">
            <p>Sistema de Gestión © {{ date('Y') }} | Documento generado automáticamente</p>
        </div>
    </div>
</body>

</html>