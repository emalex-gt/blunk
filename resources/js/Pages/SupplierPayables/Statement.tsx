import Modal from '@/Components/Modal';
import { makeOperationKey } from '@/lib/idempotency';
import { DialogTitle } from '@headlessui/react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import {
    actionClass, chargeStates, dueDate, Filters, FormErrors, inputClass, linkClass, localDate, movementNames, PayablesLayout,
    PaymentsTable, primaryClass, ReasonAction, Summary, Table, usePayables,
    type Branch, type Charge, type ConfirmationMap, type Filter, type Method, type Money, type Page, type Party, type Payment,
} from './Shared';

type Movement = {
    id: number; type: string; amount: Money; balance_after: Money; occurred_at: string | null; branch_id: number | null;
    branch?: Branch | null; created_by?: Party | null; reason?: string | null; is_reversed: boolean; reversal_of_id: number | null;
    purchase?: { id: number; business_number: number | null } | null; payment?: { id: number; payment_number: number | null } | null;
};
const tabNames = { charges: 'Compras', payments: 'Abonos', movements: 'Movimientos', adjustments: 'Ajustes' };
type Tab = keyof typeof tabNames;
type Operation = 'payment' | 'advance' | 'adjustment';

type StatementProps = {
    supplier: Party; activeBranch: Branch; branches: Branch[]; filters: Filter; timezone: string;
    tab: Tab; returnUrl: string | null; hasOpenCash: boolean;
    summary: { current_balance: Money; purchase_debt: Money; overdue: Money; due_soon: Money; advance_remaining: Money; unallocated: Money };
    charges: Page<Charge>; payments: Page<Payment>; movements: Page<Movement>;
    paymentMethods: Method[]; confirmationLinks: ConfirmationMap;
};

