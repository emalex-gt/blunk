<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerAccountMovement;
use App\Models\CustomerCreditAccount;
use App\Models\CustomerCreditBalanceAdjustment;
use App\Models\CustomerCreditPayment;
use App\Models\TenantSetting;
use App\Services\BranchAccessService;
use App\Support\AccountsReceivable;
use App\Support\BranchInventory;
use App\Support\BusinessLogo;
use App\Support\CheckoutPaymentMethods;
use App\Support\Credits;
use App\Support\CsvSpreadsheet;
use App\Support\IdempotencyService;
use App\Support\Permissions;
use App\Support\Reports\ReportDateRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountReceivableController extends Controller
{
    private const STATEMENT_CSV_MAX_MOVEMENTS = 10000;

    public function index(Request $request): Response
    {
        $this->ensureAvailable($request, Permissions::CREDITS_ACCOUNTS_VIEW);
        $businessId = currentBusinessId();
        $search = trim((string) $request->query('customer_search', ''));
        $status = (string) $request->query('status', 'all');
        $balanceStatus = $request->query('balance_status');
        $balanceStatus = in_array($balanceStatus, ['pending', 'zero', 'all'], true) ? $balanceStatus : 'pending';
        $minBalance = $request->filled('min_balance') ? (float) $request->query('min_balance') : null;
        // The account balance is tenant-wide. Only movement metadata is branch-scoped.
        $branchIds = BranchInventory::branchesEnabled($businessId)
            ? app(BranchAccessService::class)->authorizedBranches($request->user(), $businessId)->pluck('id')
            : [BranchInventory::defaultBranch($businessId)->id];
        $latestMovement = CustomerAccountMovement::query()
            ->where('business_id', $businessId)
            ->whereColumn('customer_id', 'customer_credit_accounts.customer_id')
            ->whereColumn('customer_credit_account_id', 'customer_credit_accounts.id')
            ->latest('created_at')->latest('id')->limit(1);
        $visibleMovement = (clone $latestMovement)->whereIn('branch_id', $branchIds);
        $latestMovementId = (clone $latestMovement)->select('id');

        $accounts = CustomerCreditAccount::query()
            ->where('business_id', $businessId)
            ->when($balanceStatus === 'pending', fn ($query) => $query->where('current_balance', '>', 0))
            ->when($balanceStatus === 'zero', fn ($query) => $query->where('current_balance', 0))
            ->with('customer:id,business_id,name,doc_type,doc_number')
            ->addSelect([
                'movements_max_created_at' => (clone $visibleMovement)->select('created_at'),
                'visible_zero_balance_reason' => (clone $visibleMovement)->selectRaw("
                    CASE
                        WHEN id <> ({$latestMovementId->toSql()}) OR balance_after <> 0 THEN 'undetermined'
                        WHEN type = 'payment' THEN 'settled'
                        WHEN type = 'cancellation' AND sale_id IS NOT NULL AND direction = 'credit' THEN 'cancelled'
                        ELSE 'undetermined'
                    END
                ", $latestMovementId->getBindings()),
            ])
            ->when($search !== '', fn ($query) => $query->whereHas('customer', fn ($customer) => $customer
                ->where(fn ($match) => $match->where('name', 'like', "%{$search}%")->orWhere('doc_number', 'like', "%{$search}%"))))
            ->when($minBalance !== null, fn ($query) => $query->where('current_balance', '>=', $minBalance))
            ->when($status === 'blocked', fn ($query) => $query->where('is_blocked', true))
            ->when($status === 'active', fn ($query) => $query->where('is_blocked', false))
            ->orderByDesc('current_balance')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Credits/Accounts', [
            'accounts' => $accounts,
            'filters' => compact('search', 'status', 'balanceStatus', 'minBalance'),
        ]);
    }

    public function payments(Request $request): Response
    {
        abort_unless(Credits::enabled(currentBusinessId()), 403, 'El módulo de créditos no está habilitado.');
        abort_unless(
            Permissions::userHas($request->user(), Permissions::CREDITS_PAYMENTS_VIEW)
            || Permissions::userHas($request->user(), Permissions::CREDITS_PAYMENTS_CREATE),
            403,
        );
        $businessId = currentBusinessId();
        $branch = BranchInventory::activeBranch($businessId);
        $business = Business::query()->find($businessId);
        $range = ReportDateRange::monthToDate($request, $business);
        $search = trim((string) $request->query('customer_search', ''));
        $method = trim((string) $request->query('payment_method', ''));
        $status = $request->query('status', '');
        $status = in_array($status, ['completed', CustomerCreditPayment::PENDING_APPLICATION, 'rejected', 'cancelled'], true) ? $status : '';
        $canViewPayments = Permissions::userHas($request->user(), Permissions::CREDITS_PAYMENTS_VIEW);

        $payments = CustomerCreditPayment::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branch->id)
            ->when(! $canViewPayments, fn ($query) => $query->whereRaw('1 = 0'))
            ->whereBetween('created_at', [$range->start, $range->end])
            ->with(['customer:id,name,doc_number', 'branch:id,name', 'createdBy:id,name'])
            ->when($search !== '', fn ($query) => $query->whereHas('customer', fn ($customer) => $customer
                ->where('name', 'like', "%{$search}%")
                ->orWhere('doc_number', 'like', "%{$search}%")))
            ->when($method !== '', fn ($query) => $query->where('payment_method', $method))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Credits/Payments', [
            'payments' => $payments,
            'paymentConfirmations' => app(\App\Services\PaymentConfirmationService::class)
                ->documentLinks('customer_payment', $businessId, $branch->id, $payments->getCollection()->modelKeys()),
            'filters' => [
                'date_from' => $range->dateFrom,
                'date_to' => $range->dateTo,
                'customer_search' => $search,
                'payment_method' => $method,
                'status' => $status,
            ],
            'can_view_payments' => $canViewPayments,
        ]);
    }

    public function statement(Request $request, Customer $customer): Response
    {
        $this->ensureAvailable($request, Permissions::CREDITS_STATEMENT_VIEW);
        $this->ensureCustomer($customer);
        $businessId = currentBusinessId();
        $branch = BranchInventory::activeBranch($businessId);
        $business = Business::query()->find($businessId);
        $range = $this->statementRange($request, $business);
        $account = AccountsReceivable::accountFor($customer, $branch->id);
        $statementView = TenantSetting::query()
            ->where('business_id', $businessId)
            ->value('credit_statement_view') === 'notebook' ? 'notebook' : 'standard';

        $movementQuery = $this->statementMovements($businessId, $branch->id, $customer->id);

        $openingBalance = (clone $movementQuery)
            ->where('created_at', '<', $range->start)
            ->latest('created_at')
            ->latest('id')
            ->value('balance_after');

        $movements = $this->statementPeriodMovements($movementQuery, $range)
            ->with([
                'sale' => fn ($query) => $query->where('business_id', $businessId)->where('branch_id', $branch->id)
                    ->select('id', 'business_number', 'total', 'credit_balance', 'payment_status', 'status', 'created_at'),
                'sale.items:id,sale_id,product_name,quantity,unit_price,total_before_discount,line_discount_amount,general_discount_amount,total_after_discount',
                'payment' => fn ($query) => $query->where('business_id', $businessId)->where('branch_id', $branch->id)
                    ->select('id', 'payment_number', 'payment_method', 'status', 'reference'),
                'createdBy:id,name',
                'branch:id,name',
            ])
            ->paginate(30)
            ->withQueryString();
        $pendingChecks = CustomerCreditPayment::query()->where('business_id', $businessId)
            ->where('branch_id', $branch->id)->where('customer_id', $customer->id)
            ->where('status', CustomerCreditPayment::PENDING_APPLICATION)
            ->latest()->latest('id')->simplePaginate(15, ['id', 'payment_number', 'amount', 'reference', 'created_at'], 'pending_page')
            ->withQueryString();

        return Inertia::render('Credits/Statement', [
            'customer' => $customer->only(['id', 'name', 'doc_type', 'doc_number', 'address']),
            'account' => $account->only(['id', 'current_balance', 'credit_limit', 'is_blocked', 'notes']),
            'movements' => $movements,
            'pendingChecks' => $pendingChecks,
            'paymentConfirmations' => app(\App\Services\PaymentConfirmationService::class)
                ->documentLinks('customer_payment', $businessId, $branch->id,
                    $movements->getCollection()->pluck('payment_id')->filter()->merge($pendingChecks->getCollection()->modelKeys())->all()),
            'saleConfirmations' => app(\App\Services\PaymentConfirmationService::class)
                ->documentLinks('sale', $businessId, $branch->id, $movements->getCollection()->pluck('sale_id')->filter()->all()),
            'filters' => ['date_from' => $range->dateFrom, 'date_to' => $range->dateTo],
            'opening_balance' => $openingBalance,
            'timezone' => $range->timezone,
            'statement_view' => $statementView,
            'branch' => $branch->only(['id', 'name']),
        ]);
    }

    public function statementCsv(Request $request, Customer $customer): StreamedResponse
    {
        $this->ensureAvailable($request, Permissions::CREDITS_STATEMENT_VIEW);
        $this->ensureCustomer($customer);
        $businessId = currentBusinessId();
        $branchId = BranchInventory::activeBranch($businessId)->id;
        $range = $this->statementRange($request, Business::query()->find($businessId));
        $movements = $this->statementPeriodMovements(
            $this->statementMovements($businessId, $branchId, $customer->id),
            $range,
        );
        $lastId = (clone $movements)->reorder()->max('id');
        $movements->where('id', '<=', $lastId ?? 0);

        if ((clone $movements)->offset(self::STATEMENT_CSV_MAX_MOVEMENTS)->limit(1)->exists()) {
            throw ValidationException::withMessages([
                'date_from' => 'El CSV admite hasta 10,000 movimientos. Selecciona un período más corto.',
            ]);
        }

        $movements->with([
            'sale' => fn ($query) => $query->where('business_id', $businessId)->where('branch_id', $branchId)
                ->select('id', 'business_number'),
            'payment' => fn ($query) => $query->where('business_id', $businessId)->where('branch_id', $branchId)
                ->select('id', 'payment_number'),
        ])->select('id', 'created_at', 'sale_id', 'payment_id', 'description', 'direction', 'amount', 'balance_after');

        return response()->streamDownload(function () use ($movements, $range) {
            $output = fopen('php://output', 'wb');

            try {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, ['Fecha', 'Documento', 'Descripción', 'Cargo', 'Abono', 'Saldo global tras el movimiento'], escape: '');

                foreach ($movements->lazy(500) as $movement) {
                    $document = $movement->sale
                        ? format_sale_number($movement->sale)
                        : ($movement->payment ? format_credit_payment_number($movement->payment) : '');
                    fputcsv($output, [
                        $movement->created_at->setTimezone($range->timezone)->toIso8601String(),
                        CsvSpreadsheet::safeCell($document),
                        CsvSpreadsheet::safeCell($movement->description),
                        $movement->direction === 'debit' ? $movement->amount : '',
                        $movement->direction === 'credit' ? $movement->amount : '',
                        $movement->balance_after,
                    ], escape: '');
                }
            } finally {
                fclose($output);
            }
        }, "estado-de-cuenta-{$customer->id}-{$range->dateFrom}-{$range->dateTo}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function storePayment(Request $request): RedirectResponse
    {
        $this->ensureAvailable($request, Permissions::CREDITS_PAYMENTS_CREATE);
        $businessId = currentBusinessId();
        $branch = BranchInventory::activeBranch($businessId);
        $country = (string) Business::query()->whereKey($businessId)->value('country');
        $paymentMethods = [...array_column(CheckoutPaymentMethods::forOperation($country, 'customer_payment'), 'id'), 'bank_transfer'];
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'customer_id' => ['required', 'integer'],
            'amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/', 'gt:0'],
            'payment_method' => ['required', Rule::in($paymentMethods)],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        // `bank_transfer` is retained only for historical payments. New payments use
        // the common `transfer` identifier used by sales, purchases and reports.
        $data['payment_method'] = $this->canonicalPaymentMethod($data['payment_method']);

        $customer = Customer::query()
            ->where('business_id', $businessId)
            ->findOrFail($data['customer_id']);

        $idempotencyResult = app(IdempotencyService::class)->run(
            $businessId,
            $branch->id,
            $request->user()->id,
            'credit_payment_store',
            $data['idempotency_key'],
            $this->paymentIdempotencyPayload($data, $businessId, $branch->id, $request->user()->id, 'credit_payment_store'),
            function () use ($customer, $branch, $data, $request) {
                $payment = AccountsReceivable::recordPayment(
                    $customer,
                    $branch->id,
                    (float) $data['amount'],
                    $data['payment_method'],
                    $data['reference'] ?? null,
                    $data['notes'] ?? null,
                    $request->user(),
                );

                return [
                    'result_id' => $payment->id,
                    'response_payload' => ['payment_id' => $payment->id],
                ];
            },
            'credit_payment',
        );

        return back()
            ->with('success', 'Abono registrado correctamente.')
            ->with('credit_payment_print_url', route('credits.payments.print', $idempotencyResult->resultId));
    }

    public function storeBalanceAdjustment(Request $request, Customer $customer): RedirectResponse
    {
        $this->ensureAvailable($request, Permissions::CREDITS_BALANCE_ADJUST);
        $this->ensureCustomer($customer);
        $businessId = currentBusinessId();
        $branch = BranchInventory::activeBranch($businessId);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'direction' => ['required', Rule::in(['debit', 'credit'])],
            'amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/', 'gt:0'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        app(IdempotencyService::class)->run(
            $businessId,
            $branch->id,
            $request->user()->id,
            'credit_balance_adjustment',
            $data['idempotency_key'],
            [
                'business_id' => $businessId,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'direction' => $data['direction'],
                'amount' => $this->moneyAmount($data['amount']),
                'reason' => $data['reason'],
            ],
            function () use ($customer, $branch, $data, $request) {
                return DB::transaction(function () use ($customer, $branch, $data, $request) {
                    $account = AccountsReceivable::accountFor($customer, $branch->id, true);
                    $amount = $this->moneyAmount($data['amount']);
                    $current = (string) $account->current_balance;
                    $nextBalance = $data['direction'] === 'debit'
                        ? bcadd($current, $amount, 2)
                        : bcsub($current, $amount, 2);

                    if (bccomp($nextBalance, '0', 2) < 0) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'amount' => 'El ajuste no puede dejar un saldo de crédito negativo.',
                        ]);
                    }

                    $adjustment = CustomerCreditBalanceAdjustment::query()->create([
                        'business_id' => $customer->business_id,
                        'branch_id' => $branch->id,
                        'customer_id' => $customer->id,
                        'customer_credit_account_id' => $account->id,
                        'idempotency_key' => $data['idempotency_key'],
                        'direction' => $data['direction'],
                        'amount' => $amount,
                        'reason' => $data['reason'],
                        'created_by' => $request->user()->id,
                    ]);

                    $account->update(['current_balance' => $nextBalance]);
                    CustomerAccountMovement::query()->create([
                        'business_id' => $customer->business_id,
                        'branch_id' => $branch->id,
                        'customer_id' => $customer->id,
                        'customer_credit_account_id' => $account->id,
                        'type' => 'manual_adjustment',
                        'direction' => $data['direction'],
                        'description' => 'Ajuste manual de saldo',
                        'amount' => $amount,
                        'balance_after' => $nextBalance,
                        'notes' => $data['reason'],
                        'metadata' => ['adjustment_id' => $adjustment->id],
                        'created_by' => $request->user()->id,
                    ]);

                    return [
                        'result_id' => $adjustment->id,
                        'response_payload' => ['adjustment_id' => $adjustment->id],
                    ];
                });
            },
            'credit_balance_adjustment',
        );

        return back()->with('success', 'Ajuste de saldo registrado. No se modificaron facturas ni asignaciones existentes.');
    }

    public function reverseBalanceAdjustment(Request $request, CustomerCreditBalanceAdjustment $adjustment): RedirectResponse
    {
        $this->ensureAvailable($request, Permissions::CREDITS_BALANCE_ADJUST_REVERSE);
        $businessId = currentBusinessId();
        abort_unless((int) $adjustment->business_id === (int) $businessId, 403);
        $branchId = BranchInventory::activeBranch($businessId)->id;
        abort_unless((int) $adjustment->branch_id === (int) $branchId, 403);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $userId = $request->user()->id;

        DB::transaction(function () use ($adjustment, $data, $businessId, $branchId, $userId) {
            $original = CustomerCreditBalanceAdjustment::query()
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->findOrFail($adjustment->id);
            $key = ['business_id' => $businessId, 'idempotency_key' => $data['idempotency_key']];
            $reason = 'Reversión: '.$data['reason'];
            $conflict = 'Esta clave ya se usó para otro ajuste o con otros datos.';
            $existing = CustomerCreditBalanceAdjustment::query()->where($key)->first();

            if ($existing) {
                abort_unless($original->reversed_at
                    && (int) $existing->reversal_of_id === (int) $original->id
                    && (int) $existing->branch_id === (int) $branchId
                    && (int) $existing->created_by === (int) $userId
                    && $existing->reason === $reason, 409, $conflict);

                return;
            }

            if ($original->reversed_at) {
                throw ValidationException::withMessages(['adjustment' => 'Este ajuste ya fue revertido.']);
            }

            $account = CustomerCreditAccount::query()
                ->where('business_id', $businessId)
                ->where('customer_id', $original->customer_id)
                ->lockForUpdate()
                ->findOrFail($original->customer_credit_account_id);
            $decrease = $original->direction === 'debit';
            $amount = (string) $original->amount;
            $balance = (string) $account->current_balance;
            $next = $decrease ? bcsub($balance, $amount, 2) : bcadd($balance, $amount, 2);

            if (bccomp($next, '0', 2) < 0) {
                throw ValidationException::withMessages(['adjustment' => 'La reversión dejaría el saldo negativo.']);
            }

            $reverse = CustomerCreditBalanceAdjustment::query()->createOrFirst($key, [
                'branch_id' => $branchId,
                'customer_id' => $original->customer_id,
                'customer_credit_account_id' => $account->id,
                'direction' => $decrease ? 'credit' : 'debit',
                'amount' => $amount,
                'reason' => $reason,
                'reversal_of_id' => $original->id,
                'created_by' => $userId,
            ]);
            abort_unless($reverse->wasRecentlyCreated, 409, $conflict);

            $account->update(['current_balance' => $next]);
            CustomerAccountMovement::query()->create([
                'business_id' => $businessId,
                'branch_id' => $branchId,
                'customer_id' => $original->customer_id,
                'customer_credit_account_id' => $account->id,
                'type' => 'manual_adjustment_reversal',
                'direction' => $reverse->direction,
                'description' => 'Reversión de ajuste manual',
                'amount' => $amount,
                'balance_after' => $next,
                'notes' => $data['reason'],
                'metadata' => ['adjustment_id' => $original->id, 'reversal_id' => $reverse->id],
                'created_by' => $userId,
            ]);
            $original->update(['reversed_at' => now(), 'reversed_by' => $userId]);
        });

        return back()->with('success', 'Ajuste revertido.');
    }

    public function cancelPayment(Request $request, CustomerCreditPayment $payment): RedirectResponse
    {
        $this->ensureAvailable($request, Permissions::CREDITS_PAYMENTS_CANCEL);
        abort_unless((int) $payment->business_id === (int) currentBusinessId(), 403);
        abort_unless((int) $payment->branch_id === (int) BranchInventory::activeBranch(currentBusinessId())->id, 403);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'pending_only' => ['sometimes', 'boolean'],
        ]);
        app(IdempotencyService::class)->run(
            (int) $payment->business_id,
            (int) $payment->branch_id,
            $request->user()->id,
            'credit_payment_cancel',
            $data['idempotency_key'],
            [
                'business_id' => (int) $payment->business_id,
                'branch_id' => (int) $payment->branch_id,
                'user_id' => $request->user()->id,
                'operation_type' => 'credit_payment_cancel',
                'payment_id' => $payment->id,
                ...array_intersect_key($data, array_flip(['reason', 'pending_only'])),
            ],
            fn () => [
                'result_id' => tap($payment, fn ($payment) => AccountsReceivable::cancelPayment(
                    $payment, $request->user(), $data['reason'] ?? null, $data['pending_only'] ?? false,
                ))->id,
                'response_payload' => ['payment_id' => $payment->id],
            ],
            'credit_payment',
        );

        return back()->with('success', 'Abono anulado correctamente.');
    }

    public function updateAccount(Request $request, Customer $customer): RedirectResponse
    {
        $this->ensureAvailable($request, Permissions::CREDITS_LIMITS_MANAGE);
        $this->ensureCustomer($customer);
        $data = $request->validate([
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'is_blocked' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $account = AccountsReceivable::accountFor($customer, BranchInventory::activeBranch(currentBusinessId())->id);
        $account->update($data);

        return back()->with('success', 'Configuración de crédito actualizada.');
    }

    public function printPayment(Request $request, CustomerCreditPayment $payment)
    {
        abort_unless(
            Permissions::userHas($request->user(), Permissions::CREDITS_PRINT)
            || Permissions::userHas($request->user(), Permissions::CREDITS_PAYMENTS_VIEW),
            403,
        );
        abort_unless(Credits::enabled(currentBusinessId()), 403, 'El módulo de créditos no está habilitado.');
        abort_unless((int) $payment->business_id === (int) currentBusinessId(), 403);
        abort_unless((int) $payment->branch_id === (int) BranchInventory::activeBranch(currentBusinessId())->id, 403);
        $payment->load(['customer', 'branch', 'createdBy']);
        $business = Business::query()->findOrFail($payment->business_id);
        $settings = TenantSetting::query()->where('business_id', $business->id)->first();
        $unapplied = $payment->deferred_application && $payment->applied_at === null;
        $movement = $unapplied ? null : CustomerAccountMovement::query()
            ->where('business_id', $business->id)
            ->where('payment_id', $payment->id)
            ->where('type', 'payment')
            ->firstOrFail();
        $format = $settings?->receipt_format === 'document' ? 'document' : 'ticket';

        return view("credits.payment-{$format}", [
            'business' => $business,
            'branch' => $payment->branch,
            'payment' => $payment,
            'paymentMethodLabel' => match ($payment->payment_method) {
                'bank_transfer' => 'Transferencia bancaria',
                'other' => 'Otro',
                default => collect(CheckoutPaymentMethods::forCountry((string) $business->country))
                    ->firstWhere('id', $payment->payment_method)['label'] ?? $payment->payment_method,
            },
            'movement' => $movement,
            'logoUrl' => BusinessLogo::forPrint($business, $payment->branch),
            'previousBalance' => $movement ? round((float) $movement->balance_after + (float) $payment->amount, 2) : null,
            'newBalance' => $movement?->balance_after,
            'unapplied' => $unapplied,
        ]);
    }

    private function ensureAvailable(Request $request, string $permission): void
    {
        abort_unless(Credits::enabled(currentBusinessId()), 403, 'El módulo de créditos no está habilitado.');
        abort_unless(Permissions::userHas($request->user(), $permission), 403);
    }

    private function ensureCustomer(Customer $customer): void
    {
        abort_unless((int) $customer->business_id === (int) currentBusinessId(), 403);
    }

    private function paymentIdempotencyPayload(array $data, int $businessId, int $branchId, int $userId, string $operationType): array
    {
        return [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'operation_type' => $operationType,
            'customer_id' => (int) ($data['customer_id'] ?? 0),
            'amount' => round((float) ($data['amount'] ?? 0), 4),
            'payment_method' => $data['payment_method'] ?? null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    private function canonicalPaymentMethod(string $method): string
    {
        return $method === 'bank_transfer' ? 'transfer' : $method;
    }

    private function moneyAmount(string|int|float $amount): string
    {
        return bcadd((string) $amount, '0', 2);
    }

    private function statementRange(Request $request, ?Business $business): object
    {
        $timezone = tenantTimezone($business);
        $today = now($timezone);
        $dates = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = Carbon::parse($dates['date_from'] ?? $today->copy()->startOfMonth()->toDateString(), $timezone)->startOfDay();
        $to = Carbon::parse($dates['date_to'] ?? $today->toDateString(), $timezone)->startOfDay();

        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        return (object) [
            'dateFrom' => $from->toDateString(),
            'dateTo' => $to->toDateString(),
            'start' => $from->utc(),
            'endExclusive' => $to->addDay()->utc(),
            'timezone' => $timezone,
        ];
    }

    private function statementMovements(int $businessId, int $branchId, int $customerId): Builder
    {
        return CustomerAccountMovement::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('customer_id', $customerId);
    }

    private function statementPeriodMovements(Builder $movements, object $range): Builder
    {
        return $movements
            ->where('created_at', '>=', $range->start)
            ->where('created_at', '<', $range->endExclusive)
            ->oldest('created_at')
            ->oldest('id');
    }
}
