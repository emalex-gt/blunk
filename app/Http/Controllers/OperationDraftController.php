<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\FiscalDocumentIntent;
use App\Models\OperationIdempotencyKey;
use App\Models\Sale;
use App\Services\BranchAccessService;
use App\Models\OperationDraft;
use App\Models\Supplier;
use App\Models\TenantFelSetting;
use App\Support\OperationDrafts;
use App\Support\Permissions;
use App\Support\IdempotencyService;
use App\Support\IdempotencyConflictException;
use App\Support\BranchInventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

class OperationDraftController extends Controller
{
    public function pendingPosFiscalOperations(Request $request): JsonResponse
    {
        $hasPendingOperation = FiscalDocumentIntent::query()
            ->where('business_id', currentBusinessId())
            ->where('created_by', $request->user()->id)
            ->where('operation_type', 'sale')
            ->whereIn('status', [
                FiscalDocumentIntent::PENDING,
                FiscalDocumentIntent::UNKNOWN,
                FiscalDocumentIntent::CERTIFIED,
                FiscalDocumentIntent::RETRYABLE,
            ])
            ->exists();

        return response()->json(['has_pending_fiscal_operation' => $hasPendingOperation]);
    }

    public function posSaleStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:255'],
            'branch_id' => ['required', 'integer'],
        ]);

        $businessId = (int) currentBusinessId();
        $branch = Branch::query()
            ->where('business_id', $businessId)
            ->findOrFail($data['branch_id']);

        if (BranchInventory::branchesEnabled($businessId)) {
            app(BranchAccessService::class)->assertCanAccessBranch($request->user(), $branch, $businessId);
        } else {
            // Match the POS default without creating or changing any branch.
            $default = Branch::query()->where('business_id', $businessId)
                ->orderByRaw("CASE WHEN code = 'MAIN' THEN 0 ELSE 1 END")
                ->orderByDesc('is_active')->orderBy('id')->value('id');
            abort_unless($branch->is_active && (int) $default === (int) $branch->id, 403);
        }

        $record = OperationIdempotencyKey::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branch->id)
            ->where('user_id', $request->user()->id)
            ->where('operation_type', 'pos_sale')
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();

        if (! $record) {
            return response()->json(['status' => 'not_found']);
        }

        // Recheck the scoped claim and absence of an intent under the checkout lock.
        if (IdempotencyService::isSafelyRecoverableFailure($record)) {
            try {
                $status = app(IdempotencyService::class)->withPosCheckoutLock($businessId, $request->user()->id,
                    $data['idempotency_key'], function () use ($record, $businessId, $data): array {
                        $current = $record->fresh();
                        if (! $current || ! IdempotencyService::isSafelyRecoverableFailure($current)
                            || FiscalDocumentIntent::query()->where('business_id', $businessId)
                                ->where('idempotency_key', $data['idempotency_key'])->exists()) {
                            return ['status' => 'unresolved'];
                        }

                        $message = $current->last_error === TenantFelSetting::MISSING_ISSUER_NAME
                            ? $current->last_error : data_get($current->response_payload, 'document_type_error');

                        return ['status' => 'failed', 'safe_to_edit' => true]
                            + (is_string($message) && $message !== '' ? ['message' => $message] : []);
                    });
            } catch (IdempotencyConflictException) {
                $status = ['status' => 'unresolved'];
            }

            return response()->json($status);
        }

        if (! in_array($record->result_type, ['sale', 'fiscal_document_intent'], true)) {
            return response()->json(['status' => 'unresolved']);
        }

        $sale = null;

        if ($record->result_type === 'fiscal_document_intent' && $record->result_id) {
            $intent = FiscalDocumentIntent::query()
                ->where('business_id', $businessId)
                ->where('branch_id', $branch->id)
                ->where('created_by', $request->user()->id)
                ->where('operation_type', 'sale')
                ->where('idempotency_key', $data['idempotency_key'])
                ->find($record->result_id);

            if (! $intent) {
                return response()->json(['status' => 'unresolved']);
            }

            if ($intent->status !== FiscalDocumentIntent::FINALIZED || ! $intent->finalized_sale_id) {
                $provisional = $intent->provisional_accepted_at && $intent->finalized_sale_id
                    && $intent->status !== FiscalDocumentIntent::CANCELLED_NO_DTE
                    && Permissions::userHas($request->user(), Permissions::SALES_PRINT)
                    && $intent->finalizedSale()->where('business_id', $businessId)->where('branch_id', $branch->id)
                        ->where('created_by', $request->user()->id)->where('status', 'completed')->exists();

                return response()->json([
                    'status' => 'fiscal_'.$intent->status,
                    'fiscal_intent_id' => $intent->id,
                    'safe_to_edit' => $intent->hasDefinitiveCheckoutRejection(),
                    'can_accept_provisional' => $intent->canAcceptProvisional()
                        && Permissions::userHas($request->user(), Permissions::POS_SELL),
                    'provisional_accepted' => (bool) $intent->provisional_accepted_at,
                    'provisional_receipt_url' => $provisional ? route('fiscal-intents.provisional-receipt', $intent) : null,
                ]);
            }

            $sale = $intent->finalizedSale()->first();
            if ($sale && $sale->document_type !== $intent->document_type) {
                return response()->json(['status' => 'unresolved']);
            }
        }

        $saleId = $record->result_type === 'fiscal_document_intent'
            ? $sale?->id
            : $record->result_id;

        $sale ??= $saleId ? Sale::query()
            ->where('business_id', $businessId)
            ->where('branch_id', $branch->id)
            ->find($saleId) : null;

        if (! $sale || (int) $sale->business_id !== $businessId || (int) $sale->branch_id !== (int) $branch->id
            || (int) $sale->created_by !== (int) $record->user_id
            || $record->status !== IdempotencyService::STATUS_COMPLETED) {
            return response()->json(['status' => 'unresolved']);
        }
        if ($sale->document_type === 'invoice' && ($sale->status !== 'completed' || $sale->certification_status !== 'certified'
            || $sale->electronicDocument?->status !== 'certified' || ! filled($sale->electronicDocument->uuid)
            || (int) $sale->electronicDocument->business_id !== $businessId
            || (int) $sale->electronicDocument->sale_id !== (int) $sale->id)) {
            return response()->json(['status' => 'unresolved']);
        }

        $canViewSale = Permissions::userHas($request->user(), Permissions::SALES_VIEW);
        $canViewFelDocument = Permissions::userHas($request->user(), Permissions::FEL_DOCUMENTS_VIEW)
            || (
                (int) $sale->created_by === (int) $request->user()->id
                && Permissions::userHas($request->user(), Permissions::POS_SELL)
            );

        return response()->json([
            'status' => 'finalized',
            'sale_id' => $sale->id,
            'document_type' => $sale->document_type,
            'sale_url' => $canViewSale ? route('sales.show', $sale) : null,
            'document_url' => $sale->status === 'completed' && $sale->document_type === 'invoice' && $canViewFelDocument
                ? URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id])
                : null,
            'receipt_url' => $sale->status === 'completed' && $sale->document_type === 'receipt'
                && Permissions::userHas($request->user(), Permissions::SALES_PRINT) ? route('sales.receipt', $sale) : null,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(OperationDrafts::allowedTypes())],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $branchId = OperationDrafts::validateBranchReference($request->user(), $data['branch_id'] ?? null, 'branch_id');

        $drafts = OperationDrafts::activeQueryFor($request, $data['type'], $branchId)
            ->with(['branch:id,name', 'sourceBranch:id,name', 'destinationBranch:id,name', 'customer:id,name,doc_number', 'supplier:id,name', 'user:id,name'])
            ->latest('updated_at')
            ->limit(50)
            ->get()
            ->map(fn (OperationDraft $draft) => $this->serializeDraft($draft));

        return response()->json(['drafts' => $drafts]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(OperationDrafts::allowedTypes())],
            'title' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'source_branch_id' => ['nullable', 'integer'],
            'destination_branch_id' => ['nullable', 'integer'],
            'payload' => ['required', 'array'],
            'payload_version' => ['nullable', 'integer', 'min:1'],
        ]);

        OperationDrafts::assertTypePermission($request->user(), $data['type']);
        if ($data['type'] === OperationDraft::TYPE_TRANSFER) {
            abort_unless(BranchInventory::branchesEnabled(), 403);
            BranchInventory::activeBranch(currentBusinessId());
        }

        $draft = OperationDraft::query()->create([
            'business_id' => currentBusinessId(),
            'branch_id' => OperationDrafts::validateBranchReference($request->user(), $data['branch_id'] ?? null, 'branch_id'),
            'user_id' => $request->user()->id,
            'type' => $data['type'],
            'title' => $data['title'] ?? null,
            'customer_id' => OperationDrafts::validateBusinessReference($data['customer_id'] ?? null, Customer::class, 'customer_id'),
            'supplier_id' => OperationDrafts::validateBusinessReference($data['supplier_id'] ?? null, Supplier::class, 'supplier_id'),
            'source_branch_id' => OperationDrafts::validateBranchReference($request->user(), $data['source_branch_id'] ?? null, 'source_branch_id'),
            'destination_branch_id' => OperationDrafts::validateBranchReference($request->user(), $data['destination_branch_id'] ?? null, 'destination_branch_id'),
            'payload' => $data['payload'],
            'payload_version' => OperationDrafts::normalizePayloadVersion($data['payload_version'] ?? null),
            'status' => OperationDraft::STATUS_ACTIVE,
            'last_used_at' => now(),
        ]);

        $draft->load(['branch:id,name', 'sourceBranch:id,name', 'destinationBranch:id,name', 'customer:id,name,doc_number', 'supplier:id,name', 'user:id,name']);

        return response()->json(['draft' => $this->serializeDraft($draft)], 201);
    }

    public function discard(Request $request, OperationDraft $draft): JsonResponse
    {
        abort_unless((int) $draft->business_id === (int) currentBusinessId(), 403);
        OperationDrafts::assertTypePermission($request->user(), $draft->type);
        abort_unless((int) $draft->user_id === (int) $request->user()->id || OperationDrafts::canManageOthers($request->user()), 403);
        abort_unless(OperationDrafts::scopeToAuthorizedBranches(OperationDraft::query(), $request->user())->whereKey($draft->id)->exists(), 403);

        if ($draft->status === OperationDraft::STATUS_ACTIVE) {
            $draft->update([
                'status' => OperationDraft::STATUS_DISCARDED,
                'discarded_at' => now(),
                'last_used_at' => now(),
            ]);
        }

        return response()->json(['ok' => true]);
    }

    private function serializeDraft(OperationDraft $draft): array
    {
        $payload = $draft->payload ?? [];
        $items = collect($payload['cart'] ?? $payload['items'] ?? []);
        $total = (float) ($payload['total'] ?? $items->sum(function ($item) {
            $quantity = (float) ($item['quantity'] ?? 0);
            $price = (float) ($item['unit_price'] ?? $item['unit_cost'] ?? 0);

            return $quantity * $price;
        }));

        return [
            'id' => $draft->id,
            'type' => $draft->type,
            'title' => $draft->title,
            'payload' => $payload,
            'payload_version' => $draft->payload_version,
            'customer' => $draft->customer ? ['id' => $draft->customer->id, 'name' => $draft->customer->name, 'doc_number' => $draft->customer->doc_number] : null,
            'supplier' => $draft->supplier ? ['id' => $draft->supplier->id, 'name' => $draft->supplier->name] : null,
            'branch' => $draft->branch ? ['id' => $draft->branch->id, 'name' => $draft->branch->name] : null,
            'source_branch' => $draft->sourceBranch ? ['id' => $draft->sourceBranch->id, 'name' => $draft->sourceBranch->name] : null,
            'destination_branch' => $draft->destinationBranch ? ['id' => $draft->destinationBranch->id, 'name' => $draft->destinationBranch->name] : null,
            'user' => $draft->user ? ['id' => $draft->user->id, 'name' => $draft->user->name] : null,
            'item_count' => $items->count(),
            'total' => round($total, 2),
            'updated_at' => $draft->updated_at?->toISOString(),
            'last_used_at' => $draft->last_used_at?->toISOString(),
        ];
    }
}
