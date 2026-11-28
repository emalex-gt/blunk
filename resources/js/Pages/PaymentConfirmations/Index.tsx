import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import { direction, financialStatuses, Method, RecordRow, statuses, types } from './Shared';

type Props = {
    records: { data: RecordRow[]; links: { url: string | null; label: string; active: boolean }[] };
    filters: Record<string, string | number | null>;
    branches: { id: number; name: string }[];
    methods: Record<string, Method[]>;
    summary: { currency: string; operation_type: string; pending: number; pending_amount: string | null; observed: number }[];
    confirmed: { currency: string; operation_type: string; count: number }[];
};

export default function Index({ records, filters, branches, methods, summary, confirmed }: Props) {
    const [selected, setSelected] = useState<number[]>([]);
    const [busy, setBusy] = useState(false);
    const page = usePage();
    const canConfirm = (page.props.auth as { permissions?: string[] }).permissions?.includes('payment_confirmations.confirm');
    const message = (page.props.flash as { success?: string })?.success;
    const errors = Object.values((page.props.errors ?? {}) as Record<string, string>);
    const inside = records.data.filter(record => selected.includes(record.id));
    const methodOptions = Object.fromEntries(Object.values(methods).flat().map(method => [method.id, method.label]));

    function filter(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setSelected([]);
        const data = Object.fromEntries([...new FormData(event.currentTarget)].filter(([, value]) => value !== ''));
        router.get(route('payment-confirmations.index'), data as Record<string, string>);
    }

    function bulk() {
        setBusy(true);
        router.post(route('payment-confirmations.bulk'), { records: inside.map(({ id, version }) => ({ id, version })) }, {
            preserveScroll: true, onSuccess: () => setSelected([]), onFinish: () => setBusy(false),
        });
    }

    const selects = {
        branch_id: Object.fromEntries(branches.map(branch => [branch.id, branch.name])),
        operation_type: types,
        payment_method: methodOptions,
        status: statuses,
    };
    const labels: Record<string, string> = { branch_id: 'Sucursal', operation_type: 'Tipo', payment_method: 'Método', status: 'Estado' };
    const inputs = { date_from: 'Desde', date_to: 'Hasta', customer_id: 'ID de cliente', supplier_id: 'ID de proveedor',
        document_number: 'Documento', reference: 'Referencia', registered_by: 'ID de quien registró', confirmed_by: 'ID de quien confirmó' };

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Confirmaciones de pagos</h2>}>
        <Head title="Confirmaciones de pagos" />
        <div className="mx-auto max-w-7xl space-y-4 p-6">
            <form onSubmit={filter} className="grid gap-3 rounded-xl bg-white p-4 sm:grid-cols-3 lg:grid-cols-4">
                {Object.entries(selects).map(([name, values]) => <label key={name}>{labels[name]}<select name={name} defaultValue={filters[name] ?? ''} className="block w-full rounded border-slate-300"><option value="">Todos</option>{Object.entries(values).map(([id, label]) => <option key={id} value={id}>{label}</option>)}</select></label>)}
                {Object.entries(inputs).map(([name, label]) => <label key={name}>{label}<input name={name} type={name.startsWith('date') ? 'date' : 'text'} defaultValue={filters[name] ?? ''} className="block w-full rounded border-slate-300" /></label>)}
                <button className="rounded bg-orange-600 px-3 py-2 text-white">Filtrar</button>
                <a className="self-center text-orange-800 underline" href={route('payment-confirmations.export', filters)}>Exportar CSV</a>
            </form>
            <section className="grid gap-3 sm:grid-cols-3">
                {summary.map(row => <div key={row.operation_type + row.currency} className="rounded-xl bg-white p-4">
                    <h3 className="font-semibold">{direction(row.operation_type)} · {types[row.operation_type]} · {row.currency}</h3>
                    <p>{row.pending} pendientes · {row.pending_amount ?? '0'} por verificar</p><p>{row.observed} observadas</p>
                </div>)}
                {confirmed.map(row => <div key={row.operation_type + row.currency} className="rounded-xl bg-white p-4">
                    {row.count} confirmaciones en el período · {direction(row.operation_type)} · {types[row.operation_type]} · {row.currency}
                </div>)}
            </section>
            {message && <p role="status" className="rounded bg-green-50 p-3">{message}</p>}
            {errors.length > 0 && <p role="alert" className="text-red-700">{errors.join(' ')}</p>}
            {canConfirm && <button onClick={bulk} disabled={!inside.length || busy} className="rounded bg-orange-600 px-3 py-2 text-white disabled:opacity-50">Confirmar selección ({inside.length})</button>}
            {inside.some(record => record.financial_status === 'pending_application') && <p className="text-sm text-slate-700">Los cheques pendientes seleccionados se aplicarán al confirmar.</p>}
            <div className="overflow-x-auto rounded-xl bg-white">
                <table className="w-full text-left text-sm"><thead><tr>{['', 'Operación', 'Sucursal', 'Método', 'Importe', 'Estado', 'Referencia', 'Registro'].map((label, index) => <th key={index} className="p-3">{label}</th>)}</tr></thead>
                    <tbody>{records.data.map(record => <tr key={record.id} className="border-t">
                        <td className="p-3">{canConfirm && ['pending', 'observed'].includes(record.status) && <input aria-label={`Seleccionar control ${record.id}`} type="checkbox" checked={selected.includes(record.id)} onChange={e => setSelected(current => e.target.checked ? [...current, record.id] : current.filter(id => id !== record.id))} />}</td>
                        <td className="p-3"><Link className="text-orange-800 underline" href={route('payment-confirmations.show', record.id)}>{types[record.operation_type]} {record.document_number}</Link></td>
                        <td className="p-3">{branches.find(branch => branch.id === record.branch_id)?.name}</td>
                        <td className="p-3">{methodOptions[record.payment_method] ?? record.payment_method}</td>
                        <td className="p-3">{record.amount} {record.currency}</td><td className="p-3">{statuses[record.status]}{record.financial_status && <div className="text-xs text-slate-600">{financialStatuses[record.financial_status]}</div>}</td>
                        <td className="p-3">{record.reference ?? '—'}</td><td className="p-3">{record.registered_at ? new Date(record.registered_at).toLocaleString() : record.registered_on ?? '—'}</td>
                    </tr>)}</tbody>
                </table>
                {records.data.length === 0 && <p className="p-4">No hay operaciones para los filtros seleccionados.</p>}
            </div>
            <nav className="flex flex-wrap gap-2" aria-label="Páginas">{records.links.map((link, i) => link.url && <Link key={i} href={link.url} className={link.active ? 'font-bold' : 'underline'}>{i === 0 ? 'Anterior' : i === records.links.length - 1 ? 'Siguiente' : link.label}</Link>)}</nav>
        </div>
    </AuthenticatedLayout>;
}
