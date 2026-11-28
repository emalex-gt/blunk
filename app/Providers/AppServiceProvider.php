<?php

namespace App\Providers;

use App\Models\CustomerCreditPayment;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SupplierPayment;
use App\Services\PaymentConfirmationService;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        SalePayment::created(fn (SalePayment $payment) => app(PaymentConfirmationService::class)->salePayment($payment));
        CustomerCreditPayment::created(fn (CustomerCreditPayment $payment) => app(PaymentConfirmationService::class)->creditPayment($payment));
        SupplierPayment::created(fn (SupplierPayment $payment) => app(PaymentConfirmationService::class)->supplierPayment($payment));

        Sale::updated(function (Sale $sale) {
            if (! $sale->wasChanged('status')) {
                return;
            }
            $service = app(PaymentConfirmationService::class);
            if ($sale->status === 'completed' && $sale->getOriginal('status') === 'fiscal_pending') {
                $sale->capturedPayments()->each(fn (SalePayment $payment) => $service->salePayment($payment));
            } elseif ($sale->status === 'cancelled') {
                $service->cancel('sale', $sale->business_id, $sale->id, actor: $sale->cancelled_by);
            }
        });

        SalePayment::updated(function (SalePayment $payment) {
            if ($payment->wasChanged('status') && $payment->status === 'reversed') {
                app(PaymentConfirmationService::class)->cancel('sale', $payment->business_id, $payment->sale_id, $payment->id, auth()->id());
            }
        });

        Purchase::updated(function (Purchase $purchase) {
            if ($purchase->wasChanged('status') && $purchase->status === 'cancelled') {
                app(PaymentConfirmationService::class)->cancel('purchase', $purchase->business_id, $purchase->id, actor: $purchase->cancelled_by);
            }
        });

        CustomerCreditPayment::updated(function (CustomerCreditPayment $payment) {
            if ($payment->wasChanged('status') && $payment->status === 'cancelled') {
                app(PaymentConfirmationService::class)->cancel('customer_payment', $payment->business_id, $payment->id,
                    actor: $payment->cancelled_by, reason: $payment->cancellation_reason);
            }
        });

        SupplierPayment::updated(function (SupplierPayment $payment) {
            if ($payment->wasChanged('status') && $payment->status === 'cancelled') {
                app(PaymentConfirmationService::class)->cancel('supplier_payment', $payment->business_id, $payment->id,
                    actor: $payment->cancelled_by, reason: $payment->cancellation_reason);
            }
        });
    }
}
