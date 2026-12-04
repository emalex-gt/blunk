import Modal from '@/Components/Modal';
import { reportCard, reportContent, reportPrimary, reportSecondary, ReportTableFooter, reportTableHeader } from '@/Components/ReportLayout';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ConfirmationLinks, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { DialogTitle } from '@headlessui/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';

export type Money = string | number | null;
export type Branch = { id: number; name: string };
export type Party = { id: number; name: string };
export type Method = { id: string; label: string };
export type Page<T> = { data: T[]; links: { url: string | null; label: string; active: boolean }[] };
export type Filter = { search?: string; branch_id?: number | string; date_from?: string; date_to?: string; status?: string; charge_status?: string };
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

export const inputClass = 'min-w-0 max-w-full rounded-xl border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100';
export const actionClass = reportSecondary;
export const primaryClass = reportPrimary;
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
        money: (value: Money) => {
            const [, fraction = ''] = String(value ?? '').split('.');
            return formatCurrency(value, business?.country ?? 'GT', Math.max(2, fraction.replace(/0+$/, '').length));
        },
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

export function PayablesLayout({ title, actions, children }: { title: string; actions?: ReactNode; children: ReactNode }) {
    const { can, error, success } = usePayables();
    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">{title}</h2>}>
            <Head title={title} />
            <main className={reportContent}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <nav className="flex flex-wrap gap-2" aria-label="Cuentas por pagar">
                        {([
                            ['view', 'supplier-payables.index', 'Proveedores'],
                            ['view', 'supplier-payables.payments.index', 'Ver abonos'],
                            ['reports', 'supplier-payables.reports.aging', 'Antigüedad de saldos'],
                        ] as const).filter(([permission]) => can(permission)).map(([, name, label]) => (
                            <Link key={name} className={route().current(name) ? 'rounded-lg bg-orange-50 px-3 py-2 text-sm font-semibold text-orange-900' : actionClass}
                                aria-current={route().current(name) ? 'page' : undefined} href={route(name)}>{label}</Link>
                        ))}
                    </nav>
                    {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
                </div>
                {error && <p role="alert" className="rounded-lg bg-red-50 px-4 py-2 text-sm text-red-800">{error}</p>}
                {success && <p role="status" className="rounded-lg bg-emerald-50 px-4 py-2 text-sm text-emerald-800">{success}</p>}
                {children}
            </main>
        </AuthenticatedLayout>
    );
}

export function Summary({ metrics }: { metrics: { label: string; value: string }[] }) {
    return (
        <dl className="grid grid-cols-2 gap-x-5 gap-y-3 rounded-xl border border-slate-200 bg-white px-4 py-3 sm:flex sm:flex-wrap sm:justify-between">
            {metrics.map(({ label, value }) => (
                <div key={label}>
                    <dt className="text-xs font-medium text-slate-600">{label}</dt>
                    <dd className="mt-0.5 text-lg font-semibold tabular-nums text-slate-900">{value}</dd>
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
        <section className={`${reportCard} overflow-hidden`}>
            {title && <h3 className="px-5 py-4 text-xl font-semibold text-slate-950">{title}</h3>}
            <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-200 text-left text-sm">
                    <thead className={reportTableHeader}>
                        <tr>{headers.map(header => <th key={header} scope="col" className="px-4 py-3">{header}</th>)}</tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {rows.map(row => <tr key={row.id} className="transition-colors hover:bg-orange-50/30">{row.cells.map((cell, index) => <td key={index} className="px-4 py-3 align-top">{cell}</td>)}</tr>)}
                        {!rows.length && <tr><td colSpan={headers.length} className="px-4 py-12 text-center text-slate-500">No hay registros para los filtros seleccionados.</td></tr>}
                    </tbody>
                </table>
            </div>
            {links && <ReportTableFooter links={links} />}
        </section>
    );
}

export function Filters({ action, filters, branches, search, dates, statuses, context = {}, children }: {
    action: string; filters: Filter; branches?: Branch[]; search?: string; dates?: boolean; statuses?: boolean;
    context?: Record<string, string>; children?: ReactNode;
}) {
    function apply(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget).entries());
        router.get(action, { ...context, ...Object.fromEntries(Object.entries(fields).filter(([, value]) => typeof value === 'string' && value !== '')) }, { preserveScroll: true });
    }
    return (
        <form onSubmit={apply} className={`${reportCard} flex flex-wrap items-center gap-3 p-5`}>
            {search && <input name="search" type="search" aria-label={search} placeholder={search} defaultValue={filters.search} className={`${inputClass} min-w-0 grow sm:max-w-64`} />}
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
            <Link href={action} data={context} preserveScroll className={actionClass}>Limpiar</Link>
        </form>
    );
}

export function ReasonAction({ url, label }: { url: string; label: string }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '', idempotency_key: makeOperationKey('supplier-action') });

    return (
        <>
            <button type="button" onClick={() => { form.clearErrors(); setOpen(true); }} className="text-sm font-semibold text-red-700 hover:underline">{label}</button>
            <Modal show={open} onClose={() => setOpen(false)} closeable={!form.processing} maxWidth="md">
                <form className="space-y-4 p-5" onSubmit={event => {
                    event.preventDefault();
                    form.post(url, { preserveScroll: true, onSuccess: () => {
                        form.setData({ reason: '', idempotency_key: makeOperationKey('supplier-action') });
                        setOpen(false);
                    } });
                }}>
                    <DialogTitle className="text-lg font-semibold text-slate-900">{label}</DialogTitle>
                    <label className="block text-sm font-medium">Motivo
                        <textarea value={form.data.reason} onChange={event => form.setData('reason', event.target.value)}
                            className={`${inputClass} mt-1 w-full`} required minLength={3} maxLength={2000} />
                    </label>
                    <FormErrors errors={form.errors} />
                    <div className="flex flex-wrap justify-end gap-2">
                        <button type="button" className={actionClass} onClick={() => setOpen(false)} disabled={form.processing}>Cancelar</button>
                        <button className={primaryClass} disabled={form.processing}>{form.processing ? 'Procesando…' : 'Confirmar'}</button>
                    </div>
                </form>
            </Modal>
        </>
    );
}

