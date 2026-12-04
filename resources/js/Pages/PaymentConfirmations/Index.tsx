import { PaginationLink, reportCard, reportContent, reportField, reportLabel, reportPrimary, reportSecondary, ReportTableFooter, reportTableHeader } from '@/Components/ReportLayout';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import { confirmationDate, confirmationMoney, direction, financialStatuses, Method, paymentMethodLabel, RecordRow, statuses, types } from './Shared';

type Props = {
    records: { data: RecordRow[]; total: number; links: PaginationLink[] };
    filters: Record<string, string | number | null>;
    branches: { id: number; name: string }[];
    methods: Record<string, Method[]>;
    summary: { currency: string; operation_type: string; pending: number; pending_amount: string | null; observed: number }[];
    confirmed: { currency: string; operation_type: string; count: number }[];
    timezone: string;
};

export default function Index({ records, filters, branches, methods, summary, confirmed, timezone }: Props) {
    const [selected, setSelected] = useState<number[]>([]);
    const [busy, setBusy] = useState(false);
    const page = usePage();
    const canConfirm = (page.props.auth as { permissions?: string[] }).permissions?.includes('payment_confirmations.confirm');
    const message = (page.props.flash as { success?: string })?.success;
    const errors = Object.values((page.props.errors ?? {}) as Record<string, string>);
    const inside = records.data.filter(record => selected.includes(record.id) && ['pending', 'observed'].includes(record.status));
    const methodOptions = Object.fromEntries(Object.values(methods).flat().map(method => [method.id, method.label]));

    function filter(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setSelected([]);
        const data = Object.fromEntries([...new FormData(event.currentTarget)].filter(([, value]) => value !== ''));
        router.get(route('payment-confirmations.index'), data as Record<string, string>);
    }

    function bulk() {
        setBusy(true);
        router.post(route('payment-confirmations.bulk'), { records: inside.map(({ id, version }) => ({ id, version })), return_to: page.url }, {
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
    const dates = { date_from: 'Desde', date_to: 'Hasta' };
    const search = { customer_name: 'Cliente o documento fiscal', supplier_name: 'Proveedor', document_number: 'Documento' };
    const more = { registered_name: 'Registrado por', confirmed_name: 'Confirmado por', reference: 'Referencia' };

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-950">Confirmaciones de pagos</h2>}>
        <Head title="Confirmaciones de pagos" />
        <div className={reportContent}>
            <form key={page.url} onSubmit={filter} className={`${reportCard} space-y-4 p-5`}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h3 className="text-base font-semibold text-slate-950">Filtros</h3>
                    <a className={reportSecondary} href={route('payment-confirmations.export', filters)}>Exportar CSV</a>
                </div>
                <div className="grid gap-4 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
                    {Object.entries(dates).map(([name, label]) => <label key={name} className={reportLabel}>{label}<input name={name} type="date" defaultValue={filters[name] ?? ''} className={reportField} /></label>)}
                    {Object.entries(selects).map(([name, values]) => <label key={name} className={reportLabel}>{labels[name]}<select name={name} defaultValue={filters[name] ?? ''} className={reportField}><option value="">Todos</option>{Object.entries(values).map(([id, label]) => <option key={id} value={id}>{label}</option>)}</select></label>)}
                </div>
                <div className="grid gap-4 sm:grid-cols-3">
                    {Object.entries(search).map(([name, label]) => <label key={name} className={reportLabel}>{label}<input name={name} type="search" defaultValue={filters[name] ?? ''} className={reportField} /></label>)}
                </div>
                <details open={Object.keys(more).some(key => Boolean(filters[key]))}>
                    <summary className="cursor-pointer text-sm font-semibold text-slate-700">Más filtros</summary>
                    <div className="mt-2 grid gap-4 sm:grid-cols-3">
                        {Object.entries(more).map(([name, label]) => <label key={name} className={reportLabel}>{label}<input name={name} defaultValue={filters[name] ?? ''} className={reportField} /></label>)}
                    </div>
                </details>
                <div className="flex flex-wrap gap-2">
                    <button className={reportPrimary}>Aplicar</button>
                    <Link className={reportSecondary} href={route('payment-confirmations.index')}>Limpiar</Link>
                </div>
            </form>
            {(summary.length > 0 || confirmed.length > 0) && <details className={`${reportCard} px-5 py-3`}>
                <summary className="cursor-pointer text-sm font-semibold">{summary.reduce((total, row) => total + Number(row.pending), 0)} pendientes · {summary.reduce((total, row) => total + Number(row.observed), 0)} observadas · {confirmed.reduce((total, row) => total + Number(row.count), 0)} confirmadas en el período</summary>
                <dl className="mt-3 space-y-1 text-sm">
                    {summary.map(row => <div className="flex flex-wrap justify-between gap-2 py-1" key={row.operation_type + row.currency}>
                        <dt>{direction(row.operation_type)} · {types[row.operation_type]}</dt>
                        <dd>{row.pending} pendientes · {confirmationMoney(row.pending_amount, row.currency)} · {row.observed} observadas</dd>
                    </div>)}
                </dl>
            </details>}
            {message && <p role="status" className="rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{message}</p>}
            {errors.length > 0 && <p role="alert" className="text-red-700">{errors.join(' ')}</p>}
            <section className={`${reportCard} overflow-hidden`}>
                <div className="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                    <h3 className="text-xl font-semibold text-slate-950">Operaciones</h3>
                    {canConfirm && records.data.length > 0 && <button onClick={bulk} disabled={!inside.length || busy} className={reportPrimary}>Confirmar selección ({inside.length})</button>}
                    {inside.some(record => record.financial_status === 'pending_application') && <p className="basis-full text-sm text-slate-700">Los cheques pendientes seleccionados se aplicarán al confirmar.</p>}
                </div>
                <div className="overflow-x-auto">
                <table className="min-w-full text-left text-sm"><thead className={reportTableHeader}><tr>
                    {canConfirm && <th scope="col" className="px-4 py-3"><span className="sr-only">Seleccionar</span></th>}
                    {['Operación', 'Sucursal', 'Método', 'Importe', 'Estado', 'Referencia', 'Registro'].map(label => <th key={label} scope="col" className={`px-4 py-3 ${label === 'Importe' ? 'text-right' : ''}`}>{label}</th>)}
                </tr></thead>
                    <tbody className="divide-y divide-slate-100">{records.data.map(record => <tr key={record.id} className="transition-colors hover:bg-orange-50/30">
                        {canConfirm && <td className="px-4 py-3">{['pending', 'observed'].includes(record.status) && <input aria-label={`Seleccionar control ${record.id}`} type="checkbox" checked={selected.includes(record.id)} onChange={e => setSelected(current => e.target.checked ? [...current, record.id] : current.filter(id => id !== record.id))} />}</td>}
                        <td className="px-4 py-3"><Link className="font-semibold text-orange-800 hover:underline" href={route('payment-confirmations.show', { confirmation: record.id, return_to: page.url })}>{types[record.operation_type]} {record.document_number}</Link>
                            {(record.customer_name || record.supplier_name) && <div className="text-xs text-slate-600">{record.customer_name ?? record.supplier_name}</div>}
                        </td>
                        <td className="px-4 py-3">{branches.find(branch => branch.id === record.branch_id)?.name}</td>
                        <td className="px-4 py-3">{methodOptions[record.payment_method] ?? paymentMethodLabel(record.payment_method)}</td>
                        <td className="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums">{confirmationMoney(record.amount, record.currency)}</td><td className="px-4 py-3"><span className="rounded-full bg-orange-50 px-2.5 py-1 text-xs font-semibold text-orange-900">{statuses[record.status]}</span>{record.financial_status && <div className="mt-1 text-xs text-slate-600">{financialStatuses[record.financial_status]}</div>}</td>
                        <td className="px-4 py-3">{record.reference ?? '—'}</td><td className="px-4 py-3">{confirmationDate(record.registered_at, record.registered_on, timezone)}{record.registered_name && <div className="text-xs text-slate-600">{record.registered_name}</div>}</td>
                    </tr>)}</tbody>
                </table>
                </div>
                {records.data.length === 0 && <p className="px-4 py-12 text-center text-sm text-slate-500">No hay operaciones para los filtros seleccionados.</p>}
                <ReportTableFooter links={records.links} total={records.total} />
            </section>
        </div>
    </AuthenticatedLayout>;
}
