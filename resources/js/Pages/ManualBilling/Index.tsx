import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import { reportCard, reportContent } from '@/Components/ReportLayout';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatQuantity } from '@/utils/quantity';
import { DialogTitle } from '@headlessui/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import { fieldClass, formatEventDate, headClass, labelClass, linkClass, Notices, Pager, PaginationData, statusLabels, tableClass } from './Workspace';

type Status = Exclude<keyof typeof statusLabels, 'all'>;
type Decision = 'confirmed' | 'not_invoiced';
type Filters = { status: keyof typeof statusLabels; from: string; to: string; customer: string; product: string; document: string };
type Control = {
    id: number;
    sale_id: number;
    status: Status;
    reason: string | null;
    created_at: string;
    resolved_at: string | null;
    resolver?: { name: string } | null;
    snapshot?: { items?: { sale_item_id: number; product_name: string; quantity: string }[] };
    sale: { business_number: number | null; customer_name: string | null; customer_doc_number: string | null; status: string; fel_number: string | null };
};

const badges: Record<Status, string> = {
    pending: 'bg-amber-50 text-amber-800', confirmed: 'bg-emerald-50 text-emerald-800',
    not_invoiced: 'bg-slate-100 text-slate-700', cancelled: 'bg-red-50 text-red-700',
};

