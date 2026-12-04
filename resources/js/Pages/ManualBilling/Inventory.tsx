import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import { reportCard, reportContent } from '@/Components/ReportLayout';
import SecondaryButton from '@/Components/SecondaryButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { makeOperationKey } from '@/lib/idempotency';
import { formatQuantity } from '@/utils/quantity';
import { DialogTitle } from '@headlessui/react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useEffect, useState } from 'react';
import { fieldClass, formatEventDate, headClass, labelClass, linkClass, Notices, Pager, PaginationData, tableClass } from './Workspace';

type Product = { id: number; name: string; code?: string | null; is_active?: boolean };
type InventoryRow = {
    product: Product;
    eligible_for_opening: boolean;
    physical_stock: string;
    pending: string;
    adjustments_net: string | null;
    stock_control: string | null;
    opening_quantity: string | null;
    opening_at: string | null;
    purchases_net: string | null;
    transfers_net: string | null;
    confirmed_out: string | null;
    confirmed_cancelled_sale: string;
    confirmed: string;
    not_invoiced: string;
};
type Adjustment = {
    id: number;
    product_id: number;
    product?: Product | null;
    creator?: { name: string } | null;
    quantity: string;
    reason: string;
    created_at: string;
    reversal_of_id: number | null;
    reversal_exists: boolean;
};
type Filters = { search: string; tab: 'stock' | 'adjustments'; state: 'all' | 'pending' | 'adjusted' };
type ProductResults = { data: Product[]; next_page_url: string | null; prev_page_url: string | null };

const controlQuantity = (value: string | null) => value === null ? '—' : formatQuantity(value);

function ProductPicker({ onSelect }: { onSelect: (product: Product) => void }) {
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [results, setResults] = useState<ProductResults | null>(null);
    const [error, setError] = useState(false);
    const [retry, setRetry] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(route('manual-billing.inventory.products', { search, page }), {
                    signal: controller.signal,
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error('No se pudieron cargar los productos.');
                const result: ProductResults = await response.json();
                if (!controller.signal.aborted) setResults(result);
            } catch {
                if (!controller.signal.aborted) setError(true);
            }
        }, 200);
        return () => { window.clearTimeout(timer); controller.abort(); };
    }, [search, page, retry]);

    function goTo(nextPage: number) {
        setResults(null);
        setError(false);
        setPage(nextPage);
    }

    return (
        <div className="space-y-2">
            <label><span className={labelClass}>Buscar producto</span><input className={fieldClass} value={search} onChange={event => { setSearch(event.target.value); goTo(1); }} maxLength={200} placeholder="Nombre, código o código de barras" /></label>
            {error ? <div className="flex flex-wrap items-center gap-2 text-sm text-red-700" role="alert">No se pudieron cargar los productos. <button type="button" className="underline" onClick={() => { setError(false); setRetry(retry + 1); }}>Reintentar</button></div> : !results ? <p role="status" className="text-sm text-slate-500">Buscando productos…</p> : <>
                {results.data.length ? <ul className="max-h-44 divide-y overflow-y-auto rounded-lg border" aria-label="Productos encontrados">{results.data.map(product => <li key={product.id}>
                    <button type="button" onClick={() => onSelect(product)} className="w-full px-3 py-2 text-left text-sm hover:bg-orange-50 focus-visible:outline-orange-600">
                        <span className="font-medium text-slate-900">{product.name}</span>{product.code && <span className="ml-2 text-slate-500">{product.code}</span>}{product.is_active === false && <span className="ml-2 text-xs text-slate-500">Inactivo</span>}
                    </button>
                </li>)}</ul> : <p className="text-sm text-slate-500">No hay productos con apertura que coincidan.</p>}
                <div className="flex gap-2">{results.prev_page_url && <SecondaryButton type="button" onClick={() => goTo(page - 1)}>Anterior</SecondaryButton>}{results.next_page_url && <SecondaryButton type="button" onClick={() => goTo(page + 1)}>Siguiente</SecondaryButton>}</div>
            </>}
        </div>
    );
}

