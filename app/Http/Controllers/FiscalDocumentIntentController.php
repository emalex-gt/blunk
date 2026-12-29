<?php

namespace App\Http\Controllers;

use App\Models\FiscalDocumentIntent;
use App\Services\Fiscal\FiscalDocumentIntentService;
use App\Services\BranchAccessService;
use App\Support\OperationDrafts;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\URL;

class FiscalDocumentIntentController extends Controller
{
    public function acceptProvisionalReceipt(Request $request, FiscalDocumentIntent $intent, FiscalDocumentIntentService $intents): RedirectResponse
    {
        abort_unless((int) $intent->business_id === (int) currentBusinessId(), 403);
        abort_unless($intent->branch_id && app(BranchAccessService::class)->canAccessBranch($request->user(), (int) $intent->branch_id, currentBusinessId()), 403);
        abort_unless((int) $intent->created_by === (int) $request->user()->id, 403);

        $intent = $intents->acceptProvisionalCommercialFinalization($intent, $request->user()->id);
        $sale = $intent->finalizedSale()->where('business_id', $intent->business_id)
            ->where('branch_id', $intent->branch_id)->where('created_by', $request->user()->id)
            ->where('status', 'completed')->firstOrFail();

        OperationDrafts::markConverted(
            filled(data_get($intent->operation_payload, 'draft_id')) ? (int) data_get($intent->operation_payload, 'draft_id') : null,
            'pos_sale',
            'sale',
            (int) $intent->finalized_sale_id,
            $request,
        );

        if ($intent->status === FiscalDocumentIntent::FINALIZED) {
            $document = $sale->electronicDocument;
            abort_unless($sale->certification_status === 'certified' && $document?->status === 'certified'
                && (int) $document->business_id === (int) $intent->business_id && (int) $document->sale_id === (int) $sale->id
                && filled($document->uuid) && $document->uuid === $sale->fel_uuid, 409);

            return back()->with('success', 'La factura ya fue certificada.')
                ->with('fel_print_sale_id', $sale->id)
                ->with('fel_print_url', URL::temporarySignedRoute('sales.fel-document', now()->addMinutes(10), ['sale' => $sale->id]));
        }

        return back()->with('success', 'Constancia provisional de operación aceptada.')
            ->with('provisional_receipt_url', route('fiscal-intents.provisional-receipt', $intent));
    }

    public function provisionalReceipt(Request $request, FiscalDocumentIntent $intent): Response
    {
        abort_unless((int) $intent->business_id === (int) currentBusinessId(), 403);
        abort_unless($intent->branch_id && app(BranchAccessService::class)->canAccessBranch($request->user(), (int) $intent->branch_id, currentBusinessId()), 403);
        $sale = $intent->finalizedSale()->first();
        abort_unless(
            $intent->provisional_accepted_at
            && $intent->status !== FiscalDocumentIntent::CANCELLED_NO_DTE
            && $sale
            && $sale->status === 'completed',
            404,
        );

        return response()->view('fiscal-intents.provisional-receipt', [
            'intent' => $intent->load('business.tenantFelSetting', 'branch'),
            'operation' => $intent->operation_payload ?? [],
        ]);
    }
}
