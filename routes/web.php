<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\PriceListController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\ProductLocationController;
use App\Http\Controllers\CashRegisterController;
use App\Http\Controllers\AccountReceivableController;
use App\Http\Controllers\SupplierPayablesController;
use App\Http\Controllers\CreditReceiptController;
use App\Http\Controllers\FiscalDocumentIntentController;
use App\Http\Controllers\FuelPumpController;
use App\Http\Controllers\FuelTerminalController;
use App\Http\Controllers\InventoryTransferController;
use App\Http\Controllers\OperationDraftController;
use App\Http\Controllers\ManualBillingControlController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RouteController;
use App\Http\Controllers\RoutePreSaleCollectionController;
use App\Http\Controllers\RoutePostConversionCollectionController;
use App\Http\Controllers\RoutePreparationBatchController;
use App\Http\Controllers\RouteDeliveryBatchController;
use App\Http\Controllers\RouteExternalDeliveryReconciliationController;
use App\Http\Controllers\RouteDeliveryRunController;
use App\Http\Controllers\RouteDeliveryStopController;
use App\Http\Controllers\RouteOperationReturnController;
use App\Http\Controllers\RouteCommercialCorrectionController;
use App\Http\Controllers\RouteDeliveryCollectionReversalController;
use App\Http\Controllers\RouteCashSettlementController;
use App\Http\Controllers\RouteCashSettlementVarianceController;
use App\Http\Controllers\RoutePendingCollectionController;
use App\Http\Controllers\RoutePreSaleFelController;
use App\Http\Controllers\RoutePreSaleInvoiceController;
use App\Http\Controllers\RouteGlobalOperationsController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\TenantUserController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\DeployController as SuperAdminDeployController;
use App\Http\Controllers\SuperAdmin\FelIncidentController as SuperAdminFelIncidentController;
use App\Http\Controllers\SuperAdmin\MaintenanceAnnouncementController as SuperAdminMaintenanceAnnouncementController;
use App\Http\Controllers\SuperAdmin\OperationsDiagnosticsController as SuperAdminOperationsDiagnosticsController;
use App\Http\Controllers\SuperAdmin\OperationalMonitorController as SuperAdminOperationalMonitorController;
use App\Http\Controllers\SuperAdmin\ProductImportController as SuperAdminProductImportController;
use App\Http\Controllers\SuperAdmin\ProductCostRecalculationController as SuperAdminProductCostRecalculationController;
use App\Http\Controllers\SuperAdmin\SecurityController as SuperAdminSecurityController;
use App\Http\Controllers\SuperAdmin\TenantController as SuperAdminTenantController;
use App\Http\Controllers\SuperAdmin\TenantBranchController as SuperAdminTenantBranchController;
use App\Http\Controllers\SuperAdmin\TenantBranchRouteSettingsController as SuperAdminTenantBranchRouteSettingsController;
use App\Http\Controllers\SuperAdmin\TenantSubscriptionController as SuperAdminTenantSubscriptionController;
use App\Http\Controllers\SuperAdmin\TenantUserController as SuperAdminTenantUserController;
use App\Services\Fel\Providers\Digifact\DigifactClient;
use App\Services\Fel\Providers\Digifact\DigifactInvoiceService;
use App\Support\AuthRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Models\Business;
use App\Models\Sale;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if ($user = auth()->user()) {
        return redirect(AuthRedirect::pathFor($user));
    }

    return redirect()->route('login');
});

Route::get('/dashboard', [ReportController::class, 'dashboard'])
    ->middleware(['auth', 'verified', 'tenant.active'])
    ->name('dashboard');

Route::get('/session/keep-alive', function (Request $request) {
    $request->session()->put('_last_keep_alive_at', now()->timestamp);

    return response()->json([
        'ok' => true,
        'csrf_token' => csrf_token(),
        'expires_in' => (int) config('session.lifetime') * 60,
    ]);
})->middleware('auth')->name('session.keep-alive');

