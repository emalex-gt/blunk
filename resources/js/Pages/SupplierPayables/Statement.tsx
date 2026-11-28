import { Link, useForm } from '@inertiajs/react';
import { makeOperationKey } from '@/lib/idempotency';
import {
    actionClass, chargeStates, dueDate, Filters, inputClass, linkClass, localDate, movementNames, PayablesLayout,
    PaymentsTable, primaryClass, ReasonAction, Summary, Table, usePayables,
    type Branch, type Charge, type ConfirmationMap, type Filter, type Method, type Money, type Page, type Party, type Payment,
} from './Shared';

type Movement = {
    id: number; type: string; amount: Money; balance_after: Money; occurred_at: string | null; branch_id: number | null;
    branch?: Branch | null; created_by?: Party | null; reason?: string | null; is_reversed: boolean;
    purchase?: { id: number; business_number: number | null } | null; payment?: { id: number; payment_number: number | null } | null;
};
type StatementProps = {
    supplier: Party; activeBranch: Branch; branches: Branch[]; filters: Filter; timezone: string;
    summary: { current_balance: Money; purchase_debt: Money; overdue: Money; due_soon: Money; advance_remaining: Money; unallocated: Money };
    charges: Page<Charge>; payments: Page<Payment>; movements: Page<Movement>;
    paymentMethods: Method[]; confirmationLinks: ConfirmationMap;
};

