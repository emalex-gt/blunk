import { reportSecondary, reportTableHeader } from '@/Components/ReportLayout';
import { Link, usePage } from '@inertiajs/react';

export const fieldClass = 'block w-full min-w-0 rounded-xl border-slate-200 bg-white text-sm text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100';
export const linkClass = reportSecondary;
export const tableClass = 'min-w-full text-left text-sm';
export const headClass = reportTableHeader;
export const labelClass = 'mb-1 block text-sm font-medium text-slate-700';

export const statusLabels = {
    pending: 'Pendiente', confirmed: 'Confirmado', not_invoiced: 'No facturado', cancelled: 'Anulado', all: 'Todos',
} as const;

export type PaginationData = {
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    total: number;
};

export function Pager({ page, countLabel }: { page: PaginationData; countLabel: string }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-4 py-3 text-sm text-slate-600 print:hidden">
            <p>{page.total.toLocaleString('es')} {countLabel} · Página {page.current_page} de {page.last_page}</p>
            <nav className="flex gap-2" aria-label="Paginación">
                {page.prev_page_url && <Link preserveScroll href={page.prev_page_url} className={linkClass}>Anterior</Link>}
                {page.next_page_url && <Link preserveScroll href={page.next_page_url} className={linkClass}>Siguiente</Link>}
            </nav>
        </div>
    );
}

export function Notices({ enabled, showErrors }: { enabled: boolean; showErrors: boolean }) {
    const { errors, flash } = usePage().props;
    const messages = flash as { success?: string; warning?: string } | undefined;
    return (
        <div className="empty:hidden space-y-2 print:hidden">
            {!enabled && <p className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">El control manual está desactivado. Puedes consultar los registros existentes. Para resolver controles o ajustar inventario, solicita la reactivación a Super Admin.</p>}
            {messages?.success && <p role="status" className="rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{messages.success}</p>}
            {messages?.warning && <p role="status" className="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">{messages.warning}</p>}
            {showErrors && Object.values(errors ?? {}).map((error, index) => (
                <p role="alert" key={index} className="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700">{String(error)}</p>
            ))}
        </div>
    );
}

export function formatEventDate(date: string | null | undefined): string {
    if (!date) return '—';
    return new Intl.DateTimeFormat('es-GT', { dateStyle: 'short', timeStyle: 'short' }).format(new Date(date));
}