Route::middleware(['auth', 'super.admin'])
    ->prefix('super-admin')
    ->name('super-admin.')
    ->group(function () {
        Route::get('/', SuperAdminDashboardController::class)->name('dashboard');
        Route::prefix('development/tasks')->name('development.tasks.')->controller(\App\Http\Controllers\SuperAdmin\DevelopmentTaskController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{task}', 'show')->name('show');
            Route::put('/{task}', 'update')->name('update');
            Route::patch('/{task}/archive', 'archive')->name('archive');
            Route::post('/{task}/comments', 'comment')->name('comments');
        });
        Route::get('/system/deploy', [SuperAdminDeployController::class, 'index'])->name('system.deploy.index');
        Route::post('/system/deploy/check', [SuperAdminDeployController::class, 'check'])->name('system.deploy.check');
        Route::post('/system/deploy/run', [SuperAdminDeployController::class, 'run'])->name('system.deploy.run');
        Route::get('/system/deploy/{deployRun}', [SuperAdminDeployController::class, 'show'])->name('system.deploy.show');
        Route::get('/system/deploy/{deployRun}/log', [SuperAdminDeployController::class, 'log'])->name('system.deploy.log');
        Route::get('/system/maintenance-announcements', [SuperAdminMaintenanceAnnouncementController::class, 'index'])->name('system.maintenance-announcements.index');
        Route::post('/system/maintenance-announcements', [SuperAdminMaintenanceAnnouncementController::class, 'store'])->name('system.maintenance-announcements.store');
        Route::put('/system/maintenance-announcements/{maintenanceAnnouncement}', [SuperAdminMaintenanceAnnouncementController::class, 'update'])->name('system.maintenance-announcements.update');
        Route::delete('/system/maintenance-announcements/{maintenanceAnnouncement}', [SuperAdminMaintenanceAnnouncementController::class, 'destroy'])->name('system.maintenance-announcements.destroy');
        Route::get('/system/operations', [SuperAdminOperationsDiagnosticsController::class, 'index'])->name('system.operations.index');
        Route::get('/system/monitor', [SuperAdminOperationalMonitorController::class, 'index'])->name('system.monitor.index');
        Route::post('/system/monitor/{incident}/acknowledge', [SuperAdminOperationalMonitorController::class, 'acknowledge'])->name('system.monitor.acknowledge');
        Route::get('/fel-incidents', [SuperAdminFelIncidentController::class, 'index'])->name('fel-incidents.index');
        Route::post('/fel-incidents/cancellations/{cancellation}/evidence', [SuperAdminFelIncidentController::class, 'recordCancellationEvidence'])->name('fel-incidents.cancellations.evidence');
        Route::get('/fel-incidents/cancellations/{cancellation}/evidence/{event}/document', [SuperAdminFelIncidentController::class, 'downloadCancellationEvidence'])->whereNumber('event')->name('fel-incidents.cancellations.evidence.document');
        Route::post('/fel-incidents/cancellations/{cancellation}/approve', [SuperAdminFelIncidentController::class, 'approveCancellationEvidence'])->name('fel-incidents.cancellations.approve');
        Route::post('/fel-incidents/cancellations/{cancellation}/retry', [SuperAdminFelIncidentController::class, 'retryCancellation'])->name('fel-incidents.cancellations.retry');
        Route::post('/fel-incidents/cancellations/{cancellation}/restore-incident', [SuperAdminFelIncidentController::class, 'restoreCancellationIncident'])->name('fel-incidents.cancellations.restore-incident');
        Route::post('/fel-incidents/cancellations/{cancellation}/finalize', [SuperAdminFelIncidentController::class, 'finalizeCancellation'])->name('fel-incidents.cancellations.finalize');
        Route::post('/fel-incidents/intents/{intent}/reconcile', [SuperAdminFelIncidentController::class, 'reconcileIntent'])->name('fel-incidents.intents.reconcile');
        Route::get('/fel-incidents/intents/{intent}/recovered-invoice', [SaleController::class, 'recoveredProvisionalInvoice'])->name('fel-incidents.intents.recovered-invoice');
        Route::post('/fel-incidents/intents/{intent}/cancel-provisional-cash', [SuperAdminFelIncidentController::class, 'cancelProvisionalCashSale'])->name('fel-incidents.intents.cancel-provisional-cash');
        Route::post('/fel-incidents/intents/{intent}/retry', [SuperAdminFelIncidentController::class, 'retryIntent'])->name('fel-incidents.intents.retry');
        Route::post('/fel-incidents/intents/{intent}/retry-certification', [SuperAdminFelIncidentController::class, 'retryProvisionalCertification'])->name('fel-incidents.intents.retry-certification');
        Route::post('/fel-incidents/intents/{intent}/finalize', [SuperAdminFelIncidentController::class, 'finalizeIntent'])->name('fel-incidents.intents.finalize');
        Route::post('/fel-incidents/reconciliations/{reconciliation}/check', [SuperAdminFelIncidentController::class, 'reconcileLegacy'])->name('fel-incidents.reconciliations.check');
        Route::post('/fel-incidents/{incident}/review', [SuperAdminFelIncidentController::class, 'review'])->name('fel-incidents.review');
        Route::post('/fel-incidents/{incident}/resolve', [SuperAdminFelIncidentController::class, 'resolve'])->name('fel-incidents.resolve');
        Route::get('/security/roles', [SuperAdminSecurityController::class, 'roles'])->name('security.roles');
        Route::post('/security/roles', [SuperAdminSecurityController::class, 'storeRole'])->name('security.roles.store');
        Route::put('/security/roles/{role}', [SuperAdminSecurityController::class, 'updateRole'])->name('security.roles.update');
        Route::delete('/security/roles/{role}', [SuperAdminSecurityController::class, 'destroyRole'])->name('security.roles.destroy');
        Route::get('/security/permissions', [SuperAdminSecurityController::class, 'permissions'])->name('security.permissions');
        Route::post('/security/permissions', [SuperAdminSecurityController::class, 'storePermission'])->name('security.permissions.store');
        Route::put('/security/permissions/{permission}', [SuperAdminSecurityController::class, 'updatePermission'])->name('security.permissions.update');
        Route::delete('/security/permissions/{permission}', [SuperAdminSecurityController::class, 'destroyPermission'])->name('security.permissions.destroy');
        Route::get('/security/assignments', [SuperAdminSecurityController::class, 'assignments'])->name('security.assignments');
        Route::put('/security/assignments/{user}', [SuperAdminSecurityController::class, 'updateAssignment'])->name('security.assignments.update');
        Route::get('/tenants', [SuperAdminTenantController::class, 'index'])->name('tenants.index');
        Route::get('/tenants/create', [SuperAdminTenantController::class, 'create'])->name('tenants.create');
        Route::post('/tenants', [SuperAdminTenantController::class, 'store'])->name('tenants.store');
        Route::get('/tenants/{business}/edit', [SuperAdminTenantController::class, 'edit'])->name('tenants.edit');
        Route::put('/tenants/{business}', [SuperAdminTenantController::class, 'update'])->name('tenants.update');
        Route::post('/tenants/{business}/fel/test-connection', [SuperAdminTenantController::class, 'testFelConnection'])->name('tenants.fel.test-connection');
        Route::get('/tenants/{business}/users', [SuperAdminTenantUserController::class, 'index'])->name('tenants.users');
        Route::post('/tenants/{business}/users', [SuperAdminTenantUserController::class, 'store'])->name('tenants.users.store');
        Route::put('/tenants/{business}/users/{user}', [SuperAdminTenantUserController::class, 'update'])->name('tenants.users.update');
        Route::delete('/tenants/{business}/users/{user}', [SuperAdminTenantUserController::class, 'destroy'])->name('tenants.users.destroy');
        Route::get('/tenants/{business}/branches', [SuperAdminTenantBranchController::class, 'index'])->name('tenants.branches');
        Route::post('/tenants/{business}/branches', [SuperAdminTenantBranchController::class, 'store'])->name('tenants.branches.store');
        Route::put('/tenants/{business}/branches/{branch}', [SuperAdminTenantBranchController::class, 'update'])->name('tenants.branches.update');
        Route::delete('/tenants/{business}/branches/{branch}', [SuperAdminTenantBranchController::class, 'destroy'])->name('tenants.branches.destroy');
        Route::get('/tenants/{business}/branches/{branch}/route-settings', [SuperAdminTenantBranchRouteSettingsController::class, 'index'])->name('tenants.branches.route-settings.index');
        Route::put('/tenants/{business}/branches/{branch}/route-settings', [SuperAdminTenantBranchRouteSettingsController::class, 'update'])->name('tenants.branches.route-settings.update');
        Route::get('/tenants/{business}/subscription', [SuperAdminTenantSubscriptionController::class, 'edit'])->name('tenants.subscription');
        Route::put('/tenants/{business}/subscription', [SuperAdminTenantSubscriptionController::class, 'update'])->name('tenants.subscription.update');
        Route::post('/tenants/{business}/subscription/{status}', [SuperAdminTenantSubscriptionController::class, 'setStatus'])->name('tenants.subscription.status');
        Route::get('/businesses/{business}/product-imports/create', [SuperAdminProductImportController::class, 'create'])->name('product-imports.create');
        Route::post('/businesses/{business}/product-imports/preview', [SuperAdminProductImportController::class, 'preview'])->name('product-imports.preview');
        Route::post('/businesses/{business}/product-imports/confirm', [SuperAdminProductImportController::class, 'confirm'])->name('product-imports.confirm');
        Route::get('/product-import-template', [SuperAdminProductImportController::class, 'template'])->name('product-imports.template');
        Route::get('/product-imports/reports/{token}', [SuperAdminProductImportController::class, 'report'])->name('product-imports.report');
        Route::get('/tools/product-cost-recalculation', [SuperAdminProductCostRecalculationController::class, 'index'])->name('tools.product-cost-recalculation.index');
        Route::post('/tools/product-cost-recalculation/apply', [SuperAdminProductCostRecalculationController::class, 'apply'])->name('tools.product-cost-recalculation.apply');
    });

