import SuperAdminLayout from '@/Layouts/SuperAdminLayout';
import Modal from '@/Components/Modal';
import { Link, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

type Incident = {
    id: number;
    business: { id: number; name: string } | null;
    sale_id: number;
    cancellation_request_id: number | null;
    internal_reference: string;
    type: string;
    severity: string;
    status: string;
    message: string;
    created_at: string | null;
};

type Paginated<T> = {
    data: T[];
    prev_page_url?: string | null;
    next_page_url?: string | null;
};

const incidentTableLayout = 'overflow-x-auto max-sm:[&_table]:block max-sm:[&_thead]:hidden max-sm:[&_tbody]:block max-sm:[&_tr]:block max-sm:[&_tr]:py-2 max-sm:[&_td]:block max-sm:[&_td]:break-words max-sm:[&_td]:py-1 max-sm:[&_td]:[overflow-wrap:anywhere]';

const fiscalIntentStatus: Record<string, string> = {
    pending: 'Pendiente de consulta',
    unknown: 'Certificación en verificación',
    retryable: 'Revisión fiscal pendiente',
    certified: 'Certificada · cierre local pendiente',
    finalized: 'Certificada y finalizada',
    rejected: 'Rechazada por Digifact',
    cancelled_no_dte: 'Anulada comercialmente sin DTE',
};

type CancellationRow = {
    id: number;
    business: string | null;
    sale_id: number;
    uuid: string;
    environment: string;
    status: string;
    commercial_reversed: boolean;
    error: string | null;
    provider_code?: string | number | null;
};

type CancellationEvent = { id: number; actor_id: number | null; kind: string; created_at: string; data: Record<string, unknown> };
type CancellationDetail = CancellationRow & {
    provider: string;
    issuer: string | null;
    receiver: string | null;
    total: string | null;
    currency: string | null;
    sale_status: string | null;
    branch_name: string | null;
    commercial_reversed_at: string | null;
    commercial_reason: string | null;
    commercial_operator: string | null;
    provider_message: string | null;
    branch_id: number | null;
    finalized: boolean;
    can_finalize: boolean;
    attempt_phase: string;
    retry_token: string | null;
    impossibility_evidence_id: number | null;
    incident_sync_error: string | null;
    incident_registration_pending: boolean;
    provider_cancellation_notice: { reported_cancelled_at: string | null; recorded_at: string | null } | null;
    require_second_admin: boolean;
    original_response: Record<string, unknown> | null;
    events: Paginated<CancellationEvent>;
    reviewable_evidence: CancellationEvent | null;
};

const cancellationStatus: Record<string, string> = {
    pending: 'En proceso', rejected: 'Rechazo informado', unknown: 'Resultado incierto',
    confirmed: 'Confirmada fiscalmente', manual_resolution_required: 'Revisión manual',
};

function CancellationPages({ data }: { data: Paginated<unknown> }) {
    return <nav className="mt-3 flex gap-4 text-sm">
        {data.prev_page_url && <Link href={data.prev_page_url} preserveScroll>Anterior</Link>}
        {data.next_page_url && <Link href={data.next_page_url} preserveScroll>Siguiente</Link>}
    </nav>;
}

function CancellationRecovery({ item }: { item: CancellationDetail }) {
    const [selectedOutcome, setOutcome] = useState('inconclusive');
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState('');
    const canReview = ['pending', 'unknown', 'rejected'].includes(item.status);
    const notice = item.provider_cancellation_notice;
    const outcome = notice && selectedOutcome === 'active' ? 'inconclusive' : selectedOutcome;
    const evidence = item.reviewable_evidence;
    const field = 'rounded-lg border-gray-300 text-sm';

    function submit(event: FormEvent<HTMLFormElement>, action: 'retry' | 'evidence' | 'approve' | 'finalize' | 'restore-incident') {
        event.preventDefault();
        if (busy) return;
        const values = new FormData(event.currentTarget);
        setBusy(true);
        setFeedback('');
        router.post(route(`super-admin.fel-incidents.cancellations.${action}`, item.id), values, {
            preserveScroll: true,
            onError: (errors) => setFeedback(Object.values(errors)[0] ?? 'No se pudo completar la acción.'),
            onSuccess: (page) => {
                const flash = page.props.flash as { success?: string; warning?: string } | undefined;
                setFeedback(flash?.warning ?? flash?.success ?? '');
            },
            onFinish: () => setBusy(false),
        });
    }

    return <div className="mt-4 space-y-4 border-t border-gray-200 pt-4 text-sm">
        <h3 className="font-semibold">Solicitud {item.id} · {item.business} · Venta {item.sale_id}</h3>
        <p className="break-all">{item.uuid} · {item.provider} · {item.environment}</p>
        <p>Emisor {item.issuer ?? '—'} · Receptor {item.receiver ?? '—'} · Total {item.total ?? '—'} {item.currency} · Sucursal {item.branch_name ?? item.branch_id ?? 'Por identificar'}</p>
        <p>Estado fiscal {cancellationStatus[item.status] ?? item.status} · Venta {item.sale_status === 'cancelled' ? 'anulada comercialmente' : 'vigente'}{item.finalized && ' · Solicitud finalizada'}</p>
        {item.commercial_reversed && <p className="rounded-lg bg-amber-50 p-3 break-words">Contingencia registrada por {item.commercial_operator ?? '—'} el {formatLocalDateTime(item.commercial_reversed_at)}. Motivo {item.commercial_reason}</p>}
        {item.provider_message && <p className="break-words">Digifact {item.provider_code != null ? `${item.provider_code} · ` : ''}{item.provider_message}</p>}
        {item.status === 'pending' && !notice && <p>{item.attempt_phase === 'reserved'
            ? 'Envío reservado. La recuperación comprueba que ningún proceso siga activo.'
            : 'No consta un resultado definitivo. Verifica el intento con la fuente antes de autorizar otro envío.'}</p>}
        {notice && <div role="status" className="space-y-1 rounded-lg border p-3">
            {canReview && <p>Digifact informa que el documento ya está anulado. Se requiere verificar su identidad fiscal para completar la conciliación.</p>}
            <p>Fecha informada por Digifact {notice.reported_cancelled_at ? `${notice.reported_cancelled_at.replace('T', ' ')} (zona horaria sin verificar)` : 'no disponible'}</p>
            <p>Registro local de la respuesta {notice.recorded_at ? <time dateTime={notice.recorded_at}>{notice.recorded_at}</time> : 'no disponible'}</p>
        </div>}
        {item.error && (!notice || !canReview) && <p className="text-red-700">{item.error}</p>}
        {item.commercial_reversed && item.can_finalize && !item.finalized && <p className="text-amber-800">La anulación fiscal está confirmada y la reversión comercial ya se ejecutó. El cierre administrativo está pendiente. Solo procede reintentar la finalización local.</p>}
        {item.incident_sync_error && <p className="text-red-700">{item.incident_sync_error}</p>}
        {item.incident_registration_pending && <form onSubmit={(event) => submit(event, 'restore-incident')}>
            <button disabled={busy} className="rounded-lg border px-3 py-1.5">Recuperar incidencia sin llamar a Digifact</button>
        </form>}
        {canReview && item.impossibility_evidence_id && <p className="text-amber-800">Existe evidencia de imposibilidad fiscal. Solo una aclaración posterior de Digifact permite reconsiderar el envío.</p>}
        {feedback && <p role="status" className="rounded-lg bg-gray-50 p-2">{feedback}</p>}
        {item.status === 'unknown' && <p className="text-amber-800">El resultado es incierto. Registra evidencia del intento original. Si la anulación está verificada, concilia sin reenviar.</p>}
        {item.retry_token && (
            <form onSubmit={(event) => submit(event, 'retry')} className="space-y-2 rounded-lg border p-3">
                <h4 className="font-semibold">Reintentar anulación fiscal</h4>
                <input type="hidden" name="retry_token" value={item.retry_token} />
                <label className="grid gap-1">Motivo del reintento<textarea required name="review_note" minLength={15} maxLength={4000} className={field} /></label>
                <label className="block"><input required type="checkbox" name="confirm_send" value="1" /> Confirmo un nuevo envío a Digifact para este DTE.</label>
                <button disabled={busy} className="rounded-lg border px-3 py-1.5">Reintentar anulación fiscal</button>
            </form>
        )}
        {canReview && (
            <form onSubmit={(event) => submit(event, 'evidence')} className="space-y-3 rounded-lg border p-3">
                <h4 className="font-semibold">Registrar evidencia fiscal</h4>
                <p>Consulta el DTE en el <a className="underline" href="https://felpub.c.sat.gob.gt/verificador-web/publico/vistas/verificacionDte.jsf" target="_blank" rel="noreferrer">verificador oficial SAT</a> o en el caso de soporte de Digifact. Adjunta el resultado documental de la consulta.</p>
                <div className="grid gap-2 sm:grid-cols-2">
                    <label className="grid gap-1">Fuente
                        <select name="source" className={field}><option value="digifact_support">Soporte Digifact</option><option value="sat_verifier">Verificador SAT</option></select>
                    </label>
                    <label className="grid gap-1">Resultado
                        <select name="outcome" className={field} value={outcome} onChange={(event) => setOutcome(event.target.value)}>
                            <option value="inconclusive">No concluyente</option><option value="cancelled">Anulación verificada</option>
                            <option value="unresolvable">Anulación fiscal imposible, con respaldo documental</option>
                            {!notice && <option value="active">{item.impossibility_evidence_id ? 'Aclaración de Digifact sobre la imposibilidad fiscal' : 'Vigencia verificada por Digifact'}</option>}
                        </select>
                    </label>
                    {[
                        ['reference', 'Referencia de evidencia'], ['uuid', 'UUID verificado'], ['issuer', 'NIT emisor verificado'],
                        ['receiver', 'Documento del receptor verificado'], ['total', 'Importe verificado'],
                    ].map(([name, label]) => <label key={name} className="grid gap-1">{label}<input required name={name} className={field} /></label>)}
                    <label className="grid gap-1">Ambiente verificado
                        <select name="environment" required className={field} defaultValue=""><option value="" disabled>Seleccionar</option><option value="production">Producción</option><option value="test">Pruebas</option></select>
                    </label>
                    {outcome === 'cancelled' && <label className="grid gap-1">Fecha de anulación (Guatemala)<input required type="datetime-local" name="cancelled_at" className={field} /></label>}
                    <label className="grid gap-1">Cuándo verificaste el resultado (Guatemala)<input required type="datetime-local" step="1" name="observed_at" className={field} /></label>
                    <label className="grid gap-1">Evidencia privada (PDF, PNG o JPEG, hasta 2 MiB)<input required type="file" name="document" accept="application/pdf,image/png,image/jpeg" className={field} /></label>
                </div>
                {outcome === 'active' && <label className="block"><input required type="checkbox" name="prior_attempt_closed" value="1" /> Digifact confirma que el intento anterior terminó y no hay una anulación en curso.</label>}
                {outcome === 'active' && item.impossibility_evidence_id && <input type="hidden" name="clarifies_event_id" value={item.impossibility_evidence_id} />}
                <label className="grid gap-1">Resultado exacto y pasos para verificar la evidencia<textarea required name="notes" minLength={15} maxLength={4000} className={field} /></label>
                <button disabled={busy} className="rounded-lg border px-3 py-1.5">Guardar evidencia sin enviar a Digifact</button>
            </form>
        )}
        {canReview && evidence && (
            <form onSubmit={(event) => submit(event, 'approve')} className="space-y-2 rounded-lg border p-3">
                <h4 className="font-semibold">{item.require_second_admin ? 'Verificación por otro Super Admin' : 'Confirmación de la revisión documental'}</h4>
                <p>Referencia {String(evidence.data.reference)} · {evidence.data.outcome === 'active' ? 'Vigencia' : 'Anulación'} · usuario {evidence.actor_id}</p>
                <p className="whitespace-pre-wrap break-words">{String(evidence.data.notes)}</p>
                <input type="hidden" name="evidence_id" value={evidence.id} />
                <label className="grid gap-1">Referencia comprobada<input required name="reference" className={field} /></label>
                <label className="grid gap-1">Cómo comprobaste el resultado<textarea required name="review_note" minLength={15} maxLength={4000} className={field} /></label>
                <label className="block"><input required type="checkbox" name="independently_verified" value="1" /> {evidence.data.outcome === 'active'
                    ? 'Comprobé que el intento anterior terminó y confirmo un nuevo envío a Digifact.'
                    : 'Consulté la fuente y comprobé la anulación de este DTE.'}</label>
                <button disabled={busy} className="rounded-lg border px-3 py-1.5">{evidence.data.outcome === 'active' ? 'Confirmar y reenviar a Digifact' : 'Conciliar sin enviar a Digifact'}</button>
            </form>
        )}
        {item.can_finalize && (
            <form onSubmit={(event) => submit(event, 'finalize')}><button disabled={busy} className="rounded-lg border px-3 py-1.5">{item.finalized ? 'Reparar el estado fiscal' : 'Reintentar solo la finalización local'}</button></form>
        )}
        {item.original_response && <details><summary className="cursor-pointer">Respuesta original</summary><pre className="overflow-auto whitespace-pre-wrap break-all">{JSON.stringify(item.original_response, null, 2)}</pre></details>}
        <h4 className="font-semibold">Historial de la solicitud</h4>
        {item.events.data.map((event) => <details key={event.id} className="border-b pb-2">
            <summary className="cursor-pointer">{event.kind} · {new Date(event.created_at).toLocaleString('es-GT')} · usuario {event.actor_id ?? '—'}</summary>
            {event.kind === 'evidence_recorded' && Boolean(event.data.document_sha256) && <a className="underline"
                href={route('super-admin.fel-incidents.cancellations.evidence.document', { cancellation: item.id, event: event.id })}>Descargar evidencia privada</a>}
            <pre className="overflow-auto whitespace-pre-wrap break-all">{JSON.stringify(event.data, null, 2)}</pre>
        </details>)}
        <CancellationPages data={item.events} />
    </div>;
}

type FiscalIntent = {
    id: number;
    business: { id: number; name: string } | null;
    sale_id: number | null;
    recovered_invoice_url: string | null;
    certification_retry: {
        issued_at: string | null;
        expires_at: string | null;
        age_seconds: number | null;
        token: string | null;
        reason: string | null;
    } | null;
    branch_id: number | null;
    internal_reference: string;
    provider: string;
    environment: string;
    status: string;
    certification_dispatched_at: string | null;
    can_reconcile: boolean;
    can_review_closed: boolean;
    provisional_cash_total: string | null;
    branch_name: string | null;
    sale_status: string | null;
    sale_total: string | null;
    currency: string | null;
    negative_reconciliation_count: number;
    last_reconciliation_at: string | null;
    next_reconciliation_at: string | null;
    last_reconciliation_result: Record<string, unknown> | null;
    last_reconciliation_error: string | null;
    last_finalization_error: string | null;
    provisional_accepted_at: string | null;
    provisional_accepted_by: string | null;
    created_at: string | null;
};

type LegacyReconciliation = {
    id: number;
    business: { id: number; name: string } | null;
    sale_id: number | null;
    internal_reference: string;
    status: string;
    attempts: number;
    last_error: string | null;
    checked_at: string | null;
};

const statusLabels: Record<string, string> = {
    open: 'Abierta',
    review: 'En revisión',
    reviewed: 'Revisada',
    resolved: 'Alerta cerrada',
};

type ActionFeedback = {
    tone: 'success' | 'warning' | 'error';
    message: string;
};

function formatLocalDateTime(value: string | null): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    return new Intl.DateTimeFormat(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(date);
}

function reconciliationSummary(result: Record<string, unknown> | null): string {
    const outcome = typeof result?.outcome === 'string' ? result.outcome : null;

    const summaries: Record<string, string> = {
        found: 'Documento encontrado en Digifact',
        not_found: 'Digifact no confirmó un documento; la intención sigue en verificación.',
        dispatch_reserved: 'Intento persistido. El resultado del envío está pendiente de confirmación.',
        legacy_dispatch_unverified: 'El envío de la intención histórica queda por verificar.',
        manual_review_required: 'Revisión fiscal manual requerida. La consulta puede repetirse con la referencia original.',
        reconciliation_unavailable: 'Digifact no devolvió un resultado inequívoco; la intención sigue en verificación.',
        certification_ambiguous: 'La certificación continúa en verificación; no se reemitió ningún documento.',
    };

    return outcome ? (summaries[outcome] ?? 'Resultado de conciliación registrado. Revisa el detalle técnico.') : 'Sin resultado de conciliación disponible.';
}

function RetryCertification({ intent, onClose, onResult }: {
    intent: FiscalIntent;
    onClose: () => void;
    onResult: (flash: unknown) => void;
}) {
    const form = useForm({ token: intent.certification_retry?.token ?? '', reason: '', confirm_send: false });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (form.processing || !form.data.token) return;
        form.post(route('super-admin.fel-incidents.intents.retry-certification', intent.id), {
            preserveScroll: true,
            onSuccess: (page) => {
                onResult(page.props.flash);
                onClose();
            },
        });
    }

    return (
        <Modal show closeable={!form.processing} onClose={onClose}>
            <form onSubmit={submit} className="space-y-4 p-5 sm:p-6">
                <h2 className="text-lg font-semibold">Reintentar certificación</h2>
                <p className="text-sm">{intent.business?.name} · Venta #{intent.sale_id} · {intent.environment}</p>
                <p className="break-all text-sm">Referencia {intent.internal_reference}</p>
                <p className="text-sm">Primero se consultará el DTE original. Si Digifact confirma su ausencia y el plazo sigue vigente, se enviará una vez la solicitud original con VALIDAR.</p>
                <label className="block text-sm">Motivo
                    <textarea required minLength={10} maxLength={500} disabled={form.processing}
                        value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)}
                        className="mt-1 block w-full rounded-md border-gray-300" />
                </label>
                <label className="flex items-start gap-2 text-sm">
                    <input type="checkbox" required disabled={form.processing} checked={form.data.confirm_send}
                        onChange={(event) => form.setData('confirm_send', event.target.checked)} />
                    Autorizo el reenvío fiscal de esta venta si se cumplen las condiciones.
                </label>
                {Object.values(form.errors).map((error) => <p role="alert" key={error} className="text-sm text-red-700">{error}</p>)}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" onClick={onClose} disabled={form.processing} className="rounded-md border px-3 py-2 text-sm">Cancelar</button>
                    <button type="submit" disabled={form.processing || !form.data.confirm_send} className="rounded-md bg-orange-600 px-3 py-2 text-sm font-semibold text-white disabled:opacity-60">
                        {form.processing ? 'Verificando…' : 'Confirmar reintento'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}

