<?php

namespace App\Models\Sales;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Sales\SaleDetail;
use App\Traits\RecordsFinancialMovements;

use App\Traits\SerializeDateLocal;
use App\Traits\HasAttachments;

class Sale extends Model
{
    use HasFactory, SoftDeletes, RecordsFinancialMovements, SerializeDateLocal, HasAttachments;

    protected $fillable = [
        'document_type',
        'document_number',
        'client_id',
        'vehicle_id',
        'work_order_id',
        'work_order_number',
        'mileage',
        'service_date',
        'subtotal',
        'tax_amount',
        'total',
        'status',
        'payment_status',
        'is_credited',
        'payment_method',
        'observations',
        'user_id',
        'subtotal_iva_15',
        'subtotal_iva_0',
        'subtotal_no_objeto',
        'subtotal_exento',
        'sri_access_key',
        'sri_authorization_date',
        'sri_status',
        'sri_error',
        'xml_path',
        'pdf_path',
        'email_sent_at',
        'email_sent_to',
        'email_send_status',
        'email_send_error',
        'converted_to_sale_id',
        'cancellation_reason'
    ];

    protected $casts = [
        'service_date'           => 'date',
        'sri_authorization_date' => 'datetime',
        'email_sent_at'          => 'datetime',
        'is_credited'            => 'boolean',
        'subtotal'               => 'decimal:2',
        'tax_amount'             => 'decimal:2',
        'total'                  => 'decimal:2',
        'subtotal_iva_15'        => 'decimal:2',
        'subtotal_iva_0'         => 'decimal:2',
        'subtotal_no_objeto'     => 'decimal:2',
        'subtotal_exento'        => 'decimal:2',
    ];

    /**
     * Facturas electrónicas que aún no han sido autorizadas.
     */
    public function scopePendientesSRI($query)
    {
        return $query->where('document_type', 'invoice')
            ->whereNotIn('status', ['draft', 'canceled'])
            ->whereIn('sri_status', ['CREADA', 'ENVIADA', 'DEVUELTA']);
    }

    /**
     * Una venta tiene muchos detalles (items).
     */
    public function details()
    {
        return $this->hasMany(SaleDetail::class);
    }

    /**
     * Una venta pertenece a un cliente.
     */
    public function client()
    {
        return $this->belongsTo(\App\Models\Client\Client::class);
    }

    /**
     * Una venta pertenece a un vehículo (opcional).
     */
    public function vehicle()
    {
        return $this->belongsTo(\App\Models\Vehicles\Vehicle::class);
    }

    /**
     * Una venta pertenece a un usuario.
     */
    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    /**
     * Una venta puede tener un registro financiero asociado.
     */
    public function financeRecord()
    {
        return $this->hasOne(\App\Models\Finance\FinanceRecord::class, 'invoice_number', 'document_number');
    }

    /**
     * Una venta puede pertenecer a una orden de trabajo.
     */
    public function workOrder()
    {
        return $this->belongsTo(\App\Models\WorkOrder\WorkOrder::class, 'work_order_id');
    }

    /**
     * Técnicos asignados a la venta (heredados de la orden de trabajo).
     */
    public function technicians()
    {
        return $this->belongsToMany(\App\Models\Employee\Employee::class, 'sale_technicians');
    }

    /**
     * Relación: cotización convertida apunta a la venta/factura resultante.
     */
    public function convertedSale()
    {
        return $this->belongsTo(Sale::class, 'converted_to_sale_id');
    }

    /**
     * Accessor: verifica si la cotización ya fue convertida.
     */
    public function getIsConvertedAttribute(): bool
    {
        return !is_null($this->converted_to_sale_id);
    }

    /**
     * Notas de crédito emitidas para esta venta/factura.
     */
    public function creditNotes()
    {
        return $this->hasMany(CreditNote::class, 'sale_id');
    }

    /**
     * Última nota de crédito emitida para esta venta/factura.
     */
    public function creditNote()
    {
        return $this->hasOne(CreditNote::class, 'sale_id')->latestOfMany();
    }
}
