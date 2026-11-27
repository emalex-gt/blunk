<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\PaymentConfirmation;
use App\Models\TenantSetting;
use App\Services\BranchAccessService;
use App\Services\PaymentConfirmationService;
use App\Support\BranchInventory;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
            'records' => $query->latest('registered_at')->latest('id')->paginate(30)->withQueryString()
                ->through(fn ($record) => $this->row($record)),
            'filters' => $filters,
            'branches' => $branches,
            'summary' => $summary,
            'confirmed' => $confirmed,
            'methods' => $this->methods(),
        ]);
    }

    public function show(Request $request, int $confirmation)
    {
        $record = $this->scope($request)->with('history.actor:id,name')->findOrFail($confirmation);

        return Inertia::render('PaymentConfirmations/Show', [
            'record' => $this->row($record),
            'history' => $record->history->map(fn ($event) => [
                'version' => $event->version, 'from_status' => $event->from_status, 'to_status' => $event->to_status,
                'actor' => $event->actor?->name, 'occurred_at' => $event->occurred_at, 'occurred_on' => $event->occurred_on,
                'reason' => $event->reason,
            ]),
        ]);
    }

    public function update(Request $request, PaymentConfirmationService $service, int $confirmation)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['confirm', 'observe', 'reopen', 'reverse'])],
            'version' => ['required', 'integer', 'min:0'],
            'reason' => ['required_if:action,observe,reopen,reverse', 'nullable', 'string', 'max:2000'],
        ]);
        $permission = match ($data['action']) {
            'confirm' => 'confirm',
            'reverse' => 'reverse',
            default => 'observe',
        };
        abort_unless(Permissions::userHas($request->user(), "payment_confirmations.$permission"), 403);
        $scope = $this->scope($request);
        abort_unless((clone $scope)->whereKey($confirmation)->exists(), 404);
        $result = $service->transition($scope, $confirmation, $data['action'], $data['version'], $request->user()->id, $data['reason'] ?? null);

        return $result === 'rejected'
            ? back()->withErrors(['confirmation' => 'La operación cambió o la transición no está permitida.'])
            : back()->with('success', $result === 'updated' ? 'Control actualizado.' : 'El control ya tiene ese estado.');
    }

    public function bulk(Request $request, PaymentConfirmationService $service)
    {
        $data = $request->validate([
            'records' => ['required', 'array', 'min:1', 'max:100'],
            'records.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'records.*.version' => ['required', 'integer', 'min:0'],
        ]);
        $counts = ['updated' => 0, 'skipped' => 0, 'rejected' => 0];
        $scope = $this->scope($request);
        foreach ($data['records'] as $row) {
            $result = $service->transition($scope, $row['id'], 'confirm', $row['version'], $request->user()->id, null);
            $counts[$result]++;
        }

        return back()->with('success', sprintf('%d confirmadas, %d omitidas, %d rechazadas.', ...array_values($counts)));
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

    public function settings()
    {
        $setting = TenantSetting::query()->where('business_id', currentBusinessId())->first();

        return Inertia::render('PaymentConfirmations/Settings', [
            'enabled' => (bool) $setting?->payment_confirmations_enabled,
            'selected' => $setting?->payment_confirmation_methods ?? (object) [],
            'methods' => $this->methods(),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $rules = ['enabled' => ['required', 'boolean'], 'methods' => ['present', 'array:'.implode(',', PaymentConfirmationService::TYPES)]];
        foreach ($this->methods() as $type => $options) {
            $rules["methods.$type"] = ['sometimes', 'array'];
            $rules["methods.$type.*"] = ['required', 'string'];
        }
        $data = $request->validate($rules);
        $methods = [];
        foreach ($this->methods() as $type => $options) {
            $selected = array_unique(array_map(PaymentConfirmationService::canonicalMethod(...), $data['methods'][$type] ?? []));
            if (array_diff($selected, array_column($options, 'id'))) {
                throw \Illuminate\Validation\ValidationException::withMessages(["methods.$type" => 'Método de pago inválido para esta operación.']);
            }
            $methods[$type] = array_values($selected);
        }

        TenantSetting::query()->updateOrCreate(['business_id' => currentBusinessId()], [
            'payment_confirmations_enabled' => $data['enabled'], 'payment_confirmation_methods' => $methods,
        ]);

        return back()->with('success', 'Configuración guardada para operaciones nuevas.');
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
        $business = currentBusinessId();

        return BranchInventory::branchesEnabled($business)
            ? app(BranchAccessService::class)->authorizedBranches($request->user(), $business)
            : collect([BranchInventory::defaultBranch($business)]);
    }

    private function scope(Request $request, $branches = null): Builder
    {
        return PaymentConfirmation::query()->where('business_id', currentBusinessId())
            ->whereIn('branch_id', ($branches ?? $this->branches($request))->pluck('id'));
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
        ]);
        $branches = $this->branches($request);
        $query = $this->scope($request, $branches);
        foreach (['branch_id', 'operation_type', 'payment_method', 'customer_id', 'supplier_id', 'registered_by', 'confirmed_by', 'document_number', 'reference'] as $key) {
            if (isset($filters[$key])) {
                $value = $filters[$key];
                $query->where($key, $key === 'payment_method' ? PaymentConfirmationService::canonicalMethod($value) : $value);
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
        };
        $original = $record->operation_type === 'customer_payment' ? $record->customer_id : $record->operation_id;

        return $record->attributesToArray() + [
            'original_url' => $original && Permissions::userHas(auth()->user(), $permission) ? route($route, $original) : null,
        ];
    }

    private function days(array $period): array
    {
        $zone = tenantTimezone();

        return array_map(fn (CarbonImmutable $date) => $date->setTimezone($zone)->toDateString(), $period);
    }
}
