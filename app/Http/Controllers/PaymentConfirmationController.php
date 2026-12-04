<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\PaymentConfirmation;
use App\Services\PaymentConfirmationService;
use App\Services\SupplierPayablesService;
use App\Support\BranchInventory;
use App\Support\ContextReturn;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PaymentConfirmationController extends Controller
{
    public function index(Request $request)
    {
        [$query, $filters, $branches] = $this->filtered($request);
        $period = $this->dates($filters);
        $registered = clone $query;
        if (isset($filters['date_from']) || isset($filters['date_to'])) {
            $registered->where(function ($q) use ($period) {
                $q->whereBetween('registered_at', $period)
                    ->orWhere(fn ($dateOnly) => $dateOnly->whereNull('registered_at')->whereBetween('registered_on', $this->days($period)));
            });
        }
        $summary = (clone $registered)->reorder()->selectRaw("
            currency, operation_type,
            count(*) filter (where status = 'pending') as pending,
            sum(amount) filter (where status = 'pending') as pending_amount,
            count(*) filter (where status = 'observed') as observed
        ")->groupBy('currency', 'operation_type')->get();
        $confirmed = (clone $query)->reorder()->join('payment_confirmation_events as e', 'e.payment_confirmation_id', '=', 'payment_confirmations.id')
            ->where('e.to_status', 'confirmed')->where(function ($q) use ($period) {
                $q->whereBetween('e.occurred_at', $period)
                    ->orWhere(fn ($dateOnly) => $dateOnly->whereNull('e.occurred_at')->whereBetween('e.occurred_on', $this->days($period)));
            })
            ->selectRaw('currency, operation_type, count(*) as count')->groupBy('currency', 'operation_type')->get();
        $query = $registered;

        if ($filters['status'] ?? null) {
            $query->where('status', $filters['status']);
        }

        return Inertia::render('PaymentConfirmations/Index', [
            'records' => $query->with($this->details())
                ->latest('registered_at')->latest('id')->paginate(30)->withQueryString()
                ->through(fn ($record) => $this->row($record)),
            'filters' => $filters,
            'branches' => $branches,
            'summary' => $summary,
            'confirmed' => $confirmed,
            'methods' => $this->methods(),
            'timezone' => tenantTimezone(),
        ]);
    }

    public function show(Request $request, int $confirmation)
    {
        $record = $this->scope($request)->with(['history.actor:id,name', ...$this->details()])
            ->findOrFail($confirmation);
        $return = $this->contextReturn($request, $record);

        return Inertia::render('PaymentConfirmations/Show', [
            'record' => $this->row($record),
            'return_url' => $return,
            'origin_context' => $this->detailPath($record, $return),
            'timezone' => tenantTimezone(),
            'history' => $record->history->map(fn ($event) => [
                'version' => $event->version, 'from_status' => $event->from_status, 'to_status' => $event->to_status,
                'actor' => $event->actor?->name, 'occurred_at' => $event->occurred_at, 'occurred_on' => $event->occurred_on,
                'reason' => $event->reason,
            ]),
        ]);
    }

    public function update(Request $request, PaymentConfirmationService $service, int $confirmation)
    {
        $scope = $this->scope($request);
        $record = (clone $scope)->findOrFail($confirmation);
        $return = $this->contextReturn($request, $record);
        $detail = $this->detailPath($record, $return);
        try {
            $data = $request->validate([
                'action' => ['required', Rule::in(['confirm', 'observe', 'reopen', 'reverse', 'reject'])],
                'version' => ['required', 'integer', 'min:0'],
                'reason' => ['required_if:action,observe,reopen,reverse,reject', 'nullable', 'string', 'max:2000'],
            ]);
            $permission = match ($data['action']) {
                'confirm' => 'payment_confirmations.confirm',
                'reverse' => 'payment_confirmations.reverse',
                'reject' => Permissions::CREDITS_PAYMENTS_CANCEL,
                default => 'payment_confirmations.observe',
            };
            abort_unless(Permissions::userHas($request->user(), $permission), 403);
            $result = $service->transition($scope, $confirmation, $data['action'], $data['version'], $request->user()->id, $data['reason'] ?? null);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($detail);
        }

        return $result === 'rejected'
            ? redirect()->to($detail)->withErrors(['confirmation' => 'La operación cambió o la transición no está permitida.'])
            : redirect()->to($return ?? $detail)
                ->with('success', $result === 'updated' ? 'Control actualizado.' : 'El control ya tiene ese estado.');
    }

    public function bulk(Request $request, PaymentConfirmationService $service)
    {
        $index = route('payment-confirmations.index', absolute: false);
        $return = ContextReturn::resolve($request, [$index => 'payment_confirmations.view']) ?? $index;
        try {
            $data = $request->validate([
                'records' => ['required', 'array', 'min:1', 'max:100'],
                'records.*.id' => ['required', 'integer', 'min:1', 'distinct'],
                'records.*.version' => ['required', 'integer', 'min:0'],
            ]);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($return);
        }
        $counts = ['updated' => 0, 'skipped' => 0, 'rejected' => 0];
        $failures = [];
        $scope = $this->scope($request);
        foreach ($data['records'] as $row) {
            try {
                $result = $service->transition($scope, $row['id'], 'confirm', $row['version'], $request->user()->id, null);
            } catch (ValidationException $exception) {
                $result = 'rejected';
                $failures[] = 'Control #'.$row['id'].' · '.$exception->validator->errors()->first();
            }
            $counts[$result]++;
        }

        $response = redirect()->to($return)
            ->with('success', sprintf('%d confirmadas, %d omitidas, %d rechazadas.', ...array_values($counts)));

        return $failures === [] ? $response : $response->withErrors(['confirmation' => implode(' ', $failures)]);
    }

    public function export(Request $request)
    {
        [$query, $filters] = $this->filtered($request);
        if (isset($filters['date_from']) || isset($filters['date_to'])) {
            $period = $this->dates($filters);
            $query->where(fn ($q) => $q->whereBetween('registered_at', $period)
                ->orWhere(fn ($dateOnly) => $dateOnly->whereNull('registered_at')->whereBetween('registered_on', $this->days($period))));
        }
        if ($filters['status'] ?? null) {
            $query->where('status', $filters['status']);
        }

        return response()->streamDownload(function () use ($query) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Tipo', 'Documento', 'Sucursal', 'Método', 'Importe', 'Moneda', 'Estado', 'Referencia', 'Registro', 'Usuario de registro', 'Confirmación', 'Usuario de confirmación'], escape: '');
            foreach ($query->lazyById() as $record) {
                $columns = [$record->operation_type, $record->document_number, $record->branch_id, $record->payment_method,
                    $record->amount, $record->currency, $record->status, $record->reference, $record->registered_at?->toIso8601String() ?? $record->registered_on,
                    $record->registered_by, $record->confirmed_at?->toIso8601String() ?? $record->confirmed_on, $record->confirmed_by];
                fputcsv($output, array_map(fn ($value) => preg_match('/^[\s]*[=+@-]|^[\t\r\n]/', (string) $value) ? "'".$value : $value, $columns), escape: '');
            }
            fclose($output);
        }, 'confirmaciones.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function methods(): array
    {
        $country = (string) Business::query()->whereKey(currentBusinessId())->value('country');
        $methods = [];
        foreach (PaymentConfirmationService::TYPES as $type) {
            $methods[$type] = PaymentConfirmationService::methods($country, $type);
        }

        return $methods;
    }

    private function branches(Request $request)
    {
        return app(PaymentConfirmationService::class)->branchesFor($request->user(), currentBusinessId());
    }

    private function scope(Request $request, $branches = null): Builder
    {
        return app(PaymentConfirmationService::class)->scopedRecords(currentBusinessId(), $branches ?? $this->branches($request));
    }

    private function filtered(Request $request): array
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
        $branches = $this->branches($request);
        $query = $this->scope($request, $branches);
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

    private function dates(array $filters): array
    {
        $zone = tenantTimezone();
        $now = CarbonImmutable::now($zone);

        return [
            CarbonImmutable::parse($filters['date_from'] ?? (isset($filters['date_to']) ? '1900-01-01' : $now->startOfMonth()), $zone)->startOfDay()->utc(),
            CarbonImmutable::parse($filters['date_to'] ?? (isset($filters['date_from']) ? '9999-12-31' : $now), $zone)->endOfDay()->utc(),
        ];
    }

    private function row(PaymentConfirmation $record): array
    {
        [$permission, $route] = match ($record->operation_type) {
            'sale' => ['sales.view', 'sales.show'],
            'purchase' => ['purchases.view', 'purchases.show'],
            'customer_payment' => ['credits.statement.view', 'credits.accounts.statement'],
            'supplier_payment' => ['supplier_payables.view', 'supplier-payables.statement'],
        };
        $original = match ($record->operation_type) {
            'supplier_payment' => $record->supplier_id,
            'customer_payment' => $record->customer_id,
            default => $record->operation_id,
        };
        $payment = match ($record->operation_type) {
            'customer_payment' => $record->customerPayment,
            'supplier_payment' => $record->supplierPayment,
            default => null,
        };
        $samePaymentScope = $payment && (int) $payment->business_id === (int) $record->business_id
            && (int) $payment->branch_id === (int) $record->branch_id;
        $originalAvailable = match ($record->operation_type) {
            'sale' => module_enabled('pos', $record->business_id),
            'purchase' => module_enabled('purchases', $record->business_id),
            'customer_payment' => module_enabled('credits', $record->business_id),
            'supplier_payment' => $this->supplierPayablesReadable($record->business_id),
        };
        $canOpenOriginal = $original && $originalAvailable && Permissions::userHas(auth()->user(), $permission);
        $originalUrl = $canOpenOriginal
            ? route($route, $record->operation_type === 'supplier_payment' ? ['supplier' => $original, 'tab' => 'payments'] : $original)
            : null;

        return $record->attributesToArray() + [
            'financial_status' => $samePaymentScope ? $payment->status : null,
            'applied_at' => $samePaymentScope && $record->operation_type === 'customer_payment' ? $payment->applied_at : null,
            'original_url' => $originalUrl,
            'payment_url' => $samePaymentScope && $originalAvailable && $record->operation_type === 'customer_payment'
                && (int) $record->branch_id === $this->activeBranchId($record->business_id)
                && Permissions::userHas(auth()->user(), Permissions::CREDITS_PAYMENTS_VIEW)
                    ? route('credits.payments.show', $payment->id) : null,
            'customer_name' => $record->customer?->name,
            'supplier_name' => $record->supplier?->name,
            'registered_name' => $record->registrar?->name,
            'confirmed_name' => $record->confirmer?->name,
        ];
    }

    private function details(): array
    {
        $tenantParty = fn ($query) => $query->where('business_id', currentBusinessId())->select(['id', 'name']);

        return [
            'customerPayment:id,business_id,branch_id,status,deferred_application,applied_at',
            'supplierPayment:id,business_id,branch_id,status',
            'customer' => $tenantParty, 'supplier' => $tenantParty,
            'registrar' => $tenantParty, 'confirmer' => $tenantParty,
        ];
    }

    private function contextReturn(Request $request, PaymentConfirmation $record): ?string
    {
        $destinations = [route('payment-confirmations.index', absolute: false) => 'payment_confirmations.view'];
        if ($record->operation_type === 'supplier_payment' && $record->supplier_id && $this->supplierPayablesReadable($record->business_id)) {
            $destinations[route('supplier-payables.statement', $record->supplier_id, false)] = 'supplier_payables.view';
            $destinations[route('supplier-payables.payments.index', absolute: false)] = 'supplier_payables.view';
        }
        if (in_array($record->operation_type, ['sale', 'customer_payment'], true)
            && $record->customer_id && module_enabled('credits', $record->business_id)) {
            $destinations[route('credits.accounts.statement', $record->customer_id, false)] = Permissions::CREDITS_STATEMENT_VIEW;
        }
        if ($record->operation_type === 'customer_payment' && module_enabled('credits', $record->business_id)) {
            $destinations[route('credits.payments.show', $record->operation_id, false)] = Permissions::CREDITS_PAYMENTS_VIEW;
            $destinations[route('credits.payments.index', absolute: false)] = Permissions::CREDITS_PAYMENTS_VIEW;
        }
        if ($record->operation_type === 'sale' || $record->operation_type === 'purchase') {
            $type = $record->operation_type.'s';
            $destinations[route($type.'.show', $record->operation_id, false)] = $type.'.view';
        }

        return ContextReturn::resolve($request, $destinations);
    }

    private function detailPath(PaymentConfirmation $record, ?string $return): string
    {
        return route('payment-confirmations.show', array_filter([
            'confirmation' => $record->id, 'return_to' => $return,
        ]), false);
    }

    private function supplierPayablesReadable(int $businessId): bool
    {
        return once(fn () => SupplierPayablesService::readable($businessId));
    }

    private function activeBranchId(int $businessId): int
    {
        return once(fn () => (int) BranchInventory::activeBranch($businessId)->id);
    }

    private function days(array $period): array
    {
        $zone = tenantTimezone();

        return array_map(fn (CarbonImmutable $date) => $date->setTimezone($zone)->toDateString(), $period);
    }
}
