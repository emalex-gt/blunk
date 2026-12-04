import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { reportCard, reportContent, reportField, reportLabel, reportPrimary, reportSecondary } from '@/Components/ReportLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { confirmationDate, confirmationMoney, financialStatuses, paymentMethodLabel, RecordRow, statuses, types } from './Shared';

type Entry = { version: number; from_status: string | null; to_status: string; actor: string | null; occurred_at: string | null; occurred_on: string | null; reason: string | null };
type Action = 'confirm' | 'observe' | 'reopen' | 'reverse' | 'reject';
const labels: Record<Action, string> = { confirm: 'Confirmar', observe: 'Registrar observación', reopen: 'Volver a pendiente', reverse: 'Revertir confirmación', reject: 'Rechazar cheque' };

export default function Show({ record, history, return_url, origin_context, timezone }: {
    record: RecordRow; history: Entry[]; return_url: string | null; origin_context: string; timezone: string;
}) {
    const page = usePage();
    const permissions = (page.props.auth as { permissions?: string[] }).permissions ?? [];
    const errors = Object.values((page.props.errors ?? {}) as Record<string, string>);
    const withContext = (url: string) => `${url}${url.includes('?') ? '&' : '?'}return_to=${encodeURIComponent(origin_context)}`;
    const message = (page.props.flash as { success?: string })?.success;
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [selectedAction, setSelectedAction] = useState<Action | null>(null);
    const formatDate = (date: string | null, day: string | null) => confirmationDate(date, day, timezone);
    const actionLabel = (action: Action) => action === 'confirm' && pendingApplication ? 'Confirmar y aplicar' : labels[action];
    const can = (action: string) => permissions.includes(`payment_confirmations.${action}`);
    const actions: Action[] = [];
    if (['pending', 'observed'].includes(record.status) && can('confirm')) actions.push('confirm');
    if (record.status === 'pending' && can('observe')) actions.push('observe');
    if (record.status === 'observed' && can('observe')) actions.push('reopen');
    if (record.status === 'confirmed' && can('reverse')) actions.push('reverse');
    const pendingApplication = record.financial_status === 'pending_application';
    if (pendingApplication && ['pending', 'observed'].includes(record.status) && permissions.includes('credits.payments.cancel')) actions.push('reject');

    function submit(action: Action) {
        setBusy(true);
        router.patch(route('payment-confirmations.update', record.id), { action, reason, version: record.version, return_to: return_url }, {
            preserveScroll: true, onSuccess: () => { setReason(''); setSelectedAction(null); }, onFinish: () => setBusy(false),
        });
    }

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-950">Control de pago · {types[record.operation_type]} {record.document_number}</h2>}>
        <Head title="Control de pago" />
        <div className={reportContent}>
            <nav className="flex flex-wrap gap-2" aria-label="Navegación de la confirmación">
                <Link className={reportSecondary} preserveScroll href={return_url ?? route('payment-confirmations.index')}>{return_url ? 'Volver al origen' : 'Volver a confirmaciones'}</Link>
                {record.original_url && <Link className={reportSecondary} href={withContext(record.original_url)}>Abrir operación original</Link>}
                {record.payment_url && <Link className={reportSecondary} href={withContext(record.payment_url)}>Ver abono</Link>}
            </nav>
            <section className={`${reportCard} space-y-4 p-5`}>
                <h3 className="text-xl font-semibold text-slate-950">{confirmationMoney(record.amount, record.currency)} · {paymentMethodLabel(record.payment_method)}</h3>
                {(record.customer_name || record.supplier_name) && <p className="font-medium">{record.customer_name ?? record.supplier_name}</p>}
                <dl className="grid gap-4 text-sm text-slate-700 sm:grid-cols-2">
                    <div><dt className="font-semibold">Referencia</dt><dd>{record.reference ?? '—'}</dd></div>
                    <div><dt className="font-semibold">Registro</dt><dd>{formatDate(record.registered_at, record.registered_on)} · {record.registered_name ?? 'Usuario sin identificar'}</dd></div>
                    {record.financial_status && <div><dt className="font-semibold">Aplicación financiera</dt><dd>{financialStatuses[record.financial_status] ?? '—'}{record.applied_at && ` · ${formatDate(record.applied_at, null)}`}</dd></div>}
                    <div>
                        <dt className="font-semibold">Confirmación administrativa</dt>
                        <dd className="mt-1"><span className="inline-flex rounded-full bg-orange-50 px-2.5 py-1 text-xs font-semibold text-orange-800">{statuses[record.status]}</span></dd>
                        {(record.confirmed_at || record.confirmed_on) && <dd className="mt-1">{formatDate(record.confirmed_at, record.confirmed_on)} · {record.confirmed_name ?? 'Usuario sin identificar'}</dd>}
                    </div>
                </dl>
                {record.notes && <p>{record.notes}</p>}
                <div className="flex flex-wrap gap-2">{actions.map(action => <button key={action}
                    className={action === 'confirm' ? reportPrimary : reportSecondary}
                    onClick={() => { setReason(''); setSelectedAction(action); }}>{actionLabel(action)}</button>)}</div>
                {message && <p role="status" className="rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{message}</p>}{!selectedAction && errors.length > 0 && <p role="alert" className="text-sm text-red-700">{errors.join(' ')}</p>}
            </section>
            <Modal show={selectedAction !== null} closeable={!busy} onClose={() => setSelectedAction(null)} maxWidth="md">
                {selectedAction && <form className="space-y-4 p-5" onSubmit={event => { event.preventDefault(); submit(selectedAction); }}>
                    <h3 className="text-lg font-semibold text-slate-950">{actionLabel(selectedAction)}</h3>
                    {selectedAction === 'confirm' && pendingApplication && <p className="text-sm">El abono por cheque se aplicará al saldo del cliente.</p>}
                    {selectedAction !== 'confirm' && <label className={reportLabel}>Motivo
                        <textarea required className={reportField} value={reason} onChange={event => setReason(event.target.value)} maxLength={2000} />
                    </label>}
                    {errors.length > 0 && <p role="alert" className="text-sm text-red-700">{errors.join(' ')}</p>}
                    <div className="flex justify-end gap-2">
                        <button type="button" disabled={busy} onClick={() => setSelectedAction(null)} className={reportSecondary}>Cancelar</button>
                        <button disabled={busy || (selectedAction !== 'confirm' && !reason.trim())} className={reportPrimary}>{busy ? 'Guardando…' : actionLabel(selectedAction)}</button>
                    </div>
                </form>}
            </Modal>
            <section className={`${reportCard} space-y-3 p-5`}><h3 className="text-xl font-semibold text-slate-950">Historial</h3>
                {history.length === 0 && <p className="py-8 text-center text-sm text-slate-500">Sin transiciones registradas.</p>}
                {history.map(entry => <div key={entry.version} className="border-t border-slate-100 pt-3 text-sm text-slate-700">
                    {entry.from_status === 'confirmed' && entry.to_status === 'pending'
                        ? 'Confirmación revertida'
                        : <>{entry.from_status && <span>{statuses[entry.from_status]} → </span>}{statuses[entry.to_status]}</>} · {formatDate(entry.occurred_at, entry.occurred_on)} · {entry.actor ?? 'Usuario sin identificar'}
                    {entry.reason && <p>{entry.reason}</p>}
                </div>)}
            </section>
        </div>
    </AuthenticatedLayout>;
}
