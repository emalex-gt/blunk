import ConfirmDialog from '@/Components/ConfirmDialog';
import { PaginationLink, reportCard, reportContent, ReportTableFooter, reportTableHeader } from '@/Components/ReportLayout';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ConfirmationLinks, financialStatuses, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useRef, useState, type FormEvent } from 'react';
import PaymentForm, { creditInput, creditPrimary, creditSecondary, PaymentPrintLink, paymentMethodLabel, type PaymentCustomer, type PaymentFormData, type PaymentMethods } from './PaymentForm';

type Payment = {
    id: number; payment_number: number; amount: string | number; payment_method: string; status: string;
    applied_at: string | null; created_at: string; customer: { id: number; name: string; doc_number: string | null };
};
type PageData = { data: Payment[]; total?: number; links: PaginationLink[] };

export default function Payments({ payments, filters, can_view_payments, paymentConfirmations, payment_form, payment_methods, timezone, customer_filter, return_to }: {
    payments: PageData; filters: Record<string, string>; can_view_payments: boolean;
    paymentConfirmations?: Record<number, ConfirmationRows>; payment_form: PaymentFormData | null; payment_methods: PaymentMethods; timezone: string;
    customer_filter: PaymentCustomer | Pick<PaymentCustomer, 'id' | 'name'> | null; return_to: string | null;
}) {
    const page = usePage();
    const country = (page.props.business as { country?: string } | null)?.country ?? 'GT';
    const permissions = (page.props.auth as { permissions?: string[] }).permissions ?? [];
    const creditEnabled = Boolean((page.props.features as { enable_credit_sales?: boolean } | undefined)?.enable_credit_sales);
    const [openPayment, setOpenPayment] = useState(false);
    const [canceling, setCanceling] = useState<Payment | null>(null);
    const cancel = useForm({ idempotency_key: '', reason: '', pending_only: false });
    const locked = useRef(false);
    const dateTime = new Intl.DateTimeFormat('es', { dateStyle: 'short', timeStyle: 'short', timeZone: timezone });

    function filter(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.currentTarget));
        router.get(route('credits.payments.index'), {
            ...Object.fromEntries(Object.entries(data).filter(([, value]) => value !== '')),
            ...(customer_filter ? { customer_id: customer_filter.id } : {}), ...(return_to ? { return_to } : {}),
        }, { replace: true });
    }

    function startCancellation(payment: Payment) {
        setCanceling(payment);
        cancel.clearErrors();
        cancel.setData({ idempotency_key: makeOperationKey('credit-payment-cancel'), reason: '', pending_only: payment.status === 'pending_application' });
    }

    function submitCancellation() {
        if (!canceling || locked.current) return;
        locked.current = true;
        cancel.post(route('credits.payments.cancel', canceling.id), {
            preserveScroll: true,
            onSuccess: () => setCanceling(null),
            onFinish: () => { locked.current = false; },
        });
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">Abonos de clientes</h2>}>
            <Head title="Abonos de clientes" />
            {openPayment && payment_form && <PaymentForm key={customer_filter?.id ?? 'unfiltered'} config={payment_form} country={country}
                customer={customer_filter && 'current_balance' in customer_filter ? customer_filter : undefined}
                onClose={() => setOpenPayment(false)} />}
            <ConfirmDialog open={canceling !== null} title={cancel.data.pending_only ? 'Anular cheque pendiente' : 'Anular abono'}
                message={cancel.data.pending_only ? 'El cheque dejará de estar disponible para aplicar.' : 'Confirma la anulación del abono seleccionado.'}
                details={<label className="block text-sm font-semibold">Motivo
                    <textarea value={cancel.data.reason} maxLength={2000} onChange={event => cancel.setData('reason', event.target.value)} className={`mt-1 block w-full ${creditInput}`} />
                    {Object.values(cancel.errors).map(error => <p key={error} role="alert" className="mt-2 text-red-800">{error}</p>)}
                </label>}
                confirmLabel="Anular" processing={cancel.processing} onCancel={() => setCanceling(null)} onConfirm={submitCancellation} />
            <div className={reportContent}>
                <div className="flex flex-wrap items-center gap-2">
                    {return_to && <Link href={return_to} className={creditSecondary}>Volver al estado de cuenta</Link>}
                    {payment_form && <button type="button" onClick={() => setOpenPayment(true)} className={creditPrimary}>Registrar abono</button>}
                    {permissions.includes('credits.accounts.view') && <Link href={route('credits.accounts.index')} className={creditSecondary}>Cuentas por cobrar</Link>}
                    <PaymentPrintLink allowed={can_view_payments || permissions.includes('credits.print')} />
                </div>
                {can_view_payments && <>
                    {customer_filter && <h3 className="font-semibold text-slate-900">{customer_filter.name}</h3>}
                    <form key={JSON.stringify(filters)} onSubmit={filter} className={`${reportCard} flex flex-wrap gap-3 p-5`}>
                        <input name="customer_search" aria-label="Cliente o NIT" defaultValue={filters.customer_search} placeholder="Buscar cliente / NIT" className={creditInput} />
                        <input type="date" name="date_from" aria-label="Desde" defaultValue={filters.date_from} className={creditInput} />
                        <input type="date" name="date_to" aria-label="Hasta" defaultValue={filters.date_to} className={creditInput} />
                        <select name="payment_method" aria-label="Método" defaultValue={filters.payment_method} className={creditInput}>
                            <option value="">Todos los métodos</option>
                            {payment_methods.map(method => <option key={method.id} value={method.id}>{method.label}</option>)}
                            <option value="bank_transfer">Transferencia bancaria (histórico)</option>
                        </select>
                        <select name="status" aria-label="Estado financiero" defaultValue={filters.status} className={creditInput}>
                            <option value="">Todos los estados</option>
                            {Object.entries(financialStatuses).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                        </select>
                        <button className={creditPrimary}>Filtrar</button>
                        <Link href={route('credits.payments.index', { ...(customer_filter ? { customer_id: customer_filter.id } : {}), ...(return_to ? { return_to } : {}) })} className={creditSecondary}>Limpiar</Link>
                    </form>
                    {Object.values(page.props.errors ?? {}).length > 0 && <p role="alert" className="text-sm text-red-700">{Object.values(page.props.errors ?? {})[0] as string}</p>}
                    <section className={`${reportCard} overflow-hidden`}>
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-slate-200 text-sm">
                                <thead className={reportTableHeader}><tr>
                                    {['Abono', 'Cliente', 'Método', 'Importe', 'Estado financiero', 'Control administrativo', 'Acciones'].map(label => <th key={label} scope="col" className={`px-4 py-3 ${label === 'Importe' ? 'text-right' : ''}`}>{label}</th>)}
                                </tr></thead>
                                <tbody className="divide-y divide-slate-100">
                                    {payments.data.map(payment => <tr key={payment.id}>
                                        <td className="px-4 py-3"><Link className="font-semibold text-orange-700 hover:underline" href={route('credits.payments.show', { payment: payment.id, return_to: page.url })}>AB-{payment.payment_number}</Link><p className="text-xs text-slate-500">{dateTime.format(new Date(payment.created_at))}</p></td>
                                        <td className="px-4 py-3">
                                            {permissions.includes('credits.statement.view') ? <Link className="font-semibold text-orange-700 hover:underline" href={route('credits.accounts.statement', { customer: payment.customer.id, return_to: page.url })}>{payment.customer.name}</Link> : payment.customer.name}
                                            {payment.customer.doc_number && <p className="text-xs text-slate-500">{payment.customer.doc_number}</p>}
                                        </td>
                                        <td className="px-4 py-3">{paymentMethodLabel(payment.payment_method, payment_methods)}</td>
                                        <td className="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums">{formatCurrency(payment.amount, country)}</td>
                                        <td className="px-4 py-3">
                                            <span className={payment.status === 'pending_application' ? 'rounded-full bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-900' : ''}>{financialStatuses[payment.status] ?? 'Estado sin identificar'}</span>
                                            {payment.applied_at && <p className="text-xs text-slate-500">{dateTime.format(new Date(payment.applied_at))}</p>}
                                        </td>
                                        <td className="px-4 py-3">{paymentConfirmations?.[payment.id]?.length ? <ConfirmationLinks records={paymentConfirmations[payment.id]} returnTo={page.url} /> : <span className="text-slate-500">—</span>}</td>
                                        <td className="px-4 py-3"><div className="flex flex-wrap items-center gap-3">
                                            <a href={route('credits.payments.print', payment.id)} target="_blank" rel="noreferrer" className="font-semibold text-orange-700 hover:underline">Imprimir</a>
                                            {creditEnabled && ['completed', 'pending_application'].includes(payment.status) && permissions.includes('credits.payments.cancel') && <button type="button" onClick={() => startCancellation(payment)} className="font-semibold text-red-700 hover:underline">Anular</button>}
                                        </div></td>
                                    </tr>)}
                                    {!payments.data.length && <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-500">No hay abonos para estos filtros.</td></tr>}
                                </tbody>
                            </table>
                        </div>
                        <ReportTableFooter links={payments.links} total={payments.total} />
                    </section>
                </>}
            </div>
        </AuthenticatedLayout>
    );
}
