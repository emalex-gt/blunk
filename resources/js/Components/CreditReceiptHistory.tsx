import { Link } from '@inertiajs/react';

export type ReceiptHistoryStatus = 'pending' | 'invoiced' | 'cancelled' | 'all';

export type ReceiptHistoryPage<T> = {
    data: T[];
    prev_page_url: string | null;
    next_page_url: string | null;
};

const statusLabels: Record<string, string> = {
    pending: 'Pendiente',
    partially_invoiced: 'Parcialmente facturada',
    invoiced: 'Facturada',
    cancelled: 'Anulada',
};

export function receiptStatusLabel(status: string) {
    return statusLabels[status] ?? status;
}

export function ReceiptStatusFilter({
    status,
    onChange,
}: {
    status: ReceiptHistoryStatus;
    onChange: (status: ReceiptHistoryStatus) => void;
}) {
    return (
        <select
            aria-label="Estado de la reserva"
            value={status}
            onChange={(event) => onChange(event.target.value as ReceiptHistoryStatus)}
            className="h-10 rounded-lg border-slate-300 text-sm"
        >
            <option value="pending">Pendientes y parcialmente facturadas</option>
            <option value="invoiced">Facturadas</option>
            <option value="cancelled">Anuladas</option>
            <option value="all">Todas</option>
        </select>
    );
}

export function ReceiptHistoryPagination({ page }: { page: ReceiptHistoryPage<unknown> }) {
    if (!page.prev_page_url && !page.next_page_url) {
        return null;
    }

    const linkClass = 'rounded-lg border border-slate-200 px-3 py-1.5 text-sm font-semibold text-slate-700';

    return (
        <nav aria-label="Paginación" className="mt-4 flex justify-end gap-2">
            {page.prev_page_url && <Link href={page.prev_page_url} preserveState className={linkClass}>Anterior</Link>}
            {page.next_page_url && <Link href={page.next_page_url} preserveState className={linkClass}>Siguiente</Link>}
        </nav>
    );
}
