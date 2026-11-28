import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ConfirmationLinks, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';

export type Money = string | number | null;
export type Branch = { id: number; name: string };
export type Party = { id: number; name: string };
export type Method = { id: string; label: string };
export type Page<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[] };
export type Filter = { search?: string; branch_id?: number | string; date_from?: string; date_to?: string; status?: string };
export type Allocation = { id: number; amount: Money; kind: string; reversed_at: string | null; charge?: {
    id: number; purchase?: { id: number; business_number: number | null } | null;
} | null; payment?: { id: number; payment_number: number | null; occurred_at: string | null; status: string } | null };
export type Payment = {
    id: number; payment_number: number | null; branch_id: number | null; supplier?: Party | null; branch?: Branch | null; created_by?: Party | null;
    amount: Money; method: string; status: string; occurred_at: string | null; reference: string | null; notes: string | null; cancellation_reason?: string | null;
    advance_amount: Money; advance_remaining: Money; unallocated_amount: Money; allocations?: Allocation[];
};
export type Charge = {
    id: number; amount: Money; outstanding: Money; status: string; occurred_at: string | null; due_date: string | null; branch?: Branch | null;
    purchase?: { id: number; business_number: number | null; supplier_invoice_number: string | null } | null;
};
export type ConfirmationMap = Record<number, ConfirmationRows>;

export const inputClass = 'rounded-lg border-slate-300 px-3 py-2 text-sm';
export const actionClass = 'rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700';
export const primaryClass = 'rounded-lg bg-orange-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50';
export const linkClass = 'font-semibold text-orange-700 hover:underline';

export const chargeStates: Record<string, string> = { pending: 'Pendiente', partial: 'Parcial', paid: 'Pagada', cancelled: 'Anulada' };
export const movementNames: Record<string, string> = {
    charge: 'Compra a crédito', payment: 'Abono', adjustment: 'Ajuste', adjustment_reversal: 'Reversión de ajuste',
    payment_cancellation: 'Anulación de abono', charge_cancellation: 'Anulación de compra',
};

export function usePayables() {
    const { auth, business, errors, features, flash } = usePage().props as {
        auth: { permissions?: string[]; user?: { is_super_admin?: boolean } };
        business?: { country?: string } | null;
        features?: { supplier_payables_enabled?: boolean };
        errors?: Record<string, string>;
        flash?: { success?: string | null };
    };

    return {
        can: (permission: string) => Boolean(auth.user?.is_super_admin) || (auth.permissions ?? []).includes(`supplier_payables.${permission}`),
        money: (value: Money) => formatCurrency(value, business?.country ?? 'GT', /\.\d{2}\d*[1-9]/.test(String(value ?? '')) ? 5 : 2),
        enabled: Boolean(features?.supplier_payables_enabled),
        error: Object.values(errors ?? {})[0],
        success: flash?.success,
    };
}

export function localDate(value: string | null, timezone: string) {
    return value ? new Date(value).toLocaleString('es', { dateStyle: 'short', timeStyle: 'short', timeZone: timezone }) : '—';
}

export function dueDate(value: string | null) {
    if (!value) return 'Sin vencimiento';
    const [year, month, day] = value.slice(0, 10).split('-');
    return `${day}/${month}/${year}`;
}

export function PayablesLayout({ title, children }: { title: string; children: ReactNode }) {
    const { can, enabled, error, success } = usePayables();
    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">{title}</h2>}>
            <Head title={title} />
            <main className="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6 lg:px-8">
                <nav className="flex flex-wrap gap-2" aria-label="Cuentas por pagar">
                    {enabled && can('view') && <Link className={actionClass} href={route('supplier-payables.index')}>Proveedores</Link>}
                    {enabled && can('view') && <Link className={actionClass} href={route('supplier-payables.payments.index')}>Historial de abonos</Link>}
                    {enabled && can('reports') && <Link className={actionClass} href={route('supplier-payables.reports.aging')}>Antigüedad de saldos</Link>}
                    {can('configure') && <Link className={actionClass} href={route('supplier-payables.settings')}>Configuración</Link>}
                </nav>
                {error && <p role="alert" className="rounded-lg bg-red-50 px-4 py-2 text-sm text-red-800">{error}</p>}
                {success && <p role="status" className="rounded-lg bg-emerald-50 px-4 py-2 text-sm text-emerald-800">{success}</p>}
                {children}
            </main>
        </AuthenticatedLayout>
    );
}

