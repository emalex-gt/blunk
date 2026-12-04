import { Link } from '@inertiajs/react';

export const reportContent = 'mx-auto max-w-[1800px] space-y-5 px-5 py-5 sm:px-6';
export const reportCard = 'rounded-2xl border border-slate-200/80 bg-white/95 shadow-[0_8px_30px_rgba(15,23,42,0.06)]';
export const reportField = 'mt-1 block w-full min-w-0 rounded-xl border-slate-200 bg-white text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100';
export const reportLabel = 'block text-sm font-medium text-slate-700';
export const reportPrimary = 'rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white hover:bg-orange-700 disabled:opacity-50';
export const reportSecondary = 'inline-flex rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-50 disabled:opacity-50';
export const reportTableHeader = 'bg-slate-50/80 text-left text-xs font-semibold uppercase tracking-wide text-slate-500';

export type PaginationLink = { url: string | null; label: string; active: boolean };

export function ReportTableFooter({ links, total, preserveState }: { links: PaginationLink[]; total?: number; preserveState?: boolean }) {
    const showPages = links.length > 3;
    if (total === undefined && !showPages) return null;

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-3">
            {total !== undefined && <p className="text-sm text-slate-600">{total.toLocaleString('es')} {total === 1 ? 'resultado' : 'resultados'}</p>}
            {showPages && <nav aria-label="Paginación" className="ml-auto flex flex-wrap items-center gap-1">
                {links.map((link, index) => {
                    const label = index === 0 ? 'Anterior' : index === links.length - 1 ? 'Siguiente' : link.label;
                    const style = 'rounded-lg px-3 py-1.5 text-sm font-semibold';

                    return link.url
                        ? <Link key={index} href={link.url} preserveScroll preserveState={preserveState} aria-current={link.active ? 'page' : undefined}
                            className={`${style} ${link.active ? 'bg-orange-50 text-orange-800' : 'border border-slate-200 text-slate-700 hover:bg-orange-50'}`}>{label}</Link>
                        : <span key={index} className={`${style} text-slate-500`}>{label}</span>;
                })}
            </nav>}
        </div>
    );
}
