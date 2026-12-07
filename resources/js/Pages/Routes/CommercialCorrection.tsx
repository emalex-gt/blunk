import ConfirmDialog from '@/Components/ConfirmDialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, router } from '@inertiajs/react';
import axios from 'axios';
import { FormEvent, useRef, useState } from 'react';

type Line = { product_id: number; name: string; code: string | null; decimal: boolean; quantity: string; total: string };
type Sale = { id: number; number: string; total: string; amount_paid: string; is_credit: boolean; items: Line[] };
type FiscalPlan = {
    plan_id: number; cancellation_id: number | null; cancellation_status: string | null;
    commercial_applied: boolean; certification_status: string | null; complete: boolean;
    can_resume: boolean; error: string | null;
};
const fiscalStatus: Record<string, string> = {
    pending: 'Pendiente', rejected: 'Rechazada', unknown: 'En verificación',
    confirmed: 'Confirmada', certified: 'Certificada', finalized: 'Finalizada',
    manual_resolution_required: 'Revisión manual', retryable: 'Revisión fiscal',
};
type Editor = {
    entry_id: number;
    actor_id: number;
    country: string | null;
    customer: string | null;
    sale: Sale | null;
    original: Sale | null;
    history: (Sale & { reason: string; date: string | null })[];
    block_reason: string | null;
    back_url: string;
    statement_url: string | null;
    can_view_sales: boolean;
    fiscal: boolean;
    fiscal_plan: FiscalPlan | null;
    can_resume_fiscal: boolean;
    finance: { complement: string | null; can_collect: boolean; delivery_cash: boolean; payment_methods: string[]; refund_due: string; refund_options: { id: number; source: 'custody' | 'branch_cash'; available: string }[] };
};
type Product = { id: number; name: string; code: string | null; allow_decimal_quantity: boolean };
type Change = { product_id: number; returned: string; added: string };
type Quote = {
    quote: string;
    total: string;
    difference: string;
    discount: string;
    pending_before: string;
    pending_after: string;
    financial: { paid: string; excess: string; blocked_reason: string | null; requires_confirmation: boolean; custody_status: string | null; settled: boolean; can_finance_difference: boolean };
    changes: Change[];
    lines: { product_id: number; total: string }[];
};
type Item = { product_id: number; quantity: string; returned_quantity?: string; additional_origin?: 'branch_stock' };
type Submission = { sale_id: number; items: Item[]; quote: string; reason: string; idempotency_key: string; confirm_financial?: boolean; finance_difference?: boolean };
type PaymentAction = { endpoint: 'collections' | 'refunds'; data: Record<string, string | number | boolean> };

const primary = 'rounded-lg bg-orange-600 px-4 py-2 text-sm font-semibold text-white hover:bg-orange-700 disabled:opacity-50';
const secondary = 'rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50';
const input = 'rounded-lg border-slate-300 text-sm focus:border-orange-500 focus:ring-orange-500';
const isPositive = (value?: string) => Number(value) > 0;
const paymentLabels: Record<string, string> = { cash: 'Efectivo', card: 'Tarjeta', transfer: 'Transferencia', check: 'Cheque' };

function failure(error: unknown, fallback: string): string {
    if (!axios.isAxiosError(error)) return fallback;
    const data = error.response?.data;
    const messages = data?.errors && Object.values(data.errors).flat();
    return Array.isArray(messages) && typeof messages[0] === 'string'
        ? messages[0]
        : typeof data?.message === 'string' ? data.message : fallback;
}

function savedSubmission<T = Submission>(key: string): T | null {
    try {
        return JSON.parse(sessionStorage.getItem(key) ?? 'null') as T | null;
    } catch {
        return null;
    }
}

function storeSubmission(key: string, value: Submission | PaymentAction | null) {
    try {
        if (value) sessionStorage.setItem(key, JSON.stringify(value));
        else sessionStorage.removeItem(key);
    } catch {
        // The current page still retains the complete request in memory.
    }
}

