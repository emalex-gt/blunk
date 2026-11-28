import ConfirmDialog from '@/Components/ConfirmDialog';
import { ConfirmationLinks, financialStatuses, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useEffect, useRef, useState } from 'react';

type Payment = {
    id: number;
    payment_number: number;
    amount: string | number;
    payment_method: string;
    status: string;
    applied_at: string | null;
    created_at: string;
    customer: { name: string; doc_number: string | null };
    branch: { name: string } | null;
    created_by: { name: string } | null;
};
type PageData = { data: Payment[]; links: { url: string | null; label: string; active: boolean }[] };

export default function Payments({
    payments,
    filters,
    can_view_payments,
    paymentConfirmations,
}: {
    payments: PageData;
    filters: Record<string, string>;
    can_view_payments: boolean;
    paymentConfirmations?: Record<number, ConfirmationRows>;
}) {
    const page = usePage().props as {
        business?: { country?: string } | null;
        auth?: { permissions?: string[] };
        flash?: { credit_payment_print_url?: string | null };
        errors?: { payment?: string; reason?: string };
    };
    const country = page.business?.country ?? 'GT';
    const permissions = page.auth?.permissions ?? [];
    const [search, setSearch] = useState(filters.customer_search ?? '');
    const [method, setMethod] = useState(filters.payment_method ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [cancelingPaymentId, setCancelingPaymentId] = useState<number | null>(null);
    const [pendingCancellation, setPendingCancellation] = useState<Payment | null>(null);
    const [cancellationReason, setCancellationReason] = useState('');
    const cancelLockedRef = useRef(false);

    useEffect(() => {
        if (page.flash?.credit_payment_print_url) {
            window.open(page.flash.credit_payment_print_url, '_blank');
        }
    }, [page.flash?.credit_payment_print_url]);

    function filter(event: FormEvent) {
        event.preventDefault();
        router.get(
            route('credits.payments.index'),
            { ...filters, customer_search: search, payment_method: method, status },
            { preserveState: true, replace: true },
        );
    }

    function cancelPayment(paymentId: number, reason?: string) {
        if (cancelLockedRef.current) {
            return;
        }

        cancelLockedRef.current = true;
        setCancelingPaymentId(paymentId);
        router.post(
            route('credits.payments.cancel', paymentId),
            { idempotency_key: makeOperationKey('credit-payment-cancel'), ...(reason !== undefined ? { reason, pending_only: true } : {}) },
            {
                preserveScroll: true,
                onSuccess: () => setPendingCancellation(null),
                onFinish: () => {
                    cancelLockedRef.current = false;
                    setCancelingPaymentId(null);
                },
            },
        );
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">Abonos</h2>}>
            <ConfirmDialog open={pendingCancellation !== null} title="Anular cheque pendiente"
                message="El cheque dejará de estar disponible para aplicar."
                details={<div>
                    <label>Motivo<textarea className="mt-1 block w-full rounded border-slate-300" value={cancellationReason}
                        maxLength={2000} onChange={event => setCancellationReason(event.target.value)} /></label>
                    {(page.errors?.reason || page.errors?.payment) && <p role="alert" className="mt-2 text-red-800">{page.errors.reason ?? page.errors.payment}</p>}
                </div>}
                confirmLabel="Anular cheque" processing={cancelingPaymentId !== null}
                onCancel={() => setPendingCancellation(null)}
                onConfirm={() => {
                    if (pendingCancellation) cancelPayment(pendingCancellation.id, cancellationReason.trim());
                }} />
            <Head title="Abonos" />
            <div className="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <div className="flex flex-wrap gap-2">
                    <Link href={route('credits.accounts.index')} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700">
                        Cuentas por cobrar
                    </Link>
                    <Link href={route('credits.index')} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700">
                        Reservas pendientes
                    </Link>
                </div>

                {can_view_payments && (
                    <>
                        {(page.errors?.payment || page.errors?.reason) && <p role="alert" className="rounded bg-red-50 p-3 text-red-800">{page.errors.payment ?? page.errors.reason}</p>}
                        <form onSubmit={filter} className="flex flex-wrap gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Buscar cliente / NIT" className="rounded-lg border-slate-300 text-sm" />
                            <select value={method} onChange={(event) => setMethod(event.target.value)} className="rounded-lg border-slate-300 text-sm">
                                <option value="">Todos los métodos</option>
                                <option value="cash">Efectivo</option>
                                <option value="card">Tarjeta</option>
                                <option value="transfer">Transferencia</option>
                                <option value="bank_transfer">Transferencia (histórico)</option>
                                <option value="deposit">Depósito</option>
                                <option value="check">Cheque</option>
                                <option value="other">Otro</option>
                            </select>
                            <select aria-label="Estado financiero" value={status} onChange={event => setStatus(event.target.value)} className="rounded-lg border-slate-300 text-sm">
                                <option value="">Todos los estados</option>
                                {Object.entries(financialStatuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                            </select>
                            <button className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Filtrar</button>
                        </form>

                        <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                            <div className="overflow-x-auto">
                                <table className="min-w-full divide-y divide-slate-200 text-sm">
                                    <thead className="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-500">
                                        <tr>
                                            <th className="px-4 py-3">Abono</th>
                                            <th className="px-4 py-3">Fecha</th>
                                            <th className="px-4 py-3">Cliente</th>
                                            <th className="px-4 py-3">Método</th>
                                            <th className="px-4 py-3 text-right">Monto</th>
                                            <th className="px-4 py-3">Estado</th>
                                            <th />
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {payments.data.map((payment) => (
                                            <tr key={payment.id}>
                                                <td className="px-4 py-3 font-semibold">AB-{payment.payment_number}</td>
                                                <td className="px-4 py-3">{new Date(payment.created_at).toLocaleString()}</td>
                                                <td className="px-4 py-3">
                                                    {payment.customer.name}
                                                    <div className="text-xs text-slate-500">{payment.customer.doc_number}</div>
                                                </td>
                                                <td className="px-4 py-3">{payment.payment_method}<ConfirmationLinks records={paymentConfirmations?.[payment.id]} /></td>
                                                <td className="px-4 py-3 text-right font-semibold">{formatCurrency(payment.amount, country)}</td>
                                                <td className="px-4 py-3">
                                                    <span className={payment.status === 'pending_application' ? 'font-semibold text-amber-800' : undefined}>{financialStatuses[payment.status] ?? payment.status}</span>
                                                    {payment.applied_at && <div className="text-xs text-slate-600">{new Date(payment.applied_at).toLocaleString()}</div>}
                                                </td>
                                                <td className="space-x-3 px-4 py-3 text-right">
                                                    <a href={route('credits.payments.print', payment.id)} target="_blank" className="font-semibold text-orange-600">
                                                        Imprimir
                                                    </a>
                                                    {payment.status === 'completed' && permissions.includes('credits.payments.cancel') && (
                                                        <button type="button" disabled={cancelingPaymentId !== null} onClick={() => cancelPayment(payment.id)} className="font-semibold text-red-600 disabled:opacity-50">
                                                            {cancelingPaymentId === payment.id ? 'Anulando...' : 'Anular'}
                                                        </button>
                                                    )}
                                                    {payment.status === 'pending_application' && permissions.includes('credits.payments.cancel') && (
                                                        <button type="button" className="font-semibold text-red-600" onClick={() => {
                                                            setCancellationReason('');
                                                            setPendingCancellation(payment);
                                                        }}>Anular cheque</button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                        {payments.data.length === 0 && (
                                            <tr>
                                                <td colSpan={7} className="px-4 py-12 text-center text-slate-500">No hay abonos en este período.</td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            <div className="flex flex-wrap gap-2 border-t border-slate-200 p-4">
                                {payments.links.map((link, index) => link.url ? (
                                    <Link key={index} href={link.url} preserveState className={`rounded-lg px-3 py-1.5 text-sm ${link.active ? 'bg-orange-600 text-white' : 'border border-slate-200 text-slate-700'}`} dangerouslySetInnerHTML={{ __html: link.label }} />
                                ) : null)}
                            </div>
                        </section>
                    </>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
