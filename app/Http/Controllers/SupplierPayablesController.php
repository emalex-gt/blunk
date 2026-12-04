<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayableAccount;
use App\Models\SupplierPayableCharge;
use App\Models\SupplierPayableMovement;
use App\Models\SupplierPayment;
use App\Services\BranchAccessService;
use App\Services\PaymentConfirmationService;
use App\Services\SupplierPayablesService;
use App\Support\BranchInventory;
use App\Support\BusinessLogo;
use App\Support\CashRegister;
use App\Support\CheckoutPaymentMethods;
use App\Support\ContextReturn;
use App\Support\CsvSpreadsheet;
use App\Support\IdempotencyService;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupplierPayablesController extends Controller
{
    private const REPORT_LIMIT = 10000;

    public function __construct(private readonly SupplierPayablesService $payables) {}

    public function index(Request $request): Response
    {
        $business = $this->business(readOnly: true);
        $branches = $this->historicalScope($request, $business, $this->visibleBranches($request, $business));
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'balance' => ['nullable', Rule::in(['all', 'pending', 'zero', 'credit'])],
        ]);
        $balance = $filters['balance'] ?? 'all';
        $search = $filters['search'] ?? '';
        $accounts = Supplier::query()
            ->where('suppliers.business_id', $business->id)
            ->leftJoin('supplier_payable_accounts as account', function ($join) {
                $join->on('account.supplier_id', '=', 'suppliers.id')->on('account.business_id', '=', 'suppliers.business_id');
            })
            ->leftJoinSub($this->chargeTotals($business, $branches)->groupBy('supplier_id')->addSelect('supplier_id'), 'totals', 'totals.supplier_id', '=', 'suppliers.id')
            ->when($search !== '', fn ($query) => $this->filterSuppliers($query, $business, $branches, $search))
            ->when($balance === 'pending', fn ($query) => $query->where('account.current_balance', '>', 0))
            ->when($balance === 'zero', fn ($query) => $query->whereRaw('COALESCE(account.current_balance, 0) = 0'))
            ->when($balance === 'credit', fn ($query) => $query->where('account.current_balance', '<', 0))
            ->orderBy('suppliers.name')->orderBy('suppliers.id')
            ->paginate(25, ['suppliers.id', 'suppliers.name', 'account.current_balance', 'totals.purchase_debt', 'totals.overdue', 'totals.due_soon'])
            ->withQueryString();

        $balances = SupplierPayableAccount::query()->where('business_id', $business->id)
            ->selectRaw('COALESCE(SUM(CASE WHEN current_balance > 0 THEN current_balance ELSE 0 END), 0) AS due_balance')
            ->selectRaw('COALESCE(SUM(CASE WHEN current_balance < 0 THEN -current_balance ELSE 0 END), 0) AS credit_balance')
            ->first();

        return Inertia::render('SupplierPayables/Index', [
            'accounts' => $accounts,
            'summary' => array_merge($balances->getAttributes(), $this->chargeTotals($business, $branches)->first()->getAttributes()),
            'filters' => compact('search', 'balance'),
        ]);
    }

    public function statement(Request $request, Supplier $supplier): Response
    {
        $business = $this->business(readOnly: true);
        $this->ensureSupplier($business, $supplier);
        $access = $this->visibleBranches($request, $business);
        $scope = $this->historicalScope($request, $business, $access);
        $filters = $this->historyFilters($request, [
            'tab' => ['nullable', Rule::in(['charges', 'payments', 'movements', 'adjustments'])],
            'charge_status' => ['nullable', Rule::in(['pending', 'paid', 'cancelled', 'all'])],
        ]);
        $tab = $filters['tab'] ?? 'charges';
        $chargeStatus = $filters['charge_status'] ?? 'pending';
        unset($filters['tab']);
        $branches = $this->filterBranches($scope, $filters);
        $activeBranch = BranchInventory::activeBranch($business->id);
        $payments = $this->paymentQuery($business, $branches, $filters)->where('supplier_id', $supplier->id)
            ->paginate(15, pageName: 'payment_page')->withQueryString();
        $charges = $this->chargeQuery($business, $branches)->where('supplier_id', $supplier->id)
            ->when($chargeStatus !== 'all', fn ($query) => $query->whereIn(
                'status',
                $chargeStatus === 'pending' ? ['pending', 'partial'] : [$chargeStatus],
            ));
        $availablePayments = $this->inBranches(SupplierPayment::query()->where('business_id', $business->id), $scope)
            ->where('supplier_id', $supplier->id)->where('status', 'completed')
            ->selectRaw('COALESCE(SUM(advance_remaining), 0) AS advance_remaining')
            ->selectRaw('COALESCE(SUM(unallocated_amount), 0) AS unallocated')->first()->getAttributes();

        return Inertia::render('SupplierPayables/Statement', [
            'supplier' => $supplier->only(['id', 'name']),
            'activeBranch' => $activeBranch->only(['id', 'name']),
            'branches' => $access,
            'tab' => $tab,
            'filters' => $filters + ['charge_status' => $chargeStatus],
            'returnUrl' => ContextReturn::confirmation(
                $request, $business->id, $access->pluck('id')->all(), 'supplier_payment', ['supplier_id' => $supplier->id],
            ) ?? ContextReturn::resolve($request, [
                route('supplier-payables.index', absolute: false) => 'supplier_payables.view',
                route('supplier-payables.payments.index', absolute: false) => 'supplier_payables.view',
                route('supplier-payables.reports.aging', absolute: false) => 'supplier_payables.reports',
            ]),
            'hasOpenCash' => CashRegister::currentOpenSession($business->id, branchId: $activeBranch->id) !== null,
            'summary' => [
                'current_balance' => $this->balance($supplier),
                ...$this->chargeTotals($business, $scope)->where('supplier_id', $supplier->id)->first()->getAttributes(),
                ...$availablePayments,
            ],
            'charges' => $this->filterDates($charges, $business, $filters)
                ->with(['purchase:id,business_number,supplier_invoice_number', 'branch:id,name'])
                ->latest('occurred_at')->latest('id')->paginate(15, pageName: 'charge_page')->withQueryString(),
            'payments' => $payments,
            'movements' => $this->statementMovements($business, $supplier, $branches, $filters)
                ->when($tab === 'adjustments', fn ($query) => $query->whereIn('type', [
                    SupplierPayableMovement::ADJUSTMENT, SupplierPayableMovement::ADJUSTMENT_REVERSAL,
                ]))
                ->withExists('reversal as is_reversed')
                ->paginate(20, pageName: $tab === 'adjustments' ? 'adjustment_page' : 'movement_page')->withQueryString(),
            'paymentMethods' => CheckoutPaymentMethods::forOperation($business->country, 'supplier_payment'),
            'confirmationLinks' => $this->confirmationLinks($request, $business, $payments->getCollection()),
            'timezone' => tenantTimezone($business),
        ]);
    }

    public function purchase(Request $request, SupplierPayableCharge $charge): Response
    {
        $business = $this->business(readOnly: true);
        $branches = $this->historicalScope($request, $business, $this->visibleBranches($request, $business));
        $this->ensureOperation($business, $branches, $charge->business_id, $charge->branch_id);
        $charge->load(['purchase.items', 'branch:id,name', 'supplier:id,name', 'allocations' => fn ($query) => $query
            ->whereHas('payment', fn ($payment) => $this->inBranches($payment->where('business_id', $business->id), $branches))
            ->with('payment:id,payment_number,occurred_at,status')]);

        return Inertia::render('SupplierPayables/Purchase', [
            'charge' => $charge,
            'timezone' => tenantTimezone($business),
            'returnUrl' => ContextReturn::resolve($request, [
                route('supplier-payables.statement', $charge->supplier_id, absolute: false) => 'supplier_payables.view',
                route('supplier-payables.payments.index', absolute: false) => 'supplier_payables.view',
            ]),
        ]);
    }

    public function storePayment(Request $request, Supplier $supplier): RedirectResponse
    {
        $business = $this->business();
        $this->ensureSupplier($business, $supplier);
        $branch = BranchInventory::activeBranch($business->id);
        $method = $request->input('payment_method');
        if ($method === 'bank_transfer') {
            $request->merge(['payment_method' => 'transfer']);
        }
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(['payment', 'advance'])],
            'amount' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,5})?$/', 'gt:0'],
            'payment_method' => ['required', Rule::in(array_column(CheckoutPaymentMethods::forOperation($business->country, 'supplier_payment'), 'id'))],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ]);
        $advance = ($data['kind'] ?? 'payment') === 'advance';
        abort_unless(Permissions::userHas($request->user(), $advance ? 'supplier_payables.advance' : 'supplier_payables.pay'), 403);
        $this->payables->recordPayment($supplier, $branch->id, (string) $data['amount'], $data['payment_method'],
            $data['reference'] ?? null, $data['notes'] ?? null, $request->user(), $data['idempotency_key'], $advance);

        return back()->with('success', $advance ? 'Anticipo registrado.' : 'Abono registrado.');
    }

    public function cancelPayment(Request $request, SupplierPayment $payment): RedirectResponse
    {
        $business = $this->business();
        $branch = BranchInventory::activeBranch($business->id);
        $this->ensureOperation($business, collect([$branch]), $payment->business_id, $payment->branch_id);
        $data = $this->reason($request);
        $actor = $request->user();
        app(IdempotencyService::class)->run($business->id, $branch->id, $actor->id, 'supplier_payment_cancel',
            $data['idempotency_key'], ['payment_id' => $payment->id, 'reason' => $data['reason']],
            fn () => $this->payables->cancelPayment($payment, $actor, $data['reason'])->id,
            'supplier_payment',
            beforeClaim: function () use ($business) {
                Business::query()->sharedLock()->findOrFail($business->id);
                abort_unless($this->payables->enabled($business->id), 403);
            },
        );

        return back()->with('success', 'Abono anulado.');
    }

    public function storeAdjustment(Request $request, Supplier $supplier): RedirectResponse
    {
        $business = $this->business();
        $this->ensureSupplier($business, $supplier);
        $branch = BranchInventory::activeBranch($business->id);
        $data = $this->reason($request, [
            'direction' => ['required', Rule::in(['debit', 'credit'])],
            'amount' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,5})?$/', 'gt:0'],
        ]);
        $delta = ($data['direction'] === 'credit' ? '-' : '').$data['amount'];
        $this->payables->adjust($supplier, $branch->id, $delta, $data['reason'], $request->user(), $data['idempotency_key']);

        return back()->with('success', 'Ajuste registrado.');
    }

    public function reverseAdjustment(Request $request, SupplierPayableMovement $adjustment): RedirectResponse
    {
        $business = $this->business();
        $this->ensureOperation($business, collect([BranchInventory::activeBranch($business->id)]), $adjustment->business_id, $adjustment->branch_id);
        $data = $this->reason($request);
        $this->payables->reverseAdjustment($adjustment, $request->user(), $data['reason'], $data['idempotency_key']);

        return back()->with('success', 'Ajuste revertido.');
    }

    public function payments(Request $request): Response
    {
        $business = $this->business(readOnly: true);
        $access = $this->visibleBranches($request, $business);
        $scope = $this->historicalScope($request, $business, $access);
        $filters = $this->historyFilters($request, [
            'status' => ['nullable', Rule::in(['completed', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $payments = $this->paymentQuery($business, $this->filterBranches($scope, $filters), $filters)
            ->paginate(25)->withQueryString();

        return Inertia::render('SupplierPayables/Payments', [
            'payments' => $payments,
            'branches' => $access,
            'activeBranch' => BranchInventory::activeBranch($business->id)->only(['id', 'name']),
            'filters' => $filters,
            'timezone' => tenantTimezone($business),
            'paymentMethods' => CheckoutPaymentMethods::forOperation($business->country, 'supplier_payment'),
            'confirmationLinks' => $this->confirmationLinks($request, $business, $payments->getCollection()),
        ]);
    }

    public function aging(Request $request): Response
    {
        $business = $this->business(readOnly: true);
        $access = $this->visibleBranches($request, $business);
        $scope = $this->historicalScope($request, $business, $access);
        $filters = $this->agingFilters($request);
        $branches = $this->filterBranches($scope, $filters);

        return Inertia::render('SupplierPayables/Aging', [
            'rows' => $this->agingQuery($business, $branches, $filters)->paginate(25)->withQueryString(),
            'branches' => $access,
            'filters' => $filters,
            'asOf' => now(tenantTimezone($business))->toDateString(),
        ]);
    }

    public function printPayment(Request $request, SupplierPayment $payment): View
    {
        $business = $this->business(readOnly: true);
        $branches = $this->historicalScope($request, $business, $this->visibleBranches($request, $business));
        $this->ensureOperation($business, $branches, $payment->business_id, $payment->branch_id);
        $payment->load(['supplier:id,name', 'branch:id,name', 'createdBy:id,name',
            'allocations' => fn ($query) => $query->whereHas('charge', fn ($charge) => $this->inBranches($charge->where('business_id', $business->id), $branches))
                ->with('charge.purchase:id,business_number'),
        ]);

        $method = PaymentConfirmationService::canonicalMethod($payment->method);

        return view('supplier-payables.payment', [
            'business' => $business,
            'payment' => $payment,
            'logoUrl' => BusinessLogo::forPrint($business, $payment->branch),
            'method' => collect(CheckoutPaymentMethods::forOperation($business->country, 'supplier_payment'))
                ->firstWhere('id', $method)['label'] ?? $payment->method,
            'money' => $this->printAmount(...),
        ]);
    }

    public function printStatement(Request $request, Supplier $supplier): View
    {
        $business = $this->business(readOnly: true);
        $this->ensureSupplier($business, $supplier);
        $filters = $this->historyFilters($request);
        $branches = $this->filterBranches($this->historicalScope($request, $business, $this->visibleBranches($request, $business)), $filters);
        $query = $this->statementMovements($business, $supplier, $branches, $filters);
        $this->ensureReportSize($query);

        return view('supplier-payables.statement', [
            'business' => $business,
            'supplier' => $supplier,
            'logoUrl' => BusinessLogo::forPrint($business, BranchInventory::activeBranch($business->id)),
            'balance' => $this->balance($supplier),
            'movements' => $query->limit(self::REPORT_LIMIT)->get(),
            'filters' => $filters,
            'money' => $this->printAmount(...),
        ]);
    }

    public function statementCsv(Request $request, Supplier $supplier): StreamedResponse
    {
        $business = $this->business(readOnly: true);
        $this->ensureSupplier($business, $supplier);
        $filters = $this->historyFilters($request);
        $branches = $this->filterBranches($this->historicalScope($request, $business, $this->visibleBranches($request, $business)), $filters);
        $query = $this->statementMovements($business, $supplier, $branches, $filters);

        return $this->csv($query, "cartera-proveedor-{$supplier->id}.csv",
            ['Fecha', 'Tipo', 'Documento', 'Sucursal', 'Importe', 'Saldo global tras el movimiento', 'Motivo'],
            fn ($movement) => [
                $this->localTimestamp($movement->occurred_at, $business), $movement->type,
                CsvSpreadsheet::safeCell($movement->purchase ? format_purchase_number($movement->purchase) : ($movement->payment ? 'AP-'.$movement->payment->payment_number : '')),
                CsvSpreadsheet::safeCell($movement->branch?->name),
                $movement->amount, $movement->balance_after, CsvSpreadsheet::safeCell($movement->reason),
            ],
        );
    }

    public function paymentsCsv(Request $request): StreamedResponse
    {
        $business = $this->business(readOnly: true);
        $filters = $this->historyFilters($request, [
            'status' => ['nullable', Rule::in(['completed', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
        $branches = $this->filterBranches($this->historicalScope($request, $business, $this->visibleBranches($request, $business)), $filters);

        return $this->csv($this->paymentQuery($business, $branches, $filters), 'abonos-proveedores.csv',
            ['Abono', 'Fecha', 'Proveedor', 'Sucursal', 'Método', 'Estado', 'Importe', 'Sin aplicar', 'Anticipo disponible', 'Referencia', 'Notas'],
            fn ($payment) => [
                'AP-'.$payment->payment_number, $this->localTimestamp($payment->occurred_at, $business),
                CsvSpreadsheet::safeCell($payment->supplier?->name), CsvSpreadsheet::safeCell($payment->branch?->name),
                CsvSpreadsheet::safeCell($payment->method), $payment->status, $payment->amount, $payment->unallocated_amount,
                $payment->advance_remaining, CsvSpreadsheet::safeCell($payment->reference), CsvSpreadsheet::safeCell($payment->notes),
            ],
        );
    }

    public function agingCsv(Request $request): StreamedResponse
    {
        $business = $this->business(readOnly: true);
        $filters = $this->agingFilters($request);
        $branches = $this->filterBranches($this->historicalScope($request, $business, $this->visibleBranches($request, $business)), $filters);

        return $this->csv($this->agingQuery($business, $branches, $filters), 'antiguedad-proveedores.csv',
            ['Proveedor', 'Compras pendientes', 'Sin vencimiento', 'No vencido', '1 a 30 días', '31 a 60 días', 'Más de 60 días'],
            fn ($row) => [CsvSpreadsheet::safeCell($row->supplier_name), $row->purchase_debt, $row->without_due_date, $row->not_due, $row->days_1_30, $row->days_31_60, $row->days_over_60],
        );
    }

    private function business(bool $readOnly = false): Business
    {
        $business = Business::query()->findOrFail(currentBusinessId());
        $available = $readOnly ? $this->payables->readable($business->id) : $this->payables->enabled($business->id);
        abort_unless($available, 403, 'Cuentas por pagar no está habilitado.');

        return $business;
    }

    private function visibleBranches(Request $request, Business $business): Collection
    {
        if (! BranchInventory::branchesEnabled($business->id)) {
            return Branch::query()->whereKey(BranchInventory::defaultBranch($business->id)->id)->get(['id', 'name']);
        }

        return app(BranchAccessService::class)->authorizedBranches($request->user(), $business)
            ->map(fn ($branch) => $branch->only(['id', 'name']));
    }

    private function historicalScope(Request $request, Business $business, Collection $branches): Collection
    {
        if (! BranchInventory::branchesEnabled($business->id)
            || app(BranchAccessService::class)->canAccessAllBranches($request->user(), $business)) {
            $branches = collect($branches->all())->push(['id' => null]);
        }

        return $branches;
    }

    private function inBranches(Builder $query, Collection $branches): Builder
    {
        $column = $query->qualifyColumn('branch_id');
        $ids = $branches->pluck('id');

        return $query->where(fn ($scope) => $scope->whereIn($column, $ids->filter()->all())
            ->when($ids->containsStrict(null), fn ($scope) => $scope->orWhereNull($column)));
    }

    private function filterBranches(Collection $branches, array $filters): Collection
    {
        if (! isset($filters['branch_id'])) {
            return $branches;
        }

        $branch = $branches->whereStrict('id', (int) $filters['branch_id']);
        abort_if($branch->isEmpty(), 403);

        return $branch->values();
    }

    private function ensureSupplier(Business $business, Supplier $supplier): void
    {
        abort_unless((int) $supplier->business_id === (int) $business->id, 403);
    }

    private function ensureOperation(Business $business, Collection $branches, int $businessId, ?int $branchId): void
    {
        abort_unless($business->id === $businessId && $branches->contains(fn ($branch) => data_get($branch, 'id') === $branchId), 403);
    }

    private function reason(Request $request, array $rules = []): array
    {
        return $request->validate($rules + [
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
        ]);
    }

    private function historyFilters(Request $request, array $rules = []): array
    {
        return $request->validate($rules + [
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
    }

    private function agingFilters(Request $request): array
    {
        return $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function filterDates(Builder $query, Business $business, array $filters): Builder
    {
        $timezone = tenantTimezone($business);

        return $query
            ->when(isset($filters['date_from']), fn ($query) => $query->where('occurred_at', '>=', Carbon::parse($filters['date_from'], $timezone)->utc()))
            ->when(isset($filters['date_to']), fn ($query) => $query->where('occurred_at', '<', Carbon::parse($filters['date_to'], $timezone)->addDay()->utc()));
    }

    private function chargeQuery(Business $business, Collection $branches): Builder
    {
        return $this->inBranches(SupplierPayableCharge::query()->where('supplier_payable_charges.business_id', $business->id), $branches);
    }

    private function filterSuppliers(Builder $query, Business $business, Collection $branches, string $search, string $table = 'suppliers'): Builder
    {
        $pattern = '%'.$search.'%';
        $documents = $this->inBranches(Purchase::query()->where('purchases.business_id', $business->id), $branches)
            ->whereColumn('purchases.supplier_id', $table.'.id')->where('purchases.supplier_invoice_number', 'ilike', $pattern);

        return $query->where(fn ($supplier) => $supplier->where($table.'.name', 'ilike', $pattern)->orWhereExists($documents->selectRaw('1')));
    }

    private function chargeTotals(Business $business, Collection $branches): Builder
    {
        $today = now(tenantTimezone($business));

        return $this->chargeQuery($business, $branches)
            ->whereIn('status', ['pending', 'partial'])->where('outstanding', '>', 0)
            ->selectRaw('COALESCE(SUM(outstanding), 0) AS purchase_debt')
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN outstanding ELSE 0 END), 0) AS overdue', [$today->toDateString()])
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date BETWEEN ? AND ? THEN outstanding ELSE 0 END), 0) AS due_soon', [$today->toDateString(), $today->addDays(7)->toDateString()]);
    }

    private function agingQuery(Business $business, Collection $branches, array $filters): Builder
    {
        $today = now(tenantTimezone($business));
        $day30 = $today->copy()->subDays(30)->toDateString();
        $day60 = $today->copy()->subDays(60)->toDateString();
        $search = $filters['search'] ?? '';

        return $this->chargeQuery($business, $branches)->whereIn('status', ['pending', 'partial'])->where('outstanding', '>', 0)
            ->join('suppliers as supplier', function ($join) {
                $join->on('supplier.id', '=', 'supplier_payable_charges.supplier_id')
                    ->on('supplier.business_id', '=', 'supplier_payable_charges.business_id');
            })
            ->when($search !== '', fn ($query) => $this->filterSuppliers($query, $business, $branches, $search, 'supplier'))
            ->groupBy('supplier.id', 'supplier.name')->orderBy('supplier.name')->orderBy('supplier.id')
            ->selectRaw('supplier.id AS supplier_id, supplier.name AS supplier_name, SUM(outstanding) AS purchase_debt')
            ->selectRaw('SUM(CASE WHEN due_date IS NULL THEN outstanding ELSE 0 END) AS without_due_date')
            ->selectRaw('SUM(CASE WHEN due_date >= ? THEN outstanding ELSE 0 END) AS not_due', [$today->toDateString()])
            ->selectRaw('SUM(CASE WHEN due_date >= ? AND due_date < ? THEN outstanding ELSE 0 END) AS days_1_30', [$day30, $today->toDateString()])
            ->selectRaw('SUM(CASE WHEN due_date >= ? AND due_date < ? THEN outstanding ELSE 0 END) AS days_31_60', [$day60, $day30])
            ->selectRaw('SUM(CASE WHEN due_date < ? THEN outstanding ELSE 0 END) AS days_over_60', [$day60]);
    }

    private function paymentQuery(Business $business, Collection $branches, array $filters): Builder
    {
        $query = $this->inBranches(SupplierPayment::query()->where('business_id', $business->id), $branches)
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['search']), fn ($query) => $query->where(fn ($matches) => $matches
                ->where('reference', 'ilike', '%'.$filters['search'].'%')
                ->orWhereHas('supplier', fn ($supplier) => $this->filterSuppliers($supplier, $business, $branches, $filters['search']))))
            ->with(['supplier:id,name', 'branch:id,name', 'createdBy:id,name', 'allocations' => fn ($query) => $query
                ->whereHas('charge', fn ($charge) => $this->inBranches($charge->where('business_id', $business->id), $branches))
                ->with('charge.purchase:id,business_number'),
            ]);

        return $this->filterDates($query, $business, $filters)->latest('occurred_at')->latest('id');
    }

    private function statementMovements(Business $business, Supplier $supplier, Collection $branches, array $filters): Builder
    {
        $query = $this->inBranches(SupplierPayableMovement::query()->where('business_id', $business->id), $branches)
            ->where('supplier_id', $supplier->id)
            ->with(['branch:id,name', 'createdBy:id,name', 'purchase:id,business_number', 'payment:id,payment_number']);

        if (BranchInventory::branchesEnabled($business->id)
            && ! app(BranchAccessService::class)->canAccessAllBranches(request()->user(), $business)) {
            $query->select('supplier_payable_movements.*')->selectRaw('NULL AS balance_after');
        }

        return $this->filterDates($query, $business, $filters)->latest('occurred_at')->latest('id');
    }

    private function balance(Supplier $supplier): string
    {
        return (string) (SupplierPayableAccount::query()->where('business_id', $supplier->business_id)
            ->where('supplier_id', $supplier->id)->value('current_balance') ?? '0.00');
    }

    private function printAmount(string $value): string
    {
        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integer).'.'.str_pad(rtrim($fraction, '0'), 2, '0');
    }

    private function confirmationLinks(Request $request, Business $business, Collection $payments): array
    {
        if (! Permissions::userHas($request->user(), 'payment_confirmations.view')) {
            return [];
        }
        $service = app(PaymentConfirmationService::class);
        $links = [];
        foreach ($payments->whereNotNull('branch_id')->groupBy('branch_id') as $branchId => $group) {
            $links += $service->documentLinks('supplier_payment', $business->id, $branchId, $group->pluck('id')->all());
        }

        return $links;
    }

    private function localTimestamp(mixed $date, Business $business): ?string
    {
        return $date?->copy()->setTimezone(tenantTimezone($business))->toIso8601String();
    }

    private function ensureReportSize(Builder $query): void
    {
        if ((clone $query)->offset(self::REPORT_LIMIT)->limit(1)->exists()) {
            throw ValidationException::withMessages(['date_from' => 'El reporte admite hasta 10,000 registros. Ajusta los filtros.']);
        }
    }

    private function csv(Builder $query, string $filename, array $heading, callable $row): StreamedResponse
    {
        $this->ensureReportSize($query);

        return response()->streamDownload(function () use ($query, $heading, $row) {
            $output = fopen('php://output', 'wb');
            try {
                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, $heading, escape: '');
                foreach ($query->lazy(500)->take(self::REPORT_LIMIT) as $model) {
                    fputcsv($output, $row($model), escape: '');
                }
            } finally {
                fclose($output);
            }
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