export default function Inventory({ rows, adjustments, pagination, branch, filters, canAdjust, canOpen, enabled }: {
    rows: InventoryRow[];
    adjustments: Adjustment[];
    pagination: PaginationData;
    branch: { name: string };
    filters: Filters;
    canAdjust: boolean;
    canOpen: boolean;
    enabled: boolean;
}) {
    const [action, setAction] = useState<'new' | Adjustment | null>(null);
    const [product, setProduct] = useState<Product | null>(null);
    const [detail, setDetail] = useState<InventoryRow | null>(null);
    const [opening, setOpening] = useState<InventoryRow | null>(null);
    const [loading, setLoading] = useState(false);
    const form = useForm({ product_id: '', quantity: '', reason: '', idempotency_key: '' });
    const openingForm = useForm({ product_id: 0, quantity: '', reason: '' });
    const isStock = filters.tab === 'stock';
    const canViewControls = (usePage().props.features as { manual_billing_readable?: boolean } | undefined)?.manual_billing_readable;

    function openAdjustment(next: 'new' | Adjustment) {
        form.clearErrors();
        form.setData({ product_id: '', quantity: '', reason: '', idempotency_key: makeOperationKey('manual-billing') });
        setProduct(null);
        setAction(next);
    }

    function submitAdjustment(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!action || form.processing || (action === 'new' && !product)) return;
        form.post(action === 'new' ? route('manual-billing.adjust') : route('manual-billing.adjustments.reverse', action.id), {
            preserveScroll: true,
            onSuccess: () => setAction(null),
        });
    }

    function submitFilters(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const query = Object.fromEntries(new FormData(event.currentTarget));
        router.get(route('manual-billing.inventory'), { ...filters, ...query }, { preserveState: true, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    }

    function openOpening(row: InventoryRow) {
        openingForm.clearErrors();
        openingForm.setData({ product_id: row.product.id, quantity: '', reason: '' });
        setOpening(row);
    }

    function submitOpening(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (openingForm.processing) return;
        openingForm.post(route('manual-billing.inventory.open'), { preserveScroll: true, onSuccess: () => setOpening(null) });
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">Inventario de control</h2>}>
            <Head title="Inventario de control" />
            <div className={reportContent}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-slate-600">{branch.name}</p>
                    <div className="flex flex-wrap gap-2 print:hidden">
                        {canViewControls && <Link href={route('manual-billing.index')} className={linkClass}>Control manual de facturación</Link>}
                        <a href={route('manual-billing.inventory.export', filters)} className={linkClass}>Exportar CSV filtrado</a>
                        <button type="button" className={linkClass} onClick={() => window.print()}>Imprimir página</button>
                        {canAdjust && <PrimaryButton type="button" onClick={() => openAdjustment('new')}>Nuevo ajuste</PrimaryButton>}
                    </div>
                </div>
                <Notices enabled={enabled} showErrors={!action && !opening} />
                <div className={reportCard}>
                    <nav className="flex gap-1 border-b px-3 print:hidden" aria-label="Vista de inventario de control">
                        {([['stock', 'Existencias'], ['adjustments', 'Historial de ajustes']] as const).map(([tab, label]) => <Link key={tab} href={route('manual-billing.inventory', { ...filters, tab })} aria-current={filters.tab === tab ? 'page' : undefined} className={`border-b-2 px-3 py-3 text-sm font-semibold ${filters.tab === tab ? 'border-orange-600 text-orange-700' : 'border-transparent text-slate-600 hover:text-slate-900'}`}>{label}</Link>)}
                    </nav>
                    <form key={JSON.stringify(filters)} onSubmit={submitFilters} className="flex flex-wrap items-end gap-4 p-5 print:hidden">
                        <label className="w-full sm:w-72"><span className={labelClass}>Buscar producto</span><input className={fieldClass} name="search" defaultValue={filters.search} maxLength={200} placeholder="Nombre, código o código de barras" /></label>
                        {isStock && <label className="w-full sm:w-52"><span className={labelClass}>Mostrar</span><select className={fieldClass} name="state" defaultValue={filters.state}><option value="all">Todos</option><option value="pending">Con control pendiente</option><option value="adjusted">Con ajustes</option></select></label>}
                        <PrimaryButton disabled={loading}>{loading ? 'Buscando…' : 'Filtrar'}</PrimaryButton>
                        <Link href={route('manual-billing.inventory', { tab: filters.tab })} className={linkClass}>Limpiar</Link>
                    </form>
                </div>
                <section className={`${reportCard} overflow-hidden`} aria-busy={loading}>
                    <div className="border-b px-4 py-3">
                        <h3 className="font-semibold text-slate-900">{isStock ? 'Existencias y control virtual' : 'Historial de ajustes'}</h3>
                        {isStock && <p className="mt-1 text-sm text-slate-600">El saldo de control usa la apertura registrada, las compras y traslados netos, las salidas confirmadas y los ajustes de control.</p>}
                    </div>
                    <div className="overflow-x-auto print:overflow-visible">
                        {isStock ? <table className={tableClass}>
                            <thead className={headClass}><tr><th scope="col" className="px-4 py-3">Producto</th>{['Físico (referencia)', 'Pendiente de control', 'Ajustes desde apertura', 'Stock de control'].map(label => <th key={label} scope="col" className="px-4 py-3 text-right">{label}</th>)}<th scope="col" className="px-4 py-3 print:hidden">Acciones</th></tr></thead>
                            <tbody className="divide-y divide-slate-100">{rows.map(row => <tr className="hover:bg-slate-50" key={row.product.id}>
                                <td className="px-4 py-2 font-medium text-slate-900">{row.product.name}{row.product.code && <p className="text-xs font-normal text-slate-500">{row.product.code}</p>}</td>
                                {[row.physical_stock, row.pending, row.adjustments_net].map((value, index) => <td key={index} className="whitespace-nowrap px-4 py-2 text-right tabular-nums">{controlQuantity(value)}</td>)}
                                <td className="whitespace-nowrap px-4 py-2 text-right font-semibold tabular-nums">{row.stock_control === null ? 'Sin apertura' : formatQuantity(row.stock_control)}</td>
                                <td className="px-4 py-2 print:hidden">
                                    <div className="flex flex-wrap gap-2">
                                        <button type="button" className="whitespace-nowrap font-medium text-orange-700 hover:underline" onClick={() => setDetail(row)}>Ver desglose</button>
                                        {canOpen && row.eligible_for_opening && <button type="button" className={linkClass} onClick={() => openOpening(row)}>Registrar apertura</button>}
                                    </div>
                                </td>
                            </tr>)}</tbody>
                        </table> : <table className={tableClass}>
                            <thead className={headClass}><tr>{['Fecha', 'Producto', 'Cantidad', 'Motivo', 'Usuario', 'Estado', 'Acción'].map(label => <th key={label} scope="col" className={`px-4 py-3 ${label === 'Acción' ? 'print:hidden' : ''}`}>{label}</th>)}</tr></thead>
                            <tbody className="divide-y divide-slate-100">{adjustments.map(adjustment => <tr className="hover:bg-slate-50" key={adjustment.id}>
                                <td className="whitespace-nowrap px-4 py-2">{formatEventDate(adjustment.created_at)}</td>
                                <td className="px-4 py-2 font-medium">{adjustment.product?.name ?? 'Producto sin nombre'}</td>
                                <td className="whitespace-nowrap px-4 py-2 tabular-nums">{formatQuantity(adjustment.quantity)}</td>
                                <td className="max-w-72 whitespace-pre-wrap break-words px-4 py-2">{adjustment.reason}</td>
                                <td className="px-4 py-2">{adjustment.creator?.name ?? '—'}</td>
                                <td className="whitespace-nowrap px-4 py-2">{adjustment.reversal_of_id !== null ? `Compensa #${adjustment.reversal_of_id}` : adjustment.reversal_exists ? 'Revertido' : 'Vigente'}</td>
                                <td className="px-4 py-2 print:hidden">{canAdjust && !adjustment.reversal_exists && adjustment.reversal_of_id === null && <button type="button" className="font-medium text-orange-700 hover:underline" onClick={() => openAdjustment(adjustment)}>Revertir</button>}</td>
                            </tr>)}</tbody>
                        </table>}
                    </div>
                    {(isStock ? rows : adjustments).length === 0 && <p className="px-4 py-10 text-center text-sm text-slate-600">{isStock ? 'No hay productos de control que coincidan con los filtros.' : 'No hay ajustes que coincidan con la búsqueda.'}</p>}
                    <Pager page={pagination} countLabel={isStock ? 'productos' : 'ajustes'} />
                </section>
            </div>
            <Modal show={action !== null} onClose={() => setAction(null)} closeable={!form.processing} maxWidth="lg">
                {action && <form className="space-y-4 p-5" onSubmit={submitAdjustment}>
                    <DialogTitle className="text-lg font-semibold">{action === 'new' ? 'Nuevo ajuste de control' : `Revertir ajuste #${action.id}`}</DialogTitle>
                    {action === 'new' ? <>
                        <p className="text-sm text-slate-600">Solo puedes ajustar productos con una apertura de control registrada en esta sucursal.</p>
                        {product ? <div className="flex items-center justify-between gap-3 rounded-lg border px-3 py-2 text-sm"><span>{product.name}</span><button type="button" className="font-medium text-orange-700 hover:underline" onClick={() => { setProduct(null); form.setData('product_id', ''); }}>Cambiar producto</button></div> : <ProductPicker onSelect={selected => { setProduct(selected); form.setData('product_id', String(selected.id)); }} />}
                        <label><span className={labelClass}>Cantidad con signo</span><input className={fieldClass} inputMode="decimal" value={form.data.quantity} onChange={event => form.setData('quantity', event.target.value)} placeholder="Ej. -1.25" required /></label>
                    </> : <p className="text-sm text-slate-700">{action.product?.name ?? 'Producto'} · Cantidad original {formatQuantity(action.quantity)}</p>}
                    <label><span className={labelClass}>Motivo</span><textarea className={fieldClass} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} required minLength={3} maxLength={2000} rows={3} /></label>
                    {Object.entries(form.errors).map(([field, message]) => <InputError key={field} message={message} />)}
                    <div className="flex justify-end gap-2"><SecondaryButton type="button" disabled={form.processing} onClick={() => setAction(null)}>Cancelar</SecondaryButton><PrimaryButton disabled={form.processing || (action === 'new' && !product)}>{form.processing ? 'Guardando…' : action === 'new' ? 'Guardar ajuste' : 'Revertir ajuste'}</PrimaryButton></div>
                </form>}
            </Modal>
            <Modal show={opening !== null} onClose={() => setOpening(null)} closeable={!openingForm.processing} maxWidth="lg">
                {opening && <form className="space-y-4 p-5" onSubmit={submitOpening}>
                    <DialogTitle className="text-lg font-semibold">Registrar apertura</DialogTitle>
                    <p className="text-sm"><strong>{opening.product.name}</strong> · {branch.name}</p>
                    <p className="text-sm">Existencia física de referencia: {formatQuantity(opening.physical_stock)}.</p>
                    <p className="text-sm text-slate-600">El saldo debe corresponder al instante inmediatamente anterior al corte del servidor. Pausa las operaciones de este producto en la sucursal y espera a que terminen antes de contar y registrar. La apertura no cambia el inventario físico.</p>
                    <label><span className={labelClass}>Cantidad inicial de control</span><input className={fieldClass} inputMode="decimal" required
                        value={openingForm.data.quantity} onChange={event => openingForm.setData('quantity', event.target.value)} /></label>
                    <label><span className={labelClass}>Motivo y origen de la existencia</span><textarea className={fieldClass} required minLength={3} maxLength={2000}
                        value={openingForm.data.reason} onChange={event => openingForm.setData('reason', event.target.value)} /></label>
                    {Object.entries(openingForm.errors).map(([field, message]) => <InputError key={field} message={message} />)}
                    <div className="flex justify-end gap-2">
                        <SecondaryButton type="button" disabled={openingForm.processing} onClick={() => setOpening(null)}>Cancelar</SecondaryButton>
                        <PrimaryButton disabled={openingForm.processing}>Registrar apertura</PrimaryButton>
                    </div>
                </form>}
            </Modal>
            <Modal show={detail !== null} onClose={() => setDetail(null)} maxWidth="sm">
                {detail && <div className="space-y-4 p-5">
                    <DialogTitle className="text-lg font-semibold">{detail.product.name}</DialogTitle>
                    <p className="text-sm text-slate-600">{detail.opening_at ? `Corte de apertura (UTC): ${detail.opening_at}` : 'Falta registrar una apertura de control para este producto.'}</p>
                    <dl className="space-y-2 text-sm">{([
                        ['Apertura', detail.opening_quantity], ['Compras netas', detail.purchases_net], ['Traslados netos', detail.transfers_net],
                        ['Salidas confirmadas desde apertura', detail.confirmed_out], ['Ajustes netos desde apertura', detail.adjustments_net],
                        ['Stock de control', detail.stock_control], ['Físico (referencia)', detail.physical_stock],
                        ['Pendiente de control', detail.pending], ['Facturado histórico', detail.confirmed],
                        ['No facturado', detail.not_invoiced], ['Facturado con venta anulada', detail.confirmed_cancelled_sale],
                    ] as const).map(([label, value]) => <div key={label} className="flex justify-between gap-3"><dt>{label}</dt><dd className="tabular-nums">{controlQuantity(value)}</dd></div>)}</dl>
                    <div className="flex justify-end"><SecondaryButton type="button" onClick={() => setDetail(null)}>Cerrar</SecondaryButton></div>
                </div>}
            </Modal>
        </AuthenticatedLayout>
    );
}