Route::middleware('auth')->group(function () {
    Route::post('/tenant/switch', function (Request $request): RedirectResponse {
        abort_unless($request->user()?->id === 1 && $request->user()->is_super_admin, 403);

        $data = $request->validate([
            'business_id' => ['required', 'exists:businesses,id'],
        ]);

        $business = Business::query()
            ->where('is_active', true)
            ->findOrFail($data['business_id']);

        session(['active_business_id' => $business->id]);

        return back()->with('success', 'Negocio cambiado correctamente');
    })->name('tenant.switch');

    Route::middleware('tenant.active')->group(function () {
        Route::prefix('payment-confirmations')->name('payment-confirmations.')
            ->controller(\App\Http\Controllers\PaymentConfirmationController::class)->group(function () {
                Route::get('/', 'index')->middleware('permission:payment_confirmations.view')->name('index');
                Route::get('/export', 'export')->middleware('permission:payment_confirmations.view')->name('export');
                Route::post('/bulk', 'bulk')->middleware(['permission:payment_confirmations.view', 'permission:payment_confirmations.confirm'])->name('bulk');
                Route::get('/{confirmation}', 'show')->whereNumber('confirmation')->middleware('permission:payment_confirmations.view')->name('show');
                Route::patch('/{confirmation}', 'update')->whereNumber('confirmation')->middleware('permission:payment_confirmations.view')->name('update');
            });
        Route::middleware('permission:fuel.manage_terminals')->prefix('fuel/terminals')->name('fuel.terminals.')->group(function () {
            Route::get('/', [FuelTerminalController::class, 'index'])->name('index');
            Route::post('/', [FuelTerminalController::class, 'store'])->name('store');
            Route::put('/{terminal}', [FuelTerminalController::class, 'update'])->whereNumber('terminal')->name('update');
            Route::post('/{terminal}/pairing-code', [FuelTerminalController::class, 'pairingCode'])->whereNumber('terminal')->name('pairing-code');
            Route::post('/{terminal}/revoke', [FuelTerminalController::class, 'revoke'])->whereNumber('terminal')->name('revoke');
        });
        Route::get('/fuel/pumps', [FuelPumpController::class, 'index'])->middleware('permission:fuel.manage_pumps')->name('fuel.pumps.index');
        Route::post('/fuel/pumps', [FuelPumpController::class, 'store'])->middleware('permission:fuel.manage_pumps')->name('fuel.pumps.store');
        Route::put('/fuel/pumps/{pump}', [FuelPumpController::class, 'update'])->middleware('permission:fuel.manage_pumps')->name('fuel.pumps.update');
        Route::post('/fuel/pumps/{pump}/nozzles', [FuelPumpController::class, 'storeNozzle'])->middleware('permission:fuel.manage_pumps')->name('fuel.pumps.nozzles.store');
        Route::put('/fuel/pumps/{pump}/nozzles/{nozzle}', [FuelPumpController::class, 'updateNozzle'])->middleware('permission:fuel.manage_pumps')->name('fuel.pumps.nozzles.update');
        Route::get('/operation-drafts', [OperationDraftController::class, 'index'])->name('operation-drafts.index');
        Route::get('/operation-drafts/pending-pos-fiscal-operations', [OperationDraftController::class, 'pendingPosFiscalOperations'])
            ->middleware(['module:pos', 'permission:pos.view'])
            ->name('operation-drafts.pending-pos-fiscal-operations');
        Route::get('/operation-drafts/pos-sale-status', [OperationDraftController::class, 'posSaleStatus'])
            ->middleware(['module:pos', 'permission:pos.sell'])
            ->name('operation-drafts.pos-sale-status');
        Route::post('/operation-drafts', [OperationDraftController::class, 'store'])->name('operation-drafts.store');
        Route::post('/operation-drafts/{draft}/discard', [OperationDraftController::class, 'discard'])->name('operation-drafts.discard');

        Route::get('/pos', [SaleController::class, 'create'])->middleware(['module:pos', 'permission:pos.view'])->name('sales.create');
        Route::get('/pos/products/search', [SaleController::class, 'productSearch'])
            ->middleware(['module:pos', 'permission:pos.view'])
            ->name('sales.products.search');
        Route::post('/pos/fel/prewarm-token', [SaleController::class, 'prewarmFelToken'])
            ->middleware(['module:pos', 'module:fel_gt', 'permission:pos.view'])
            ->name('sales.fel.prewarm-token');
        Route::post('/pos/trace/timing', [SaleController::class, 'recordTraceTiming'])
            ->middleware(['module:pos', 'permission:pos.sell', 'throttle:120,1'])
            ->name('sales.trace.timing');
        Route::post('/sales/checkout/prepare', [SaleController::class, 'preparePosCheckout'])
            ->middleware(['module:pos', 'permission:pos.sell', 'throttle:120,1'])->name('sales.checkout.prepare');
        Route::post('/sales', [SaleController::class, 'store'])->middleware(['module:pos', 'permission:pos.sell'])->name('sales.store');
        Route::get('/manual-billing-controls', [ManualBillingControlController::class, 'index'])->middleware(['module:pos', 'permission:manual_billing.view'])->name('manual-billing.index');
        Route::get('/manual-billing-controls/export', [ManualBillingControlController::class, 'export'])->middleware(['module:pos', 'permission:manual_billing.view'])->name('manual-billing.export');
        Route::get('/manual-billing-controls/inventory', [ManualBillingControlController::class, 'inventory'])->middleware(['module:pos', 'permission:manual_billing.view'])->name('manual-billing.inventory');
        Route::get('/manual-billing-controls/inventory/export', [ManualBillingControlController::class, 'exportInventory'])->middleware(['module:pos', 'permission:manual_billing.view'])->name('manual-billing.inventory.export');
        Route::get('/manual-billing-controls/inventory/products', [ManualBillingControlController::class, 'inventoryProducts'])->middleware(['module:pos', 'permission:manual_billing.adjust'])->name('manual-billing.inventory.products');
        Route::post('/manual-billing-controls/bulk', [ManualBillingControlController::class, 'bulkResolve'])->middleware(['module:pos'])->name('manual-billing.bulk');
        Route::post('/manual-billing-controls/adjustments', [ManualBillingControlController::class, 'adjust'])->middleware(['module:pos','permission:manual_billing.adjust'])->name('manual-billing.adjust');
        Route::post('/manual-billing-controls/inventory/openings', [ManualBillingControlController::class, 'openInventory'])
            ->middleware(['module:pos', 'permission:manual_billing.view', 'permission:manual_billing.open'])->name('manual-billing.inventory.open');
        Route::post('/manual-billing-controls/adjustments/{adjustment}/reverse', [ManualBillingControlController::class, 'reverseAdjustment'])->middleware(['module:pos','permission:manual_billing.adjust'])->name('manual-billing.adjustments.reverse');
        Route::post('/manual-billing-controls/{control}', [ManualBillingControlController::class, 'resolve'])->middleware(['module:pos'])->name('manual-billing.resolve');
        Route::get('/quotations', [QuotationController::class, 'index'])->middleware(['module:pos', 'permission:quotations.view'])->name('quotations.index');
        Route::post('/quotations', [QuotationController::class, 'store'])->middleware(['module:pos', 'permission:quotations.create'])->name('quotations.store');
        Route::get('/quotations/{quotation}/edit', [QuotationController::class, 'edit'])->middleware(['module:pos', 'permission:quotations.create', 'permission:pos.view'])->name('quotations.edit');
        Route::patch('/quotations/{quotation}', [QuotationController::class, 'update'])->middleware(['module:pos', 'permission:quotations.create'])->name('quotations.update');
        Route::post('/quotations/{quotation}/duplicate', [QuotationController::class, 'duplicate'])->middleware(['module:pos', 'permission:quotations.create'])->name('quotations.duplicate');
        Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->middleware(['module:pos', 'permission:quotations.view'])->name('quotations.show');
        Route::post('/quotations/{quotation}/convert', [QuotationController::class, 'convert'])->middleware(['module:pos', 'permission:quotations.convert', 'permission:pos.view'])->name('quotations.convert');
        Route::get('/quotations/{quotation}/print/{format}', [QuotationController::class, 'print'])->middleware(['module:pos', 'permission:quotations.print'])->name('quotations.print');
        Route::post('/quotations/{quotation}/cancel', [QuotationController::class, 'cancel'])->middleware(['module:pos', 'permission:quotations.cancel'])->name('quotations.cancel');
        Route::get('/sales/cancelled', fn () => redirect()->route('reports.sales', ['status' => 'cancelled']))
            ->middleware(['module:reports', 'permission:reports.sales.view'])
            ->name('sales.cancelled');
        Route::get('/sales/{sale}', [SaleController::class, 'show'])->middleware(['module:pos', 'permission:sales.view'])->name('sales.show');
        Route::post('/sales/{sale}/cancel', [SaleController::class, 'cancel'])->middleware(['module:pos', 'permission:sales.cancel'])->name('sales.cancel');
        Route::post('/sales/{sale}/fel-contingency', [SaleController::class, 'cancelFelContingency'])
            ->middleware(['module:pos', 'permission:sales.cancel', 'permission:sales.cancel_fel_contingency'])->name('sales.fel-contingency');
        Route::get('/sales/{sale}/receipt', [SaleController::class, 'receipt'])->middleware(['module:pos', 'permission:sales.print'])->name('sales.receipt');
        Route::post('/sales/{sale}/fel/retry', [SaleController::class, 'retryFelCertification'])->middleware(['module:fel_gt', 'permission:fel.certify'])->name('sales.fel.retry');
        Route::get('/sales/{sale}/fel-document', [SaleController::class, 'felDocument'])->middleware(['module:fel_gt', 'permission:fel.documents.view,signed'])->name('sales.fel-document');
        Route::get('/sales/{sale}/fel-download/{format}', [SaleController::class, 'felDownload'])
            ->middleware(['module:fel_gt', 'permission:fel.documents.view'])
            ->whereIn('format', ['xml', 'pdf'])
            ->name('sales.fel-download');
        Route::get('/sales/{sale}/fel-print', [SaleController::class, 'felPrint'])->middleware(['module:fel_gt', 'permission:fel.documents.view,signed'])->name('sales.fel-print');
        Route::get('/sales/{sale}/invoice-document', [SaleController::class, 'invoiceDocument'])->middleware(['module:fel_gt', 'permission:fel.documents.view,signed'])->name('sales.invoice-document');
        Route::get('/fiscal-intents/{intent}/provisional-receipt', [FiscalDocumentIntentController::class, 'provisionalReceipt'])
            ->middleware(['module:pos', 'permission:sales.print'])
            ->name('fiscal-intents.provisional-receipt');
        Route::post('/fiscal-intents/{intent}/provisional-receipt/accept', [FiscalDocumentIntentController::class, 'acceptProvisionalReceipt'])
            ->middleware(['module:pos', 'permission:pos.sell'])
            ->name('fiscal-intents.provisional-receipt.accept');
        Route::get('/customers', [CustomerController::class, 'index'])->middleware(['module:customers', 'permission:customers.view'])->name('customers.index');
        Route::get('/customers/search', [CustomerController::class, 'search'])->middleware(['module:customers', 'permission:customers.view'])->name('customers.search');
        Route::get('/customers/lookup/nit', [CustomerController::class, 'lookupNit'])->middleware(['module:customers', 'permission:customers.view'])->name('customers.lookup.nit');
        Route::get('/customers/gt/nit-lookup', [CustomerController::class, 'lookupGuatemalaNit'])->middleware(['module:fel_gt', 'permission:customers.view'])->name('customers.gt.nit-lookup');
        Route::get('/customers/gt/identity-lookup', [CustomerController::class, 'lookupGuatemalaIdentity'])->middleware(['module:fel_gt', 'permission:customers.view'])->name('customers.gt.identity-lookup');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->middleware(['module:customers', 'permission:customers.view'])->name('customers.edit');
        Route::match(['put', 'patch'], '/customers/{customer}', [CustomerController::class, 'update'])->middleware(['module:customers', 'permission:any:customers.update|customers.manage'])->name('customers.update');
        Route::post('/customers/{customer}/refresh-tax-data', [CustomerController::class, 'refreshTaxData'])->middleware(['module:customers', 'permission:any:customers.update|customers.manage'])->name('customers.refresh-tax-data');
        Route::post('/customers/{customer}/assign-nit', [CustomerController::class, 'assignNit'])->middleware(['module:customers', 'permission:any:customers.update|customers.manage'])->name('customers.assign-nit');
        Route::get('/customers/{customer}/products/{product}/last-price', [SaleController::class, 'lastCustomerProductPrice'])
            ->middleware(['module:pos', 'permission:sales.view'])
            ->name('customers.products.last-price');

        Route::prefix('supplier-payables')->name('supplier-payables.')->group(function () {
            Route::get('/', [SupplierPayablesController::class, 'index'])->middleware('permission:supplier_payables.view')->name('index');
            Route::get('/suppliers/{supplier}', [SupplierPayablesController::class, 'statement'])->middleware('permission:supplier_payables.view')->name('statement');
            Route::get('/suppliers/{supplier}/print', [SupplierPayablesController::class, 'printStatement'])->middleware('permission:supplier_payables.view')->name('statement.print');
            Route::get('/suppliers/{supplier}/csv', [SupplierPayablesController::class, 'statementCsv'])->middleware('permission:supplier_payables.view,supplier_payables.export')->name('statement.csv');
            Route::get('/charges/{charge}', [SupplierPayablesController::class, 'purchase'])->middleware('permission:supplier_payables.view')->name('charges.show');
            Route::get('/payments', [SupplierPayablesController::class, 'payments'])->middleware('permission:supplier_payables.view')->name('payments.index');
            Route::get('/payments/csv', [SupplierPayablesController::class, 'paymentsCsv'])->middleware('permission:supplier_payables.view,supplier_payables.export')->name('payments.csv');
            Route::get('/payments/{payment}/print', [SupplierPayablesController::class, 'printPayment'])->middleware('permission:supplier_payables.view')->name('payments.print');
            Route::post('/suppliers/{supplier}/payments', [SupplierPayablesController::class, 'storePayment'])->middleware('permission:any:supplier_payables.pay|supplier_payables.advance')->name('payments.store');
            Route::post('/payments/{payment}/cancel', [SupplierPayablesController::class, 'cancelPayment'])->middleware('permission:supplier_payables.cancel')->name('payments.cancel');
            Route::post('/suppliers/{supplier}/adjustments', [SupplierPayablesController::class, 'storeAdjustment'])->middleware('permission:supplier_payables.adjust')->name('adjustments.store');
            Route::post('/adjustments/{adjustment}/reverse', [SupplierPayablesController::class, 'reverseAdjustment'])->middleware('permission:supplier_payables.reverse')->name('adjustments.reverse');
            Route::get('/aging', [SupplierPayablesController::class, 'aging'])->middleware('permission:supplier_payables.reports')->name('reports.aging');
            Route::get('/aging/csv', [SupplierPayablesController::class, 'agingCsv'])->middleware('permission:supplier_payables.reports,supplier_payables.export')->name('reports.aging.csv');
        });

        Route::middleware('module:credits')->group(function () {
            Route::get('/credits/accounts', [AccountReceivableController::class, 'index'])
                ->middleware('permission:credits.accounts.view')
                ->name('credits.accounts.index');
            Route::get('/credits/accounts/{customer}/statement', [AccountReceivableController::class, 'statement'])
                ->middleware('permission:credits.statement.view')
                ->name('credits.accounts.statement');
            Route::get('/credits/accounts/{customer}/statement/csv', [AccountReceivableController::class, 'statementCsv'])
                ->middleware('permission:credits.statement.view')
                ->name('credits.accounts.statement.csv');
            Route::get('/credits/accounts/{customer}/statement/print', [AccountReceivableController::class, 'printNotebook'])
                ->middleware('permission:credits.statement.view')
                ->name('credits.accounts.statement.print');
            Route::patch('/credits/accounts/{customer}', [AccountReceivableController::class, 'updateAccount'])
                ->middleware('permission:credits.limits.manage')
                ->name('credits.accounts.update');
            Route::get('/credits/payments', [AccountReceivableController::class, 'payments'])
                ->middleware('permission:any:credits.payments.view|credits.payments.create')
                ->name('credits.payments.index');
            Route::post('/credits/payments', [AccountReceivableController::class, 'storePayment'])
                ->middleware('permission:credits.payments.create')
                ->name('credits.payments.store');
            Route::get('/credits/payments/customers', [AccountReceivableController::class, 'paymentCustomers'])
                ->middleware('permission:credits.payments.create')
                ->name('credits.payments.customers');
            Route::get('/credits/payments/{payment}', [AccountReceivableController::class, 'showPayment'])
                ->whereNumber('payment')->middleware('permission:credits.payments.view')
                ->name('credits.payments.show');
            Route::post('/credits/accounts/{customer}/adjustments', [AccountReceivableController::class, 'storeBalanceAdjustment'])
                ->middleware('permission:credits.balance.adjust')
                ->name('credits.accounts.adjustments.store');
            Route::post('/credits/adjustments/{adjustment}/reverse', [AccountReceivableController::class, 'reverseBalanceAdjustment'])
                ->middleware('permission:credits.balance.adjust.reverse')
                ->name('credits.adjustments.reverse');
            Route::post('/credits/payments/{payment}/cancel', [AccountReceivableController::class, 'cancelPayment'])
                ->middleware('permission:credits.payments.cancel')
                ->name('credits.payments.cancel');
            Route::get('/credits/payments/{payment}/print', [AccountReceivableController::class, 'printPayment'])
                ->middleware('permission:any:credits.print|credits.payments.view')
                ->name('credits.payments.print');
            Route::get('/credits', [CreditReceiptController::class, 'index'])
                ->middleware('permission:credits.view')
                ->name('credits.index');
            Route::get('/credits/receipts/customer-identity', [CreditReceiptController::class, 'recoverCustomerIdentity'])
                ->middleware(['module:pos', 'permission:pos.view', 'permission:credits.create'])
                ->name('credits.receipts.customer-identity');
            Route::post('/credits/receipts', [CreditReceiptController::class, 'store'])
                ->middleware('permission:credits.create')
                ->name('credits.receipts.store');
            Route::get('/credits/customers/{customer}', [CreditReceiptController::class, 'customer'])
                ->middleware('permission:credits.view')
                ->name('credits.customers.show');
            Route::get('/credits/customers/{customer}/print-general', [CreditReceiptController::class, 'printGeneral'])
                ->middleware('permission:credits.view,credits.print')
                ->name('credits.customers.print-general');
            Route::get('/credits/receipts/{creditReceipt}', [CreditReceiptController::class, 'show'])
                ->middleware('permission:credits.view')
                ->name('credits.receipts.show');
            Route::get('/credits/receipts/{creditReceipt}/print', [CreditReceiptController::class, 'print'])
                ->middleware('permission:credits.print,signed')
                ->name('credits.receipts.print');
            Route::post('/credits/customers/{customer}/transfer', [CreditReceiptController::class, 'transfer'])
                ->middleware('permission:credits.transfer_customer')
                ->name('credits.customers.transfer');
            Route::get('/credits/resolve-nit', [CreditReceiptController::class, 'resolveNit'])
                ->middleware('permission:credits.transfer_customer')
                ->name('credits.resolve-nit');
            Route::post('/credits/invoice-selection', [CreditReceiptController::class, 'invoiceSelection'])
                ->middleware('permission:credits.invoice')
                ->name('credits.invoice-selection');
            Route::delete('/credits/invoice-selection', [CreditReceiptController::class, 'cancelInvoiceSelection'])
                ->middleware('permission:pos.view')
                ->name('credits.invoice-selection.cancel');
            Route::get('/credits/invoice-lines', [CreditReceiptController::class, 'invoiceLines'])
                ->middleware('permission:credits.invoice')
                ->name('credits.invoice-lines');
            Route::post('/credits/invoice-preview', [CreditReceiptController::class, 'invoicePreview'])
                ->middleware('permission:credits.invoice')
                ->name('credits.invoice-preview');
            Route::delete('/credits/lines/{line}', [CreditReceiptController::class, 'cancelLine'])
                ->middleware('permission:credits.cancel_lines')
                ->name('credits.lines.cancel');
        });

        Route::middleware('module:routes')->prefix('routes')->name('routes.')->group(function () {
            Route::get('/reports/sap', [\App\Http\Controllers\RouteSapReportController::class, 'index'])
                ->middleware('permission:routes.reports.sap.view')->name('reports.sap');
            Route::get('/reports/sap/export', [\App\Http\Controllers\RouteSapReportController::class, 'export'])
                ->middleware('permission:routes.reports.sap.view')->name('reports.sap.export');
            Route::get('/global-operations', [RouteGlobalOperationsController::class, 'index'])
                ->middleware('permission:routes.pre_sales.admin_view')->name('global-operations.index');
            Route::post('/global-operations/prepare', [RouteGlobalOperationsController::class, 'prepare'])
                ->middleware('permission:routes.pre_sales.pick')->name('global-operations.prepare');
            Route::post('/global-operations/generate-sales', [RouteGlobalOperationsController::class, 'generateSales'])
                ->middleware('permission:routes.pre_sales.pick')->name('global-operations.generate-sales');
            Route::get('/global-operations/documents/consolidated', [RouteGlobalOperationsController::class, 'consolidated'])
                ->middleware('permission:routes.pre_sales.admin_view')->name('global-operations.documents.consolidated');
            Route::get('/global-operations/documents/products', [RouteGlobalOperationsController::class, 'products'])
                ->middleware('permission:routes.pre_sales.admin_view')->name('global-operations.documents.products');
            Route::get('/global-operations/documents/receipts', [RouteGlobalOperationsController::class, 'receipts'])
                ->middleware('permission:routes.pre_sales.admin_view')->name('global-operations.documents.receipts');
            Route::get('/zones', [RouteController::class, 'zones'])
                ->middleware('permission:routes.manage')
                ->name('zones.index');
            Route::post('/zones', [RouteController::class, 'storeZone'])
                ->middleware('permission:routes.manage')
                ->name('zones.store');
            Route::put('/zones/{zone}', [RouteController::class, 'updateZone'])
                ->middleware('permission:routes.manage')
                ->name('zones.update');
            Route::get('/zones/{zone}/customers', [RouteController::class, 'zoneCustomers'])
                ->middleware('permission:routes.assign_customers')
                ->name('zones.customers');
            Route::post('/zones/{zone}/customers', [RouteController::class, 'storeZoneCustomer'])
                ->middleware('permission:routes.assign_customers')
                ->name('zones.customers.store');
            Route::post('/zones/{zone}/customers/create', [RouteController::class, 'createZoneCustomer'])
                ->middleware('permission:routes.assign_customers')
                ->name('zones.customers.create');
            Route::put('/zones/{zone}/customers/{assignment}', [RouteController::class, 'updateZoneCustomer'])
                ->middleware('permission:routes.assign_customers')
                ->name('zones.customers.update');
            Route::put('/zones/{zone}/customers/{assignment}/details', [RouteController::class, 'updateZoneCustomerDetails'])
                ->middleware('permission:routes.assign_customers')
                ->name('zones.customers.details.update');
            Route::delete('/zones/{zone}/customers/{assignment}', [RouteController::class, 'destroyZoneCustomer'])
                ->middleware('permission:routes.assign_customers')
                ->name('zones.customers.destroy');

            Route::get('/work-days/closed', [RouteController::class, 'closedWorkDays'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('work-days.closed');
            Route::get('/work-days/{workDay}', [RouteController::class, 'showWorkDay'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('work-days.show');
            Route::post('/work-days/{workDay}/prepare-all', [RoutePreparationBatchController::class, 'prepareAll'])
                ->middleware('permission:routes.pre_sales.pick')
                ->name('work-days.prepare-all');
            Route::post('/work-days/{workDay}/deliver-all', [RouteDeliveryBatchController::class, 'deliverAll'])
                ->middleware('permission:routes.pre_sales.pick')
                ->name('work-days.deliver-all');
            Route::get('/delivery-batches', [RouteDeliveryBatchController::class, 'index'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('delivery-batches.index');
            Route::get('/delivery-batches/{batch}', [RouteDeliveryBatchController::class, 'show'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('delivery-batches.show');
            Route::post('/delivery-batches/{batch}/entries/{entry}/external-reconciliation', [RouteExternalDeliveryReconciliationController::class, 'store'])
                ->middleware('permission:routes.external_delivery.reconcile')
                ->name('delivery-batches.external-reconciliation.store');
            Route::post('/external-delivery-reconciliation-items/{item}/correct', [RouteExternalDeliveryReconciliationController::class, 'correct'])
                ->middleware('permission:routes.external_delivery.reconcile.correct')
                ->name('external-delivery-reconciliation-items.correct');
            Route::post('/delivery-entries/{entry}/commercial-corrections', [RouteCommercialCorrectionController::class, 'store'])
                ->name('delivery-entries.commercial-corrections.store');
            Route::post('/delivery-entries/{entry}/commercial-corrections/fiscal-resume', [RouteCommercialCorrectionController::class, 'resumeFiscal'])
                ->name('delivery-entries.commercial-corrections.fiscal-resume');
            Route::post('/delivery-entries/{entry}/commercial-corrections/refunds', [RouteCommercialCorrectionController::class, 'refund'])
                ->name('delivery-entries.commercial-corrections.refunds.store');
            Route::post('/delivery-entries/{entry}/commercial-corrections/collections', [RouteCommercialCorrectionController::class, 'collectComplement'])
                ->name('delivery-entries.commercial-corrections.collections.store');
            Route::get('/delivery-entries/{entry}/commercial-corrections', [RouteCommercialCorrectionController::class, 'show'])
                ->name('delivery-entries.commercial-corrections.show');
            Route::post('/delivery-entries/{entry}/commercial-corrections/preview', [RouteCommercialCorrectionController::class, 'preview'])
                ->name('delivery-entries.commercial-corrections.preview');
            Route::get('/delivery-entries/{entry}/commercial-corrections/products', [RouteCommercialCorrectionController::class, 'products'])
                ->name('delivery-entries.commercial-corrections.products');
            Route::post('/pre-sales/{preSale}/commercial-corrections', [RouteCommercialCorrectionController::class, 'storeForPreSale'])
                ->middleware(['permission:routes.pre_sales.admin_view', 'permission:routes.pre_sales.edit'])
                ->name('pre-sales.commercial-corrections.store');
            Route::post('/external-delivery-reconciliation-items/{item}/return', [RouteOperationReturnController::class, 'external'])
                ->middleware('permission:routes.external_delivery.reconcile.correct')
                ->name('external-delivery-reconciliation-items.return');

            Route::get('/delivery-runs', [RouteDeliveryRunController::class, 'index'])->middleware('permission:routes.delivery_runs.view')->name('delivery-runs.index');
            Route::post('/delivery-runs', [RouteDeliveryRunController::class, 'store'])->middleware('permission:routes.delivery_runs.manage')->name('delivery-runs.store');
            Route::get('/delivery-runs/{run}', [RouteDeliveryRunController::class, 'show'])->middleware('permission:routes.delivery_runs.view')->name('delivery-runs.show');
            Route::post('/delivery-runs/{run}/assign', [RouteDeliveryRunController::class, 'assign'])->middleware('permission:routes.delivery_runs.manage')->name('delivery-runs.assign');
            Route::post('/delivery-runs/{run}/batches/{batch}/assign', [RouteDeliveryRunController::class, 'assignBatch'])->middleware('permission:routes.delivery_runs.manage')->name('delivery-runs.assign-batch');
            Route::delete('/delivery-runs/{run}/stops/{stop}', [RouteDeliveryRunController::class, 'remove'])->middleware('permission:routes.delivery_runs.manage')->name('delivery-runs.stops.destroy');
            Route::put('/delivery-runs/{run}/order', [RouteDeliveryRunController::class, 'reorder'])->middleware('permission:routes.delivery_runs.manage')->name('delivery-runs.reorder');
            Route::post('/delivery-runs/{run}/start', [RouteDeliveryRunController::class, 'start'])->middleware('permission:routes.delivery_runs.execute')->name('delivery-runs.start');
            Route::post('/delivery-runs/{run}/close', [RouteDeliveryRunController::class, 'close'])->middleware('permission:routes.delivery_runs.execute')->name('delivery-runs.close');
            Route::get('/delivery-stops/{stop}', [RouteDeliveryStopController::class, 'show'])->middleware('permission:routes.delivery_runs.view')->name('delivery-stops.show');
            Route::post('/delivery-stops/{stop}/complete', [RouteDeliveryStopController::class, 'complete'])->middleware('permission:routes.delivery_runs.execute')->name('delivery-stops.complete');
            Route::post('/delivery-stops/{stop}/collect', [RouteDeliveryStopController::class, 'collect'])->middleware('permission:routes.delivery_runs.execute')->name('delivery-stops.collect');
            Route::post('/delivery-stops/{stop}/correct', [RouteDeliveryStopController::class, 'correct'])->middleware('permission:routes.delivery_runs.correct')->name('delivery-stops.correct');
            Route::post('/delivery-stops/{stop}/return', [RouteOperationReturnController::class, 'inApp'])->middleware('permission:routes.delivery_runs.correct')->name('delivery-stops.return');
            Route::post('/delivery-collections/{collection}/reverse', [RouteDeliveryCollectionReversalController::class, 'store'])->middleware('permission:routes.delivery_collections.reverse')->name('delivery-collections.reverse');

            Route::get('/cash-settlements', [RouteCashSettlementController::class, 'index'])->name('cash-settlements.index');
            Route::post('/cash-settlements', [RouteCashSettlementController::class, 'store'])->name('cash-settlements.store');
            Route::get('/cash-settlements/variances', [RouteCashSettlementVarianceController::class, 'index'])->name('cash-settlement-variances.index');
            Route::get('/cash-settlements/variances/{variance}', [RouteCashSettlementVarianceController::class, 'show'])->name('cash-settlement-variances.show');
            Route::post('/cash-settlements/variances/{variance}/events', [RouteCashSettlementVarianceController::class, 'event'])->name('cash-settlement-variances.events.store');
            Route::patch('/cash-settlements/variances/{variance}/assignment', [RouteCashSettlementVarianceController::class, 'assignment'])->name('cash-settlement-variances.assignment.update');
            Route::post('/cash-settlements/variances/{variance}/resolutions', [RouteCashSettlementVarianceController::class, 'resolve'])->name('cash-settlement-variances.resolutions.store');
            Route::get('/cash-settlements/{settlement}', [RouteCashSettlementController::class, 'show'])->name('cash-settlements.show');
            Route::post('/cash-settlements/{settlement}/items', [RouteCashSettlementController::class, 'addItems'])->name('cash-settlements.items.store');
            Route::delete('/cash-settlements/{settlement}/items/{item}', [RouteCashSettlementController::class, 'removeItem'])->name('cash-settlements.items.destroy');
            Route::post('/cash-settlements/{settlement}/cancel', [RouteCashSettlementController::class, 'cancel'])->name('cash-settlements.cancel');
            Route::post('/cash-settlements/{settlement}/confirm', [RouteCashSettlementController::class, 'confirm'])->name('cash-settlements.confirm');
            Route::post('/cash-settlements/{settlement}/reverse', [RouteCashSettlementController::class, 'reverse'])->middleware('permission:routes.cash_settlements.reverse')->name('cash-settlements.reverse');
            Route::get('/pending-collections', [RoutePendingCollectionController::class, 'index'])->middleware('permission:routes.pending_collections.view')->name('pending-collections.index');
            Route::get('/pending-collections/sales/{sale}', [RoutePendingCollectionController::class, 'showSale'])->middleware('permission:routes.pending_collections.view')->name('pending-collections.sales.show');
            Route::post('/pending-collections/sales/{sale}/events', [RoutePendingCollectionController::class, 'eventForSale'])->middleware('permission:routes.pending_collections.manage')->name('pending-collections.sales.events.store');
            Route::post('/pending-collections/sales/{sale}/collect', [RoutePendingCollectionController::class, 'collectForSale'])->middleware('permission:routes.pending_collections.collect')->name('pending-collections.sales.collect');
            Route::get('/pending-collections/{case}', [RoutePendingCollectionController::class, 'show'])->whereNumber('case')->middleware('permission:routes.pending_collections.view')->name('pending-collections.show');
            Route::post('/pending-collections/{case}/events', [RoutePendingCollectionController::class, 'event'])->whereNumber('case')->middleware('permission:routes.pending_collections.manage')->name('pending-collections.events.store');
            Route::patch('/pending-collections/{case}/assignment', [RoutePendingCollectionController::class, 'assignment'])->whereNumber('case')->middleware('permission:routes.pending_collections.manage')->name('pending-collections.assignment.update');
            Route::post('/pending-collections/{case}/collect', [RoutePendingCollectionController::class, 'collect'])->whereNumber('case')->middleware('permission:routes.pending_collections.collect')->name('pending-collections.collect');

            Route::get('/preparation-batches', [RoutePreparationBatchController::class, 'index'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('preparation-batches.index');
            Route::get('/preparation-batches/{batch}', [RoutePreparationBatchController::class, 'show'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('preparation-batches.show');
            Route::get('/preparation-batches/{batch}/documents/consolidated', [RoutePreparationBatchController::class, 'consolidated'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('preparation-batches.documents.consolidated');
            Route::get('/preparation-batches/{batch}/documents/receipts', [RoutePreparationBatchController::class, 'receipts'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('preparation-batches.documents.receipts');
            Route::get('/preparation-batches/{batch}/documents/products', [RoutePreparationBatchController::class, 'products'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('preparation-batches.documents.products');

            Route::get('/pre-sales', [RouteController::class, 'preSales'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('pre-sales.index');
            Route::get('/pre-sales/{preSale}', [RouteController::class, 'showPreSale'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('pre-sales.show');
            Route::get('/pre-sales/{preSale}/closed-edit', [RouteController::class, 'editClosedPreSale'])
                ->middleware(['permission:routes.pre_sales.admin_view', 'permission:routes.pre_sales.edit'])
                ->name('pre-sales.closed-edit');
            Route::post('/pre-sales/{preSale}/closed-edit', [RouteController::class, 'updateClosedPreSale'])
                ->middleware(['permission:routes.pre_sales.admin_view', 'permission:routes.pre_sales.edit'])
                ->name('pre-sales.closed-edit.save');
            Route::post('/pre-sales/{preSale}/processing', [RouteController::class, 'markPreSaleProcessing'])
                ->middleware('permission:routes.pre_sales.admin_view')
                ->name('pre-sales.processing');
            Route::get('/pre-sales/{preSale}/pick', [RouteController::class, 'pickPreSale'])
                ->middleware('permission:routes.pre_sales.pick')
                ->name('pre-sales.pick');
            Route::post('/pre-sales/{preSale}/pick', [RouteController::class, 'storePreSalePicking'])
                ->middleware('permission:routes.pre_sales.pick')
                ->name('pre-sales.pick.store');
            Route::post('/pre-sales/{preSale}/invoice', [RoutePreSaleInvoiceController::class, 'store'])
                ->middleware('permission:routes.pre_sales.invoice')
                ->name('pre-sales.invoice');
            Route::post('/pre-sales/{preSale}/collection', [RoutePreSaleCollectionController::class, 'store'])
                ->middleware('permission:routes.pre_sales.view')
                ->name('pre-sales.collection.store');
            Route::get('/mobile/post-conversion-collections', [RoutePostConversionCollectionController::class, 'index'])
                ->middleware('permission:routes.post_conversion_collections.collect')
                ->name('mobile.post-conversion-collections.index');
            Route::post('/post-conversion-collections', [RoutePostConversionCollectionController::class, 'store'])
                ->middleware('permission:routes.post_conversion_collections.collect')
                ->name('post-conversion-collections.store');
            Route::post('/post-conversion-collections/{collection}/reversals', [RoutePostConversionCollectionController::class, 'reverse'])
                ->middleware('permission:routes.post_conversion_collections.reverse')
                ->name('post-conversion-collections.reversals.store');
            Route::post('/pre-sales/{preSale}/fel/certify', [RoutePreSaleFelController::class, 'certify'])
                ->middleware(['module:fel_gt', 'permission:fel.certify'])
                ->name('pre-sales.fel.certify');

            Route::get('/mobile/zones', [RouteController::class, 'mobileZones'])
                ->middleware('permission:routes.work')
                ->name('mobile.zones');
            Route::post('/mobile/zones/{zone}/work-day/start', [RouteController::class, 'startWorkDay'])
                ->middleware('permission:routes.work')
                ->name('mobile.zones.work-day.start');
            Route::get('/mobile/work-days/{workDay}', [RouteController::class, 'workDay'])
                ->middleware('permission:routes.work')
                ->name('mobile.work-days.show');
            Route::post('/mobile/work-days/{workDay}/customers', [RouteController::class, 'createMobileCustomer'])
                ->middleware('permission:routes.work')
                ->name('mobile.work-days.customers.store');
            Route::post('/mobile/work-days/{workDay}/close', [RouteController::class, 'closeWorkDay'])
                ->middleware('permission:routes.work_days.close')
                ->name('mobile.work-days.close');
            Route::get('/mobile/visits/{visit}', [RouteController::class, 'visit'])
                ->middleware('permission:routes.pre_sales.view')
                ->name('mobile.visits.show');
            Route::get('/mobile/visits/{visit}/products/search', [RouteController::class, 'visitProductSearch'])
                ->middleware('permission:routes.pre_sales.view')
                ->name('mobile.visits.products.search');
            Route::get('/resolve-nit', [RouteController::class, 'resolveNit'])
                ->middleware('permission:any:routes.work|routes.assign_customers')
                ->name('resolve-nit');
            Route::put('/mobile/visits/{visit}/customer', [RouteController::class, 'updateVisitCustomer'])
                ->middleware('permission:routes.work')
                ->name('mobile.visits.customer.update');
            Route::post('/mobile/visits/{visit}/pre-sale', [RouteController::class, 'savePreSale'])
                ->middleware('permission:any:routes.pre_sales.create|routes.pre_sales.edit')
                ->name('mobile.visits.pre-sale.store');
            Route::patch('/mobile/visits/{visit}/pre-sale/draft', [RouteController::class, 'syncPreSaleDraft'])
                ->middleware('permission:any:routes.pre_sales.create|routes.pre_sales.edit')
                ->name('mobile.visits.pre-sale.draft');
            Route::post('/mobile/visits/{visit}/without-sale', [RouteController::class, 'withoutSale'])
                ->middleware('permission:routes.work')
                ->name('mobile.visits.without-sale');
            Route::post('/pre-sales/{preSale}/cancel', [RouteController::class, 'cancelPreSale'])
                ->middleware('permission:routes.pre_sales.cancel')
                ->name('pre-sales.cancel');
        });

        Route::match(['get', 'patch'], '/settings/fel', fn () => abort(403));
        Route::post('/settings/fel/test-connection', fn () => abort(403));
        Route::get('/debug/digifact/nit/{nit}', function (Request $request, string $nit) {
            abort_unless($request->user()?->id === 1 || $request->user()?->is_super_admin, 403);

            $business = Business::query()->findOrFail(currentBusinessId());
            $client = DigifactClient::forBusiness($business);

            return response()->json($client->debugLookupNit($nit));
        })->name('debug.digifact.nit');
        Route::get('/debug/digifact/last-response/{sale}', function (Request $request, Sale $sale) {
            abort_unless($request->user()?->id === 1 || $request->user()?->is_super_admin, 403);
            abort_unless((int) $sale->business_id === (int) currentBusinessId(), 403);

            $sale->load('electronicDocument');
            $document = $sale->electronicDocument;
            $response = $document?->response_payload ?? [];

            return response()->json([
                'sale_id' => $sale->id,
                'electronic_document' => $document ? [
                    'id' => $document->id,
                    'status' => $document->status,
                    'uuid' => $document->uuid,
                    'series' => $document->series,
                    'number' => $document->number,
                    'certification_date' => $document->certification_date?->toIso8601String(),
                    'error_message' => $document->error_message,
                ] : null,
                'request_payload' => $document?->request_payload,
                'request_payload_pretty' => $document?->request_payload
                    ? json_encode($document->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null,
                'response_payload' => $document?->response_payload,
                'response_payload_pretty' => $document?->response_payload
                    ? json_encode($document->response_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null,
                'extracted_identifiers' => is_array($response)
                    ? app(DigifactInvoiceService::class)->extractCertificationIdentifiers($response)
                    : null,
            ]);
        })->name('debug.digifact.last-response');

        Route::middleware('module:inventory')->group(function () {
            Route::get('/brands', [BrandController::class, 'index'])->middleware('permission:brands.view')->name('brands.index');
            Route::post('/brands', [BrandController::class, 'store'])->middleware('permission:brands.create')->name('brands.store');
            Route::put('/brands/{brand}', [BrandController::class, 'update'])->middleware('permission:brands.edit')->name('brands.update');
            Route::delete('/brands/{brand}', [BrandController::class, 'destroy'])->middleware('permission:brands.delete')->name('brands.destroy');

            Route::get('/categories', [CategoryController::class, 'index'])->middleware('permission:products.view')->name('categories.index');
            Route::post('/categories', [CategoryController::class, 'store'])->middleware('permission:products.create')->name('categories.store');
            Route::put('/categories/{category}', [CategoryController::class, 'update'])->middleware('permission:products.update')->name('categories.update');

            Route::get('/product-locations', [ProductLocationController::class, 'index'])->middleware('permission:product_locations.view')->name('product-locations.index');
            Route::post('/product-locations', [ProductLocationController::class, 'store'])->middleware('permission:product_locations.create')->name('product-locations.store');
            Route::put('/product-locations/{productLocation}', [ProductLocationController::class, 'update'])->middleware('permission:product_locations.edit')->name('product-locations.update');
            Route::delete('/product-locations/{productLocation}', [ProductLocationController::class, 'destroy'])->middleware('permission:product_locations.delete')->name('product-locations.destroy');

            Route::get('/products', [ProductController::class, 'index'])->middleware('permission:products.view')->name('products.index');
            Route::get('/products/check-identity', [ProductController::class, 'checkIdentity'])->middleware('permission:products.view')->name('products.check-identity');
            Route::post('/products', [ProductController::class, 'store'])->middleware('permission:products.create')->name('products.store');
            Route::get('/products/{product}/stock-history', [ProductController::class, 'stockHistory'])->middleware('permission:products.view')->name('products.stock-history');
            Route::get('/inventory/products/{product}/reservations', [ProductController::class, 'reservations'])->middleware('permission:any:inventory.view|reports.inventory.view')->name('inventory.products.reservations');
            Route::put('/products/{product}', [ProductController::class, 'update'])->middleware('permission:products.update')->name('products.update');

            Route::get('/stock', [StockController::class, 'index'])->middleware('permission:inventory.view')->name('stock.index');
            Route::post('/stock', [StockController::class, 'store'])->middleware('permission:inventory.adjust')->name('stock.store');
            Route::get('/stock/products/search', [StockController::class, 'searchProducts'])->middleware('permission:inventory.view')->name('stock.products.search');
            Route::post('/stock/adjustments', [StockController::class, 'adjust'])->middleware('permission:inventory.adjust')->name('stock.adjustments.store');
            Route::get('/stock/quick', [StockController::class, 'quick'])->middleware('permission:inventory.view')->name('stock.quick');
            Route::post('/stock/quick', [StockController::class, 'quickStore'])->middleware('permission:inventory.adjust')->name('stock.quick.store');
        });

        Route::middleware('module:inventory')->group(function () {
            Route::get('/price-lists', [PriceListController::class, 'index'])->middleware('permission:price_lists.view')->name('price-lists.index');
            Route::get('/price-lists/create', [PriceListController::class, 'create'])->middleware('permission:price_lists.manage')->name('price-lists.create');
            Route::post('/price-lists', [PriceListController::class, 'store'])->middleware('permission:price_lists.manage')->name('price-lists.store');
            Route::get('/price-lists/{priceType}/edit', [PriceListController::class, 'edit'])->middleware('permission:price_lists.manage')->name('price-lists.edit');
            Route::patch('/price-lists/{priceType}', [PriceListController::class, 'update'])->middleware('permission:price_lists.manage')->name('price-lists.update');
            Route::delete('/price-lists/{priceType}', [PriceListController::class, 'destroy'])->middleware('permission:price_lists.manage')->name('price-lists.destroy');
            Route::post('/price-lists/{priceType}/set-default', [PriceListController::class, 'setDefault'])->middleware('permission:price_lists.manage')->name('price-lists.set-default');
            Route::get('/price-lists/{priceType}/prices', [PriceListController::class, 'prices'])->middleware('permission:price_lists.manage')->name('price-lists.prices');
            Route::patch('/price-lists/{priceType}/prices', [PriceListController::class, 'updatePrices'])->middleware('permission:price_lists.manage')->name('price-lists.prices.update');
        });

        Route::middleware(['module:branches'])->group(function () {
            Route::post('/branches/active', [BranchController::class, 'activate'])->name('branches.active');

            Route::get('/inventory/transfers', [InventoryTransferController::class, 'index'])->middleware('permission:inventory.transfers.view')->name('inventory.transfers.index');
            Route::get('/inventory/transfers/export/{format}', [InventoryTransferController::class, 'export'])->middleware('permission:inventory.transfers.export')->name('inventory.transfers.export');
            Route::get('/inventory/transfers/products/search', [InventoryTransferController::class, 'productSearch'])->middleware('permission:inventory.transfers.create')->name('inventory.transfers.products.search');
            Route::get('/inventory/transfers/create', [InventoryTransferController::class, 'create'])->middleware('permission:inventory.transfers.create')->name('inventory.transfers.create');
            Route::post('/inventory/transfers', [InventoryTransferController::class, 'store'])->middleware('permission:inventory.transfers.create')->name('inventory.transfers.store');
            Route::post('/inventory/transfers/{transfer}/cancel', [InventoryTransferController::class, 'cancel'])->middleware('permission:inventory.transfers.cancel')->name('inventory.transfers.cancel');
            Route::get('/inventory/transfers/{transfer}/print', [InventoryTransferController::class, 'print'])->middleware('permission:inventory.transfers.view')->name('inventory.transfers.print');
            Route::get('/inventory/transfers/{transfer}', [InventoryTransferController::class, 'show'])->middleware('permission:inventory.transfers.view')->name('inventory.transfers.show');
        });

        Route::middleware('module:cash_register')->group(function () {
            Route::get('/cash-register', [CashRegisterController::class, 'index'])->middleware('permission:cash_register.view')->name('cash-register.index');
            Route::post('/cash-register/open', [CashRegisterController::class, 'open'])->middleware('permission:cash_register.open')->name('cash-register.open');
            Route::post('/cash-register/expenses', [CashRegisterController::class, 'expense'])->middleware('permission:cash_register.expenses')->name('cash-register.expenses.store');
            Route::post('/cash-register/expenses/{expense}/cancel', [CashRegisterController::class, 'cancelExpense'])->middleware('permission:cash_register.expenses.cancel')->name('cash-register.expenses.cancel');
            Route::post('/cash-register/close', [CashRegisterController::class, 'close'])->middleware('permission:cash_register.close')->name('cash-register.close');
            Route::get('/cash-register/closings', [CashRegisterController::class, 'closings'])->middleware('permission:cash_register.view')->name('cash-register.closings.index');
            Route::get('/cash-register/closings/{session}', [CashRegisterController::class, 'closingShow'])->middleware('permission:cash_register.view')->name('cash-register.closings.show');
            Route::get('/cash-register/closings/{session}/print', [CashRegisterController::class, 'closingPrint'])->middleware('permission:cash_register.view')->name('cash-register.closings.print');
            Route::get('/cash-register/closing-corrections/{correction}/print', [CashRegisterController::class, 'correctionPrint'])->middleware('permission:cash_register.view')->name('cash-register.closing-corrections.print');
        });

        Route::middleware('module:purchases')->group(function () {
            Route::get('/purchases', [PurchaseController::class, 'index'])->middleware('permission:purchases.view')->name('purchases.index');
            Route::get('/purchases/export/{format}', [PurchaseController::class, 'export'])->middleware('permission:purchases.export')->name('purchases.export');
            Route::get('/purchases/products/search', [PurchaseController::class, 'productSearch'])->middleware('permission:purchases.create')->name('purchases.products.search');
            Route::get('/purchases/suppliers/search', [PurchaseController::class, 'supplierSearch'])->middleware('permission:purchases.create')->name('purchases.suppliers.search');
            Route::get('/purchases/create', [PurchaseController::class, 'create'])->middleware('permission:purchases.create')->name('purchases.create');
            Route::post('/purchases', [PurchaseController::class, 'store'])->middleware('permission:purchases.create')->name('purchases.store');
            Route::post('/purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->middleware('permission:purchases.cancel')->name('purchases.cancel');
            Route::get('/purchases/{purchase}/print', [PurchaseController::class, 'print'])->middleware('permission:purchases.view')->name('purchases.print');
            Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])->middleware('permission:purchases.view')->name('purchases.show');
        });

        Route::middleware('module:reports')->group(function () {
            Route::get('/reports/inventory', [ReportController::class, 'inventory'])->middleware('permission:reports.inventory.view')->name('reports.inventory');
            Route::get('/reports/inventory-adjustments', [ReportController::class, 'inventoryAdjustments'])->middleware('permission:reports.inventory_adjustments.view')->name('reports.inventory-adjustments');
            Route::get('/reports/inventory-adjustments/detail', [ReportController::class, 'inventoryAdjustmentsDetail'])->middleware('permission:reports.inventory_adjustments.view')->name('reports.inventory-adjustments-detail');
            Route::get('/reports/daily', [ReportController::class, 'daily'])->middleware('permission:reports.daily.view')->name('reports.daily');
            Route::get('/reports/expenses', [ReportController::class, 'expenses'])->middleware('permission:reports.expenses.view')->name('reports.expenses');
            Route::get('/reports/confirmations', [ReportController::class, 'confirmations'])->middleware('permission:reports.confirmations.view')->name('reports.confirmations');
            Route::get('/reports/profit', [ReportController::class, 'profit'])->middleware('permission:reports.profit.view')->name('reports.profit');
            Route::get('/reports/warehouse-money', [ReportController::class, 'warehouseMoney'])->middleware('permission:reports.warehouse_money.view')->name('reports.warehouse-money');
            Route::get('/reports/sales-by-seller', [ReportController::class, 'salesBySeller'])->middleware('permission:reports.sales_by_seller.view')->name('reports.sales-by-seller');
            Route::get('/reports/sales-by-date', [ReportController::class, 'salesByDate'])->middleware('permission:reports.sales_by_date.view')->name('reports.sales-by-date');
            Route::get('/reports/sales-global', [ReportController::class, 'globalSales'])->middleware('permission:reports.sales.view')->name('reports.sales-global');
            Route::get('/reports/sales-by-customer', [ReportController::class, 'salesByCustomer'])->middleware('permission:reports.sales_by_customer.view')->name('reports.sales-by-customer');
            Route::get('/reports/pareto', [ReportController::class, 'pareto'])->middleware('permission:reports.sales_by_customer.view')->name('reports.pareto');
            Route::get('/reports/customers-new', [ReportController::class, 'newCustomers'])->middleware('permission:reports.sales_by_customer.view')->name('reports.customers-new');
            Route::get('/reports/customers-departures', [ReportController::class, 'departedCustomers'])->middleware('permission:reports.sales_by_customer.view')->name('reports.customers-departures');
            Route::get('/reports/customer-consistency', [ReportController::class, 'customerConsistency'])->middleware('permission:reports.sales_by_customer.view')->name('reports.customer-consistency');
            Route::get('/reports/sales-detailed', [ReportController::class, 'salesDetailed'])->middleware('permission:reports.sales_detailed.view')->name('reports.sales-detailed');
            Route::get('/reports/products-sold-detailed', [ReportController::class, 'productsSoldDetailed'])->middleware('permission:reports.products_sold_detailed.view')->name('reports.products-sold-detailed');
            Route::get('/reports/products-sold-summary', [ReportController::class, 'productsSoldSummary'])->middleware('permission:reports.products_sold_summary.view')->name('reports.products-sold-summary');
            Route::get('/reports/purchase-cost-history', [ReportController::class, 'purchaseCostHistory'])->middleware('permission:reports.purchase_cost_history.view')->name('reports.purchase-cost-history');
            Route::get('/reports/{report}/export/{format}', [ReportController::class, 'export'])->middleware('permission:reports.export')->name('reports.export');
            Route::get('/reports/sales', [ReportController::class, 'sales'])->middleware('permission:reports.sales.view')->name('reports.sales');
            Route::get('/reports/sales/export/excel', [ReportController::class, 'salesExportExcel'])->middleware(['permission:reports.sales.view', 'permission:reports.export'])->name('reports.sales.export.excel');
            Route::get('/reports/sales/export/pdf', [ReportController::class, 'salesExportPdf'])->middleware(['permission:reports.sales.view', 'permission:reports.export'])->name('reports.sales.export.pdf');
            Route::get('/reports/low-stock', [ReportController::class, 'lowStock'])->middleware('permission:reports.low_stock.view')->name('reports.low-stock');
            Route::get('/reports/low-stock/export/excel', [ReportController::class, 'lowStockExportExcel'])->middleware(['permission:reports.low_stock.view', 'permission:reports.export'])->name('reports.low-stock.export.excel');
            Route::get('/reports/low-stock/export/pdf', [ReportController::class, 'lowStockExportPdf'])->middleware(['permission:reports.low_stock.view', 'permission:reports.export'])->name('reports.low-stock.export.pdf');
            Route::get('/reports/products-without-sales', [ReportController::class, 'productsWithoutSales'])->middleware('permission:reports.products_without_sales.view')->name('reports.products-without-sales');
            Route::get('/reports/products-without-cost', [ReportController::class, 'productsWithoutCost'])->middleware('permission:reports.products_without_cost.view')->name('reports.products-without-cost');
            Route::get('/reports/anomalous-prices', [ReportController::class, 'anomalousPrices'])->middleware('permission:reports.anomalous_prices.view')->name('reports.anomalous-prices');
            Route::get('/reports/top-products', [ReportController::class, 'topProducts'])->middleware('permission:reports.top_products.view')->name('reports.top-products');
            Route::get('/reports/top-products/export/excel', [ReportController::class, 'topProductsExportExcel'])->middleware(['permission:reports.top_products.view', 'permission:reports.export'])->name('reports.top-products.export.excel');
            Route::get('/reports/top-products/export/pdf', [ReportController::class, 'topProductsExportPdf'])->middleware(['permission:reports.top_products.view', 'permission:reports.export'])->name('reports.top-products.export.pdf');
        });

        Route::middleware('tenant.users')->group(function () {
            Route::get('/users', [TenantUserController::class, 'index'])->middleware('permission:users.view')->name('users.index');
            Route::post('/users', [TenantUserController::class, 'store'])->middleware('permission:users.create,users.assign_roles')->name('users.store');
            Route::put('/users/{user}', [TenantUserController::class, 'update'])->middleware('permission:users.update,users.assign_roles')->name('users.update');
            Route::patch('/users/{user}/toggle-active', [TenantUserController::class, 'toggleActive'])->middleware('permission:any:users.update|users.delete')->name('users.toggle-active');
            Route::put('/users/{user}/password', [TenantUserController::class, 'resetPassword'])->middleware('permission:users.reset_password')->name('users.password');
        });
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
