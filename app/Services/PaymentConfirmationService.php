<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CustomerCreditPayment;
use App\Models\PaymentConfirmation;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SupplierPayment;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\CheckoutPaymentMethods;
use App\Support\Credits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

class PaymentConfirmationService
{
    public const TYPES = ['sale', 'purchase', 'customer_payment', 'supplier_payment'];

    public const PERMISSIONS = [
        'payment_confirmations.view' => 'Consultar confirmaciones de pagos',
        'payment_confirmations.confirm' => 'Confirmar pagos',
        'payment_confirmations.observe' => 'Observar pagos',
        'payment_confirmations.reverse' => 'Revertir confirmaciones de pagos',
        'payment_confirmations.configure' => 'Configurar confirmaciones de pagos',
    ];

    public static function canonicalMethod(string $method): string
    {
        return $method === 'bank_transfer' ? 'transfer' : $method;
    }

    public static function methods(string $country, string $type): array
    {
        return CheckoutPaymentMethods::forOperation($country, $type);
    }

    public function branchesFor(User $user, int $businessId, ?bool $branchesEnabled = null): Collection
    {
        return ($branchesEnabled ?? BranchInventory::branchesEnabled($businessId))
            ? app(BranchAccessService::class)->authorizedBranches($user, $businessId)
            : Branch::query()->where('business_id', $businessId)->orderByRaw("CASE WHEN code = 'MAIN' THEN 0 ELSE 1 END")
                ->orderByDesc('is_active')->orderBy('id')->limit(1)->get();
    }

    public function scopedRecords(int $businessId, Collection $branches): Builder
    {
        return PaymentConfirmation::query()->where('business_id', $businessId)->whereIn('branch_id', $branches->pluck('id'));
    }

