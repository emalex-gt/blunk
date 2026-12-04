import InputError from '@/Components/InputError';
import { PaginationLink, reportCard, reportContent, reportField, reportLabel, reportPrimary, reportSecondary, ReportTableFooter, reportTableHeader } from '@/Components/ReportLayout';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency } from '@/utils/currency';
import { formatQuantity } from '@/utils/quantity';
import { Head, Link, useForm } from '@inertiajs/react';

type Filters = { supplier: string; branch_id: number | null; from: string; to: string };
type Row = (string | number | null)[];
type Props = {
    rows: { data: Row[]; total: number; links: PaginationLink[] };
    headings: string[];
    currency: string;
    country: string;
    filters: Filters;
    branches: { id: number; name: string }[];
    suppliers: { supplier_id: number; supplier_name: string }[];
    exportLimit: number;
};

const numeric = new Set([0, 5, 7, 9, 10]);

export default function Sap({ rows, headings, currency, country, filters, branches, suppliers, exportLimit }: Props) {
    const form = useForm({ ...filters, branch_id: String(filters.branch_id ?? '') });
    const money = (value: string | number) => country === 'GT' || country === 'AR'
        ? formatCurrency(value, country)
        : new Intl.NumberFormat('es', { style: 'currency', currency }).format(Number(value));

    function renderCell(value: Row[number], column: number) {
        if (value === null || value === '') return '—';
        if (column === 5) return formatQuantity(value);
        if (column === 9 || column === 10) return money(value);
        return value;
    }

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-950">Reporte SAP</h2>}>
        <Head title="Reporte SAP" />
        <main className={reportContent}>
            <form className={`${reportCard} space-y-4 p-5`} onSubmit={event => {
                event.preventDefault();
                form.get(route('routes.reports.sap'), { preserveScroll: true });
            }}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h3 className="text-base font-semibold text-slate-950">Filtros</h3>
                    {rows.total <= exportLimit && <a className={reportSecondary} href={route('routes.reports.sap.export', filters)}>Exportar Excel</a>}
                </div>
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <label className={reportLabel}>Empresa / Proveedor
                        <select className={reportField} value={form.data.supplier} onChange={event => form.setData('supplier', event.target.value)}>
                            <option value="all">Todos</option><option value="none">Sin proveedor</option>
                            {suppliers.map(supplier => <option key={supplier.supplier_id} value={supplier.supplier_id}>{supplier.supplier_name}</option>)}
                            {!['all', 'none'].includes(form.data.supplier) && !suppliers.some(supplier => String(supplier.supplier_id) === form.data.supplier)
                                && <option value={form.data.supplier}>Proveedor seleccionado</option>}
                        </select>
                        <InputError message={form.errors.supplier} />
                    </label>
                    {branches.length > 1 && <label className={reportLabel}>Sucursal
                        <select className={reportField} value={form.data.branch_id} onChange={event => form.setData('branch_id', event.target.value)}>
                            <option value="">Sucursales autorizadas</option>
                            {branches.map(branch => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
                        </select>
                        <InputError message={form.errors.branch_id} />
                    </label>}
                    <label className={reportLabel}>Desde
                        <TextInput className="mt-1 block w-full min-w-0" value={form.data.from} onChange={event => form.setData('from', event.target.value)} type="date" required />
                        <InputError message={form.errors.from} />
                    </label>
                    <label className={reportLabel}>Hasta
                        <TextInput className="mt-1 block w-full min-w-0" value={form.data.to} onChange={event => form.setData('to', event.target.value)} type="date" required />
                        <InputError message={form.errors.to} />
                    </label>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button className={reportPrimary} disabled={form.processing}>{form.processing ? 'Aplicando…' : 'Aplicar'}</button>
                    <Link className={reportSecondary} href={route('routes.reports.sap')} preserveScroll>Limpiar</Link>
                </div>
                {rows.total > exportLimit && <p className="text-sm text-amber-900" role="status">La exportación admite hasta {exportLimit.toLocaleString('es')} líneas. Reduce el rango o filtra por proveedor.</p>}
            </form>

            <section className={`${reportCard} overflow-hidden`}>
                <div className="space-y-1 px-5 py-4 text-xs text-slate-600">
                    <h3 className="text-xl font-semibold text-slate-950">Líneas de pedidos</h3>
                    <p>El proveedor se determina por la última compra válida disponible en las sucursales autorizadas, aunque sea de otro período.</p>
                    <p>Código Cliente usa el ID interno como código provisional. Los nombres, códigos y ubicaciones sin datos históricos proceden del catálogo actual.</p>
                </div>
                <div className="overflow-x-auto">
                    <table className="min-w-full text-left text-sm">
                        <thead className={reportTableHeader}><tr>
                            {headings.map((label, index) => <th key={label} scope="col" className={`whitespace-nowrap px-4 py-3 ${numeric.has(index) ? 'text-right' : ''}`}>{label}</th>)}
                        </tr></thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.data.map(row => <tr key={row[0]} className="transition-colors hover:bg-orange-50/30">
                                {row.map((value, index) => <td key={headings[index]} className={`whitespace-nowrap px-4 py-3 align-top ${numeric.has(index) ? 'text-right tabular-nums' : ''}`}>{renderCell(value, index)}</td>)}
                            </tr>)}
                        </tbody>
                    </table>
                </div>
                {!rows.data.length && <p className="px-4 py-12 text-center text-sm text-slate-500">No hay líneas de pedidos para estos filtros.</p>}
                <ReportTableFooter links={rows.links} total={rows.total} />
            </section>
        </main>
    </AuthenticatedLayout>;
}