export default function Statement({
    supplier, activeBranch, branches, filters, timezone, tab, returnUrl, hasOpenCash,
    summary, charges, payments, movements, paymentMethods, confirmationLinks,
}: StatementProps) {
    const { can, enabled, money } = usePayables();
    const pageUrl = usePage().url;
    const [operation, setOperation] = useState<Operation | null>(null);
    const canPay = enabled && can('pay');
    const canAdvance = enabled && can('advance');
    const canAdjust = enabled && can('adjust');
    const statementUrl = route('supplier-payables.statement', supplier.id);
    const defaultMethod = paymentMethods.find(method => method.id !== 'cash' || hasOpenCash)?.id ?? '';
    const payment = useForm({
        amount: '', payment_method: defaultMethod, reference: '', notes: '',
        kind: 'payment' as 'payment' | 'advance', idempotency_key: makeOperationKey('supplier-payment'),
    });
    const adjustment = useForm({ direction: 'debit', amount: '', reason: '', idempotency_key: makeOperationKey('supplier-adjustment') });

    function openPayment(kind: 'payment' | 'advance') {
        if (payment.data.kind !== kind) {
            payment.setData({ ...payment.data, kind, amount: '', idempotency_key: makeOperationKey('supplier-payment') });
        }
        payment.clearErrors();
        setOperation(kind);
    }

    useEffect(() => {
        const url = new URL(pageUrl, 'https://local.invalid');
        if (url.searchParams.get('action') !== 'payment') return;
        if (canPay) openPayment('payment');
        url.searchParams.delete('action');
        router.replace({ url: url.pathname + url.search, preserveState: true, preserveScroll: true });
    }, [canPay, pageUrl]);

    function tabUrl(nextTab: Tab) {
        const url = new URL(pageUrl, 'https://local.invalid');
        url.searchParams.delete('action');
        url.searchParams.set('tab', nextTab);
        return url.pathname + url.search;
    }

    const printFilters = { branch_id: filters.branch_id, date_from: filters.date_from, date_to: filters.date_to };
    const pending = Number(summary.current_balance) > 0 ? summary.current_balance : 0;
    const balanceCredit = Number(summary.current_balance) < 0 ? String(summary.current_balance).replace(/^-/, '') : 0;
    const showingAdjustments = tab === 'adjustments';
    const cashMethod = payment.data.payment_method === 'cash';

    return <PayablesLayout title={supplier.name} actions={<>
        <Link href={returnUrl ?? route('supplier-payables.index')} className={actionClass} preserveScroll>
            {returnUrl ? 'Volver al listado de origen' : 'Volver a proveedores'}
        </Link>
        <a className={actionClass} target="_blank" rel="noreferrer" href={route('supplier-payables.statement.print', { supplier: supplier.id, ...printFilters })}>Imprimir</a>
        {can('export') && <a className={actionClass} href={route('supplier-payables.statement.csv', { supplier: supplier.id, ...printFilters })}>Exportar CSV</a>}
        {canPay && <button className={primaryClass} type="button" onClick={() => openPayment('payment')}>Registrar abono</button>}
    </>}>
        <section className="space-y-2" aria-label="Resumen de la cuenta">
            <Summary metrics={[
                { label: 'Saldo global pendiente', value: money(pending) },
                { label: 'Saldo global a favor', value: money(balanceCredit) },
                { label: 'Compras pendientes visibles', value: money(summary.purchase_debt) },
                { label: 'Compras vencidas visibles', value: money(summary.overdue) },
                { label: 'Anticipos disponibles visibles', value: money(summary.advance_remaining) },
                { label: 'Sin aplicar a compras visibles', value: money(summary.unallocated) },
            ]} />
            <p className="text-xs text-slate-600">El saldo global incluye toda la empresa. Los importes visibles corresponden a tus sucursales autorizadas antes de aplicar filtros.</p>
            {!enabled && <p className="text-sm text-slate-600">Histórico de solo lectura. Cuentas por pagar está desactivado.</p>}
        </section>

        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200">
            <nav className="flex flex-wrap gap-2" aria-label="Secciones del estado de cuenta">
                {Object.entries(tabNames).map(([key, label]) => <Link key={key} href={tabUrl(key as Tab)} preserveScroll
                    className={'border-b-2 px-3 py-2 text-sm font-semibold ' + (tab === key ? 'border-orange-600 text-orange-800' : 'border-transparent text-slate-600 hover:text-slate-900')}
                    aria-current={tab === key ? 'page' : undefined}>{label}</Link>)}
            </nav>
            <div className="flex flex-wrap gap-2 pb-1">
                {tab === 'payments' && canAdvance && <button type="button" className={actionClass} onClick={() => openPayment('advance')}>Registrar anticipo</button>}
                {showingAdjustments && canAdjust && <button type="button" className={actionClass} onClick={() => { adjustment.clearErrors(); setOperation('adjustment'); }}>Ajustar saldo</button>}
            </div>
        </div>
        <Filters action={statementUrl} filters={filters} branches={branches} dates context={{
            tab, ...(returnUrl ? { return_to: returnUrl } : {}),
            ...(tab !== 'charges' && filters.charge_status ? { charge_status: filters.charge_status } : {}),
        }}>
            {tab === 'charges' && <select name="charge_status" aria-label="Estado de compra" defaultValue={filters.charge_status} className={inputClass}>
                <option value="pending">Pendientes y parciales</option>
                <option value="paid">Pagadas</option>
                <option value="cancelled">Anuladas</option>
                <option value="all">Todos los estados</option>
            </select>}
        </Filters>

        {tab === 'charges' && <Table title="Compras a crédito" headers={['Compra', 'Fecha y sucursal', 'Vencimiento', 'Total', 'Pendiente', 'Estado']} links={charges.links}
            rows={charges.data.map(charge => ({ id: charge.id, cells: [
                <Link className={linkClass} href={route('supplier-payables.charges.show', { charge: charge.id, return_to: pageUrl })}>
                    C-{charge.purchase?.business_number ?? charge.purchase?.id}
                    {charge.purchase?.supplier_invoice_number && <span className="block text-xs text-slate-600">{charge.purchase.supplier_invoice_number}</span>}
                </Link>, <>{localDate(charge.occurred_at, timezone)}<span className="block text-xs text-slate-600">{charge.branch?.name}</span></>,
                dueDate(charge.due_date), money(charge.amount), money(charge.outstanding), chargeStates[charge.status] ?? charge.status,
            ] }))} />}
        {tab === 'payments' && <PaymentsTable payments={payments} activeBranch={activeBranch} timezone={timezone} methods={paymentMethods} confirmations={confirmationLinks} />}
        {(tab === 'movements' || showingAdjustments) && <Table title={showingAdjustments ? 'Ajustes y reversiones' : 'Libro de movimientos'}
            headers={['Fecha y sucursal', 'Movimiento', 'Importe', 'Saldo global', 'Motivo y usuario', ...(showingAdjustments ? ['Estado y acciones'] : [])]} links={movements.links}
            rows={movements.data.map(movement => ({ id: movement.id, cells: [
                <>{localDate(movement.occurred_at, timezone)}<span className="block text-xs text-slate-600">{movement.branch?.name}</span></>,
                <>{movementNames[movement.type] ?? movement.type}
                    {movement.purchase && <span className="block">C-{movement.purchase.business_number ?? movement.purchase.id}</span>}
                    {movement.payment && <a className={linkClass + ' block'} href={route('supplier-payables.payments.print', movement.payment.id)}
                        target="_blank" rel="noreferrer">{movement.payment.payment_number ? 'AP-' + movement.payment.payment_number : 'Abono histórico'}</a>}
                </>,
                money(movement.amount), movement.balance_after === null ? '—' : money(movement.balance_after),
                <>{movement.reason ?? '—'}<span className="block text-xs text-slate-600">{movement.created_by?.name ?? 'Usuario desconocido'}</span></>,
                ...(showingAdjustments ? [movement.type === 'adjustment_reversal' ? 'Compensa el ajuste #' + movement.reversal_of_id
                    : movement.is_reversed ? 'Revertido' : <>{'Vigente'}{enabled && can('reverse') && movement.branch_id === activeBranch.id &&
                        <div><ReasonAction url={route('supplier-payables.adjustments.reverse', movement.id)} label="Revertir ajuste" /></div>}</>] : []),
            ] }))} />}

        <Modal show={operation === 'payment' || operation === 'advance'} maxWidth="lg" closeable={!payment.processing} onClose={() => setOperation(null)}>
            <form className="space-y-4 p-5" onSubmit={event => {
                event.preventDefault();
                payment.post(route('supplier-payables.payments.store', supplier.id), {
                    preserveScroll: true, onSuccess: () => {
                        payment.setData({ ...payment.data, amount: '', reference: '', notes: '', idempotency_key: makeOperationKey('supplier-payment') });
                        setOperation(null);
                    },
                });
            }}>
                <div>
                    <DialogTitle className="text-lg font-semibold text-slate-900">{operation === 'advance' ? 'Registrar anticipo' : 'Registrar abono'}</DialogTitle>
                    <p className="text-sm text-slate-600">{supplier.name} · {activeBranch.name}</p>
                    <p className="mt-2 text-sm font-medium">Saldo global pendiente {money(pending)}</p>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="block text-sm font-medium">Importe
                        <input className={inputClass + ' mt-1 w-full'} inputMode="decimal" required
                            pattern={cashMethod ? '[0-9]{1,10}([.][0-9]{1,2})?' : '[0-9]{1,13}([.][0-9]{1,5})?'}
                            value={payment.data.amount} onChange={event => payment.setData('amount', event.target.value.replace(',', '.'))} />
                    </label>
                    <label className="block text-sm font-medium">Método de pago
                        <select className={inputClass + ' mt-1 w-full'} value={payment.data.payment_method} required
                            onChange={event => payment.setData('payment_method', event.target.value)}>
                            {paymentMethods.map(method => <option key={method.id} value={method.id}>{method.label}</option>)}
                        </select>
                    </label>
                </div>
                {cashMethod && <p className={hasOpenCash ? 'text-sm text-slate-600' : 'text-sm font-medium text-red-700'}>
                    {hasOpenCash ? 'El abono se registrará como egreso en la caja abierta de ' + activeBranch.name + '.' : 'Abre la caja de ' + activeBranch.name + ' para registrar un abono en efectivo.'}
                </p>}
                <label className="block text-sm font-medium">Referencia
                    <input className={inputClass + ' mt-1 w-full'} maxLength={255}
                        value={payment.data.reference} onChange={event => payment.setData('reference', event.target.value)} />
                </label>
                <label className="block text-sm font-medium">Observaciones
                    <textarea className={inputClass + ' mt-1 w-full'} maxLength={2000} rows={2}
                        value={payment.data.notes} onChange={event => payment.setData('notes', event.target.value)} />
                </label>
                {operation === 'advance' && <p className="text-sm text-slate-600">El excedente quedará disponible para compras posteriores de este proveedor.</p>}
                <FormErrors errors={payment.errors} />
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" className={actionClass} disabled={payment.processing} onClick={() => setOperation(null)}>Cancelar</button>
                    <button className={primaryClass} disabled={payment.processing || (cashMethod && !hasOpenCash)}>
                        {payment.processing ? 'Guardando…' : operation === 'advance' ? 'Guardar anticipo' : 'Guardar abono'}
                    </button>
                </div>
            </form>
        </Modal>
        <Modal show={operation === 'adjustment'} maxWidth="md" closeable={!adjustment.processing} onClose={() => setOperation(null)}>
            <form className="space-y-4 p-5" onSubmit={event => {
                event.preventDefault();
                adjustment.post(route('supplier-payables.adjustments.store', supplier.id), {
                    preserveScroll: true, onSuccess: () => {
                        adjustment.setData({ direction: 'debit', amount: '', reason: '', idempotency_key: makeOperationKey('supplier-adjustment') });
                        setOperation(null);
                    },
                });
            }}>
                <div>
                    <DialogTitle className="text-lg font-semibold text-slate-900">Ajustar saldo</DialogTitle>
                    <p className="text-sm text-slate-600">{supplier.name} · {activeBranch.name}</p>
                    <p className="mt-2 text-sm font-medium">Saldo contable global {money(summary.current_balance)}</p>
                </div>
                <label className="block text-sm font-medium">Tipo de ajuste
                    <select className={inputClass + ' mt-1 w-full'} value={adjustment.data.direction}
                        onChange={event => adjustment.setData('direction', event.target.value)}>
                        <option value="debit">Aumentar deuda</option><option value="credit">Reducir deuda</option>
                    </select>
                </label>
                <label className="block text-sm font-medium">Importe
                    <input className={inputClass + ' mt-1 w-full'} inputMode="decimal" required pattern="[0-9]{1,13}([.][0-9]{1,5})?"
                        value={adjustment.data.amount} onChange={event => adjustment.setData('amount', event.target.value.replace(',', '.'))} />
                </label>
                <label className="block text-sm font-medium">Motivo
                    <textarea className={inputClass + ' mt-1 w-full'} required minLength={3} maxLength={2000} rows={3}
                        value={adjustment.data.reason} onChange={event => adjustment.setData('reason', event.target.value)} />
                </label>
                <FormErrors errors={adjustment.errors} />
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" className={actionClass} disabled={adjustment.processing} onClick={() => setOperation(null)}>Cancelar</button>
                    <button className={primaryClass} disabled={adjustment.processing}>{adjustment.processing ? 'Guardando…' : 'Guardar ajuste'}</button>
                </div>
            </form>
        </Modal>
    </PayablesLayout>;
}
