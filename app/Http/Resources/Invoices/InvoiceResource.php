<?php

namespace App\Http\Resources\Invoices;

use App\Services\Purchases\PurchasePdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $summary = app(PurchasePdfService::class)->getWorkshopSummary($this->resource);

        return [
            'id' => $this->id,
            'supplier_id' => $this->supplier_id,
            'supplier' => $this->supplier
                ? [
                    'id' => $this->supplier->id,
                    'name' => $this->supplier->name,
                    'ruc' => $this->supplier->ruc ?: $this->supplier->tax_id,
                    'tax_id' => $this->supplier->tax_id,
                    'trade_name' => $this->supplier->trade_name,
                    'address' => $this->supplier->address,
                ]
                : null,
            'document_type' => $this->document_type ?: 'invoice',
            'invoice_number' => $this->invoice_number,
            'invoice_process' => $this->invoice_process,
            'is_expense' => (bool) $this->is_expense,
            'is_shared' => (bool) $summary['is_shared'],
            'excluded_items_count' => (int) $summary['excluded_count'],
            'access_key' => $this->access_key,
            'issue_date' => \Carbon\Carbon::parse($this->issue_date)->format('Y-m-d'),
            'subtotal' => (float) $this->subtotal,
            'tax' => (float) $this->tax,
            'discount' => (float) $this->discount,
            'total' => (float) $this->total,
            'workshop_subtotal' => (float) $summary['workshop_subtotal'],
            'workshop_tax' => (float) $summary['workshop_tax'],
            'workshop_total' => (float) $summary['workshop_total'],
            'original_subtotal' => (float) $summary['original_subtotal'],
            'original_tax' => (float) $summary['original_tax'],
            'original_total' => (float) $summary['original_total'],
            'created_at' => $this->created_at->format('Y/m/d h:i:s'),
            'updated_at' => $this->updated_at->format('Y/m/d h:i:s'),
        ];
    }
}