export default function CommercialCorrection({ editor }: { editor: Editor }) {
    return <CorrectionForm key={editor.sale?.id ?? editor.entry_id} editor={editor} />;
}

function CorrectionForm({ editor }: { editor: Editor }) {
    const money = (amount: string) => formatCurrency(amount, editor.country);
    const storageKey = `route-commercial-correction:${editor.actor_id}:${editor.entry_id}`;
    const [pending, setPending] = useState(() => savedSubmission(storageKey));
    const current = new Map((editor.sale?.items ?? []).map(line => [line.product_id, line]));
    const original = new Map((editor.original?.items ?? []).map(line => [line.product_id, line]));
    const [added, setAdded] = useState<Line[]>([]);
    const [quantities, setQuantities] = useState<Record<number, string>>(() => Object.fromEntries([...current].map(([id, line]) => [id, line.quantity])));
    const [confirmed, setConfirmed] = useState<Record<number, boolean>>({});
    const [financialConfirmed, setFinancialConfirmed] = useState(false);
    const [financeDifference, setFinanceDifference] = useState(false);
    const [reason, setReason] = useState('');
    const [query, setQuery] = useState('');
    const [products, setProducts] = useState<Product[]>([]);
    const [searched, setSearched] = useState(false);
    const [quote, setQuote] = useState<Quote | null>(null);
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const [dialog, setDialog] = useState(false);
    const [applied, setApplied] = useState(false);
    const inFlight = useRef(false);
    const paymentStorage = `route-commercial-finance-${editor.actor_id}-${editor.entry_id}`;
    const [paymentAction, setPaymentAction] = useState(() => savedSubmission<PaymentAction>(paymentStorage));
    const [selectedMethod, setPaymentMethod] = useState('');
    const paymentMethod = editor.finance.payment_methods.includes(selectedMethod) ? selectedMethod : editor.finance.payment_methods[0] ?? '';
    const [paymentMessage, setPaymentMessage] = useState('');
    const editable = Boolean(editor.sale && !editor.block_reason && !pending && !applied && !paymentAction);
    const rows = new Map([...original, ...current, ...added.map(line => [line.product_id, line] as const)]);
    const changes = new Map((quote?.changes ?? []).map(change => [change.product_id, change]));
    const totals = new Map((quote?.lines ?? []).map(line => [line.product_id, line.total]));
    const blockedReason = financeDifference && quote?.financial.can_finance_difference ? null : quote?.financial.blocked_reason;
    const endpoint = (action: 'preview' | 'store' | 'products' | 'fiscal-resume') => route(`routes.delivery-entries.commercial-corrections.${action}`, editor.entry_id);

    const updateQuantities = (next: Record<number, string>) => {
        setQuantities(next);
        setQuote(null);
        setConfirmed({});
        setFinancialConfirmed(false);
        setFinanceDifference(false);
        setError('');
    };

    const request = async (operation: () => Promise<void>) => {
        if (inFlight.current) return;
        inFlight.current = true;
        setBusy(true);
        setError('');
        try {
            await operation();
        } finally {
            inFlight.current = false;
            setBusy(false);
        }
    };

    const submitPayment = (action: PaymentAction) => request(async () => {
        setPaymentMessage('');
        setPaymentAction(action);
        storeSubmission(paymentStorage, action);
        try {
            await axios.post(route(`routes.delivery-entries.commercial-corrections.${action.endpoint}.store`, editor.entry_id), action.data);
            setPaymentAction(null);
            storeSubmission(paymentStorage, null);
            setQuote(null);
            setFinancialConfirmed(false);
            setPaymentMessage(action.endpoint === 'refunds' ? 'Devolución registrada.' : 'Cobro registrado.');
            await new Promise<void>(resolve => router.reload({ only: ['editor'], onFinish: () => resolve() }));
        } catch (error) {
            const status = axios.isAxiosError(error) ? error.response?.status : undefined;
            if (status && [403, 404, 422].includes(status)) {
                setPaymentAction(null);
                storeSubmission(paymentStorage, null);
            }
            setError(failure(error, 'No se pudo confirmar el resultado. Reintenta la misma operación.'));
        }
    });

    const collect = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!editor.sale || !editor.finance.complement) return;
        const form = new FormData(event.currentTarget);
        void submitPayment({ endpoint: 'collections', data: {
            idempotency_key: crypto.randomUUID(), expected_sale_id: editor.sale.id, amount: editor.finance.complement,
            payment_method: paymentMethod, reference: String(form.get('reference') ?? ''),
            confirmed: form.has('confirmed'), receive_cash_in_current_session: form.has('receive_cash'),
        } });
    };

    const refund = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const payment = editor.finance.refund_options.find(option => option.id === Number(form.get('payment')));
        if (!editor.sale || !payment) return;
        void submitPayment({ endpoint: 'refunds', data: {
            idempotency_key: crypto.randomUUID(), sale_id: editor.sale.id, payment_id: payment.id, source: payment.source,
            amount: String(form.get('amount') ?? ''), reason: String(form.get('reason') ?? ''),
            evidence: String(form.get('evidence') ?? ''), confirmed: form.has('confirmed'),
        } });
    };

    const search = (event: FormEvent) => {
        event.preventDefault();
        void request(async () => {
            try {
                const { data } = await axios.get<Product[]>(endpoint('products'), { params: { q: query.trim() } });
                setProducts(data);
                setSearched(true);
            } catch (error) {
                setError(failure(error, 'No se pudo consultar el catálogo.'));
            }
        });
    };

    const itemsFor = (withConfirmation: boolean): Item[] => [...rows.keys()].map(product_id => {
        const change = changes.get(product_id);
        return {
            product_id,
            quantity: quantities[product_id] ?? '0',
            ...(withConfirmation && isPositive(change?.returned) && confirmed[product_id] ? { returned_quantity: change?.returned } : {}),
            ...(withConfirmation && isPositive(change?.added) && confirmed[product_id] ? { additional_origin: 'branch_stock' as const } : {}),
        };
    });

    const calculate = (event: FormEvent) => {
        event.preventDefault();
        if (!editable || !editor.sale) return;
        const saleId = editor.sale.id;
        void request(async () => {
            setQuote(null);
            try {
                const { data } = await axios.post<Quote>(endpoint('preview'), { sale_id: saleId, items: itemsFor(false) });
                setQuote(data);
                setConfirmed({});
                setFinancialConfirmed(false);
                setFinanceDifference(false);
            } catch (error) {
                setError(failure(error, 'No se pudo calcular la liquidación.'));
            }
        });
    };

    const submit = (submission: Submission) => {
        void request(async () => {
            setDialog(false);
            setPending(submission);
            storeSubmission(storageKey, submission);
            try {
                const { data } = await axios.post<{ sale_id: number; complete?: boolean; error?: string | null }>(endpoint('store'), submission);
                if (!data?.sale_id) throw new Error('Respuesta incompleta');
                storeSubmission(storageKey, null);
                setPending(null);
                setApplied(data.complete ?? true);
                if (data.error) setError(data.error);
                await new Promise<void>(resolve => router.reload({ only: ['editor'], onFinish: () => resolve() }));
            } catch (error) {
                if (axios.isAxiosError(error) && error.response?.status === 422) {
                    storeSubmission(storageKey, null);
                    setPending(null);
                    setQuote(null);
                    setError(failure(error, 'Revisa la liquidación y vuelve a calcular.'));
                } else {
                    setError(failure(error, 'No se pudo confirmar el resultado. Reintenta la misma operación.'));
                }
            }
        });
    };

    const resumeFiscal = () => request(async () => {
        try {
            const { data } = await axios.post<FiscalPlan>(endpoint('fiscal-resume'));
            if (data.error) setError(data.error);
        } catch (error) {
            setError(failure(error, 'La corrección queda disponible para recuperación.'));
        }
        await new Promise<void>(resolve => router.reload({ only: ['editor'], onFinish: () => resolve() }));
    });

    const saleRef = (sale: Sale) => editor.can_view_sales
        ? <Link className="font-semibold text-orange-700 hover:underline" href={route('sales.show', sale.id)}>{sale.number}</Link>
        : <strong>{sale.number}</strong>;

    return <AuthenticatedLayout>
        <Head title="Liquidación comercial" />
        <main className="mx-auto max-w-[1800px] space-y-4 px-4 py-5 sm:px-6">
            <Link className="text-sm font-semibold text-orange-700 hover:underline" href={editor.back_url}>Volver a la operación</Link>
            <header>
                <h1 className="text-xl font-semibold text-slate-950">Liquidación comercial</h1>
                <p className="text-sm text-slate-600">{editor.customer} {editor.sale && <>· Venta vigente {saleRef(editor.sale)}</>}</p>
                <p className="mt-1 text-sm text-slate-600">Ajusta los productos entregados y consulta el resultado financiero de la venta vigente.</p>
            </header>
            {editor.block_reason && <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{editor.block_reason}</p>}
            {editor.fiscal && !editor.fiscal_plan && !editor.block_reason && <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                Al confirmar, se guardará el plan y se solicitará la anulación del DTE original. La sustitución comercial se aplicará cuando FEL confirme la anulación.
            </p>}
            {editor.fiscal_plan && <section className="space-y-2 rounded-lg border bg-white p-4 text-sm">
                <h2 className="font-semibold">{editor.fiscal_plan.complete ? 'Corrección fiscal completada' : 'Corrección fiscal pendiente'}</h2>
                <p>Anulación del original · {fiscalStatus[editor.fiscal_plan.cancellation_status ?? ''] ?? 'Por iniciar'}{editor.fiscal_plan.cancellation_id && ` · Solicitud #${editor.fiscal_plan.cancellation_id}`}</p>
                <p>{editor.fiscal_plan.commercial_applied ? 'Sustitución comercial aplicada' : 'Sustitución comercial pendiente'}</p>
                <p>Certificación del reemplazo · {fiscalStatus[editor.fiscal_plan.certification_status ?? ''] ?? 'Por iniciar'}</p>
                {editor.fiscal_plan.error && <p role="alert" className="text-amber-900">{editor.fiscal_plan.error}</p>}
                {editor.can_resume_fiscal && editor.fiscal_plan.can_resume && <button className={secondary} disabled={busy} onClick={() => void resumeFiscal()}>Continuar corrección fiscal</button>}
                {!editor.fiscal_plan.can_resume && !editor.fiscal_plan.complete && <p>La incidencia requiere revisión fiscal con la referencia original.</p>}
            </section>}
            {pending && <section className="flex flex-wrap items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm">
                Hay una confirmación por verificar. El reintento conserva la solicitud original.
                <button className={secondary} disabled={busy} onClick={() => submit(pending)}>Reintentar confirmación</button>
            </section>}
            {applied && <p role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">Liquidación confirmada. Actualizando la venta vigente.</p>}
            {error && <p role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
            {paymentMessage && <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{paymentMessage}</p>}
            {paymentAction && <div className="flex flex-wrap items-center gap-3 rounded-lg bg-amber-50 p-3 text-sm">
                Hay un movimiento por verificar.
                <button className={secondary} disabled={busy} onClick={() => void submitPayment(paymentAction)}>Reintentar el mismo movimiento</button>
            </div>}
            {(editor.finance.complement || isPositive(editor.finance.refund_due)) && <section className="space-y-3 rounded-lg border bg-white p-4 text-sm">
                <h2 className="font-semibold">Cobros y devoluciones</h2>
                {editor.finance.complement && <p>Pendiente de cobro <strong>{money(editor.finance.complement)}</strong></p>}
                {isPositive(editor.finance.refund_due) && <p>Pendiente de devolución <strong>{money(editor.finance.refund_due)}</strong></p>}
                {editor.finance.complement && !editor.finance.can_collect && <p>Un operador autorizado debe registrar el cobro complementario.</p>}
                {editor.finance.can_collect && !editor.finance.payment_methods.length && <p>La sucursal necesita una política de cobro vigente.</p>}
                {editor.finance.can_collect && !paymentAction && !pending && <form onSubmit={collect} className="space-y-3">
                    <fieldset disabled={busy || applied} className="flex flex-wrap items-end gap-3">
                        <label className="grid gap-1">Forma de pago
                            <select className={input} value={paymentMethod} onChange={event => setPaymentMethod(event.target.value)}>
                                {editor.finance.payment_methods.map(method => <option key={method} value={method}>{paymentLabels[method] ?? method}</option>)}
                            </select>
                        </label>
                        <label className="grid gap-1">Referencia<input name="reference" className={input} maxLength={255} /></label>
                        {editor.finance.delivery_cash && paymentMethod === 'cash' && <label className="flex items-center gap-2"><input type="checkbox" name="receive_cash" /> Recibido físicamente en caja</label>}
                        <label className="flex items-center gap-2"><input type="checkbox" name="confirmed" required /> Confirmo que recibí el pago</label>
                        <button className={primary} disabled={!paymentMethod}>Registrar cobro complementario</button>
                    </fieldset>
                </form>}
                {editor.finance.refund_options.length > 0 && !paymentAction && !pending && <form onSubmit={refund}>
                    <fieldset disabled={busy || applied} className="flex flex-wrap items-end gap-3">
                        <label className="grid gap-1">Cobro de origen
                            <select name="payment" className={input} required>
                                {editor.finance.refund_options.map(option => <option key={option.id} value={option.id}>#{option.id} · {option.source === 'custody' ? 'Custodia' : 'Caja'} · {money(option.available)}</option>)}
                            </select>
                        </label>
                        <label className="grid gap-1">Importe<input name="amount" className={input} type="number" step="0.01" min="0.01" max={editor.finance.refund_due} required /></label>
                        <label className="grid gap-1">Motivo<input name="reason" className={input} maxLength={1000} required /></label>
                        <label className="grid gap-1">Evidencia<input name="evidence" className={input} maxLength={2000} required /></label>
                        <label className="flex items-center gap-2"><input type="checkbox" name="confirmed" required /> Confirmo la entrega del efectivo</label>
                        <button className={primary}>Registrar devolución</button>
                    </fieldset>
                </form>}
                {isPositive(editor.finance.refund_due) && !editor.finance.refund_options.length && <p>La devolución requiere un cobro efectivo habilitado y un operador autorizado.</p>}
            </section>}
            {editor.sale && <section className="rounded-lg border bg-white p-4">
                <div className="grid gap-3 text-sm sm:grid-cols-3">
                    <p>Importe vigente <strong className="block text-lg">{money(editor.sale.total)}</strong></p>
                    <p>Importe definitivo <strong className="block text-lg">{quote ? money(quote.total) : '—'}</strong></p>
                    <p>Diferencia <strong className="block text-lg">{quote ? money(quote.difference) : '—'}</strong></p>
                </div>
                {quote && <div className="mt-3 flex flex-wrap gap-x-6 gap-y-1 border-t pt-3 text-sm text-slate-700">
                    <p>{editor.sale.is_credit ? 'Saldo de esta venta en cartera' : 'Pendiente de cobro de esta entrega'}: {money(quote.pending_before)} → {money(quote.pending_after)}</p>
                    {isPositive(quote.discount) && <p>Descuento definitivo: {money(quote.discount)}</p>}
                    {isPositive(quote.financial.excess) && <p>Excedente previsto: {money(quote.financial.excess)}</p>}
                </div>}
                {isPositive(editor.sale.amount_paid) && <p className="mt-2 text-sm text-slate-700">Pagos registrados: <strong>{money(editor.sale.amount_paid)}</strong>
                    {quote?.financial.custody_status === 'held_by_collector' && ' · Pendiente de liquidación de cobros'}
                    {quote?.financial.settled && ' · Cobro liquidado'}
                    {quote?.financial.custody_status === 'posted_to_branch_cash' && !quote.financial.settled && ' · Cobro ingresado en caja'}
                </p>}
                {blockedReason && <p role="alert" className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{blockedReason}</p>}
                {editor.statement_url && <Link href={editor.statement_url} className="mt-2 inline-block text-sm font-semibold text-orange-700">Consultar saldo y abonos en cartera</Link>}
            </section>}
            {editable && <form onSubmit={search} className="rounded-lg border bg-white p-4">
                <label key="search" className="text-sm font-semibold" htmlFor="commercial-product">Agregar producto</label>
                <div className="mt-2 flex flex-wrap gap-2">
                    <input id="commercial-product" className={`${input} min-w-0 flex-1`} value={query} onChange={event => setQuery(event.target.value)} placeholder="Nombre o código" maxLength={80} />
                    <button className={secondary} disabled={busy || query.trim().length < 2}>Buscar</button>
                </div>
                {searched && products.length === 0 && <p className="mt-2 text-sm text-slate-500">Sin resultados.</p>}
                {products.length > 0 && <ul className="mt-2 divide-y">
                    {products.map(product => <li key={product.id} className="flex items-center justify-between gap-2 py-2 text-sm">
                        <span>{product.name} {product.code && <small className="text-slate-500">{product.code}</small>}</span>
                        <button type="button" className={secondary} disabled={busy || isPositive(quantities[product.id])} onClick={() => {
                            if (!rows.has(product.id)) setAdded([...added, { product_id: product.id, name: product.name, code: product.code, decimal: product.allow_decimal_quantity, quantity: '0', total: '0' }]);
                            updateQuantities({ ...quantities, [product.id]: '1' });
                        }}>Agregar</button>
                    </li>)}
                </ul>}
            </form>}
            <form onSubmit={calculate} className="space-y-4 rounded-lg border bg-white p-4">
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[640px] text-sm">
                        <thead className="border-b bg-slate-50 text-slate-700"><tr>
                            <th className="p-2 text-left">Producto</th><th className="p-2 text-right">Original</th><th className="p-2 text-right">Vigente</th>
                            <th className="p-2 text-right">Definitiva</th><th className="p-2 text-right">Importe definitivo</th><th className="p-2 text-left">Inventario</th>
                        </tr></thead>
                        <tbody className="divide-y">
                            {[...rows].map(([id, line]) => {
                                const change = changes.get(id);
                                const returned = isPositive(change?.returned);
                                return <tr key={id}>
                                    <td className="p-2">{line.name}{line.code && <small className="block text-slate-500">{line.code}</small>}</td>
                                    <td className="p-2 text-right tabular-nums">{original.get(id)?.quantity ?? '0'}</td>
                                    <td className="p-2 text-right tabular-nums">{current.get(id)?.quantity ?? '0'}</td>
                                    <td className="p-2 text-right">
                                        <input aria-label={`Cantidad definitiva de ${line.name}`} className={`${input} w-24 text-right`} type="number" min="0"
                                            step={line.decimal ? '0.0001' : '1'} required disabled={!editable || busy} value={quantities[id] ?? '0'}
                                            onChange={event => updateQuantities({ ...quantities, [id]: event.target.value })} />
                                        {editable && isPositive(quantities[id]) && <button type="button" className="mt-1 block w-full text-right text-xs text-rose-700" disabled={busy}
                                            onClick={() => updateQuantities({ ...quantities, [id]: '0' })}>Quitar</button>}
                                    </td>
                                    <td className="p-2 text-right tabular-nums">{quote ? money(totals.get(id) ?? '0') : '—'}</td>
                                    <td className="p-2">
                                        {change && <label className="flex items-start gap-2">
                                            <input type="checkbox" checked={Boolean(confirmed[id])} disabled={!editable || busy} onChange={event => setConfirmed({ ...confirmed, [id]: event.target.checked })} />
                                            <span>{returned ? `Recibí físicamente ${change.returned}` : `Retiré ${change.added} del stock de la sucursal`}</span>
                                        </label>}
                                    </td>
                                </tr>;
                            })}
                        </tbody>
                    </table>
                </div>
                {editable && <div className="space-y-3">
                    {quote?.financial.can_finance_difference && <label className="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" checked={financeDifference} onChange={event => {
                            setFinanceDifference(event.target.checked);
                            setFinancialConfirmed(false);
                        }} />
                        Autorizar {money(quote.pending_after)} como crédito y cobrar después desde cartera.
                    </label>}
                    {quote?.financial.requires_confirmation && !blockedReason && <label className="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" checked={financialConfirmed} onChange={event => setFinancialConfirmed(event.target.checked)} />
                        Confirmo que se conservarán {money(quote.financial.paid)} en pagos y que el saldo de la venta quedará en {money(quote.pending_after)}.
                    </label>}
                    <label className="block text-sm font-semibold">Motivo de modificación
                        <textarea className={`${input} mt-1 block w-full`} rows={2} maxLength={2000} value={reason} onChange={event => setReason(event.target.value)} />
                    </label>
                    <div className="flex flex-wrap gap-2">
                        <button className={secondary} type="button" disabled={busy} onClick={() => updateQuantities(Object.fromEntries([...original].map(([id, row]) => [id, row.quantity])))}>Restaurar cantidades originales</button>
                        <button className={secondary} type="button" disabled={busy} onClick={() => updateQuantities(Object.fromEntries([...current].map(([id, row]) => [id, row.quantity])))}>Restablecer venta vigente</button>
                        <button className={quote ? secondary : primary} disabled={busy}>Calcular ajuste</button>
                        {quote && <button className={primary} type="button" disabled={busy || !reason.trim() || Boolean(blockedReason)
                            || (quote.financial.requires_confirmation && !financialConfirmed) || !quote.changes.every(change => confirmed[change.product_id])}
                            onClick={() => setDialog(true)}>Confirmar liquidación comercial</button>}
                    </div>
                </div>}
            </form>
            {editor.history.length > 0 && <section className="space-y-2 rounded-lg border bg-white p-4">
                <h2 className="font-semibold">Ventas sustituidas</h2>
                {editor.history.map(sale => <details className="rounded-lg border p-3 text-sm" key={sale.id}>
                    <summary className="cursor-pointer">Venta {sale.number} · {money(sale.total)}</summary>
                    <p className="mt-2">{sale.reason}</p>
                    <ul className="mt-2 list-inside list-disc">{sale.items.map(line => <li key={line.product_id}>{line.name} · {line.quantity} · {money(line.total)}</li>)}</ul>
                    {editor.can_view_sales && <div className="mt-2">{saleRef(sale)}</div>}
                </details>)}
            </section>}
            {quote && <ConfirmDialog open={dialog} title="Confirmar liquidación comercial" message={`Se sustituirá la venta vigente por una de ${money(quote.total)}.`}
                confirmLabel="Confirmar liquidación" processing={busy} onCancel={() => setDialog(false)} onConfirm={() => {
                    if (editor.sale && editable) submit({ sale_id: editor.sale.id, quote: quote.quote, reason: reason.trim(), idempotency_key: makeOperationKey('route-commercial'),
                        items: itemsFor(true), confirm_financial: financialConfirmed, finance_difference: financeDifference });
                }} />}
        </main>
    </AuthenticatedLayout>;
}