function ProvisionalCashCancellation({ intent, onClose, onResult }: {
    intent: FiscalIntent;
    onClose: () => void;
    onResult: (flash: unknown) => void;
}) {
    const form = useForm({
        reason: '',
        portal_evidence: '',
        portal_verified_at: '',
        portal_no_dte_confirmed: false,
        cash_refund_confirmed: false,
        physical_return_confirmed: false,
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (form.processing) {
            return;
        }
        form.post(route('super-admin.fel-incidents.intents.cancel-provisional-cash', intent.id), {
            preserveScroll: true,
            onSuccess: (page) => {
                onResult(page.props.flash);
                onClose();
            },
        });
    }

    return (
        <Modal show onClose={() => { if (!form.processing) onClose(); }}>
            <form onSubmit={submit} className="space-y-4 p-5 sm:p-6">
                <h2 className="text-lg font-semibold">Anular comercialmente sin DTE</h2>
                <p className="text-sm text-gray-600">{intent.business?.name} · Venta #{intent.sale_id} · Q{intent.provisional_cash_total}</p>
                <p className="text-sm text-gray-600">Se verificará la referencia original y el reporte diario. El cierre registra la devolución en la caja original y deja abierta la revisión fiscal.</p>
                <label className="block text-sm">Motivo<textarea required minLength={10} maxLength={500} className="mt-1 block w-full rounded-md border-gray-300" value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} /></label>
                <label className="block text-sm">Referencia o descripción de la evidencia del portal<textarea required minLength={10} maxLength={500} className="mt-1 block w-full rounded-md border-gray-300" value={form.data.portal_evidence} onChange={(event) => form.setData('portal_evidence', event.target.value)} /></label>
                <label className="flex items-start gap-2 text-sm"><input type="checkbox" required checked={form.data.portal_no_dte_confirmed} onChange={(event) => {
                    form.setData({
                        ...form.data,
                        portal_no_dte_confirmed: event.target.checked,
                        portal_verified_at: event.target.checked ? new Date().toISOString().replace(/\.\d{3}Z$/, '+00:00') : '',
                    });
                }} />Acabo de verificar en el portal de Digifact que la referencia original no tiene DTE.</label>
                <label className="flex items-start gap-2 text-sm"><input type="checkbox" required checked={form.data.cash_refund_confirmed} onChange={(event) => form.setData('cash_refund_confirmed', event.target.checked)} />Confirmo la devolución efectiva del importe completo desde la caja original.</label>
                <label className="flex items-start gap-2 text-sm"><input type="checkbox" required checked={form.data.physical_return_confirmed} onChange={(event) => form.setData('physical_return_confirmed', event.target.checked)} />Confirmo la devolución física de todos los productos.</label>
                {Object.values(form.errors).map((error) => <p role="alert" key={error} className="text-sm text-red-700">{error}</p>)}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" onClick={onClose} disabled={form.processing} className="rounded-md border px-3 py-2 text-sm">Cerrar</button>
                    <button type="submit" disabled={form.processing} className="rounded-md bg-red-700 px-3 py-2 text-sm font-semibold text-white disabled:opacity-60">Registrar anulación comercial</button>
                </div>
            </form>
        </Modal>
    );
}