export default function Statement({
    supplier, activeBranch, branches, filters, timezone, summary, charges, payments, movements, paymentMethods, confirmationLinks,
}: StatementProps) {
    const { can, money } = usePayables();
    const canPay = can('pay');
    const canAdvance = can('advance');
    const payment = useForm({
        amount: '', payment_method: paymentMethods[0]?.id ?? '', reference: '', notes: '',
        kind: canPay ? 'payment' : 'advance', idempotency_key: makeOperationKey('supplier-payment'),
    });
    const adjustment = useForm({ direction: 'debit', amount: '', reason: '', idempotency_key: makeOperationKey('supplier-adjustment') });

    return <PayablesLayout title={`Estado de cuenta · ${supplier.name}`}>
        <Summary metrics={[
            { label: 'Saldo contable global', value: money(summary.current_balance) },
            { label: 'Compras pendientes visibles', value: money(summary.purchase_debt) },
            { label: 'Vencidas / próximas', value: `${money(summary.overdue)} / ${money(summary.due_soon)}` },
            { label: 'Anticipo disponible / sin aplicar', value: `${money(summary.advance_remaining)} / ${money(summary.unallocated)}` },
        ]} />
        {(canPay || canAdvance || can('adjust')) && <section className="grid gap-4 lg:grid-cols-2">
            {(canPay || canAdvance) && <form className="space-y-3 rounded-xl bg-white p-4 shadow-sm" onSubmit={event => {
                event.preventDefault();
                payment.post(route('supplier-payables.payments.store', supplier.id), {
                    preserveScroll: true, onSuccess: () => {
                        payment.reset('amount', 'reference', 'notes');
                        payment.setData('idempotency_key', makeOperationKey('supplier-payment'));
                    },
                });
            }}>
                <h3 className="font-semibold">Registrar abono · {activeBranch.name}</h3>
                <div className="flex flex-wrap gap-2">
                    <select aria-label="Operación" className={inputClass} value={payment.data.kind} onChange={event => payment.setData('kind', event.target.value)}>
                        {canPay && <option value="payment">Abono</option>}
                        {canAdvance && <option value="advance">Autorizar excedente como anticipo</option>}
                    </select>
                    <select aria-label="Método" className={inputClass} value={payment.data.payment_method} onChange={event => payment.setData('payment_method', event.target.value)}>
                        {paymentMethods.map(method => <option key={method.id} value={method.id}>{method.label}</option>)}
                    </select>
                    <input aria-label="Importe del abono" placeholder="Importe" inputMode="decimal" className={inputClass} required
                        value={payment.data.amount} onChange={event => payment.setData('amount', event.target.value)} />
                    <input aria-label="Referencia" placeholder="Referencia" className={inputClass} maxLength={255}
                        value={payment.data.reference} onChange={event => payment.setData('reference', event.target.value)} />
                </div>
                <textarea aria-label="Observaciones" placeholder="Observaciones" className={`${inputClass} w-full`} maxLength={2000}
                    value={payment.data.notes} onChange={event => payment.setData('notes', event.target.value)} />
                {payment.data.kind === 'advance' && <p className="text-sm text-slate-600">El excedente quedará disponible para compras posteriores de este proveedor.</p>}
                <button className={primaryClass} disabled={payment.processing}>Guardar abono</button>
            </form>}
            {can('adjust') && <form className="space-y-3 rounded-xl bg-white p-4 shadow-sm" onSubmit={event => {
                event.preventDefault();
                adjustment.post(route('supplier-payables.adjustments.store', supplier.id), {
                    preserveScroll: true, onSuccess: () => {
                        adjustment.reset('amount', 'reason');
                        adjustment.setData('idempotency_key', makeOperationKey('supplier-adjustment'));
                    },
                });
            }}>
                <h3 className="font-semibold">Ajustar saldo · {activeBranch.name}</h3>
                <div className="flex flex-wrap gap-2">
                    <select aria-label="Dirección del ajuste" className={inputClass} value={adjustment.data.direction} onChange={event => adjustment.setData('direction', event.target.value)}>
                        <option value="debit">Aumentar deuda</option><option value="credit">Reducir deuda</option>
                    </select>
                    <input aria-label="Importe del ajuste" placeholder="Importe" inputMode="decimal" className={inputClass} required
                        value={adjustment.data.amount} onChange={event => adjustment.setData('amount', event.target.value)} />
                </div>
                <textarea aria-label="Motivo" placeholder="Motivo" className={`${inputClass} w-full`} required minLength={3} maxLength={2000}
                    value={adjustment.data.reason} onChange={event => adjustment.setData('reason', event.target.value)} />
                <button className={primaryClass} disabled={adjustment.processing}>Guardar ajuste</button>
            </form>}
        </section>}
        <Filters action={route('supplier-payables.statement', supplier.id)} filters={filters} branches={branches} dates />
        <div className="flex flex-wrap gap-2">
            <a className={actionClass} target="_blank" rel="noreferrer" href={route('supplier-payables.statement.print', { supplier: supplier.id, ...filters })}>Imprimir estado de cuenta</a>
            {can('export') && <a className={actionClass} href={route('supplier-payables.statement.csv', { supplier: supplier.id, ...filters })}>Exportar CSV</a>}
        </div>
        <Table title="Compras a crédito" headers={['Compra', 'Fecha y sucursal', 'Vencimiento', 'Total', 'Pendiente', 'Estado']} links={charges.links}
            rows={charges.data.map(charge => ({ id: charge.id, cells: [
                <Link className={linkClass} href={route('supplier-payables.charges.show', charge.id)}>
                    C-{charge.purchase?.business_number ?? charge.purchase?.id}
                    {charge.purchase?.supplier_invoice_number && <span className="block">{charge.purchase.supplier_invoice_number}</span>}
                </Link>, <>{localDate(charge.occurred_at, timezone)}<span className="block">{charge.branch?.name}</span></>,
                dueDate(charge.due_date), money(charge.amount), money(charge.outstanding), chargeStates[charge.status] ?? charge.status,
            ] }))} />
        <PaymentsTable payments={payments} activeBranch={activeBranch} timezone={timezone} methods={paymentMethods} confirmations={confirmationLinks} />
        <Table title="Libro de movimientos" headers={['Fecha y sucursal', 'Movimiento', 'Importe', 'Saldo global', 'Motivo', 'Acciones']} links={movements.links}
            rows={movements.data.map(movement => ({ id: movement.id, cells: [
                <>{localDate(movement.occurred_at, timezone)}<span className="block">{movement.branch?.name}</span></>,
                <>{movementNames[movement.type] ?? movement.type}
                    {movement.purchase && <span className="block">C-{movement.purchase.business_number ?? movement.purchase.id}</span>}
                    {movement.payment?.payment_number && <span className="block">AP-{movement.payment.payment_number}</span>}
                </>,
                money(movement.amount), movement.balance_after === null ? '—' : money(movement.balance_after), movement.reason ?? '—',
                movement.type === 'adjustment' && (movement.is_reversed ? 'Revertido' :
                    can('reverse') && movement.branch_id === activeBranch.id && <ReasonAction
                        url={route('supplier-payables.adjustments.reverse', movement.id)} label="Revertir ajuste" />),
            ] }))} />
    </PayablesLayout>;
}
