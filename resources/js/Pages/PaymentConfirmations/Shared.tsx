import { Link } from '@inertiajs/react';

export const types: Record<string, string> = {
    sale: 'Venta',
    purchase: 'Compra',
    customer_payment: 'Abono de cliente',
    supplier_payment: 'Abono a proveedor',
};
export const statuses: Record<string, string> = { pending: 'Pendiente', confirmed: 'Confirmada', observed: 'Observada', cancelled: 'Anulada' };
export const financialStatuses: Record<string, string> = {
    pending_application: 'Pendiente de aplicación',
    completed: 'Aplicado',
    rejected: 'Rechazado',
    cancelled: 'Anulado',
};
export const direction = (type: string) => ['purchase', 'supplier_payment'].includes(type) ? 'Salida' : 'Entrada';

export type Method = { id: string; label: string };
export type RecordRow = {
    id: number; version: number; operation_type: string; payment_method: string; amount: string; currency: string;
    status: string; document_number: string | null; reference: string | null; registered_at: string | null; branch_id: number;
    confirmed_at: string | null; registered_by: number | null; confirmed_by: number | null; original_url: string | null;
    notes: string | null; customer_id: number | null; supplier_id: number | null;
    registered_on: string | null; confirmed_on: string | null;
    financial_status: string | null; applied_at: string | null;
};

export type ConfirmationRows = Array<Pick<RecordRow, 'id' | 'status' | 'payment_method'>>;

export function ConfirmationLinks({ records = [] }: { records?: ConfirmationRows }) {
    if (!records.length) return null;

    return <div className="flex flex-wrap gap-2 py-1 text-xs">{records.map(record =>
        <Link className="rounded bg-orange-50 px-2 py-1 text-orange-900 underline" key={record.id} href={route('payment-confirmations.show', record.id)}>
            Verificación · {record.payment_method} · {statuses[record.status]}
        </Link>)}</div>;
}