export default function Index({ incidents, intents, reconciliations, cancellations, cancellation }: {
    incidents: Paginated<Incident>; intents: Paginated<FiscalIntent>; reconciliations: Paginated<LegacyReconciliation>;
    cancellations: Paginated<CancellationRow>; cancellation: CancellationDetail | null;
}) {
    const [activeIntentAction, setActiveIntentAction] = useState<number | null>(null);
    const [actionFeedback, setActionFeedback] = useState<ActionFeedback | null>(null);
    const [uuidReview, setUuidReview] = useState<{ id: number; uuid: string; reason: string } | null>(null);
    const [cashCancellation, setCashCancellation] = useState<FiscalIntent | null>(null);
    const [certificationRetry, setCertificationRetry] = useState<FiscalIntent | null>(null);

    function markReviewed(id: number) {
        router.post(route('super-admin.fel-incidents.review', id), {}, { preserveScroll: true });
    }

    function resolve(id: number) {
        router.post(route('super-admin.fel-incidents.resolve', id), {}, { preserveScroll: true });
    }

    function showIntentResult(value: unknown) {
        const flash = value as { success?: string | null; warning?: string | null } | undefined;
        setActionFeedback({
            tone: flash?.success && !flash.warning ? 'success' : 'warning',
            message: flash?.warning ?? flash?.success ?? 'Revisa el estado fiscal actualizado antes de continuar.',
        });
    }

    function reconcileIntent(id: number, evidence?: { uuid: string; reason: string }) {
        if (activeIntentAction !== null) {
            return;
        }

        setActionFeedback(null);
        setActiveIntentAction(id);
        router.post(route('super-admin.fel-incidents.intents.reconcile', id), { daily_fallback: true, ...evidence }, {
            preserveScroll: true,
            onSuccess: (page) => {
                showIntentResult(page.props.flash);
                setUuidReview(null);
            },
            onError: (errors) => {
                setActionFeedback({
                    tone: 'error',
                    message: Object.values(errors)[0] ?? 'No se pudo consultar Digifact. Inténtalo nuevamente.',
                });
            },
            onFinish: () => setActiveIntentAction(null),
        });
    }

    function finalizeIntent(id: number) {
        if (activeIntentAction !== null) return;
        setActionFeedback(null);
        setActiveIntentAction(id);
        router.post(route('super-admin.fel-incidents.intents.finalize', id), {}, {
            preserveScroll: true,
            onSuccess: (page) => showIntentResult(page.props.flash),
            onError: (errors) => setActionFeedback({
                tone: 'error',
                message: errors.finalization ?? 'No se pudo completar la finalización local. Revisa el estado de la intención.',
            }),
            onFinish: () => setActiveIntentAction(null),
        });
    }

    function reconcileLegacy(id: number) {
        router.post(route('super-admin.fel-incidents.reconciliations.check', id), {}, { preserveScroll: true });
    }

    return (
        <SuperAdminLayout title="Incidencias FEL">
            <div className="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4">
                <h2 className="font-semibold text-amber-900">Conciliación fiscal centralizada</h2>
                <p className="mt-1 text-sm text-amber-800">Las intenciones pendientes, desconocidas y reintentables se administran únicamente desde Super Admin.</p>
            </div>
            {actionFeedback && (
                <div role="status" className={`mb-6 rounded-xl border p-4 text-sm font-medium ${
                    actionFeedback.tone === 'success'
                        ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                        : actionFeedback.tone === 'warning'
                            ? 'border-amber-200 bg-amber-50 text-amber-900'
                            : 'border-red-200 bg-red-50 text-red-800'
                }`}>
                    {actionFeedback.message}
                </div>
            )}
            <section className="mb-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <h2 className="mb-3 text-lg font-semibold text-gray-900">Anulaciones FEL pendientes</h2>
                {cancellations.data.length === 0 && <p className="text-sm text-gray-500">Sin solicitudes pendientes.</p>}
                {cancellations.data.map((item) => <div key={item.id} className="flex flex-wrap justify-between gap-2 border-b py-2 text-sm">
                    <div>
                        <p>{item.business} · Venta {item.sale_id} · {cancellationStatus[item.status] ?? item.status}{item.commercial_reversed && ' · Contingencia comercial'}</p>
                        {item.error && <p className="text-gray-600">{item.provider_code != null ? `${item.provider_code} · ` : ''}{item.error}</p>}
                    </div>
                    <Link preserveScroll className="underline" href={route('super-admin.fel-incidents.index', { cancellation: item.id })}>Revisar solicitud {item.id}</Link>
                </div>)}
                <CancellationPages data={cancellations} />
                {cancellation && <CancellationRecovery key={cancellation.id} item={cancellation} />}
            </section>
            <div className="mb-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                <h2 className="mb-3 text-lg font-semibold text-gray-900">Intenciones fiscales</h2>
                {intents.data.length === 0 ? (
                    <p className="py-6 text-sm text-gray-500">No hay intenciones fiscales pendientes de revisión.</p>
                ) : (
                    <div className={incidentTableLayout}>
                        <table className="min-w-full divide-y divide-gray-200 text-sm">
                            <thead><tr className="text-left text-xs font-semibold uppercase tracking-wide text-gray-500"><th className="px-3 py-2">Empresa / sucursal</th><th className="px-3 py-2">Intent / referencia</th><th className="px-3 py-2">Estado fiscal / causa</th><th className="px-3 py-2">Consulta Digifact</th><th className="px-3 py-2 text-right">Acciones</th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {intents.data.map((intent) => (
                                    <tr key={intent.id} className="align-top">
                                        <td className="px-3 py-3 font-semibold text-gray-900">{intent.business?.name ?? '-'}<div className="text-xs font-normal text-gray-500">{intent.branch_name ?? (intent.branch_id ? `Sucursal #${intent.branch_id}` : 'Sucursal sin identificar')}</div></td>
                                        <td className="px-3 py-3 text-xs text-gray-700">
                                            <div className="font-mono">#{intent.id} · <span className="break-all">{intent.internal_reference}</span></div>
                                            <div className="mt-1 text-gray-500">Venta #{intent.sale_id ?? '—'}{intent.sale_total && ` · ${intent.sale_total} ${intent.currency ?? ''}`}</div>
                                            {intent.sale_status && <div>{intent.sale_status === 'cancelled' ? 'Venta anulada' : intent.sale_status === 'completed' ? 'Venta completada' : 'Venta pendiente'}</div>}
                                            <div className="text-gray-500">{intent.provider} / {intent.environment} · {formatLocalDateTime(intent.created_at)}</div>
                                        </td>
                                        <td className="px-3 py-3"><div className="font-medium text-gray-800">{fiscalIntentStatus[intent.status] ?? intent.status}</div><div className="mt-1 max-w-md text-xs text-gray-500">{intent.last_reconciliation_error ?? '-'}</div>{intent.last_finalization_error && <div className="mt-1 max-w-md text-xs text-red-700">Finalización: {intent.last_finalization_error}</div>}{intent.provisional_accepted_at && <div className="mt-1 max-w-md text-xs text-amber-700">Constancia aceptada: {formatLocalDateTime(intent.provisional_accepted_at)} · {intent.provisional_accepted_by ?? 'Usuario no registrado'}</div>}</td>
                                        <td className="px-3 py-3 text-xs text-gray-600"><div>Negativas válidas: {intent.negative_reconciliation_count}</div><div>Última: {formatLocalDateTime(intent.last_reconciliation_at)}</div>{intent.status !== 'finalized' && intent.next_reconciliation_at && <div>Siguiente: {formatLocalDateTime(intent.next_reconciliation_at)}</div>}<div className="mt-1 max-w-md">Resultado: {reconciliationSummary(intent.last_reconciliation_result)}</div>{intent.last_reconciliation_result && <details className="mt-1"><summary className="cursor-pointer font-medium text-orange-700">Ver detalle técnico</summary><pre className="mt-1 max-h-48 max-w-md overflow-auto whitespace-pre-wrap break-all rounded bg-gray-50 p-2 text-[11px] text-gray-500">{JSON.stringify(intent.last_reconciliation_result, null, 2)}</pre></details>}</td>
                                        <td className="px-3 py-3">
                                            {intent.certification_dispatched_at && <p className="mb-1 text-right text-xs text-gray-500">Intento registrado: {formatLocalDateTime(intent.certification_dispatched_at)}</p>}
                                            {intent.certification_retry && (
                                                <div className="mb-2 text-right text-xs text-gray-600">
                                                    <p>Emisión fiscal: {formatLocalDateTime(intent.certification_retry.issued_at)}</p>
                                                    {intent.certification_retry.age_seconds !== null && intent.certification_retry.age_seconds >= 0 && (
                                                        <p>Antigüedad: {Math.floor(intent.certification_retry.age_seconds / 3600)} h {Math.floor(intent.certification_retry.age_seconds % 3600 / 60)} min</p>
                                                    )}
                                                    <p>Vencimiento: {formatLocalDateTime(intent.certification_retry.expires_at)}</p>
                                                    {intent.certification_retry.reason && <p className="max-w-xs text-amber-800">{intent.certification_retry.reason}</p>}
                                                </div>
                                            )}
                                            <div className="flex flex-wrap justify-end gap-2">
                                                {intent.certification_retry?.token && <button type="button" disabled={activeIntentAction !== null} onClick={() => {
                                                    setActionFeedback(null);
                                                    setCertificationRetry(intent);
                                                }} className="rounded-md border border-orange-200 px-3 py-1.5 text-xs font-semibold text-orange-700 disabled:opacity-60">Reintentar certificación</button>}
                                                {intent.recovered_invoice_url && <a href={intent.recovered_invoice_url} target="_blank" rel="noopener noreferrer" className="rounded-md border border-orange-200 px-3 py-1.5 text-xs font-semibold text-orange-700">Abrir factura recuperada</a>}
                                                {intent.can_reconcile && <button type="button" onClick={() => reconcileIntent(intent.id)} disabled={activeIntentAction !== null} className="rounded-md border border-orange-200 px-3 py-1.5 text-xs font-semibold text-orange-700 hover:bg-orange-50 disabled:cursor-not-allowed disabled:opacity-60">{activeIntentAction === intent.id ? 'Consultando Digifact...' : 'Consultar y conciliar sin emitir'}</button>}
                                                {(intent.can_reconcile || intent.can_review_closed) && <button type="button" onClick={() => setUuidReview({ id: intent.id, uuid: '', reason: '' })} disabled={activeIntentAction !== null} className="rounded-md border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700">Verificar por UUID</button>}
                                                {intent.provisional_cash_total && <button type="button" onClick={() => setCashCancellation(intent)} disabled={activeIntentAction !== null} className="rounded-md border border-red-200 px-3 py-1.5 text-xs font-semibold text-red-700">Anular comercialmente</button>}
                                                {intent.status === 'certified' && <button type="button" onClick={() => finalizeIntent(intent.id)} disabled={activeIntentAction !== null} className="rounded-md border border-orange-200 px-3 py-1.5 text-xs font-semibold text-orange-700 disabled:opacity-60">{activeIntentAction === intent.id ? 'Finalizando...' : 'Reintentar finalización local'}</button>}
                                            </div>
                                            {uuidReview?.id === intent.id && (
                                                <form className="mt-2 grid gap-2 text-xs" onSubmit={(event) => {
                                                    event.preventDefault();
                                                    reconcileIntent(intent.id, { uuid: uuidReview.uuid.trim(), reason: uuidReview.reason.trim() });
                                                }}>
                                                    <label>Autorización fiscal<input required maxLength={36} value={uuidReview.uuid} onChange={(event) => setUuidReview({ ...uuidReview, uuid: event.target.value })} className="mt-1 block w-full min-w-44 rounded-md border-gray-300 text-xs" /></label>
                                                    <label>Motivo<textarea required minLength={10} maxLength={500} value={uuidReview.reason} onChange={(event) => setUuidReview({ ...uuidReview, reason: event.target.value })} className="mt-1 block w-full rounded-md border-gray-300 text-xs" /></label>
                                                    <div className="flex flex-wrap gap-2">
                                                        <button type="submit" disabled={activeIntentAction !== null} className="rounded-md bg-orange-600 px-3 py-1.5 font-semibold text-white disabled:opacity-60">{intent.can_review_closed ? 'Verificar DTE' : 'Verificar y conciliar'}</button>
                                                        <button type="button" onClick={() => setUuidReview(null)} className="rounded-md border px-3 py-1.5">Cerrar</button>
                                                    </div>
                                                </form>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
            {reconciliations.data.length > 0 && (
                <div className="mb-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                    <h2 className="mb-3 text-lg font-semibold text-gray-900">Conciliaciones legacy</h2>
                    <div className="overflow-x-auto"><table className="min-w-full divide-y divide-gray-200 text-sm"><thead><tr className="text-left text-xs font-semibold uppercase tracking-wide text-gray-500"><th className="px-3 py-2">Empresa</th><th className="px-3 py-2">Referencia</th><th className="px-3 py-2">Estado</th><th className="px-3 py-2">Resultado</th><th className="px-3 py-2" /></tr></thead><tbody className="divide-y divide-gray-100">{reconciliations.data.map((item) => <tr key={item.id}><td className="px-3 py-3">{item.business?.name ?? '-'}</td><td className="px-3 py-3 font-mono text-xs">{item.internal_reference}</td><td className="px-3 py-3">{item.status}</td><td className="px-3 py-3 text-xs text-gray-500">{item.last_error ?? `Consultas: ${item.attempts}`}</td><td className="px-3 py-3 text-right"><button type="button" onClick={() => reconcileLegacy(item.id)} className="rounded-md border border-orange-200 px-3 py-1.5 text-xs font-semibold text-orange-700 hover:bg-orange-50">Consultar Digifact</button></td></tr>)}</tbody></table></div>
                </div>
            )}
            <div className="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
                {incidents.data.length === 0 ? (
                    <div className="py-16 text-center">
                        <h2 className="text-xl font-semibold text-gray-900">No hay incidencias FEL</h2>
                        <p className="mt-2 text-sm text-gray-500">Las certificaciones pendientes de revisar aparecerán aquí.</p>
                    </div>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-gray-200 text-sm">
                            <thead>
                                <tr className="text-left text-xs font-semibold uppercase tracking-wide text-gray-500">
                                    <th className="px-4 py-3">Empresa</th>
                                    <th className="px-4 py-3">Venta</th>
                                    <th className="px-4 py-3">Referencia interna</th>
                                    <th className="px-4 py-3">Tipo</th>
                                    <th className="px-4 py-3">Estado</th>
                                    <th className="px-4 py-3">Fecha</th>
                                    <th className="px-4 py-3 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {incidents.data.map((incident) => (
                                    <tr key={incident.id} className="align-top hover:bg-gray-50">
                                        <td className="px-4 py-3 font-semibold text-gray-900">
                                            {incident.business?.name ?? '-'}
                                            <div className="text-xs font-normal text-gray-500">{incident.message}</div>
                                        </td>
                                        <td className="px-4 py-3 text-gray-600">#{incident.sale_id}</td>
                                        <td className="px-4 py-3 font-mono text-xs text-gray-700">{incident.internal_reference}</td>
                                        <td className="px-4 py-3 text-gray-600">{incident.type}{incident.severity === 'P0' && <span className="ml-2 font-semibold text-red-700">Urgente</span>}</td>
                                        <td className="px-4 py-3">
                                            <span className="rounded-full bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-700">
                                                {statusLabels[incident.status] ?? incident.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-gray-600">{formatLocalDateTime(incident.created_at)}</td>
                                        <td className="px-4 py-3">
                                            <div className="flex justify-end gap-2">
                                                {incident.cancellation_request_id ? <Link
                                                    href={route('super-admin.fel-incidents.index', { cancellation: incident.cancellation_request_id })}
                                                    className="rounded-md border border-gray-300 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-100"
                                                >Revisar anulación</Link> : incident.sale_id && <Link
                                                    href={route('sales.show', incident.sale_id)}
                                                    className="rounded-md border border-gray-300 px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-100"
                                                >
                                                    Ver venta
                                                </Link>}
                                                {incident.status === 'open' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => markReviewed(incident.id)}
                                                        className="rounded-md border border-orange-200 px-3 py-1.5 text-xs font-semibold text-orange-700 hover:bg-orange-50"
                                                    >
                                                        Marcar revisada
                                                    </button>
                                                )}
                                                {!incident.cancellation_request_id && incident.status !== 'resolved' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => resolve(incident.id)}
                                                        className="rounded-md bg-orange-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-orange-700"
                                                    >
                                                        Cerrar alerta administrativa
                                                    </button>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
            {cashCancellation && <ProvisionalCashCancellation key={cashCancellation.id} intent={cashCancellation} onClose={() => setCashCancellation(null)} onResult={showIntentResult} />}
            {certificationRetry && <RetryCertification key={certificationRetry.id} intent={certificationRetry} onClose={() => setCertificationRetry(null)} onResult={showIntentResult} />}
        </SuperAdminLayout>
    );
}
