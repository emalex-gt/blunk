<?php

namespace App\Services;

use App\Models\ManualBillingControl;
use App\Models\Sale;
use App\Models\TenantSetting;

class ManualBillingControlService
{
    public function capture(Sale $sale): ?ManualBillingControl
    {
        if (! TenantSetting::query()->where('business_id', $sale->business_id)->value('manual_billing_control_enabled')) return null;
        $sale->loadMissing('items.product');
        $items = $sale->items->filter(fn ($item) => (bool) $item->product?->requires_manual_billing_control);
        if ($items->isEmpty()) return null;
        $control = ManualBillingControl::query()->firstOrCreate(
            ['business_id' => $sale->business_id, 'sale_id' => $sale->id],
            ['branch_id' => $sale->branch_id, 'status' => 'pending', 'snapshot' => ['sale_number' => $sale->business_number, 'items' => $items->map(fn ($item) => ['sale_item_id' => $item->id, 'product_id' => $item->product_id, 'product_name' => $item->product_name, 'quantity' => (string) $item->quantity])->values()->all()]]
        );
        foreach ($items as $item) $control->items()->firstOrCreate(['sale_item_id' => $item->id], ['product_id' => $item->product_id, 'quantity' => $item->quantity]);
        return $control;
    }

    public function resolve(ManualBillingControl $control, string $status, ?string $reason, int $userId): ManualBillingControl
    {
        if (! in_array($status, ['confirmed', 'not_invoiced'], true)) throw new \InvalidArgumentException('Estado de control inválido.');
        if ($control->status !== 'pending') return $control;
        if ($status === 'not_invoiced' && blank($reason)) throw \Illuminate\Validation\ValidationException::withMessages(['reason' => 'Debes indicar el motivo.']);
        $control->update(['status' => $status, 'reason' => $reason, 'resolved_by' => $userId, 'resolved_at' => now()]);
        return $control->refresh();
    }

    public function cancel(Sale $sale): void
    {
        ManualBillingControl::query()->where('business_id', $sale->business_id)->where('sale_id', $sale->id)->where('status', 'pending')->update(['status' => 'cancelled', 'resolved_at' => now()]);
    }
}
