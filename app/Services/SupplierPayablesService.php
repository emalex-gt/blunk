<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashRegisterSession;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayableAccount;
use App\Models\SupplierPayableCharge;
use App\Models\SupplierPayableMovement;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\BranchInventory;
use App\Support\BusinessCounter;
use App\Support\CashRegister;
use App\Support\CheckoutPaymentMethods;
use App\Support\IdempotencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierPayablesService
{
    public const SCALE = 5;

    private const MAX_AMOUNT = '9999999999999.99999';

    private const MAX_CASH_AMOUNT = '9999999999.99';

    public static function enabled(int $businessId): bool
    {
        return (bool) TenantSetting::query()->where('business_id', $businessId)->value('supplier_payables_enabled');
    }

    public static function readable(int $businessId): bool
    {
        return self::enabled($businessId)
            || SupplierPayableAccount::query()->where('business_id', $businessId)->exists();
    }

    /** The settings writer takes the exclusive business lock. */
    public static function lockConfiguration(int $businessId): void
    {
        Business::query()->whereKey($businessId)->sharedLock()->firstOrFail(['id']);
    }

    private function accountFor(Supplier $supplier): SupplierPayableAccount
    {
        return SupplierPayableAccount::query()->firstOrCreate([
            'business_id' => $supplier->business_id,
            'supplier_id' => $supplier->id,
        ], ['current_balance' => '0']);
    }

    public function chargePurchase(Purchase $purchase, ?string $dueDate = null): ?SupplierPayableCharge
    {
        if ($purchase->payment_method !== 'credit') {
            return null;
        }

        return DB::transaction(function () use ($purchase, $dueDate) {
            $businessId = (int) $purchase->business_id;
            self::lockConfiguration($businessId);
            if (! self::enabled($businessId)) {
                return null;
            }

            $purchase = Purchase::query()->where('business_id', $businessId)->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->payment_method !== 'credit' || $purchase->status !== 'completed' || self::compare($purchase->total, '0') <= 0) {
                return null;
            }

            $supplier = Supplier::query()->where('business_id', $businessId)->find($purchase->supplier_id);
            if (! $supplier) {
                throw ValidationException::withMessages(['supplier_id' => 'Selecciona un proveedor para registrar la compra a crédito.']);
            }

            $account = $this->lockedAccount($supplier);
            $existing = $account->charges()->where('business_id', $businessId)->where('purchase_id', $purchase->id)->first();
            if ($existing) {
                return $existing;
            }

            $charge = $account->charges()->create([
                'business_id' => $businessId,
                'supplier_id' => $supplier->id,
                'purchase_id' => $purchase->id,
                'branch_id' => $purchase->branch_id,
                'amount' => $purchase->total,
                'outstanding' => $purchase->total,
                'status' => SupplierPayableCharge::PENDING,
                'due_date' => $dueDate,
                'occurred_at' => $purchase->created_at ?? now(),
                'created_by' => $purchase->created_by,
                'snapshot' => [
                    'supplier_name' => $supplier->name,
                    'purchase_number' => $purchase->business_number ?? $purchase->purchase_number,
                    'supplier_invoice_number' => $purchase->supplier_invoice_number,
                ],
            ]);
            $this->postMovement($account, SupplierPayableMovement::CHARGE, $charge->amount, [
                'branch_id' => $charge->branch_id,
                'purchase_id' => $purchase->id,
                'created_by' => $charge->created_by,
                'occurred_at' => $charge->occurred_at,
                'snapshot' => $charge->snapshot,
            ]);

            $this->applyPriorAdvances($account, $charge);

            return $charge;
        });
    }

    public function cancelPurchase(Purchase $purchase, User $actor, string $reason): void
    {
        DB::transaction(function () use ($purchase, $actor, $reason) {
            $businessId = (int) $purchase->business_id;
            self::lockConfiguration($businessId);
            $this->assertActor($actor, $businessId);
            $purchase = Purchase::query()->where('business_id', $businessId)->lockForUpdate()->findOrFail($purchase->id);
            $charge = SupplierPayableCharge::query()->where('business_id', $businessId)
                ->where('purchase_id', $purchase->id)->first();
            if (! $charge || $charge->status === SupplierPayableCharge::CANCELLED) {
                return;
            }

            $this->authorizedBranch($businessId, (int) $purchase->branch_id, $actor);
            $account = $this->lockDocumentAccount($businessId, (int) $charge->supplier_id, (int) $charge->account_id);
            $charge = $account->charges()->where('business_id', $businessId)->lockForUpdate()->findOrFail($charge->id);
            if ($charge->allocations()->where('business_id', $businessId)->whereNull('reversed_at')->exists()
                || self::compare($charge->outstanding, $charge->amount) !== 0) {
                throw ValidationException::withMessages([
                    'reason' => 'La compra tiene abonos o anticipos aplicados. Anúlalos antes de anular esta compra.',
                ]);
            }

            $original = $account->movements()->where('business_id', $businessId)->where('purchase_id', $purchase->id)
                ->where('type', SupplierPayableMovement::CHARGE)->sole();
            $at = now();
            $this->postMovement($account, SupplierPayableMovement::CHARGE_CANCELLATION, self::negative($charge->amount), [
                'branch_id' => $charge->branch_id,
                'purchase_id' => $purchase->id,
                'created_by' => $actor->id,
                'occurred_at' => $at,
                'reason' => $reason,
                'reversal_of_id' => $original->id,
            ]);
            $charge->update([
                'status' => SupplierPayableCharge::CANCELLED,
                'outstanding' => '0',
                'cancelled_at' => $at,
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
            ]);
        });
    }

    public function recordPayment(
        Supplier $supplier,
        int $branchId,
        string $amount,
        string $method,
        ?string $reference,
        ?string $notes,
        User $actor,
        string $idempotencyKey,
        bool $advance = false,
    ): SupplierPayment {
        $method = $method === 'bank_transfer' ? 'transfer' : $method;
        $amount = $this->parseAmount($amount, 'amount', cash: $method === 'cash');
        if (self::compare($amount, '0') <= 0) {
            throw ValidationException::withMessages(['amount' => 'El abono debe ser mayor que cero.']);
        }

        $businessId = (int) $supplier->business_id;
        $hash = IdempotencyService::requestHash([
            'supplier_id' => $supplier->id, 'branch_id' => $branchId, 'amount' => $amount, 'method' => $method,
            'reference' => $reference, 'notes' => $notes, 'actor_id' => $actor->id, 'advance' => $advance,
        ]);

        return DB::transaction(function () use ($supplier, $businessId, $branchId, $amount, $method, $reference, $notes, $actor, $idempotencyKey, $advance, $hash) {
            self::lockConfiguration($businessId);
            $this->assertEnabled($businessId);
            $branch = $this->authorizedBranch($businessId, $branchId, $actor);
            $country = Business::query()->whereKey($businessId)->value('country');
            if (! in_array($method, array_column(CheckoutPaymentMethods::forOperation($country, 'supplier_payment'), 'id'), true)) {
                throw ValidationException::withMessages(['payment_method' => 'El método no está disponible para abonos a proveedores.']);
            }
            $key = ['business_id' => $businessId, 'idempotency_key' => $idempotencyKey];
            $existing = SupplierPayment::query()->where($key)->first();
            if ($existing) {
                $this->assertReplay($existing->request_hash, $hash);

                return $existing;
            }

            // Use the same order in posting and cancellation: cash session, then account.
            $session = $method === 'cash' ? CashRegister::currentOpenSession($businessId, true, $branchId) : null;
            $account = $this->lockedAccount($supplier);
            $existing = SupplierPayment::query()->where($key)->first();
            if ($existing) {
                $this->assertReplay($existing->request_hash, $hash);

                return $existing;
            }
            if ($method === 'cash' && ! $session) {
                throw ValidationException::withMessages(['cash_register' => 'Debes abrir caja antes de pagar a un proveedor en efectivo.']);
            }

            $payable = self::compare($account->current_balance, '0') > 0 ? $account->current_balance : '0';
            $ordinary = self::minimum($amount, $payable);
            $advanceAmount = bcsub($amount, $ordinary, self::SCALE);
            if (! $advance && self::compare($advanceAmount, '0') > 0) {
                throw ValidationException::withMessages(['amount' => 'El abono excede el saldo pendiente. Autoriza un anticipo para registrar el excedente.']);
            }

            $payment = SupplierPayment::query()->createOrFirst($key, [
                'supplier_id' => $supplier->id,
                'account_id' => $account->id,
                'branch_id' => $branchId,
                'payment_number' => $this->nextPaymentNumber($businessId),
                'amount' => $amount,
                'method' => $method,
                'status' => SupplierPayment::COMPLETED,
                'reference' => $reference,
                'notes' => $notes,
                'advance_amount' => $advanceAmount,
                'advance_remaining' => $advanceAmount,
                'cash_register_session_id' => $session?->id,
                'occurred_at' => now(),
                'created_by' => $actor->id,
                'request_hash' => $hash,
                'snapshot' => ['supplier_name' => $supplier->name, 'supplier_email' => $supplier->email, 'branch_name' => $branch->name],
            ]);
            if (! $payment->wasRecentlyCreated) {
                $this->assertReplay($payment->request_hash, $hash);

                return $payment;
            }

            $this->postMovement($account, SupplierPayableMovement::PAYMENT, self::negative($amount), [
                'branch_id' => $branchId,
                'supplier_payment_id' => $payment->id,
                'created_by' => $actor->id,
                'occurred_at' => $payment->occurred_at,
                'snapshot' => $payment->snapshot,
            ]);
            $payment->unallocated_amount = $this->applyPayment($account, $payment, $ordinary);
            if ($session) {
                $payment->cash_movement_id = CashRegister::recordMovement(
                    $session, 'supplier_payment', (float) self::negative($amount), 'supplier_payment', $payment->id,
                    'Abono a proveedor '.$supplier->name.' AP-'.$payment->payment_number, $actor->id,
                )->id;
            }
            $payment->save();

            return $payment->refresh();
        });
    }

    public function cancelPayment(SupplierPayment $payment, User $actor, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($payment, $actor, $reason) {
            $businessId = (int) $payment->business_id;
            self::lockConfiguration($businessId);
            $this->assertEnabled($businessId);
            $this->authorizedBranch($businessId, (int) $payment->branch_id, $actor);

            $session = $payment->cash_register_session_id
                ? CashRegisterSession::query()->where('business_id', $businessId)
                    ->where('branch_id', $payment->branch_id)->lockForUpdate()->findOrFail($payment->cash_register_session_id)
                : null;
            $account = $this->lockDocumentAccount($businessId, (int) $payment->supplier_id, (int) $payment->account_id);
            $payment = $account->payments()->where('business_id', $businessId)->lockForUpdate()->findOrFail($payment->id);
            if ($payment->status !== SupplierPayment::COMPLETED) {
                throw ValidationException::withMessages(['reason' => 'El abono ya fue anulado.']);
            }
            if ($payment->cash_movement_id && $session?->status !== 'open') {
                throw ValidationException::withMessages(['reason' => 'Para devolver el efectivo, la caja original debe seguir abierta.']);
            }
            $original = $account->movements()->where('business_id', $businessId)->where('supplier_payment_id', $payment->id)
                ->where('type', SupplierPayableMovement::PAYMENT)->sole();

            $at = now();
            $allocations = $payment->allocations()->where('business_id', $businessId)->whereNull('reversed_at')->get();
            $charges = $account->charges()->where('business_id', $businessId)
                ->whereIn('id', $allocations->pluck('supplier_payable_charge_id'))->get()->keyBy('id');
            foreach ($allocations as $allocation) {
                $charge = $charges->get($allocation->supplier_payable_charge_id);
                if (! $charge || $charge->status === SupplierPayableCharge::CANCELLED) {
                    throw ValidationException::withMessages(['reason' => 'Hay una aplicación que no se puede revertir.']);
                }
                $this->updateResidual($charge, bcadd($charge->outstanding, $allocation->amount, self::SCALE));
                $allocation->update(['reversed_at' => $at, 'reversed_by' => $actor->id]);
            }
            $this->postMovement($account, SupplierPayableMovement::PAYMENT_CANCELLATION, $payment->amount, [
                'branch_id' => $payment->branch_id,
                'supplier_payment_id' => $payment->id,
                'reversal_of_id' => $original->id,
                'reason' => $reason,
                'created_by' => $actor->id,
                'occurred_at' => $at,
            ]);
            $cashReversal = $payment->cash_movement_id
                ? CashRegister::recordMovement($session, 'supplier_payment_cancel', (float) $payment->amount,
                    'supplier_payment', $payment->id, 'Anulación de abono AP-'.$payment->payment_number, $actor->id)
                : null;
            $payment->update([
                'status' => SupplierPayment::CANCELLED,
                'cancelled_at' => $at,
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
                'advance_remaining' => '0',
                'reversal_cash_movement_id' => $cashReversal?->id,
            ]);

            return $payment;
        });
    }

    public function adjust(Supplier $supplier, int $branchId, string $delta, string $reason, User $actor, string $key): SupplierPayableMovement
    {
        $delta = $this->parseAmount($delta, 'amount');
        if (self::compare($delta, '0') === 0) {
            throw ValidationException::withMessages(['amount' => 'El ajuste debe ser distinto de cero.']);
        }

        return $this->postAdjustment($supplier, $branchId, $delta, $reason, $actor, $key);
    }

    public function reverseAdjustment(SupplierPayableMovement $adjustment, User $actor, string $reason, string $key): SupplierPayableMovement
    {
        abort_unless($adjustment->type === SupplierPayableMovement::ADJUSTMENT, 404);
        $supplier = Supplier::query()->where('business_id', $adjustment->business_id)->findOrFail($adjustment->supplier_id);

        return $this->postAdjustment($supplier, (int) $adjustment->branch_id, self::negative($adjustment->amount), $reason, $actor, $key, $adjustment);
    }

    private function postAdjustment(
        Supplier $supplier, int $branchId, string $delta, string $reason, User $actor, string $key,
        ?SupplierPayableMovement $original = null,
    ): SupplierPayableMovement {
        $businessId = (int) $supplier->business_id;
        $type = $original ? SupplierPayableMovement::ADJUSTMENT_REVERSAL : SupplierPayableMovement::ADJUSTMENT;
        $hash = IdempotencyService::requestHash([
            'type' => $type, 'original_id' => $original?->id, 'supplier_id' => $supplier->id,
            'branch_id' => $branchId, 'amount' => $delta, 'reason' => $reason, 'actor_id' => $actor->id,
        ]);

        return DB::transaction(function () use ($supplier, $branchId, $delta, $reason, $actor, $key, $original, $businessId, $type, $hash) {
            self::lockConfiguration($businessId);
            $this->assertEnabled($businessId);
            $this->authorizedBranch($businessId, $branchId, $actor);
            $account = $this->lockedAccount($supplier);
            $scope = ['business_id' => $businessId, 'idempotency_key' => $key];
            $existing = SupplierPayableMovement::query()->where($scope)->first();
            if ($existing) {
                $this->assertReplay($existing->request_hash, $hash);

                return $existing;
            }
            if ($original) {
                abort_unless((int) $original->account_id === $account->id, 403);
                if ($account->movements()->where('reversal_of_id', $original->id)->exists()) {
                    throw ValidationException::withMessages(['reason' => 'El ajuste ya fue revertido.']);
                }
            }

            // Across different suppliers, the tenant-wide unique key is the final arbiter.
            $movement = SupplierPayableMovement::query()->createOrFirst($scope, [
                'supplier_id' => $supplier->id, 'account_id' => $account->id, 'branch_id' => $branchId,
                'type' => $type, 'amount' => $delta, 'reason' => $reason, 'created_by' => $actor->id,
                'occurred_at' => now(), 'reversal_of_id' => $original?->id, 'request_hash' => $hash,
                'balance_after' => $this->nextBalance($account, $delta),
            ]);
            $this->assertReplay($movement->request_hash, $hash);
            if ($movement->wasRecentlyCreated) {
                $account->update(['current_balance' => $movement->balance_after]);
            }

            return $movement;
        });
    }

    private function applyPayment(SupplierPayableAccount $account, SupplierPayment $payment, string $remaining): string
    {
        if (self::compare($remaining, '0') <= 0) {
            return $remaining;
        }
        $charges = $account->charges()->where('business_id', $account->business_id)
            ->where('supplier_id', $account->supplier_id)->whereIn('status', [SupplierPayableCharge::PENDING, SupplierPayableCharge::PARTIAL])
            ->where('outstanding', '>', 0)->orderBy('occurred_at')->orderBy('id');
        foreach ($charges->cursor() as $charge) {
            $allocated = self::minimum($remaining, $charge->outstanding);
            $this->allocate($payment, $charge, $allocated, SupplierPaymentAllocation::PAYMENT, $payment->created_by, $payment->occurred_at);
            $remaining = bcsub($remaining, $allocated, self::SCALE);
            if (self::compare($remaining, '0') === 0) {
                break;
            }
        }

        return $remaining;
    }

    private function applyPriorAdvances(SupplierPayableAccount $account, SupplierPayableCharge $charge): void
    {
        $payments = $account->payments()->where('business_id', $account->business_id)
            ->where('supplier_id', $account->supplier_id)->where('status', SupplierPayment::COMPLETED)
            ->where('advance_remaining', '>', 0)->where('occurred_at', '<=', $charge->occurred_at)
            ->orderBy('occurred_at')->orderBy('id');
        foreach ($payments->cursor() as $payment) {
            $allocated = self::minimum($payment->advance_remaining, $charge->outstanding);
            $this->allocate($payment, $charge, $allocated, SupplierPaymentAllocation::ADVANCE, $charge->created_by, $charge->occurred_at);
            $payment->update(['advance_remaining' => bcsub($payment->advance_remaining, $allocated, self::SCALE)]);
            if ($charge->status === SupplierPayableCharge::PAID) {
                break;
            }
        }
    }

    private function allocate(SupplierPayment $payment, SupplierPayableCharge $charge, string $amount, string $kind, ?int $actorId, mixed $at): void
    {
        $payment->allocations()->create([
            'business_id' => $payment->business_id,
            'supplier_payable_charge_id' => $charge->id,
            'amount' => $amount,
            'kind' => $kind,
            'occurred_at' => $at,
            'created_by' => $actorId,
        ]);
        $this->updateResidual($charge, bcsub($charge->outstanding, $amount, self::SCALE));
    }

    private function updateResidual(SupplierPayableCharge $charge, string $outstanding): void
    {
        if (self::compare($outstanding, '0') < 0 || self::compare($outstanding, $charge->amount) > 0) {
            throw ValidationException::withMessages(['amount' => 'El saldo de la compra no coincide con sus aplicaciones.']);
        }
        $status = match (true) {
            self::compare($outstanding, '0') === 0 => SupplierPayableCharge::PAID,
            self::compare($outstanding, $charge->amount) === 0 => SupplierPayableCharge::PENDING,
            default => SupplierPayableCharge::PARTIAL,
        };
        $charge->update(['outstanding' => $outstanding, 'status' => $status]);
    }

    private function postMovement(SupplierPayableAccount $account, string $type, string $delta, array $attributes): SupplierPayableMovement
    {
        $balance = $this->nextBalance($account, $delta);
        $movement = $account->movements()->create($attributes + [
            'business_id' => $account->business_id, 'supplier_id' => $account->supplier_id,
            'type' => $type, 'amount' => $delta, 'balance_after' => $balance,
        ]);
        $account->update(['current_balance' => $balance]);

        return $movement;
    }

    private function nextBalance(SupplierPayableAccount $account, string $delta): string
    {
        $balance = bcadd($account->current_balance, $delta, self::SCALE);
        if (self::compare($balance, self::MAX_AMOUNT) > 0 || self::compare($balance, self::negative(self::MAX_AMOUNT)) < 0) {
            throw ValidationException::withMessages(['amount' => 'El saldo resultante excede el máximo permitido.']);
        }

        return $balance;
    }

    private function nextPaymentNumber(int $businessId): int
    {
        $key = ['business_id' => $businessId, 'counter_key' => 'supplier_payments'];
        if (! DB::table('business_counters')->where($key)->exists()) {
            DB::table('business_counters')->insertOrIgnore($key + [
                'current_number' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return BusinessCounter::nextAtLeast($businessId, 'supplier_payments', fn () => (int) SupplierPayment::query()
            ->where('business_id', $businessId)->max('payment_number'));
    }

    private function lockedAccount(Supplier $supplier): SupplierPayableAccount
    {
        $account = $this->accountFor($supplier);

        return $this->lockDocumentAccount((int) $supplier->business_id, $supplier->id, $account->id);
    }

    private function lockDocumentAccount(int $businessId, int $supplierId, int $accountId): SupplierPayableAccount
    {
        return SupplierPayableAccount::query()->where('business_id', $businessId)->where('supplier_id', $supplierId)
            ->lockForUpdate()->findOrFail($accountId);
    }

    private function assertReplay(?string $existing, string $incoming): void
    {
        if ($existing === null || ! hash_equals($existing, $incoming)) {
            throw ValidationException::withMessages(['idempotency_key' => 'La clave ya pertenece a otra operación.']);
        }
    }

    private function assertEnabled(int $businessId): void
    {
        abort_unless(self::enabled($businessId), 403, 'Cuentas por pagar no está habilitado.');
    }

    private function assertActor(User $actor, int $businessId): void
    {
        abort_unless($actor->is_super_admin || (int) $actor->business_id === $businessId, 403);
    }

    private function authorizedBranch(int $businessId, int $branchId, User $actor): Branch
    {
        $this->assertActor($actor, $businessId);
        $branch = Branch::query()->where('business_id', $businessId)->where('is_active', true)->find($branchId);
        abort_unless($branch, 403);
        if (! BranchInventory::branchesEnabled($businessId)) {
            abort_unless($branch->id === BranchInventory::defaultBranch($businessId)->id, 403);

            return $branch;
        }

        return app(BranchAccessService::class)->assertCanAccessBranch($actor, $branch, $businessId);
    }

    private function parseAmount(string $value, string $field, bool $cash = false): string
    {
        $pattern = $cash ? '/^-?\d{1,13}(?:\.\d{1,2})?$/' : '/^-?\d{1,13}(?:\.\d{1,5})?$/';
        $maximum = $cash ? self::MAX_CASH_AMOUNT : self::MAX_AMOUNT;
        if (! preg_match($pattern, $value) || self::compare($value, $maximum) > 0 || self::compare($value, self::negative($maximum)) < 0) {
            throw ValidationException::withMessages([$field => 'El importe excede la precisión o el máximo permitido.']);
        }

        return bcadd($value, '0', self::SCALE);
    }

    private static function compare(string $left, string $right): int
    {
        return bccomp($left, $right, self::SCALE);
    }

    private static function negative(string $amount): string
    {
        return bcsub('0', $amount, self::SCALE);
    }

    private static function minimum(string $left, string $right): string
    {
        return self::compare($left, $right) < 0 ? $left : $right;
    }
}
