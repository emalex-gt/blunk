import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { financialStatuses, RecordRow, statuses, types } from './Shared';

type Entry = { version: number; from_status: string | null; to_status: string; actor: string | null; occurred_at: string | null; occurred_on: string | null; reason: string | null };
type Action = 'confirm' | 'observe' | 'reopen' | 'reverse' | 'reject';
const labels: Record<Action, string> = { confirm: 'Confirmar', observe: 'Registrar observación', reopen: 'Volver a pendiente', reverse: 'Revertir confirmación', reject: 'Rechazar cheque' };
const formatDate = (date: string | null, day: string | null) => date ? new Date(date).toLocaleString() : day ?? 'Sin fecha registrada';

export default function Show({ record, history }: { record: RecordRow; history: Entry[] }) {
    const page = usePage();
    const permissions = (page.props.auth as { permissions?: string[] }).permissions ?? [];
    const errors = Object.values((page.props.errors ?? {}) as Record<string, string>);
    const message = (page.props.flash as { success?: string })?.success;
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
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
        router.patch(route('payment-confirmations.update', record.id), { action, reason, version: record.version }, {
            preserveScroll: true, onSuccess: () => setReason(''), onFinish: () => setBusy(false),
        });
    }

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Control de pago · {types[record.operation_type]} {record.document_number}</h2>}>
        <Head title="Control de pago" />
        <div className="mx-auto max-w-4xl space-y-4 p-6">
            <div className="flex gap-4"><Link className="text-orange-800 underline" href={route('payment-confirmations.index')}>Ir a la central</Link>{record.original_url && <Link className="text-orange-800 underline" href={record.original_url}>Abrir operación original</Link>}</div>
            <section className="space-y-2 rounded-xl bg-white p-4">
                <h3 className="font-semibold">{statuses[record.status]} · {record.amount} {record.currency} · {record.payment_method}</h3>
                {record.financial_status && <p>Estado financiero · {financialStatuses[record.financial_status]}{record.applied_at && ` · ${formatDate(record.applied_at, null)}`}</p>}
                <p>Referencia {record.reference ?? '—'}</p><p>Registro {formatDate(record.registered_at, record.registered_on)}</p>
                {(record.confirmed_at || record.confirmed_on) && <p>Confirmación {formatDate(record.confirmed_at, record.confirmed_on)}</p>}
                {record.notes && <p>{record.notes}</p>}
                {actions.some(action => action !== 'confirm') && <label className="block">Motivo<textarea className="block w-full rounded border-slate-300" value={reason} onChange={event => setReason(event.target.value)} maxLength={2000} /></label>}
                <div className="flex flex-wrap gap-2">{actions.map(action => <button key={action} className="rounded bg-orange-600 px-3 py-2 text-white disabled:opacity-50" disabled={busy || (action !== 'confirm' && !reason.trim())} onClick={() => submit(action)}>{action === 'confirm' && pendingApplication ? 'Confirmar y aplicar' : labels[action]}</button>)}</div>
                {message && <p role="status">{message}</p>}{errors.length > 0 && <p role="alert" className="text-red-700">{errors.join(' ')}</p>}
            </section>
            <section className="space-y-3 rounded-xl bg-white p-4"><h3 className="font-semibold">Historial</h3>
                {history.length === 0 && <p>Sin transiciones registradas.</p>}
                {history.map(entry => <div key={entry.version} className="border-t pt-2">
                    {entry.from_status && <span>{statuses[entry.from_status]} → </span>}{statuses[entry.to_status]} · {formatDate(entry.occurred_at, entry.occurred_on)} · {entry.actor ?? 'Usuario sin identificar'}
                    {entry.reason && <p>{entry.reason}</p>}
                </div>)}
            </section>
        </div>
    </AuthenticatedLayout>;
}
