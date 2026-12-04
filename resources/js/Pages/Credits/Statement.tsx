import Modal from '@/Components/Modal';
import { reportCard, reportContent, ReportTableFooter, reportTableHeader } from '@/Components/ReportLayout';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ConfirmationLinks, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import { formatCurrency } from '@/utils/currency';
import { formatQuantity } from '@/utils/quantity';
import { DialogTitle } from '@headlessui/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import AdjustmentForm, { type Adjustment } from './AdjustmentForm';
import PaymentForm, { creditInput, creditPrimary, creditSecondary, PaymentPrintLink, type PaymentFormData } from './PaymentForm';

type Money = string | number;
type Movement = {
    id: number; type: string; created_at: string; description: string | null; direction: 'debit' | 'credit'; amount: Money;
    balance_after: Money; notes?: string | null; sale?: {
        id: number; business_number: number | null; document_type: string | null; electronic_document_id: number | null; fel_uuid: string | null;
    } | null;
    payment?: { id: number; payment_number: number } | null; created_by?: { name: string } | null;
};
type NotebookRow = {
    kind: 'heading' | 'product' | 'sale' | 'movement'; movement_id: number; date: string; quantity: Money | null;
    description: string; unit_price: Money | null; total: Money | null; balance: Money | null;
};
type PendingCheck = { id: number; payment_number: number; amount: Money; reference: string | null; created_at: string };
type LinkPage = { url: string | null; label: string; active: boolean };
type PageData<T> = { data: T[]; links: LinkPage[] };
type Account = { current_balance: Money; credit_limit: Money | null; is_blocked: boolean; notes?: string | null };
type Customer = { id: number; name: string; doc_number: string | null };
type StatementProps = {
    customer: Customer; account: Account; movements: PageData<Movement>; adjustments: PageData<Adjustment> | null;
    pendingChecks: { data: PendingCheck[]; prev_page_url: string | null; next_page_url: string | null };
    filters: { date_from: string; date_to: string }; opening_balance: Money | null; timezone: string;
    statement_view: 'standard' | 'notebook'; branch: { name: string }; return_to?: string | null;
    payment_form: PaymentFormData | null; notebook_rows: NotebookRow[];
    paymentConfirmations?: Record<number, ConfirmationRows>; saleConfirmations?: Record<number, ConfirmationRows>;
};

const actionLink = 'font-semibold text-orange-700 hover:underline';

function Pagination({ links }: { links: LinkPage[] }) {
    if (links.length <= 3) return null;
    return <nav className="flex flex-wrap gap-2 border-t p-3" aria-label="Paginación">
        {links.map((link, index) => link.url && <Link key={index} href={link.url} preserveScroll
            aria-current={link.active ? 'page' : undefined}
            className={`rounded-lg border border-neutral-300 px-3 py-1 text-sm ${link.active ? 'bg-neutral-100 font-bold' : 'bg-white hover:bg-neutral-50'}`}>
            {index === 0 ? 'Anterior' : index === links.length - 1 ? 'Siguiente' : link.label}
        </Link>)}
    </nav>;
}

function CreditSettings({ customer, account, onClose }: { customer: Customer; account: Account; onClose: () => void }) {
    const form = useForm({ credit_limit: account.credit_limit?.toString() ?? '', is_blocked: account.is_blocked, notes: account.notes ?? '' });
    return <Modal show maxWidth="md" closeable={!form.processing} onClose={onClose}>
        <form className="space-y-4 p-5" onSubmit={event => {
            event.preventDefault();
            form.patch(route('credits.accounts.update', customer.id), { preserveScroll: true, onSuccess: onClose });
        }}>
            <DialogTitle className="text-xl font-semibold">Límite de crédito</DialogTitle>
            <label className="block text-sm font-semibold">Límite
                <input type="number" min="0" step="0.01" value={form.data.credit_limit} onChange={event => form.setData('credit_limit', event.target.value)} className={`mt-1 block w-full ${creditInput}`} />
            </label>
            <label className="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" checked={form.data.is_blocked} onChange={event => form.setData('is_blocked', event.target.checked)} /> Bloquear crédito</label>
            <label className="block text-sm font-semibold">Notas
                <textarea value={form.data.notes} maxLength={2000} onChange={event => form.setData('notes', event.target.value)} className={`mt-1 block w-full ${creditInput}`} rows={2} />
            </label>
            {Object.values(form.errors).map(error => <p key={error} role="alert" className="text-sm text-red-700">{error}</p>)}
            <div className="flex justify-end gap-2">
                <button type="button" className={creditSecondary} onClick={onClose} disabled={form.processing}>Cancelar</button>
                <button className={creditPrimary} disabled={form.processing}>Guardar</button>
            </div>
        </form>
    </Modal>;
}

