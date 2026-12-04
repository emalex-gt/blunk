import { Link, usePage } from '@inertiajs/react';
import { actionClass, dueDate, Filters, linkClass, PayablesLayout, Table, usePayables, type Branch, type Filter, type Money, type Page } from './Shared';

type AgingRow = {
    supplier_id: number; supplier_name: string; purchase_debt: Money; without_due_date: Money; not_due: Money;
    days_1_30: Money; days_31_60: Money; days_over_60: Money;
};

export default function Aging({ rows, branches, filters, asOf }: {
    rows: Page<AgingRow>; branches: Branch[]; filters: Filter; asOf: string;
}) {
    const { can, money } = usePayables();
    const returnTo = usePage().url;
    return <PayablesLayout title="Antigüedad de saldos de proveedores" actions={can('export') && <a className={actionClass}
        href={route('supplier-payables.reports.aging.csv', filters)}>Exportar CSV</a>}>
        <p className="text-sm text-slate-600">Vencimientos al {dueDate(asOf)}</p>
        <Filters action={route('supplier-payables.reports.aging')} filters={filters} branches={branches} search="Proveedor o número de factura" />
        <Table headers={['Proveedor', 'Pendiente', 'Sin vencimiento', 'Al día', '1 a 30 días', '31 a 60 días', 'Más de 60 días']}
            links={rows.links} rows={rows.data.map(row => ({ id: row.supplier_id, cells: [
                can('view') ? <Link className={linkClass} href={route('supplier-payables.statement', { supplier: row.supplier_id, return_to: returnTo })}>{row.supplier_name}</Link> : row.supplier_name,
                money(row.purchase_debt), money(row.without_due_date), money(row.not_due),
                money(row.days_1_30), money(row.days_31_60), money(row.days_over_60),
            ] }))} />
    </PayablesLayout>;
}