export default function Index({ controls, filters, branch, enabled, canConfirm, canSkip, canViewSale }: {
    controls: PaginationData & { data: Control[] };
    filters: Filters;
    branch: { name: string };
    enabled: boolean;
    canConfirm: boolean;
    canSkip: boolean;
    canViewSale: boolean;
}) {
    const { url } = usePage();
    const [selection, setSelection] = useState<{ url: string; ids: number[] }>({ url, ids: [] });
    const [decision, setDecision] = useState<{ control: Control | null } | null>(null);
    const [detail, setDetail] = useState<Control | null>(null);
    const [loading, setLoading] = useState(false);
    const form = useForm<{ status: Decision; reason: string; ids: number[] }>({ status: 'confirmed', reason: '', ids: [] });
    const pending = controls.data.filter(control => control.status === 'pending' && control.sale.status !== 'cancelled').map(control => control.id);
    const selected = selection.url === url ? selection.ids.filter(id => pending.includes(id)) : [];
    const allSelected = pending.length > 0 && selected.length === pending.length;
    const saleNumber = (control: Control) => `V-${control.sale.business_number ?? control.sale_id}`;
    const saleUrl = (control: Control) => route('sales.show', { sale: control.sale_id, return_to: url });

    function loadFilters(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const query = Object.fromEntries(new FormData(event.currentTarget));
        router.get(route('manual-billing.index'), query, { preserveState: true, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    }

    function openDecision(status: Decision, control: Control | null = null) {
        form.clearErrors();
        form.setData({ status, reason: '', ids: control ? [] : selected });
        setDecision({ control });
    }

    function submitDecision(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!decision || form.processing) return;
        form.post(decision.control ? route('manual-billing.resolve', decision.control.id) : route('manual-billing.bulk'), {
            preserveScroll: true,
            onSuccess: () => { setDecision(null); setSelection({ url, ids: [] }); },
        });
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">Control manual de facturación</h2>}>
            <Head title="Control manual de facturación" />
            <div className={reportContent}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-slate-600">{branch.name}</p>
                    <div className="flex flex-wrap gap-2 print:hidden">
                        <Link href={route('manual-billing.inventory')} className={linkClass}>Inventario de control</Link>
                        <a href={route('manual-billing.export', filters)} className={linkClass}>Exportar CSV filtrado</a>
                        <button type="button" onClick={() => window.print()} className={linkClass}>Imprimir página</button>
                    </div>
                </div>
                <Notices enabled={enabled} showErrors={!decision} />
                <form key={JSON.stringify(filters)} onSubmit={loadFilters} className={`${reportCard} grid gap-4 p-5 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6 print:hidden`}>
                    <label><span className={labelClass}>Desde</span><input className={fieldClass} type="date" name="from" defaultValue={filters.from} /></label>
                    <label><span className={labelClass}>Hasta</span><input className={fieldClass} type="date" name="to" defaultValue={filters.to} /></label>
                    <label><span className={labelClass}>Cliente</span><input className={fieldClass} name="customer" maxLength={200} placeholder="Nombre o documento" defaultValue={filters.customer} /></label>
                    <label><span className={labelClass}>Producto</span><input className={fieldClass} name="product" maxLength={200} defaultValue={filters.product} /></label>
                    <label><span className={labelClass}>Documento de venta</span><input className={fieldClass} name="document" maxLength={200} placeholder="Venta, FEL o autorización" defaultValue={filters.document} /></label>
                    <label><span className={labelClass}>Estado</span><select className={fieldClass} name="status" defaultValue={filters.status}>{Object.entries(statusLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
                    <div className="col-span-full flex flex-wrap items-center gap-2"><PrimaryButton disabled={loading}>{loading ? 'Buscando…' : 'Filtrar'}</PrimaryButton><Link href={route('manual-billing.index')} className={linkClass}>Limpiar</Link></div>
                </form>
                <section className={`${reportCard} overflow-hidden`} aria-busy={loading}>
                    {selected.length > 0 && <div className="flex flex-wrap items-center gap-2 border-b bg-orange-50 px-4 py-2 print:hidden">
                        <span className="mr-2 text-sm font-medium text-orange-900">{selected.length} seleccionados</span>
                        {canConfirm && <PrimaryButton type="button" onClick={() => openDecision('confirmed')}>Confirmar selección</PrimaryButton>}
                        {canSkip && <SecondaryButton type="button" onClick={() => openDecision('not_invoiced')}>Marcar no facturados</SecondaryButton>}
                    </div>}
                    <div className="overflow-x-auto print:overflow-visible">
                        <table className={tableClass}>
                            <thead className={headClass}><tr>
                                {(canConfirm || canSkip) && <th scope="col" className="px-3 py-2 print:hidden"><input type="checkbox" aria-label="Seleccionar controles pendientes de esta página" disabled={!pending.length} checked={allSelected} onChange={event => setSelection({ url, ids: event.target.checked ? pending : [] })} /></th>}
                                {['Fecha', 'Venta', 'Cliente', 'Productos', 'Estado', 'Acciones'].map(label => <th scope="col" key={label} className={`px-3 py-3 ${label === 'Acciones' ? 'print:hidden' : ''}`}>{label}</th>)}
                            </tr></thead>
                            <tbody className="divide-y divide-slate-100">
                                {controls.data.map(control => {
                                    const editable = pending.includes(control.id);
                                    const products = control.snapshot?.items ?? [];
                                    return <tr key={control.id} className="hover:bg-slate-50">
                                        {(canConfirm || canSkip) && <td className="px-3 py-2 print:hidden"><input type="checkbox" aria-label={`Seleccionar ${saleNumber(control)}`} disabled={!editable} checked={selected.includes(control.id)} onChange={event => setSelection({ url, ids: event.target.checked ? [...selected, control.id] : selected.filter(id => id !== control.id) })} /></td>}
                                        <td className="whitespace-nowrap px-3 py-2">{formatEventDate(control.created_at)}</td>
                                        <td className="px-3 py-2">{canViewSale ? <Link className="font-semibold text-orange-700 hover:underline" href={saleUrl(control)}>{saleNumber(control)}</Link> : saleNumber(control)}{control.sale.fel_number && <p className="text-xs text-slate-500">FEL {control.sale.fel_number}</p>}</td>
                                        <td className="px-3 py-2">{control.sale.customer_name || '—'}{control.sale.customer_doc_number && <p className="text-xs text-slate-500">{control.sale.customer_doc_number}</p>}</td>
                                        <td className="max-w-64 px-3 py-2"><span className="block truncate" title={products.map(product => product.product_name).join(', ')}>{products[0]?.product_name ?? '—'}{products.length > 1 && ` +${products.length - 1}`}</span></td>
                                        <td className="whitespace-nowrap px-3 py-2"><span className={`rounded-full px-2 py-1 text-xs font-medium ${badges[control.status]}`}>{statusLabels[control.status]}</span></td>
                                        <td className="px-3 py-2 print:hidden"><div className="flex flex-wrap gap-x-3 gap-y-1"><button type="button" className="font-medium text-slate-700 hover:underline" onClick={() => setDetail(control)}>Detalle</button>
                                            {editable && canConfirm && <button type="button" className="font-medium text-orange-700 hover:underline" onClick={() => openDecision('confirmed', control)}>Confirmar</button>}
                                            {editable && canSkip && <button type="button" className="font-medium text-slate-700 hover:underline" onClick={() => openDecision('not_invoiced', control)}>No facturado</button>}
                                        </div></td>
                                    </tr>;
                                })}
                            </tbody>
                        </table>
                    </div>
                    {controls.data.length === 0 && <p className="px-4 py-10 text-center text-sm text-slate-600">No hay controles que coincidan con los filtros.</p>}
                    <Pager page={controls} countLabel="controles" />
                </section>
            </div>
            <Modal show={decision !== null} onClose={() => setDecision(null)} closeable={!form.processing} maxWidth="lg">
                <form className="space-y-4 p-5" onSubmit={submitDecision}>
                    <DialogTitle className="text-lg font-semibold">{form.data.status === 'confirmed' ? 'Confirmar facturación' : 'Marcar como no facturado'}</DialogTitle>
                    <p className="text-sm text-slate-600">{decision?.control ? saleNumber(decision.control) : `${form.data.ids.length} controles seleccionados`}</p>
                    {form.data.status === 'not_invoiced' && <label><span className={labelClass}>Motivo</span><textarea className={fieldClass} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} required maxLength={2000} rows={3} /></label>}
                    {Object.entries(form.errors).map(([field, message]) => <InputError key={field} message={message} />)}
                    <div className="flex justify-end gap-2"><SecondaryButton type="button" disabled={form.processing} onClick={() => setDecision(null)}>Cancelar</SecondaryButton><PrimaryButton disabled={form.processing}>{form.processing ? 'Guardando…' : 'Guardar resolución'}</PrimaryButton></div>
                </form>
            </Modal>
            <Modal show={detail !== null} onClose={() => setDetail(null)} maxWidth="lg">
                {detail && <div className="space-y-4 p-5">
                    <DialogTitle className="text-lg font-semibold">Detalle de {saleNumber(detail)}</DialogTitle>
                    <p className="text-sm text-slate-600">{statusLabels[detail.status]} · {formatEventDate(detail.created_at)}</p>
                    <p className="text-sm text-slate-700">Cliente {detail.sale.customer_name || 'sin identificar'}</p>
                    {detail.resolved_at && <p className="text-sm text-slate-700">Resuelto {formatEventDate(detail.resolved_at)}{detail.resolver?.name ? ` · ${detail.resolver.name}` : ''}</p>}
                    {detail.reason && <p className="whitespace-pre-wrap break-words text-sm text-slate-700">{detail.reason}</p>}
                    {(detail.snapshot?.items?.length ?? 0) > 0 ? <dl className="divide-y rounded-lg border text-sm">{detail.snapshot?.items?.map(item => <div className="flex justify-between gap-3 px-3 py-2" key={item.sale_item_id}><dt>{item.product_name}</dt><dd className="tabular-nums">{formatQuantity(item.quantity)}</dd></div>)}</dl> : <p className="text-sm text-slate-600">Este control no conserva el detalle de productos.</p>}
                    <div className="flex flex-wrap justify-end gap-2"><SecondaryButton type="button" onClick={() => setDetail(null)}>Cerrar</SecondaryButton>{canViewSale && <Link className={linkClass} href={saleUrl(detail)}>Ver venta</Link>}</div>
                </div>}
            </Modal>
        </AuthenticatedLayout>
    );
}