export default function Statement({
    customer, account, movements, adjustments, filters, opening_balance, timezone, statement_view, branch,
    paymentConfirmations, saleConfirmations, pendingChecks, payment_form, notebook_rows, return_to,
}: StatementProps) {
    const page = usePage();
    const country = (page.props.business as { country?: string } | null)?.country ?? 'GT';
    const permissions = (page.props.auth as { permissions?: string[] }).permissions ?? [];
    const features = page.props.features as { enable_credit_sales?: boolean } | undefined;
    const creditEnabled = Boolean(features?.enable_credit_sales);
    const modules = (page.props.enabled_modules as string[] | undefined) ?? [];
    const hasPos = modules.includes('pos');
    const canPrintFel = modules.includes('fel_gt') && permissions.includes('fel.documents.view');
    const canViewPayments = permissions.includes('credits.payments.view');
    const canPrintPayment = canViewPayments || permissions.includes('credits.print');
    const canAdjust = creditEnabled && permissions.includes('credits.balance.adjust');
    const canReverse = creditEnabled && permissions.includes('credits.balance.adjust.reverse');
    const [modal, setModal] = useState<'payment' | 'settings' | 'adjustment' | null>(null);
    const [reversal, setReversal] = useState<Adjustment>();
    const balance = Number(account.current_balance);
    const notebook = statement_view === 'notebook';
    const primaryAction = notebook ? 'rounded-lg border border-neutral-400 bg-neutral-100 px-4 py-2 text-sm font-bold text-neutral-950 hover:bg-neutral-200' : creditPrimary;
    const dateTime = new Intl.DateTimeFormat('es', { dateStyle: 'short', timeStyle: 'short', timeZone: timezone });
    const movementById = new Map(movements.data.map(movement => [movement.id, movement]));
    const amount = (value: Money) => formatCurrency(value, country);
    const filterError = (page.props.errors as { date_from?: string; date_to?: string } | undefined);
    const paging = Object.fromEntries([...new URLSearchParams(page.url.split('?')[1])].filter(([key]) => ['page', 'adjustment_page', 'pending_page'].includes(key)));
    const params = { customer: customer.id, ...filters, ...paging, ...(return_to ? { return_to } : {}) };
    const dated = Boolean(filters.date_from || filters.date_to);
    const documentParams = { customer: customer.id, ...filters, ...(!dated && paging.page ? { page: paging.page } : {}) };

    function filter(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        router.get(route('credits.accounts.statement', customer.id), {
            date_from: fields.get('date_from'), date_to: fields.get('date_to'),
            ...(adjustments ? { tab: 'adjustments' } : {}), ...(return_to ? { return_to } : {}),
        }, { replace: true, preserveScroll: true });
    }

    function documentLinks(movement: Movement) {
        const sale = movement.sale;
        const payment = movement.payment;
        const salePrint = sale && (sale.document_type === 'invoice'
            ? canPrintFel && (sale.fel_uuid || sale.electronic_document_id) && route('sales.fel-document', sale.id)
            : hasPos && permissions.includes('sales.print') && route('sales.receipt', sale.id));
        return <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
            {sale && hasPos && permissions.includes('sales.view') && <Link className={actionLink} href={route('sales.show', { sale: sale.id, return_to: page.url })}>Consultar venta</Link>}
            {salePrint && <a className={actionLink} href={salePrint} target="_blank" rel="noreferrer">Reimprimir venta</a>}
            {payment && canViewPayments && <Link className={actionLink} href={route('credits.payments.show', { payment: payment.id, return_to: page.url })}>{notebook ? 'Ver abono' : 'Consultar abono'}</Link>}
            {payment && canPrintPayment && <a className={actionLink} href={route('credits.payments.print', payment.id)} target="_blank" rel="noreferrer">Reimprimir abono</a>}
            <ConfirmationLinks records={payment ? paymentConfirmations?.[payment.id] : sale ? saleConfirmations?.[sale.id] : undefined} returnTo={page.url} />
        </div>;
    }

    function documentNumber(movement: Movement) {
        if (movement.sale) return `V-${movement.sale.business_number ?? movement.sale.id}`;
        if (movement.payment) return `AB-${movement.payment.payment_number}`;
        return '—';
    }

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">{notebook ? 'Cuaderno de crédito' : 'Estado de cuenta'}</h2>}>
        <Head title={`Estado de cuenta - ${customer.name}`} />
        {modal === 'payment' && payment_form && <PaymentForm config={payment_form} customer={{ ...customer, current_balance: account.current_balance }} country={country} onClose={() => setModal(null)} />}
        {modal === 'settings' && <CreditSettings customer={customer} account={account} onClose={() => setModal(null)} />}
        {modal === 'adjustment' && <AdjustmentForm customerId={customer.id} balance={balance} country={country} onClose={() => setModal(null)} />}
        {reversal && <AdjustmentForm customerId={customer.id} balance={balance} country={country} adjustment={reversal} onClose={() => setReversal(undefined)} />}
        <main className={notebook ? 'mx-auto max-w-7xl space-y-4 px-4 py-6 sm:px-6 lg:px-8' : reportContent}>
            <nav aria-label="Acciones del estado de cuenta" className="flex flex-wrap gap-2 print:hidden">
                {return_to ? <Link className={creditSecondary} href={return_to}>Volver al origen</Link> :
                    permissions.includes('credits.accounts.view') && <Link className={creditSecondary} href={route('credits.accounts.index')}>Cuentas por cobrar</Link>}
                {payment_form && balance > 0 && <button type="button" onClick={() => setModal('payment')} className={primaryAction}>Registrar abono</button>}
                {canAdjust && <button type="button" onClick={() => setModal('adjustment')} className={creditSecondary}>Ajustar saldo manualmente</button>}
                {canViewPayments && <Link className={creditSecondary} href={route('credits.payments.index', { customer_id: customer.id, return_to: page.url })}>Ver abonos</Link>}
                <PaymentPrintLink allowed={canPrintPayment} />
                <details className="relative">
                    <summary className={`${creditSecondary} cursor-pointer`}>Más acciones</summary>
                    <div className="absolute z-10 mt-2 grid min-w-48 gap-1 rounded-lg border bg-white p-2 text-sm shadow-lg">
                        {creditEnabled && permissions.includes('credits.limits.manage') && <button type="button" onClick={() => setModal('settings')} className="rounded p-2 text-left hover:bg-orange-50">Límite de crédito</button>}
                        <a href={route('credits.accounts.statement.csv', documentParams)} className="rounded p-2 hover:bg-neutral-100">Exportar CSV</a>
                        <a href={route('credits.accounts.statement.print', documentParams)} target="_blank" rel="noreferrer" className="rounded p-2 hover:bg-neutral-100">{notebook ? 'Imprimir cuaderno' : 'Imprimir estado de cuenta'}</a>
                    </div>
                </details>
            </nav>
            {notebook ? <div>
                <h1 className="text-lg font-bold uppercase text-neutral-950">Lista de movimientos del cliente {customer.name}</h1>
                <p className="text-xs text-neutral-600">{branch.name} · Los saldos históricos corresponden al saldo global.</p>
                <p className="text-sm text-neutral-800">Saldo pendiente global actual <strong>{amount(balance)}</strong></p>
            </div> : <section className="flex flex-wrap justify-between gap-4 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div><h1 className="text-xl font-semibold">{customer.name}</h1><p className="text-sm text-slate-600">{customer.doc_number ?? 'Sin documento'} · {branch.name}</p></div>
                <dl className="flex flex-wrap gap-5">
                    <div><dt className="text-sm text-slate-600">Saldo pendiente global</dt><dd className="text-lg font-semibold">{amount(balance)}</dd></div>
                    <div><dt className="text-sm text-slate-600">Crédito disponible</dt><dd className="text-lg font-semibold">{account.credit_limit === null ? 'Sin límite' : amount(Math.max(0, Number(account.credit_limit) - balance))}</dd></div>
                </dl>
            </section>}
            {pendingChecks.data.length > 0 && <details className={notebook ? 'border border-neutral-300 bg-white p-3' : 'rounded-xl border border-amber-200 bg-amber-50 p-4'}>
                <summary className={`cursor-pointer text-sm font-semibold ${notebook ? 'text-neutral-900' : 'text-amber-900'}`}>Cheques pendientes de aplicación financiera</summary>
                <ul className={`mt-2 divide-y text-sm ${notebook ? 'divide-neutral-200' : 'divide-amber-200'}`}>
                    {pendingChecks.data.map(check => <li key={check.id} className="flex flex-wrap items-center gap-3 py-2">
                        <strong>AB-{check.payment_number}</strong><span>{dateTime.format(new Date(check.created_at))}</span><span>{amount(check.amount)}</span>
                        {check.reference && <span>{check.reference}</span>}
                        {canViewPayments && <Link className={actionLink} href={route('credits.payments.show', { payment: check.id, return_to: page.url })}>Consultar abono</Link>}
                        {canPrintPayment && <a className={actionLink} href={route('credits.payments.print', check.id)} target="_blank" rel="noreferrer">Reimprimir</a>}
                        <ConfirmationLinks records={paymentConfirmations?.[check.id]} returnTo={page.url} />
                    </li>)}
                </ul>
                <nav className="flex gap-3 text-sm" aria-label="Páginas de cheques pendientes">
                    {pendingChecks.prev_page_url && <Link preserveScroll href={pendingChecks.prev_page_url} className={actionLink}>Anterior</Link>}
                    {pendingChecks.next_page_url && <Link preserveScroll href={pendingChecks.next_page_url} className={actionLink}>Siguiente</Link>}
                </nav>
            </details>}
            <form key={`${filters.date_from}-${filters.date_to}`} onSubmit={filter} className={`flex flex-wrap gap-2 print:hidden ${notebook ? 'rounded-xl border border-slate-200 bg-white p-3 shadow-sm' : `${reportCard} p-5`}`}>
                <input type="date" name="date_from" aria-label="Desde" defaultValue={filters.date_from} className={creditInput} />
                <input type="date" name="date_to" aria-label="Hasta" defaultValue={filters.date_to} className={creditInput} />
                <button className={primaryAction}>Filtrar</button>
                <Link href={route('credits.accounts.statement', { customer: customer.id, ...(adjustments ? { tab: 'adjustments' } : {}), ...(return_to ? { return_to } : {}) })} className={creditSecondary}>Limpiar</Link>
                {(filterError?.date_from || filterError?.date_to) && <p role="alert" className="w-full text-sm text-red-700">{filterError.date_from ?? filterError.date_to}</p>}
            </form>
            <nav aria-label="Secciones del estado de cuenta" className="flex flex-wrap gap-2 print:hidden">
                <Link href={route('credits.accounts.statement', params)} className={adjustments ? creditSecondary : primaryAction}>Movimientos</Link>
                <Link href={route('credits.accounts.statement', { ...params, tab: 'adjustments' })} className={adjustments ? primaryAction : creditSecondary}>Ajustes y reversiones</Link>
            </nav>
            {adjustments ? <section className={notebook ? 'overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm' : `${reportCard} overflow-hidden`}>
                <div className="overflow-x-auto"><table className="min-w-full divide-y text-left text-sm">
                    <thead className={notebook ? 'bg-slate-50 text-xs uppercase text-slate-600' : reportTableHeader}><tr>{['Ajuste', 'Fecha y usuario', 'Motivo', 'Importe', 'Estado', 'Acciones'].map(label => <th scope="col" key={label} className="px-4 py-3">{label}</th>)}</tr></thead>
                    <tbody className="divide-y">{adjustments.data.map(adjustment => <tr key={adjustment.id}>
                        <td className="px-4 py-3 font-semibold">#{adjustment.id}</td>
                        <td className="px-4 py-3">{dateTime.format(new Date(adjustment.created_at))}<p className="text-xs text-slate-500">{adjustment.actor_name ?? 'Usuario desconocido'}</p></td>
                        <td className="px-4 py-3">{adjustment.reason}</td>
                        <td className="px-4 py-3">{adjustment.direction === 'debit' ? '+' : '−'}{amount(adjustment.amount)}</td>
                        <td className="px-4 py-3">{adjustment.reversal_of_id ? `Compensación del #${adjustment.reversal_of_id}` : adjustment.reversed_at ? 'Revertido' : 'Registrado'}</td>
                        <td className="px-4 py-3">{canReverse && !adjustment.reversal_of_id && !adjustment.reversed_at &&
                            <button type="button" className="font-semibold text-red-700" onClick={() => setReversal(adjustment)}>Revertir</button>}</td>
                    </tr>)}
                    {!adjustments.data.length && <tr><td colSpan={6} className="p-8 text-center text-slate-500">No hay ajustes en este período.</td></tr>}</tbody>
                </table></div>
                {notebook ? <Pagination links={adjustments.links} /> : <ReportTableFooter links={adjustments.links} />}
            </section> : notebook ? <section className="border border-neutral-300 bg-white">
                <div className="overflow-x-auto print:overflow-visible">
                    <table className="min-w-full border-collapse text-left text-xs text-neutral-950 [&_td]:border [&_td]:border-neutral-200 [&_td]:px-2 [&_td]:py-1 [&_th]:border [&_th]:border-neutral-300 [&_th]:px-2 [&_th]:py-1">
                        <thead className="bg-neutral-100 print:table-header-group"><tr>
                            {['Fecha', 'Cantidad', 'Descripción', 'Precio', 'Total', 'Saldo'].map((label, index) => <th scope="col" className={index === 0 || index === 2 ? '' : 'text-right'} key={label}>{label}</th>)}
                        </tr></thead>
                        <tbody>
                            {opening_balance !== null && <tr><td colSpan={5}><strong>Saldo de arrastre</strong> · Último saldo global registrado en esta sucursal antes del bloque</td><td className="text-right font-semibold tabular-nums">{amount(opening_balance)}</td></tr>}
                            {notebook_rows.map((row, index) => {
                                const movement = movementById.get(row.movement_id);
                                if (row.kind === 'heading') return <tr key={index} className="bg-neutral-100 [break-after:avoid]">
                                    <th className="whitespace-nowrap" colSpan={6}>{row.description} · {row.date}</th>
                                </tr>;
                                return <tr key={index} className={row.kind === 'sale' ? 'font-semibold [break-inside:avoid]' : '[break-inside:avoid]'}>
                                    <td className="whitespace-nowrap">{row.date}</td>
                                    <td className="text-right tabular-nums">{row.quantity !== null && formatQuantity(row.quantity)}</td>
                                    <td>{row.description}
                                        {row.kind !== 'product' && movement && <div className="print:hidden [&_a]:!bg-transparent [&_a]:!text-neutral-800">{documentLinks(movement)}</div>}
                                    </td>
                                    <td className="whitespace-nowrap text-right tabular-nums">{row.unit_price !== null && amount(row.unit_price)}</td>
                                    <td className="whitespace-nowrap text-right tabular-nums">{row.total !== null && amount(row.total)}</td>
                                    <td className="whitespace-nowrap text-right tabular-nums">{row.balance !== null && amount(row.balance)}</td>
                                </tr>;
                            })}
                            {!notebook_rows.length && <tr><td colSpan={6} className="text-center text-neutral-600">No hay movimientos en este período.</td></tr>}
                        </tbody>
                    </table>
                </div>
                <div className="print:hidden"><Pagination links={movements.links} /></div>
            </section> : <section className={`${reportCard} overflow-hidden`}>
                <div className="border-b bg-slate-50 px-4 py-3 text-sm text-slate-700">
                    {opening_balance === null ? 'Sin movimientos previos visibles en esta sucursal' : <>Saldo de arrastre · Último saldo global registrado en esta sucursal antes del bloque · <strong>{amount(opening_balance)}</strong></>}
                </div>
                <div className="overflow-x-auto"><table className="min-w-full divide-y text-left text-sm">
                    <thead className={reportTableHeader}><tr>{['Fecha', 'Documento y descripción', 'Cargo', 'Abono', 'Saldo global', 'Usuario'].map((label, index) => <th scope="col" className={`px-4 py-3 ${index >= 2 && index <= 4 ? 'text-right' : ''}`} key={label}>{label}</th>)}</tr></thead>
                    <tbody className="divide-y">{movements.data.map(movement => <tr key={movement.id}>
                        <td className="whitespace-nowrap px-4 py-3">{dateTime.format(new Date(movement.created_at))}</td>
                        <td className="px-4 py-3"><strong>{documentNumber(movement)}</strong> · {movement.description}
                            {movement.notes && <p className="text-xs text-slate-500">{movement.notes}</p>}{documentLinks(movement)}</td>
                        <td className="whitespace-nowrap px-4 py-3 text-right tabular-nums">{movement.direction === 'debit' ? amount(movement.amount) : '—'}</td>
                        <td className="whitespace-nowrap px-4 py-3 text-right tabular-nums">{movement.direction === 'credit' ? amount(movement.amount) : '—'}</td>
                        <td className="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums">{amount(movement.balance_after)}</td>
                        <td className="px-4 py-3">{movement.created_by?.name ?? '—'}</td>
                    </tr>)}</tbody>
                </table></div>
                {!movements.data.length && <p className="p-8 text-center text-sm text-slate-500">No hay movimientos en este período.</p>}
                <ReportTableFooter links={movements.links} />
            </section>}
        </main>
    </AuthenticatedLayout>;
}
