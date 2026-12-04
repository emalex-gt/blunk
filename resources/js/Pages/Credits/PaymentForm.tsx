import Modal from '@/Components/Modal';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { DialogTitle } from '@headlessui/react';
import { useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';

export type PaymentMethods = { id: string; label: string }[];
export type PaymentFormData = { methods: PaymentMethods; branch: string; cash_open: boolean; deferred_check: boolean };
export type PaymentCustomer = { id: number; name: string; doc_number: string | null; current_balance: string | number };
export const creditPrimary = 'rounded-lg bg-orange-600 px-4 py-2 text-sm font-semibold text-white hover:bg-orange-700 disabled:opacity-50';
export const creditSecondary = 'rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50';
export const creditInput = 'rounded-lg border-slate-300 text-sm';

export function paymentMethodLabel(method: string, methods: PaymentMethods) {
    return method === 'bank_transfer' ? 'Transferencia bancaria (histórico)' : methods.find(option => option.id === method)?.label ?? 'Otro método';
}

export function PaymentPrintLink({ allowed }: { allowed: boolean }) {
    const flash = usePage().props.flash as { credit_payment_print_url?: string | null } | undefined;
    const href = flash?.credit_payment_print_url;
    return allowed && href ? <a href={href} target="_blank" rel="noreferrer" className={creditSecondary}>Imprimir comprobante registrado</a> : null;
}

export default function PaymentForm({ config, country, customer, onClose }: {
    config: PaymentFormData; country: string; customer?: PaymentCustomer; onClose: () => void;
}) {
    const [selected, setSelected] = useState(customer);
    const [search, setSearch] = useState('');
    const [results, setResults] = useState<PaymentCustomer[] | null>(null);
    const [loadError, setLoadError] = useState(false);
    const [loading, setLoading] = useState(false);
    const busy = useRef(false);
    const form = useForm({
        idempotency_key: makeOperationKey('credit-payment'),
        customer_id: customer?.id ?? 0,
        amount: '',
        payment_method: config.methods.find(method => method.id === 'cash')?.id ?? config.methods[0]?.id ?? '',
        reference: '',
        notes: '',
    });

    useEffect(() => {
        if (selected) return;
        const controller = new AbortController();
        setLoading(true);
        setLoadError(false);
        const timeout = window.setTimeout(async () => {
            try {
                const response = await fetch(route('credits.payments.customers', { search }), {
                    headers: { Accept: 'application/json' }, signal: controller.signal,
                });
                if (!response.ok) throw new Error('No se pudo cargar clientes.');
                const data = await response.json() as { customers: PaymentCustomer[] };
                if (!controller.signal.aborted) setResults(data.customers);
            } catch {
                if (!controller.signal.aborted) setLoadError(true);
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 200);
        return () => { window.clearTimeout(timeout); controller.abort(); };
    }, [search, selected]);

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!selected || busy.current) return;
        busy.current = true;
        form.post(route('credits.payments.store'), {
            preserveScroll: true,
            onSuccess: onClose,
            onFinish: () => { busy.current = false; },
        });
    }

    const cashBlocked = form.data.payment_method === 'cash' && !config.cash_open;
    const deferred = form.data.payment_method === 'check' && config.deferred_check;
    const errors = form.errors as Record<string, string>;

    return (
        <Modal show maxWidth="lg" onClose={onClose} closeable={!form.processing}>
            <form onSubmit={submit} className="space-y-4 p-5 sm:p-6">
                <DialogTitle className="text-xl font-semibold text-slate-900">Registrar abono</DialogTitle>
                {selected ? (
                    <div className="flex flex-wrap items-start justify-between gap-2 rounded-lg bg-slate-50 p-3 text-sm">
                        <div><strong>{selected.name}</strong>{selected.doc_number && <p className="text-slate-600">{selected.doc_number}</p>}<p className="text-slate-600">{config.branch}</p></div>
                        <div className="text-right"><p className="text-slate-600">Saldo pendiente global</p><strong>{formatCurrency(selected.current_balance, country)}</strong></div>
                        {!customer && <button type="button" className="text-sm font-semibold text-orange-700" onClick={() => setSelected(undefined)}>Cambiar cliente</button>}
                    </div>
                ) : (
                    <div className="space-y-2">
                        <label className="block text-sm font-semibold">Cliente o documento
                            <input value={search} onChange={event => setSearch(event.target.value)} maxLength={120}
                                className={`mt-1 block w-full ${creditInput}`} placeholder="Buscar por nombre o NIT" />
                        </label>
                        {loading && <p role="status" className="text-sm text-slate-600">Buscando clientes…</p>}
                        {loadError && <p role="alert" className="text-sm text-red-700">No se pudieron consultar los clientes. Intenta de nuevo.</p>}
                        {!loading && !loadError && results?.length === 0 && <p className="text-sm text-slate-600">No hay clientes con saldo pendiente para esta búsqueda.</p>}
                        {!loading && !loadError && <ul className="max-h-52 divide-y overflow-y-auto">
                            {results?.map(item => <li key={item.id}>
                                <button type="button" className="flex w-full flex-wrap justify-between gap-2 px-2 py-2 text-left text-sm hover:bg-orange-50"
                                    onClick={() => { setSelected(item); form.setData('customer_id', item.id); }}>
                                    <span>{item.name}{item.doc_number && <span className="ml-2 text-slate-500">{item.doc_number}</span>}</span>
                                    <strong>{formatCurrency(item.current_balance, country)}</strong>
                                </button>
                            </li>)}
                        </ul>}
                    </div>
                )}
                {selected && <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className="text-sm font-semibold">Importe
                            <input type="number" required min="0.01" max={selected.current_balance} step="0.01" value={form.data.amount}
                                onChange={event => form.setData('amount', event.target.value)} className={`mt-1 block w-full ${creditInput}`} />
                        </label>
                        <label className="text-sm font-semibold">Método de pago
                            <select value={form.data.payment_method} required onChange={event => form.setData('payment_method', event.target.value)} className={`mt-1 block w-full ${creditInput}`}>
                                {config.methods.map(method => <option key={method.id} value={method.id}>{method.label}</option>)}
                            </select>
                        </label>
                    </div>
                    {cashBlocked && <p role="status" className="text-sm text-amber-800">El efectivo requiere una caja abierta en {config.branch}. Si abres caja, vuelve a cargar esta pantalla.</p>}
                    {deferred && <p role="status" className="text-sm text-amber-800">El cheque quedará pendiente de aplicación financiera.</p>}
                    <label className="block text-sm font-semibold">Referencia
                        <input value={form.data.reference} maxLength={255} onChange={event => form.setData('reference', event.target.value)} className={`mt-1 block w-full ${creditInput}`} />
                    </label>
                    <label className="block text-sm font-semibold">Observaciones
                        <textarea value={form.data.notes} maxLength={2000} onChange={event => form.setData('notes', event.target.value)} className={`mt-1 block w-full ${creditInput}`} rows={2} />
                    </label>
                </>}
                {Object.entries(errors).map(([key, message]) => <p key={key} role="alert" className="text-sm text-red-700">{message}</p>)}
                <div className="flex flex-wrap justify-end gap-2">
                    <button type="button" className={creditSecondary} onClick={onClose} disabled={form.processing}>Cancelar</button>
                    <button className={creditPrimary} disabled={!selected || form.processing}>{form.processing ? 'Registrando…' : 'Confirmar abono'}</button>
                </div>
            </form>
        </Modal>
    );
}
