import { Link, usePage } from '@inertiajs/react';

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
const methods: Record<string, string> = {
    cash: 'Efectivo', transfer: 'Transferencia', bank_transfer: 'Transferencia', deposit: 'Depósito',
    check: 'Cheque', card: 'Tarjeta', other: 'Otro', mercadopago: 'Mercado Pago',
};
export const paymentMethodLabel = (method: string) => methods[method] ?? 'Otro método';
export const confirmationMoney = (amount: string | null, currency: string) =>
    new Intl.NumberFormat(currency === 'ARS' ? 'es-AR' : 'es-GT', { style: 'currency', currency }).format(Number(amount ?? 0));
export const confirmationDate = (value: string | null, day: string | null, timeZone: string) => value
    ? new Intl.DateTimeFormat('es', { timeZone, dateStyle: 'short', timeStyle: 'short' }).format(new Date(value))
    : day ?? '—';

export type Method = { id: string; label: string };
export type RecordRow = {
    id: number; version: number; operation_type: string; payment_method: string; amount: string; currency: string;
    status: string; document_number: string | null; reference: string | null; registered_at: string | null; branch_id: number;
    confirmed_at: string | null; registered_by: number | null; confirmed_by: number | null; original_url: string | null;
    notes: string | null; customer_id: number | null; supplier_id: number | null;
    registered_on: string | null; confirmed_on: string | null;
    financial_status: string | null; applied_at: string | null;
    customer_name: string | null; supplier_name: string | null; registered_name: string | null; confirmed_name: string | null;
    payment_url: string | null;
};

export type ConfirmationRows = Array<Pick<RecordRow, 'id' | 'status' | 'payment_method'>>;

export function ConfirmationLinks({ records = [], returnTo }: { records?: ConfirmationRows; returnTo?: string }) {
    const page = usePage();
    if (!records.length) return null;

    return <div className="flex flex-wrap gap-2 py-1 text-xs">{records.map(record =>
        <Link className="rounded bg-orange-50 px-2 py-1 text-orange-900 underline" key={record.id}
            href={route('payment-confirmations.show', { confirmation: record.id, return_to: returnTo ?? page.url })}>
            Confirmación · {paymentMethodLabel(record.payment_method)} · {statuses[record.status]}
        </Link>)}</div>;
}
