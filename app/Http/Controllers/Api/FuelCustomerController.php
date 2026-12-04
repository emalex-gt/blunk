<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\Fel\FelException;
use App\Services\Fel\FelIdentityLookupException;
use App\Support\CustomerIdentity;
use App\Support\FuelAccess;
use App\Support\FuelCustomerAccess;
use App\Support\GuatemalaCustomerIdentityPolicy;
use App\Support\Permissions;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FuelCustomerController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        [$user, $business] = FuelAccess::requireContext($request, Permissions::FUEL_VIEW, 'fuel:read');
        abort_unless(FuelCustomerAccess::capabilities($business->id, Permissions::forUser($user))['customer_search'], 403);

        $data = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:80'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:25'],
            'after_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $term = $data['q'];
        $pattern = '%'.addcslashes($term, '\\%_').'%';
        $identity = CustomerIdentity::normalizeTaxId($term);
        $limit = (int) ($data['limit'] ?? 10);

        // Blunk shares customers within a business. FuelAccess separately
        // checks the operator's current authorization for the request branch.
        $customers = Customer::query()
            ->where('business_id', $business->id)
            ->whereNull('merged_into_customer_id')
            ->whereRaw("BTRIM(name) <> ''")
            ->where('id', '>', $data['after_id'] ?? 0)
            ->where(function (Builder $query) use ($pattern, $identity, $term): void {
                $query->where('name', 'ilike', $pattern)->orWhere('commercial_name', 'ilike', $pattern)
                    ->orWhere('contact_name', 'ilike', $pattern)->orWhere('doc_number', 'ilike', $pattern);
                if ($identity !== null) {
                    $query->orWhere('normalized_tax_id', $identity);
                }
                if (preg_match('/^[+\d][\d +()-]{6,24}$/D', $term)) {
                    $query->orWhere('phone', $term);
                }
            })
            ->orderBy('id')->limit($limit + 1)
            ->get(['id', 'name', 'country', 'doc_type', 'doc_number', 'name_locked', 'tax_lookup_verified_at']);
        $page = $customers->take($limit);
        $hasMore = $customers->count() > $limit;

        return response()->json([
            'data' => $page->map(function (Customer $customer): array {
                $document = CustomerIdentity::normalizeTaxId($customer->doc_number);

                return $this->customer($customer) + [
                    'document_hint' => $document === null || $document === CustomerIdentity::CF
                        ? $document
                        : '••••'.(mb_strlen($document) > 4 ? mb_substr($document, -4) : ''),
                ];
            })->values(),
            'pagination' => ['has_more' => $hasMore, 'next_after_id' => $hasMore ? $page->last()->id : null],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function taxLookup(Request $request, GuatemalaCustomerIdentityPolicy $policy): JsonResponse
    {
        [$user, $business, $branch] = FuelAccess::requireContext($request, Permissions::FUEL_VIEW, 'fuel:read');
        abort_unless(FuelCustomerAccess::capabilities($business->id, Permissions::forUser($user))['customer_tax_lookup'], 403);

        $data = $request->validate([
            'doc_type' => ['required', 'string', 'max:24'],
            'doc_number' => ['nullable', 'string', 'max:40'],
            'dispense_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $type = CustomerIdentity::normalizeGuatemalaDocType($data['doc_type']);

        if ($type === CustomerIdentity::CF) {
            if (! isset($data['dispense_id'])) {
                throw ValidationException::withMessages(['dispense_id' => 'Selecciona el consumo para usar Consumidor Final.']);
            }
            $dispense = DB::table('fuel_dispenses')->where('id', $data['dispense_id'])
                ->where('business_id', $business->id)->where('branch_id', $branch->id)
                ->selectRaw('total >= CAST(? AS numeric) AS exceeds_cf_limit', [CustomerIdentity::GUATEMALA_CF_INVOICE_LIMIT])
                ->first();
            abort_unless($dispense, 404);

            if ($dispense->exceeds_cf_limit) {
                return $this->lookupError(422, 'final_consumer_not_allowed', 'Selecciona una identidad fiscal válida para este consumo.');
            }

            $customer = Customer::getOrCreateGenericFinalConsumer($business);
        } else {
            // Complete external lookup and verification before opening the write transaction.
            try {
                $identity = $policy->resolve($business, $type, $data['doc_number'] ?? null, preserveProviderFailure: true);
            } catch (FelException | ConnectionException $exception) {
                return $this->providerError($exception);
            }

            $customer = DB::transaction(function () use ($business, $policy, $identity): Customer {
                $customer = Customer::findOrCreateByFiscalIdentity($business, [
                    'name' => $identity['name'], 'doc_type' => $identity['doc_type'],
                    'doc_number' => $identity['doc_number'], 'country' => 'GT',
                ]);

                if (! $policy->isExactVerifiedIdentity($business, $customer, $identity['doc_type'], $identity['doc_number'])) {
                    $customer->forceFill($identity + ['country' => 'GT', 'is_final_consumer' => false, 'name_locked' => true])->save();
                }

                return $customer;
            }, 2);
        }

        return response()->json([
            'data' => $this->customer($customer) + [
                'doc_number' => CustomerIdentity::normalizeDocument($customer->doc_type, $customer->doc_number),
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    private function customer(Customer $customer): array
    {
        $type = CustomerIdentity::normalizeGuatemalaDocType($customer->doc_type);
        $verified = in_array($type, [CustomerIdentity::CUI, CustomerIdentity::NIT], true)
            && $customer->country === 'GT' && $customer->name_locked && $customer->tax_lookup_verified_at !== null;

        return [
            'id' => $customer->id, 'name' => $customer->name, 'doc_type' => $type,
            'tax_verified' => $verified,
        ];
    }

    private function providerError(FelException | ConnectionException $exception): JsonResponse
    {
        if ($exception instanceof FelIdentityLookupException) {
            if ($exception->reason() === FelIdentityLookupException::NOT_FOUND) {
                return $this->lookupError(404, 'identity_not_found', 'No se encontró esa identidad fiscal.');
            }
            if ($exception->reason() === FelIdentityLookupException::INACTIVE) {
                return $this->lookupError(422, 'identity_inactive', 'La identidad fiscal no está activa.');
            }
        }

        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (($cause instanceof ConnectException && ($cause->getHandlerContext()['errno'] ?? null) === 28)
                || ($cause instanceof ConnectionException && str_contains($cause->getMessage(), 'cURL error 28:'))) {
                return $this->lookupError(504, 'lookup_timeout', 'La consulta de identidad fiscal tardó demasiado.');
            }
        }

        return $this->lookupError(503, 'lookup_unavailable', 'La consulta de identidad fiscal no está disponible.');
    }

    private function lookupError(int $status, string $reason, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message, 'reason_code' => $reason, 'errors' => ['doc_number' => [$message]],
        ], $status, ['Cache-Control' => 'no-store']);
    }
}
