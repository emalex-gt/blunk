import { actionClass, Filters, PayablesLayout, PaymentsTable, usePayables, type Branch, type ConfirmationMap, type Filter, type Method, type Page, type Payment } from './Shared';

export default function Payments({ payments, branches, activeBranch, filters, timezone, paymentMethods, confirmationLinks }: {
    payments: Page<Payment>; branches: Branch[]; activeBranch: Branch; filters: Filter; timezone: string;
    paymentMethods: Method[]; confirmationLinks: ConfirmationMap;
}) {
    const { can } = usePayables();
    return <PayablesLayout title="Abonos a proveedores" actions={can('export') && <a className={actionClass}
        href={route('supplier-payables.payments.csv', filters)}>Exportar CSV</a>}>
        <Filters action={route('supplier-payables.payments.index')} filters={filters} branches={branches} search="Proveedor, factura o referencia" dates statuses />
        <PaymentsTable payments={payments} activeBranch={activeBranch} timezone={timezone} methods={paymentMethods} confirmations={confirmationLinks} global />
    </PayablesLayout>;
}