export function FormErrors({ errors }: { errors: Record<string, string> }) {
    return Object.keys(errors).length > 0 && (
        <ul role="alert" className="space-y-1 rounded-lg bg-red-50 p-3 text-sm text-red-800">
            {Object.entries(errors).map(([field, error]) => <li key={field}>{error}</li>)}
        </ul>
    );
}

export function PaymentsTable({ payments, activeBranch, timezone, methods, confirmations, global = false }: {
    payments: Page<Payment>; activeBranch: Branch; timezone: string; methods: Method[]; confirmations: ConfirmationMap; global?: boolean;
}) {
    const { can, enabled, money } = usePayables();
    const returnTo = usePage().url;
    return (
        <Table title="Abonos y anticipos" links={payments.links} headers={['Abono', ...(global ? ['Proveedor'] : []), 'Método y estado', 'Importe', 'Aplicaciones visibles', 'Acciones']}
            rows={payments.data.map(payment => ({
                id: payment.id,
                cells: [
                    <div><strong>{payment.payment_number ? `AP-${payment.payment_number}` : 'Abono histórico'}</strong><p>{localDate(payment.occurred_at, timezone)}</p><p className="text-slate-500">{payment.branch?.name ?? '—'} · {payment.created_by?.name ?? 'Usuario desconocido'}</p></div>,
                    ...(global ? [payment.supplier && <Link className={linkClass} href={route('supplier-payables.statement', {
                        supplier: payment.supplier.id, tab: 'payments', return_to: returnTo,
                    })}>{payment.supplier.name}</Link>] : []),
                    <div>
                        <p>{methods.find(method => method.id === (payment.method === 'bank_transfer' ? 'transfer' : payment.method))?.label ?? payment.method}</p>
                        <p className={payment.status === 'cancelled' ? 'font-medium text-red-700' : 'font-medium text-emerald-700'}>{payment.status === 'cancelled' ? 'Anulado' : 'Aplicado'}</p>
                        {payment.reference && <p className="text-slate-500">{payment.reference}</p>}
                        {payment.notes && <p className="whitespace-pre-wrap text-slate-500">{payment.notes}</p>}
                        {payment.cancellation_reason && <p className="text-slate-500">{payment.cancellation_reason}</p>}
                        <ConfirmationLinks records={confirmations[payment.id]} returnTo={returnTo} />
                    </div>,
                    <div><strong>{money(payment.amount)}</strong>
                        {Number(payment.advance_amount) > 0 && <p>Anticipo disponible {money(payment.advance_remaining)}</p>}
                        {Number(payment.unallocated_amount) > 0 && <p>Sin aplicar {money(payment.unallocated_amount)}</p>}
                    </div>,
                    payment.allocations?.length ? <details>
                        <summary className={`cursor-pointer ${linkClass}`}>Ver aplicaciones ({payment.allocations.length})</summary>
                        <ul className="mt-1 space-y-1">{payment.allocations.map(allocation => (
                            <li key={allocation.id}>{allocation.charge && <Link className={linkClass} href={route('supplier-payables.charges.show', { charge: allocation.charge.id, return_to: returnTo })}>
                                C-{allocation.charge.purchase?.business_number ?? allocation.charge.purchase?.id}
                            </Link>} · {money(allocation.amount)}{allocation.reversed_at && ' · Revertida'}</li>
                        ))}</ul>
                    </details> : '—',
                    <div className="flex flex-col items-start gap-2">
                        <a className={linkClass} href={route('supplier-payables.payments.print', payment.id)} target="_blank" rel="noreferrer">Imprimir comprobante</a>
                        {enabled && can('cancel') && payment.status !== 'cancelled' && payment.branch_id === activeBranch.id &&
                            <ReasonAction url={route('supplier-payables.payments.cancel', payment.id)} label="Anular abono" />}
                    </div>,
                ],
            }))} />
    );
}
