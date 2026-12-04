<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ManualBillingOpeningService
{
    public function __construct(private ManualBillingInventory $inventory, private BranchAccessService $access)
    {
    }

    public function validatedRow(mixed $product, mixed $quantity, ?string $label = null): array
    {
        $validator = Validator::make([
            'product_id' => is_string($product) ? trim($product) : $product,
            'quantity' => is_string($quantity) ? trim($quantity) : $quantity,
        ], [
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'regex:/\A-?\d{1,14}(?:\.\d{1,4})?\z/'],
        ]);
        if ($label !== null && $validator->fails()) {
            throw ValidationException::withMessages(['product_id' => "{$label}: ".$validator->errors()->first()]);
        }

        $data = $validator->validate();

        return [(int) $data['product_id'], bcadd((string) $data['quantity'], '0', 4)];
    }

    public function register(Branch $branch, User $actor, array $records, mixed $reason, ?string $historicalAt = null, bool $dryRun = false): int
    {
        if (! $actor->is_active || ! Permissions::userHas($actor, Permissions::MANUAL_BILLING_OPEN)
            || ! $this->access->canAccessBranch($actor, $branch)) {
            throw ValidationException::withMessages(['branch' => 'El responsable no está autorizado para registrar aperturas en esta sucursal.']);
        }
        $data = Validator::make(['reason' => is_string($reason) ? trim($reason) : $reason, 'effective_at' => $historicalAt], [
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'effective_at' => ['nullable', 'date_format:Y-m-d\\TH:i:sP', 'before_or_equal:now'],
        ])->validate();
        $knownCutoff = isset($data['effective_at']) ? CarbonImmutable::parse($data['effective_at'])->utc()->toDateTimeString() : null;

        $quantities = [];
        foreach ($records as [$product, $quantity]) {
            if (isset($quantities[$product])) {
                throw ValidationException::withMessages(['product_id' => "Producto {$product} duplicado en el CSV."]);
            }
            $quantities[$product] = $quantity;
        }

        $operation = function () use ($branch, $actor, $knownCutoff, $data, $quantities, $dryRun) {
            if (! $dryRun) {
                Branch::query()->lockForUpdate()->findOrFail($branch->id);
                $enabled = TenantSetting::query()->where('business_id', $branch->business_id)
                    ->sharedLock()->value('manual_billing_control_enabled');
                if (! $enabled) {
                    throw ValidationException::withMessages(['branch' => 'El control manual de facturación está desactivado.']);
                }
            }
            $missing = [];
            foreach (array_chunk($quantities, 500, true) as $batch) {
                $ids = array_keys($batch);
                $eligible = $this->inventory->eligibleProducts($branch)->whereKey($ids)->orderBy('products.id')
                    ->when(! $dryRun, fn ($query) => $query->lockForUpdate())->pluck('products.id')->all();
                if ($invalid = array_diff($ids, $eligible)) {
                    throw ValidationException::withMessages(['product_id' => 'Productos inexistentes, ajenos al control o no autorizados: '.implode(', ', $invalid).'.']);
                }
                $openings = $this->inventory->openings($branch)->whereIn('product_id', $ids)->get()->keyBy('product_id');
                foreach ($batch as $id => $quantity) {
                    $opening = $openings->get($id);
                    if (! $opening) {
                        $missing[] = ['product_id' => $id, 'quantity' => $quantity];
                    } elseif ($knownCutoff === null || bccomp($opening->quantity, $quantity, 4) !== 0 || $opening->effective_at !== $knownCutoff
                        || (int) $opening->created_by !== (int) $actor->id || $opening->reason !== $data['reason']) {
                        throw ValidationException::withMessages(['product_id' => "El producto {$id} ya tiene una apertura registrada."]);
                    }
                }
            }

            if (! $dryRun) {
                $now = now()->utc()->toDateTimeString();
                $attributes = [
                    'business_id' => $branch->business_id, 'branch_id' => $branch->id, 'effective_at' => $knownCutoff ?? $now,
                    'reason' => $data['reason'], 'created_by' => $actor->id, 'created_at' => $now,
                ];
                foreach (array_chunk($missing, 500) as $batch) {
                    $this->inventory->openings($branch)->insert(array_map(fn ($row) => $row + $attributes, $batch));
                }
            }

            return count($missing);
        };

        return $dryRun ? $operation() : DB::transaction($operation, 3);
    }
}