    public function filterRecords(Request $request): array
    {
        $filters = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer'],
            'operation_type' => ['nullable', Rule::in(PaymentConfirmationService::TYPES)],
            'payment_method' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', Rule::in(['pending', 'confirmed', 'observed', 'cancelled'])],
            'customer_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'registered_by' => ['nullable', 'integer'],
            'confirmed_by' => ['nullable', 'integer'],
            'document_number' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'supplier_name' => ['nullable', 'string', 'max:120'],
            'registered_name' => ['nullable', 'string', 'max:120'],
            'confirmed_name' => ['nullable', 'string', 'max:120'],
        ]);
        $branches = $this->branchesFor($request->user(), currentBusinessId());
        $query = $this->scopedRecords(currentBusinessId(), $branches);
        foreach (['branch_id', 'operation_type', 'payment_method', 'customer_id', 'supplier_id', 'registered_by', 'confirmed_by', 'document_number', 'reference'] as $key) {
            if (isset($filters[$key])) {
                $value = $filters[$key];
                $query->where($key, $key === 'payment_method' ? PaymentConfirmationService::canonicalMethod($value) : $value);
            }
        }
        foreach (['customer_name' => 'customer', 'supplier_name' => 'supplier', 'registered_name' => 'registrar', 'confirmed_name' => 'confirmer'] as $key => $relation) {
            if (filled($filters[$key] ?? null)) {
                $search = '%'.$filters[$key].'%';
                $query->whereHas($relation, fn (Builder $party) => $party
                    ->where('business_id', currentBusinessId())
                    ->where(fn (Builder $identity) => $identity->where('name', 'ilike', $search)
                        ->when($relation === 'customer', fn (Builder $customer) => $customer->orWhere('doc_number', 'ilike', $search))));
            }
        }
        if (isset($filters['date_from'], $filters['date_to']) && $filters['date_from'] > $filters['date_to']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['date_to' => 'La fecha final debe ser posterior o igual a la inicial.']);
        }
        return [$query, $filters, $branches->map->only(['id', 'name'])->values()];
    }

    public function availableForMenu(User $user, int $businessId, string $country, ?TenantSetting $settings, array $modules): bool
    {
        $branchesEnabled = in_array('branches', $modules, true) && $settings?->use_branches;
        $branches = $this->branchesFor($user, $businessId, $branchesEnabled);
        if ($branchesEnabled && $branches->isEmpty()) {
            return false;
        }

        return $this->administrativeEnabled($businessId, $country, $settings, $modules)
            || ($settings?->defer_customer_check_payments && Credits::collectionsAvailable($businessId)
                && in_array('check', array_column(self::methods($country, 'customer_payment'), 'id'), true))
            || $this->scopedRecords($businessId, $branches)->exists();
    }

    public function reportAvailable(User $user, int $businessId, string $country, ?TenantSetting $settings, array $modules): bool
    {
        return in_array('reports', $modules, true)
            && $this->administrativeEnabled($businessId, $country, $settings, $modules)
            && (! (in_array('branches', $modules, true) && $settings?->use_branches)
                || $this->branchesFor($user, $businessId, true)->isNotEmpty());
    }

    private function administrativeEnabled(int $businessId, string $country, ?TenantSetting $settings, array $modules): bool
    {
        if (! $settings?->payment_confirmations_enabled) {
            return false;
        }

        $operations = [
            'sale' => in_array('pos', $modules, true),
            'purchase' => in_array('purchases', $modules, true),
            'customer_payment' => in_array('credits', $modules, true) && Credits::collectionsAvailable($businessId),
            'supplier_payment' => (bool) $settings->supplier_payables_enabled,
        ];
        foreach (array_keys(array_filter($operations)) as $type) {
            if (array_intersect($settings->payment_confirmation_methods[$type] ?? [], array_column(self::methods($country, $type), 'id'))) {
                return true;
            }
        }

        return false;
    }

    public function documentLinks(string $type, int $business, ?int $branch, array $ids): array
    {
        if (! $branch || ! $ids || ! \App\Support\Permissions::userHas(auth()->user(), 'payment_confirmations.view')) {
            return [];
        }

        return PaymentConfirmation::query()->where('business_id', $business)->where('branch_id', $branch)
            ->where('operation_type', $type)->whereIn('operation_id', $ids)
            ->get(['id', 'operation_id', 'payment_method', 'status'])->groupBy('operation_id')->toArray();
    }

    public function salePayment(SalePayment $payment): void
    {
        if (($payment->status ?? 'captured') !== 'captured') {
            return;
        }

        $sale = $payment->sale()->where('business_id', $payment->business_id)->first();
        if (! $sale || ($sale->status ?? 'completed') !== 'completed') {
            return;
        }

        $this->capture('sale', $sale, $payment->method, $payment->amount, [
            'component_id' => $payment->id,
            'customer_id' => $sale->customer_id,
            'document_number' => (string) $sale->business_number,
            'reference' => $payment->reference,
            'registered_at' => $payment->collected_at ?? $payment->created_at,
            'registered_by' => $payment->collected_by ?? $sale->created_by,
        ]);
    }

    public function purchase(Purchase $purchase): void
    {
        if (($purchase->status ?? 'completed') !== 'completed') {
            return;
        }

        $this->capture('purchase', $purchase, (string) $purchase->payment_method, $purchase->total, [
            'supplier_id' => $purchase->supplier_id,
            'document_number' => $purchase->purchase_number ?? (string) $purchase->business_number,
            'reference' => $purchase->supplier_invoice_number,
            'registered_by' => $purchase->created_by,
        ]);
    }

    public function creditPayment(CustomerCreditPayment $payment): void
    {
        if (! in_array($payment->status, ['completed', CustomerCreditPayment::PENDING_APPLICATION], true)) {
            return;
        }

        $this->capture('customer_payment', $payment, $payment->payment_method, $payment->amount, [
            'customer_id' => $payment->customer_id,
            'document_number' => (string) $payment->payment_number,
            'reference' => $payment->reference,
            'registered_by' => $payment->created_by,
        ], required: $payment->deferred_application && $payment->status === CustomerCreditPayment::PENDING_APPLICATION);
    }

    public function supplierPayment(SupplierPayment $payment): void
    {
        if ($payment->status !== 'completed' || filled($payment->import_source) || filled($payment->historical_id)) {
            return;
        }

        $this->capture('supplier_payment', $payment, $payment->method, $payment->amount, [
            'supplier_id' => $payment->supplier_id,
            'document_number' => (string) $payment->payment_number,
            'reference' => $payment->reference,
            'notes' => $payment->notes,
            'registered_at' => $payment->occurred_at,
            'registered_by' => $payment->created_by,
        ]);
    }

    private function capture(string $type, Sale|Purchase|CustomerCreditPayment|SupplierPayment $source, string $method, string $amount, array $attributes, bool $required = false): void
    {
        if (! $source->branch_id || bccomp($amount, '0', 5) <= 0 || $method === 'credit') {
            return;
        }

        $setting = TenantSetting::query()->where('business_id', $source->business_id)->first();
        $method = self::canonicalMethod($method);
        if (! $required && (! $setting?->payment_confirmations_enabled
            || ! in_array($method, $setting->payment_confirmation_methods[$type] ?? [], true))) {
            return;
        }

        $business = Business::query()->findOrFail($source->business_id);
        if (! $required && ! in_array($method, array_column(self::methods((string) $business->country, $type), 'id'), true)) {
            return;
        }

        PaymentConfirmation::query()->firstOrCreate([
            'business_id' => $source->business_id,
            'operation_type' => $type,
            'operation_id' => $source->id,
            'component_id' => $attributes['component_id'] ?? 0,
        ], $attributes + [
            'branch_id' => $source->branch_id,
            'payment_method' => $method,
            'amount' => $amount,
            'currency' => $business->currency,
            'registered_at' => $source->created_at,
            'status' => 'pending',
        ]);
    }

    public function cancel(string $type, int $business, int $operation, ?int $component = null, ?int $actor = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($type, $business, $operation, $component, $actor, $reason) {
            PaymentConfirmation::query()->where('business_id', $business)->where('operation_type', $type)
                ->where('operation_id', $operation)->when($component !== null, fn ($q) => $q->where('component_id', $component))
                ->where('status', '!=', 'cancelled')->orderBy('id')->lockForUpdate()->get()
                ->each(fn ($record) => $this->apply($record, 'cancelled', $actor, $reason));
        });
    }

    public function transition(Builder $scope, int $id, string $action, int $version, int $actor, ?string $reason): string
    {
        return DB::transaction(function () use ($scope, $id, $action, $version, $actor, $reason) {
            // Match financial cancellation: payment → confirmation → account.
            $candidate = (clone $scope)->find($id);
            if (! $candidate) {
                return 'rejected';
            }
            $payment = $candidate->operation_type === 'customer_payment'
                ? CustomerCreditPayment::query()->where('business_id', $candidate->business_id)
                    ->where('branch_id', $candidate->branch_id)->lockForUpdate()->find($candidate->operation_id)
                : null;
            $record = (clone $scope)->lockForUpdate()->find($id);
            if (! $record) {
                return 'rejected';
            }

            $target = match ($action) {
                'confirm' => 'confirmed',
                'observe' => 'observed',
                'reopen', 'reverse' => 'pending',
                'reject' => 'cancelled',
            };
            if ($record->status === $target) {
                return $action !== 'reject' || $payment?->status === 'rejected' ? 'skipped' : 'rejected';
            }
            $allowed = match ($action) {
                'confirm' => ['pending', 'observed'],
                'observe' => ['pending'],
                'reopen' => ['observed'],
                'reverse' => ['confirmed'],
                'reject' => ['pending', 'observed'],
            };
            if ($record->version !== $version || ! in_array($record->status, $allowed, true)) {
                return 'rejected';
            }

            if ($action === 'reject') {
                if (! $payment?->deferred_application || $payment->status !== CustomerCreditPayment::PENDING_APPLICATION || blank($reason)) {
                    return 'rejected';
                }
                $payment->update([
                    'status' => 'rejected', 'cancelled_at' => now(), 'cancelled_by' => $actor, 'cancellation_reason' => $reason,
                ]);
            } elseif ($action === 'confirm' && $payment?->deferred_application) {
                if (! in_array($payment->status, [CustomerCreditPayment::PENDING_APPLICATION, 'completed'], true)) {
                    return 'rejected';
                }
                AccountsReceivable::applyDeferredPayment($payment, $actor);
            }

            $this->apply($record, $target, $actor, $reason);

            return 'updated';
        }, 3);
    }

    private function apply(PaymentConfirmation $record, string $status, ?int $actor, ?string $reason): void
    {
        $now = now();
        $record->history()->create([
            'version' => $record->version + 1,
            'from_status' => $record->status,
            'to_status' => $status,
            'actor_id' => $actor,
            'occurred_at' => $now,
            'reason' => $reason,
        ]);
        $changes = ['status' => $status, 'version' => $record->version + 1];
        if ($status === 'confirmed') {
            $changes += ['confirmed_at' => $now, 'confirmed_on' => null, 'confirmed_by' => $actor];
        } elseif ($status === 'pending') {
            $changes += ['confirmed_at' => null, 'confirmed_on' => null, 'confirmed_by' => null];
        }
        $record->update($changes);
    }
}
