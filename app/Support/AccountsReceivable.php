<?php

namespace App\Support;

use App\Models\RouteFelCorrectionPlan;

use App\Models\Customer;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditPayment;
use App\Models\CustomerCreditPaymentAllocation;
use App\Models\FiscalDocumentIntent;
use App\Models\Sale;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountsReceivable
{
    public static function accountFor(Customer $customer, ?int $branchId = null, bool $lock = false): CustomerCreditAccount
    {
        $query = CustomerCreditAccount::query()
            ->where('business_id', $customer->business_id)
            ->where('customer_id', $customer->id);

        if ($lock && ($account = $query->lockForUpdate()->first())) {
            return $account;
        }

        $account = $query->first();

        if (! $account) {
            $account = CustomerCreditAccount::query()->createOrFirst(
                ['business_id' => $customer->business_id, 'customer_id' => $customer->id],
                ['branch_id' => $branchId],
            );
        }

        return $lock
            ? CustomerCreditAccount::query()->lockForUpdate()->findOrFail($account->id)
            : $account;
    }

    public static function assertCanCharge(Customer $customer, float $amount, ?int $branchId = null): CustomerCreditAccount
    {
        $account = self::accountFor($customer, $branchId, true);
        $activeHolds = (float) FiscalDocumentIntent::query()
            ->where('business_id', $customer->business_id)
            ->where('credit_customer_id', $customer->id)
            ->whereIn('status', [
                FiscalDocumentIntent::PENDING,
                FiscalDocumentIntent::UNKNOWN,
                FiscalDocumentIntent::CERTIFIED,
                FiscalDocumentIntent::RETRYABLE,
            ])
            ->sum('credit_hold_amount');
        $nextBalance = round((float) $account->current_balance + $activeHolds + $amount, 2);

        if ($account->is_blocked || ($account->credit_limit !== null && $nextBalance > (float) $account->credit_limit)) {
            throw ValidationException::withMessages([
                'payment_condition' => 'El cliente no tiene crédito disponible.',
            ]);
        }

        return $account;
    }

    public static function createCharge(Sale $sale, ?int $userId = null, bool $outstandingOnly = false): ?CustomerAccountMovement
    {
        if (! $sale->is_credit_sale || ! $sale->customer_id || ($sale->status ?? 'completed') === 'cancelled') {
            return null;
        }

        return DB::transaction(function () use ($sale, $userId, $outstandingOnly) {
            $sale = Sale::query()
                ->where('business_id', $sale->business_id)
                ->lockForUpdate()
                ->findOrFail($sale->id);

            $existing = CustomerAccountMovement::query()
                ->where('business_id', $sale->business_id)
                ->where('sale_id', $sale->id)
                ->where('type', 'charge')
                ->first();

            if ($existing) {
                return $existing;
            }
            $amount = $outstandingOnly ? $sale->credit_balance : $sale->total;
            if ($outstandingOnly && bccomp($amount, '0', 2) <= 0) {
                return null;
            }

            $customer = Customer::query()
                ->where('business_id', $sale->business_id)
                ->lockForUpdate()
                ->findOrFail($sale->customer_id);
            $account = self::accountFor($customer, $sale->branch_id, true);
            $nextBalance = round((float) $account->current_balance + (float) $amount, 2);

            if ($account->is_blocked || ($account->credit_limit !== null && $nextBalance > (float) $account->credit_limit)) {
                throw ValidationException::withMessages([
                    'payment_condition' => 'El cliente no tiene crédito disponible.',
                ]);
            }

            $account->update([
                'branch_id' => $account->branch_id ?: $sale->branch_id,
                'current_balance' => $nextBalance,
            ]);

            return CustomerAccountMovement::query()->create([
                'business_id' => $sale->business_id,
                'branch_id' => $sale->branch_id,
                'customer_id' => $customer->id,
                'customer_credit_account_id' => $account->id,
                'sale_id' => $sale->id,
                'type' => 'charge',
                'direction' => 'debit',
                'description' => 'Venta al crédito '.format_sale_number($sale),
                'amount' => $amount,
                'balance_after' => $nextBalance,
                'created_by' => $userId,
            ]);
        });
    }

    public static function recordPayment(
        Customer $customer,
        int $branchId,
        float $amount,
        string $method,
        ?string $reference,
        ?string $notes,
        User $user,
    ): CustomerCreditPayment {
        return DB::transaction(function () use ($customer, $branchId, $amount, $method, $reference, $notes, $user) {
            $account = self::accountFor($customer, $branchId, true);
            $amount = round($amount, 2);

            self::assertPaymentAmount($account, $amount);
            $deferred = $method === 'check' && (bool) TenantSetting::query()
                ->where('business_id', $customer->business_id)->value('defer_customer_check_payments');

            $cashSession = match (true) {
                $deferred => null,
                $method === 'cash' => CashRegister::requireOpenSession(
                    (int) $customer->business_id,
                    'Debes tener una caja abierta para registrar abonos en efectivo.',
                    true,
                    $branchId,
                ),
                default => CashRegister::currentOpenSession((int) $customer->business_id, true, $branchId),
            };

            $payment = CustomerCreditPayment::query()->create([
                'business_id' => $customer->business_id,
                'branch_id' => $branchId,
                'customer_id' => $customer->id,
                'customer_credit_account_id' => $account->id,
                'payment_number' => BusinessCounter::next((int) $customer->business_id, 'customer_credit_payments'),
                'amount' => $amount,
                'payment_method' => $method,
                'paid_from_cash_register' => false,
                'cash_register_session_id' => $cashSession?->id,
                'reference' => $reference,
                'notes' => $notes,
                'status' => $deferred ? CustomerCreditPayment::PENDING_APPLICATION : 'completed',
                'deferred_application' => $deferred,
                'created_by' => $user->id,
            ]);

            if (! $deferred) {
                self::postPayment($payment, $account, $user->id);
            }

            return $payment->refresh();
        });
    }

    /** The caller holds the payment lock and owns the confirmation transaction. */
    public static function applyDeferredPayment(CustomerCreditPayment $payment, int $actor): void
    {
        if (! $payment->deferred_application || $payment->status !== CustomerCreditPayment::PENDING_APPLICATION) {
            return;
        }
        if ($payment->payment_method !== 'check') {
            throw ValidationException::withMessages(['payment' => 'Solo se pueden aplicar cheques diferidos.']);
        }

        $account = CustomerCreditAccount::query()->where('business_id', $payment->business_id)
            ->where('customer_id', $payment->customer_id)->lockForUpdate()->findOrFail($payment->customer_credit_account_id);
        self::assertPaymentAmount($account, (float) $payment->amount);
        $movement = self::postPayment($payment, $account, $actor);
        $payment->update(['status' => 'completed', 'applied_at' => $movement->created_at, 'applied_by' => $actor]);
    }

    private static function assertPaymentAmount(CustomerCreditAccount $account, float $amount): void
    {
        if ($amount <= 0 || $amount > (float) $account->current_balance) {
            throw ValidationException::withMessages(['amount' => 'El abono no puede ser mayor al saldo pendiente.']);
        }
    }

    private static function postPayment(CustomerCreditPayment $payment, CustomerCreditAccount $account, int $actor): CustomerAccountMovement
    {
        $amount = (float) $payment->amount;
        $nextBalance = round((float) $account->current_balance - $amount, 2);
        $account->update(['current_balance' => $nextBalance]);

        $movement = CustomerAccountMovement::query()->create([
            'business_id' => $payment->business_id,
            'branch_id' => $payment->branch_id,
            'customer_id' => $payment->customer_id,
            'customer_credit_account_id' => $account->id,
            'payment_id' => $payment->id,
            'type' => 'payment',
            'direction' => 'credit',
            'description' => 'Abono '.self::formatPaymentNumber($payment),
            'amount' => $amount,
            'balance_after' => $nextBalance,
            'payment_method' => $payment->payment_method,
            'reference' => $payment->reference,
            'notes' => $payment->notes,
            'created_by' => $actor,
        ]);

        self::allocatePayment($payment, $amount);

        if ($payment->payment_method === 'cash' && $payment->cashRegisterSession) {
            CashRegister::recordMovement(
                $payment->cashRegisterSession,
                'credit_payment_cash',
                $amount,
                'customer_credit_payment',
                $payment->id,
                'Abono de cliente '.$payment->customer->name.' '.self::formatPaymentNumber($payment),
                $actor,
            );
        }

        return $movement;
    }

    public static function cancelPayment(CustomerCreditPayment $payment, User $user, ?string $reason = null, bool $pendingOnly = false): CustomerCreditPayment
    {
        return DB::transaction(function () use ($payment, $user, $reason, $pendingOnly) {
            $payment = CustomerCreditPayment::query()
                ->where('business_id', currentBusinessId())
                ->lockForUpdate()
                ->with(['allocations', 'cashRegisterSession'])
                ->findOrFail($payment->id);

            if ($payment->status === CustomerCreditPayment::PENDING_APPLICATION) {
                if (blank($reason)) {
                    throw ValidationException::withMessages(['reason' => 'Indica el motivo de anulación del cheque pendiente.']);
                }
                $payment->update([
                    'status' => 'cancelled', 'cancelled_by' => $user->id, 'cancelled_at' => now(),
                    'cancellation_reason' => $reason,
                ]);

                return $payment;
            }

            if ($pendingOnly || $payment->status !== 'completed') {
                throw ValidationException::withMessages(['payment' => 'El abono ya no está disponible para esta anulación.']);
            }

            if ($payment->cashRegisterSession && $payment->cashRegisterSession->status !== 'open') {
                throw ValidationException::withMessages([
                    'payment' => 'No se puede anular el abono porque la caja ya fue cerrada.',
                ]);
            }

            $account = CustomerCreditAccount::query()->lockForUpdate()->findOrFail($payment->customer_credit_account_id);
            $nextBalance = round((float) $account->current_balance + (float) $payment->amount, 2);
            $account->update(['current_balance' => $nextBalance]);

            foreach ($payment->allocations as $allocation) {
                $sale = Sale::query()->lockForUpdate()->find($allocation->sale_id);

                if (! $sale) {
                    continue;
                }
                $correction = $sale->commercialSupersession()->with('preSale')->first();
                if ($correction) {
                    $currentSaleId = $correction->preSale->currentCommercialSaleId();
                    $sale = Sale::query()->where('business_id', $payment->business_id)->where('customer_id', $payment->customer_id)
                        ->where('branch_id', $correction->branch_id)->lockForUpdate()->findOrFail($currentSaleId);
                    if ($sale->status !== 'completed' || ! $sale->is_credit_sale
                        || bccomp($sale->amount_paid, $allocation->amount, 2) < 0) {
                        throw ValidationException::withMessages(['payment' => 'El abono aplicado a una venta corregida requiere conciliación.']);
                    }
                }

                if ($sale->document_type === 'invoice') {
                    RouteFelCorrectionPlan::assertCanApplyPayment($sale);
                }
                $amountPaid = max(0, round((float) $sale->amount_paid - (float) $allocation->amount, 2));
                $creditBalance = round((float) $sale->total - $amountPaid, 2);
                $sale->update([
                    'amount_paid' => $amountPaid,
                    'credit_balance' => $creditBalance,
                    'payment_status' => $amountPaid > 0 ? 'partial' : 'unpaid',
                ]);
            }

            CustomerAccountMovement::query()->create([
                'business_id' => $payment->business_id,
                'branch_id' => $payment->branch_id,
                'customer_id' => $payment->customer_id,
                'customer_credit_account_id' => $account->id,
                'payment_id' => $payment->id,
                'type' => 'cancellation',
                'direction' => 'debit',
                'description' => 'Anulación de abono '.self::formatPaymentNumber($payment),
                'amount' => $payment->amount,
                'balance_after' => $nextBalance,
                'payment_method' => $payment->payment_method,
                'reference' => $payment->reference,
                'created_by' => $user->id,
            ]);

            if ($payment->payment_method === 'cash' && $payment->cashRegisterSession) {
                CashRegister::recordMovement(
                    $payment->cashRegisterSession,
                    'credit_payment_cash_cancel',
                    -1 * (float) $payment->amount,
                    'customer_credit_payment',
                    $payment->id,
                    'Anulación '.self::formatPaymentNumber($payment),
                    $user->id,
                );
            }

            $payment->update([
                'status' => 'cancelled',
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
            ]);

            return $payment->refresh();
        });
    }

    public static function cancelSaleCharge(Sale $sale, ?User $user = null, ?int $branchId = null): void
    {
        if (! $sale->is_credit_sale || (float) $sale->credit_balance <= 0) {
            return;
        }

        $account = CustomerCreditAccount::query()
            ->where('business_id', $sale->business_id)
            ->where('customer_id', $sale->customer_id)
            ->lockForUpdate()
            ->first();

        if (! $account) {
            return;
        }

        $outstanding = min((float) $sale->credit_balance, (float) $account->current_balance);
        $nextBalance = round((float) $account->current_balance - $outstanding, 2);
        $account->update(['current_balance' => $nextBalance]);

        CustomerAccountMovement::query()->create([
            'business_id' => $sale->business_id,
            'branch_id' => $branchId ?? $sale->branch_id,
            'customer_id' => $sale->customer_id,
            'customer_credit_account_id' => $account->id,
            'sale_id' => $sale->id,
            'type' => 'cancellation',
            'direction' => 'credit',
            'description' => 'Anulación de venta '.format_sale_number($sale),
            'amount' => $outstanding,
            'balance_after' => $nextBalance,
            'created_by' => $user?->id,
        ]);

        $sale->update(['credit_balance' => 0, 'payment_status' => 'paid']);
    }

    public static function formatPaymentNumber(CustomerCreditPayment|int|null $payment): string
    {
        $number = $payment instanceof CustomerCreditPayment ? $payment->payment_number : $payment;

        return 'AB-'.($number ?: '0');
    }

    private static function allocatePayment(CustomerCreditPayment $payment, float $amount): void
    {
        $remaining = $amount;
        $sales = Sale::query()
            ->where('business_id', $payment->business_id)
            ->where('customer_id', $payment->customer_id)
            ->where('is_credit_sale', true)
            ->where(fn ($query) => $query->where('status', '<>', 'cancelled')->orWhereNull('status'))
            ->whereIn('payment_status', ['unpaid', 'partial'])
            ->where('credit_balance', '>', 0)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($sales as $sale) {
            if ($remaining <= 0) {
                break;
            }

            if ($sale->document_type === 'invoice') {
                RouteFelCorrectionPlan::assertCanApplyPayment($sale);
            }
            $allocated = round(min($remaining, (float) $sale->credit_balance), 2);
            $amountPaid = round((float) $sale->amount_paid + $allocated, 2);
            $creditBalance = max(0, round((float) $sale->credit_balance - $allocated, 2));

            CustomerCreditPaymentAllocation::query()->create([
                'business_id' => $payment->business_id,
                'payment_id' => $payment->id,
                'sale_id' => $sale->id,
                'amount' => $allocated,
            ]);

            $sale->update([
                'amount_paid' => $amountPaid,
                'credit_balance' => $creditBalance,
                'payment_status' => $creditBalance <= 0 ? 'paid' : 'partial',
            ]);

            $remaining = round($remaining - $allocated, 2);
        }
    }
}
