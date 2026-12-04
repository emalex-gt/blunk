import { PaginationLink, reportCard, reportContent, reportPrimary, ReportTableFooter, reportTableHeader } from '@/Components/ReportLayout';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import PaymentForm, { creditInput, PaymentPrintLink, type PaymentCustomer, type PaymentFormData } from './PaymentForm';

type Account = {
    id: number;
    credit_limit: number | string | null;
    current_balance: number | string;
    is_blocked: boolean;
    movements_max_created_at: string | null;
    visible_zero_balance_reason: 'settled' | 'cancelled' | 'undetermined' | null;
    customer: { id: number; name: string; doc_number: string | null };
};

type PageData = { data: Account[]; total: number; links: PaginationLink[] };

export default function Accounts({ accounts, filters, payment_form }: { accounts: PageData; filters: { search?: string; status?: string; balanceStatus?: string; minBalance?: number | null }; payment_form: PaymentFormData | null }) {
    const page = usePage();
    const country = (page.props.business as { country?: string } | null)?.country ?? 'GT';
    const permissions = ((page.props.auth as { permissions?: string[] })?.permissions ?? []);
    const canReadStatement = permissions.includes('credits.statement.view');
    const canViewPayments = permissions.includes('credits.payments.view');
    const canPrint = canViewPayments || permissions.includes('credits.print');
    const features = page.props.features as { enable_credit_reservations?: boolean } | undefined;
    const [paymentCustomer, setPaymentCustomer] = useState<PaymentCustomer>();
    const [search, setSearch] = useState(filters.search ?? '');
    const [status, setStatus] = useState(filters.status ?? 'all');
    const [balanceStatus, setBalanceStatus] = useState(filters.balanceStatus ?? 'pending');
    const [minBalance, setMinBalance] = useState(filters.minBalance?.toString() ?? '');

    function submit(event: FormEvent) {
        event.preventDefault();
        router.get(route('credits.accounts.index'), { customer_search: search, status, balance_status: balanceStatus, min_balance: minBalance }, { preserveState: true, replace: true });
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">Cuentas por cobrar</h2>}>
            <Head title="Cuentas por cobrar" />
            {payment_form && paymentCustomer && <PaymentForm config={payment_form} country={country} customer={paymentCustomer} onClose={() => setPaymentCustomer(undefined)} />}
            <div className={reportContent}>
                <div className="flex flex-wrap gap-2">
                    {features?.enable_credit_reservations && permissions.includes('credits.view') && <Link href={route('credits.index')} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700">Reservas pendientes</Link>}
                    {canViewPayments && <Link href={route('credits.payments.index')} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700">Ver abonos</Link>}
                    <PaymentPrintLink allowed={canPrint} />
                </div>
                <form onSubmit={submit} className={`${reportCard} grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-[1fr_repeat(3,minmax(0,180px))_auto]`}>
                    <input value={search} onChange={(event) => setSearch(event.target.value)} aria-label="Cliente o NIT" placeholder="Buscar cliente / NIT" className={creditInput} />
                    <select aria-label="Situación del saldo" value={balanceStatus} onChange={(event) => setBalanceStatus(event.target.value)} className={creditInput}>
                        <option value="pending">Con saldo pendiente</option><option value="zero">Sin saldo / Liquidadas</option><option value="all">Todas las cuentas</option>
                    </select>
                    <select aria-label="Estado de la cuenta" value={status} onChange={(event) => setStatus(event.target.value)} className={creditInput}>
                        <option value="all">Activas y bloqueadas</option><option value="active">Activas</option><option value="blocked">Bloqueadas</option>
                    </select>
                    <input type="number" min="0" step="0.01" value={minBalance} onChange={(event) => setMinBalance(event.target.value)} aria-label="Saldo mínimo" placeholder="Saldo mínimo" className={creditInput} />
                    <button className={reportPrimary}>Filtrar</button>
                </form>
                <section className={`${reportCard} overflow-hidden`}>
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-sm">
                            <thead className={reportTableHeader}><tr><th className="px-4 py-3">Cliente</th><th className="px-4 py-3">NIT</th><th className="px-4 py-3 text-right">Saldo global</th><th className="px-4 py-3 text-right">Límite</th><th className="px-4 py-3 text-right">Disponible</th><th className="px-4 py-3">Estado</th><th className="px-4 py-3">Último movimiento</th><th className="px-4 py-3 text-right">Acciones</th></tr></thead>
                            <tbody className="divide-y divide-slate-100">
                                {accounts.data.map((account) => {
                                    const limit = account.credit_limit === null ? null : Number(account.credit_limit);
                                    const balance = Number(account.current_balance);
                                    const zeroReason = {
                                        settled: 'Liquidada por abono',
                                        cancelled: 'Sin saldo por anulación',
                                        undetermined: 'Sin saldo',
                                    };
                                    return <tr key={account.id}>
                                        <td className="px-4 py-3 font-semibold text-slate-900">{account.customer.name}</td>
                                        <td className="px-4 py-3">{account.customer.doc_number ?? '-'}</td>
                                        <td className="px-4 py-3 text-right font-semibold">
                                            {formatCurrency(balance, country)}
                                            {balance === 0 && <div className="text-xs font-normal text-slate-500">{account.visible_zero_balance_reason ? zeroReason[account.visible_zero_balance_reason] : 'Sin movimientos visibles'}</div>}
                                        </td>
                                        <td className="px-4 py-3 text-right">{limit === null ? 'Sin límite' : formatCurrency(limit, country)}</td>
                                        <td className="px-4 py-3 text-right">{limit === null ? '-' : formatCurrency(Math.max(0, limit - balance), country)}</td>
                                        <td className="px-4 py-3">{account.is_blocked ? 'Bloqueada' : 'Activa'}</td>
                                        <td className="px-4 py-3 text-slate-500">{account.movements_max_created_at ? new Date(account.movements_max_created_at).toLocaleString() : '-'}</td>
                                        <td className="px-4 py-3 text-right"><div className="flex flex-col items-end gap-1">
                                            {canReadStatement && <Link href={route('credits.accounts.statement', { customer: account.customer.id, return_to: page.url })} className="font-semibold text-orange-700">Estado de cuenta</Link>}
                                            {payment_form && balance > 0 && <button type="button" onClick={() => setPaymentCustomer({ ...account.customer, current_balance: account.current_balance })} className="font-semibold text-orange-700">Registrar abono</button>}
                                        </div></td>
                                    </tr>;
                                })}
                                {accounts.data.length === 0 && <tr><td colSpan={8} className="px-4 py-12 text-center text-slate-500">No hay cuentas para los filtros seleccionados.</td></tr>}
                            </tbody>
                        </table>
                    </div>
                    <ReportTableFooter links={accounts.links} total={accounts.total} preserveState />
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
