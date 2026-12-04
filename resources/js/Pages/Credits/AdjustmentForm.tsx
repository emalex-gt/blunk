import Modal from '@/Components/Modal';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { DialogTitle } from '@headlessui/react';
import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { creditInput, creditPrimary, creditSecondary } from './PaymentForm';

export type Adjustment = {
    id: number; created_at: string; direction: 'debit' | 'credit'; amount: string; reason: string;
    reversal_of_id: number | null; reversed_at: string | null; actor_name: string | null;
};

export default function AdjustmentForm({ customerId, balance, country, adjustment, onClose }: {
    customerId: number; balance: number; country: string; adjustment?: Adjustment; onClose: () => void;
}) {
    const direction = adjustment?.direction === 'debit' ? 'credit' : 'debit';
    const form = useForm({ idempotency_key: makeOperationKey('credit-adjustment'), direction, amount: adjustment?.amount ?? '', reason: '' });
    const locked = useRef(false);
    const cents = Math.round(Number(form.data.amount) * 100);
    const next = (Math.round(balance * 100) + (form.data.direction === 'debit' ? cents : -cents)) / 100;
    const url = adjustment ? route('credits.adjustments.reverse', adjustment.id) : route('credits.accounts.adjustments.store', customerId);

    return <Modal show maxWidth="lg" closeable={!form.processing} onClose={onClose}>
        <form className="space-y-4 p-5 sm:p-6" onSubmit={event => {
            event.preventDefault();
            if (locked.current) return;
            locked.current = true;
            form.post(url, { preserveScroll: true, onSuccess: onClose, onFinish: () => { locked.current = false; } });
        }}>
            <DialogTitle className="text-xl font-semibold">{adjustment ? `Revertir ajuste #${adjustment.id}` : 'Ajustar saldo manualmente'}</DialogTitle>
            <dl className="grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-3 text-sm">
                <div><dt className="text-slate-600">Saldo global anterior</dt><dd className="font-semibold">{formatCurrency(balance, country)}</dd></div>
                <div><dt className="text-slate-600">Saldo global resultante</dt><dd className="font-semibold">{formatCurrency(next, country)}</dd></div>
            </dl>
            {adjustment ? <p className="text-sm">{direction === 'debit' ? 'Aumentar saldo' : 'Reducir saldo'} · {formatCurrency(adjustment.amount, country)}</p> : (
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="text-sm font-semibold">Tipo
                        <select value={form.data.direction} onChange={event => form.setData('direction', event.target.value as 'debit' | 'credit')} className={`mt-1 block w-full ${creditInput}`}>
                            <option value="debit">Aumentar saldo</option><option value="credit">Reducir saldo</option>
                        </select>
                    </label>
                    <label className="text-sm font-semibold">Importe
                        <input type="number" required min="0.01" step="0.01" value={form.data.amount} onChange={event => form.setData('amount', event.target.value)} className={`mt-1 block w-full ${creditInput}`} />
                    </label>
                </div>
            )}
            {next < 0 && <p className="text-sm text-red-700">La operación dejaría un saldo negativo.</p>}
            <label className="block text-sm font-semibold">Motivo
                <textarea required minLength={3} maxLength={2000} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} rows={3} className={`mt-1 block w-full ${creditInput}`} />
            </label>
            {Object.values(form.errors).map(error => <p role="alert" key={error} className="text-sm text-red-700">{error}</p>)}
            <div className="flex flex-wrap justify-end gap-2">
                <button type="button" className={creditSecondary} onClick={onClose} disabled={form.processing}>Cancelar</button>
                <button className={creditPrimary} disabled={form.processing || next < 0}>{form.processing ? 'Guardando…' : adjustment ? 'Confirmar reversión' : 'Registrar ajuste'}</button>
            </div>
        </form>
    </Modal>;
}
