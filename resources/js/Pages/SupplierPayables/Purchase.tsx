import { formatQuantity } from '@/utils/quantity';
import { Link } from '@inertiajs/react';
import { actionClass, chargeStates, dueDate, linkClass, localDate, PayablesLayout, Summary, Table, usePayables, type Allocation, type Charge, type Money, type Party } from './Shared';

type Item = { id: number; product_name: string; quantity: Money; unit_cost: Money; total: Money };
type Details = Omit<Charge, 'purchase'> & {
    purchase: NonNullable<Charge['purchase']> & { items: Item[] };
    supplier: Party; allocations: Allocation[];
};

export default function Purchase({ charge, timezone, returnUrl }: { charge: Details; timezone: string; returnUrl: string | null }) {
    const { money } = usePayables();
    const statementUrl = route('supplier-payables.statement', charge.supplier.id);
    return <PayablesLayout title={`Compra a crédito C-${charge.purchase.business_number ?? charge.purchase.id}`} actions={
        <Link href={returnUrl ?? statementUrl} className={actionClass} preserveScroll>{returnUrl ? 'Volver al origen' : 'Volver al estado de cuenta'}</Link>
    }>
        <div className="space-y-1 text-sm text-slate-600">
            <Link className={linkClass} href={statementUrl}>{charge.supplier.name}</Link>
            <p>{localDate(charge.occurred_at, timezone)} · {charge.branch?.name ?? 'Sucursal desconocida'}</p>
            {charge.purchase.supplier_invoice_number && <p>Factura {charge.purchase.supplier_invoice_number}</p>}
        </div>
        <Summary metrics={[
            { label: 'Total', value: money(charge.amount) }, { label: 'Pendiente', value: money(charge.outstanding) },
            { label: 'Estado', value: chargeStates[charge.status] ?? charge.status }, { label: 'Vencimiento', value: dueDate(charge.due_date) },
        ]} />
        <Table title="Productos" headers={['Producto', 'Cantidad', 'Costo unitario', 'Importe']}
            rows={charge.purchase.items.map(item => ({ id: item.id, cells: [item.product_name, formatQuantity(item.quantity), money(item.unit_cost), money(item.total)] }))} />
        <Table title="Aplicaciones visibles" headers={['Abono', 'Origen', 'Importe', 'Estado']}
            rows={charge.allocations.map(allocation => ({ id: allocation.id, cells: [
                allocation.payment && <a className={linkClass} href={route('supplier-payables.payments.print', allocation.payment.id)} target="_blank" rel="noreferrer">
                    {allocation.payment.payment_number ? `AP-${allocation.payment.payment_number}` : 'Abono histórico'}
                </a>,
                allocation.kind === 'advance' ? 'Anticipo' : 'Abono',
                money(allocation.amount), allocation.reversed_at ? 'Revertida' : 'Aplicada',
            ] }))} />
    </PayablesLayout>;
}