export function Summary({ metrics }: { metrics: { label: string; value: string }[] }) {
    return (
        <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            {metrics.map(({ label, value }) => (
                <div key={label} className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                    <dt className="text-sm text-slate-600">{label}</dt>
                    <dd className="mt-1 text-xl font-semibold text-slate-900">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

export function Table({ title, headers, rows, links }: {
    title?: string; headers: string[]; rows: { id: number; cells: ReactNode[] }[];
    links?: Page<unknown>['links'];
}) {
    return (
        <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            {title && <h3 className="px-4 pt-4 text-base font-semibold text-slate-900">{title}</h3>}
            <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead className="bg-slate-50 text-xs font-semibold uppercase text-slate-600">
                        <tr>{headers.map(header => <th key={header} scope="col" className="px-4 py-3">{header}</th>)}</tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {rows.map(row => <tr key={row.id}>{row.cells.map((cell, index) => <td key={index} className="px-4 py-3 align-top">{cell}</td>)}</tr>)}
                        {!rows.length && <tr><td colSpan={headers.length} className="px-4 py-8 text-center text-slate-500">No hay registros para los filtros seleccionados.</td></tr>}
                    </tbody>
                </table>
            </div>
            {links && links.length > 3 && <nav className="flex flex-wrap gap-2 border-t p-4" aria-label="Paginación">
                {links.map((link, index) => link.url && (
                    <Link key={index} href={link.url} preserveScroll className={link.active ? primaryClass : actionClass}
                        aria-current={link.active ? 'page' : undefined} dangerouslySetInnerHTML={{ __html: link.label }} />
                ))}
            </nav>}
        </section>
    );
}

export function Filters({ action, filters, branches, search, dates, statuses, children }: {
    action: string; filters: Filter; branches?: Branch[]; search?: boolean; dates?: boolean; statuses?: boolean; children?: ReactNode;
}) {
    function apply(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget).entries());
        router.get(action, Object.fromEntries(Object.entries(fields).filter(([, value]) => value !== '')), { preserveScroll: true });
    }
    return (
        <form onSubmit={apply} className="flex flex-wrap gap-2 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            {search && <input name="search" aria-label="Proveedor" placeholder="Buscar proveedor" defaultValue={filters.search} className={inputClass} />}
            {branches && <select name="branch_id" aria-label="Sucursal" defaultValue={filters.branch_id ?? ''} className={inputClass}>
                <option value="">Sucursales autorizadas</option>
                {branches.map(branch => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
            </select>}
            {dates && <>
                <input type="date" name="date_from" aria-label="Desde" defaultValue={filters.date_from} className={inputClass} />
                <input type="date" name="date_to" aria-label="Hasta" defaultValue={filters.date_to} className={inputClass} />
            </>}
            {statuses && <select name="status" aria-label="Estado" defaultValue={filters.status ?? ''} className={inputClass}>
                <option value="">Todos los estados</option><option value="completed">Aplicados</option><option value="cancelled">Anulados</option>
            </select>}
            {children}
            <button className={primaryClass}>Filtrar</button>
        </form>
    );
}

export function ReasonAction({ url, label }: { url: string; label: string }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '', idempotency_key: makeOperationKey('supplier-action') });
    if (!open) return <button type="button" onClick={() => setOpen(true)} className="text-sm font-semibold text-red-700">{label}</button>;

    return (
        <form onSubmit={event => {
            event.preventDefault();
            form.post(url, { preserveScroll: true, onSuccess: () => setOpen(false) });
        }} className="min-w-52 space-y-2 rounded-lg border border-red-100 bg-red-50 p-2">
            <label className="block text-xs font-semibold text-red-900">{label}
                <input value={form.data.reason} onChange={event => form.setData('reason', event.target.value)}
                    className={`${inputClass} mt-1 w-full`} placeholder="Motivo" required minLength={3} maxLength={2000} />
            </label>
            <div className="flex flex-wrap gap-2">
                <button className={primaryClass} disabled={form.processing}>Confirmar</button>
                <button type="button" className={actionClass} onClick={() => setOpen(false)}>Volver</button>
            </div>
        </form>
    );
}

export function PaymentsTable({ payments, activeBranch, timezone, methods, confirmations, global = false }: {
    payments: Page<Payment>; activeBranch: Branch; timezone: string; methods: Method[]; confirmations: ConfirmationMap; global?: boolean;
}) {
    const { can, money } = usePayables();
    return (
        <Table title="Abonos y anticipos" links={payments.links} headers={['Abono', ...(global ? ['Proveedor'] : []), 'Método y estado', 'Importe', 'Aplicaciones visibles', 'Acciones']}
            rows={payments.data.map(payment => ({
                id: payment.id,
                cells: [
                    <div><strong>{payment.payment_number ? `AP-${payment.payment_number}` : 'Abono histórico'}</strong><p>{localDate(payment.occurred_at, timezone)}</p><p className="text-slate-500">{payment.branch?.name ?? '—'} · {payment.created_by?.name ?? 'Usuario desconocido'}</p></div>,
                    ...(global ? [payment.supplier && <Link className={linkClass} href={route('supplier-payables.statement', payment.supplier.id)}>{payment.supplier.name}</Link>] : []),
                    <div>
                        <p>{methods.find(method => method.id === payment.method)?.label ?? payment.method}</p>
                        <p>{payment.status === 'cancelled' ? 'Anulado' : 'Aplicado'}</p>
                        {payment.reference && <p className="text-slate-500">{payment.reference}</p>}
                        {payment.notes && <p className="whitespace-pre-wrap text-slate-500">{payment.notes}</p>}
                        {payment.cancellation_reason && <p className="text-slate-500">{payment.cancellation_reason}</p>}
                        <ConfirmationLinks records={confirmations[payment.id]} />
                    </div>,
                    <div><strong>{money(payment.amount)}</strong>
                        {Number(payment.advance_amount) > 0 && <p>Anticipo disponible {money(payment.advance_remaining)}</p>}
                        {Number(payment.unallocated_amount) > 0 && <p>Sin aplicar {money(payment.unallocated_amount)}</p>}
                    </div>,
                    <ul className="space-y-1">{payment.allocations?.map(allocation => (
                        <li key={allocation.id}><Link className={linkClass} href={route('supplier-payables.charges.show', allocation.charge?.id)}>
                            C-{allocation.charge?.purchase?.business_number ?? allocation.charge?.purchase?.id}
                        </Link> · {money(allocation.amount)}{allocation.reversed_at && ' · Revertida'}</li>
                    ))}{!payment.allocations?.length && <li className="text-slate-500">—</li>}</ul>,
                    <div className="flex flex-col items-start gap-2">
                        <a className={linkClass} href={route('supplier-payables.payments.print', payment.id)} target="_blank" rel="noreferrer">Comprobante</a>
                        {can('cancel') && payment.status !== 'cancelled' && payment.branch_id === activeBranch.id &&
                            <ReasonAction url={route('supplier-payables.payments.cancel', payment.id)} label="Anular abono" />}
                    </div>,
                ],
            }))} />
    );
}
