import Checkbox from '@/Components/Checkbox';
import DangerButton from '@/Components/DangerButton';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type Branch = { id: number; name: string; code: string | null };
type Pump = { id: number; branch_id: number; number: number; name: string; is_active: boolean };
type Terminal = {
    id: number;
    name: string;
    branch_id: number;
    status: 'pending' | 'paired' | 'expired' | 'revoked';
    pump_ids: number[];
    paired_at: string | null;
};
type PairingCode = { code: string; expires_at: string };
type FormProps = { branches: Branch[]; pumps: Pump[] };
type Props = FormProps & { terminals: Terminal[]; flash?: { success?: string | null } };

const statusLabels = {
    pending: 'Pendiente de vincular',
    paired: 'Vinculado',
    expired: 'Credencial vencida',
    revoked: 'Revocado',
};

function TerminalForm({ branches, pumps, terminal, onSaved }: FormProps & { terminal?: Terminal; onSaved?: () => void }) {
    const form = useForm({
        name: terminal?.name ?? '',
        branch_id: terminal?.branch_id ?? branches[0]?.id ?? 0,
        pump_ids: terminal?.pump_ids ?? ([] as number[]),
    });
    const branchPumps = pumps.filter((pump) => pump.branch_id === form.data.branch_id);
    const pumpErrors = Object.entries(form.errors).filter(([field]) => field.startsWith('pump_ids'));

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (terminal) {
            form.put(route('fuel.terminals.update', terminal.id), {
                preserveScroll: true, errorBag: `terminal-${terminal.id}`, onSuccess: onSaved,
            });
        } else {
            form.post(route('fuel.terminals.store'), {
                preserveScroll: true, errorBag: 'new-terminal', onSuccess: () => form.reset(),
            });
        }
    }

    return (
        <form onSubmit={submit}>
            <fieldset disabled={form.processing} className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <InputLabel>
                            Nombre
                            <TextInput className="mt-1 block w-full" required maxLength={80}
                                value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                        </InputLabel>
                        <InputError message={form.errors.name} />
                    </div>
                    <div>
                        <InputLabel>
                            Sucursal
                            <select className="mt-1 block w-full rounded-xl border-slate-200 bg-white"
                                value={form.data.branch_id} onChange={(event) => form.setData({
                                    ...form.data, branch_id: Number(event.target.value), pump_ids: [],
                                })}>
                                {branches.map((branch) => (
                                    <option key={branch.id} value={branch.id}>{branch.name}{branch.code && ` (${branch.code})`}</option>
                                ))}
                            </select>
                        </InputLabel>
                        <InputError message={form.errors.branch_id} />
                    </div>
                </div>
                {terminal && form.data.branch_id !== terminal.branch_id && (
                    <p className="text-sm text-amber-800">Al cambiar de sucursal se revoca la vinculación actual.</p>
                )}
                <fieldset className="space-y-2">
                    <legend className="text-sm font-medium text-slate-800">Surtidores autorizados</legend>
                    {branchPumps.length === 0 && <p className="text-sm text-slate-600">Esta sucursal aún no tiene surtidores.</p>}
                    <div className="grid gap-2 sm:grid-cols-2">
                        {branchPumps.map((pump) => (
                            <InputLabel key={pump.id} className="flex items-center gap-2">
                                <Checkbox checked={form.data.pump_ids.includes(pump.id)} onChange={(event) => form.setData(
                                    'pump_ids',
                                    event.target.checked
                                        ? [...form.data.pump_ids, pump.id]
                                        : form.data.pump_ids.filter((id) => id !== pump.id),
                                )} />
                                {pump.number} · {pump.name}{!pump.is_active && ' (Inactivo)'}
                            </InputLabel>
                        ))}
                    </div>
                    {pumpErrors.map(([field, error]) => <InputError key={field} message={error} />)}
                </fieldset>
                <PrimaryButton disabled={form.processing}>{terminal ? 'Guardar terminal' : 'Crear terminal'}</PrimaryButton>
            </fieldset>
        </form>
    );
}

function TerminalCard({ terminal, branches, pumps }: FormProps & { terminal: Terminal }) {
    const [pairing, setPairing] = useState<PairingCode | null>(null);
    const [generating, setGenerating] = useState(false);
    const [pairingError, setPairingError] = useState('');
    const revoke = useForm({});
    const branch = branches.find((item) => item.id === terminal.branch_id);

    async function generateCode() {
        setGenerating(true);
        setPairing(null);
        setPairingError('');
        try {
            const response = await window.axios.post<{ data: PairingCode }>(route('fuel.terminals.pairing-code', terminal.id));
            setPairing(response.data.data);
            router.reload({ only: ['terminals'] });
        } catch {
            setPairingError('No se pudo generar el código de vinculación. Inténtalo nuevamente.');
        } finally {
            setGenerating(false);
        }
    }

    function revokeTerminal() {
        setPairing(null);
        revoke.post(route('fuel.terminals.revoke', terminal.id), { preserveScroll: true });
    }

    return (
        <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <div>
                    <h2 className="break-words text-lg font-semibold text-slate-900">{terminal.name}</h2>
                    <p className="text-sm text-slate-600">{branch?.name} · {terminal.pump_ids.length} surtidores asignados</p>
                </div>
                <span className="text-sm font-medium text-slate-700">{statusLabels[terminal.status]}</span>
            </div>
            <details>
                <summary className="cursor-pointer text-sm font-medium text-slate-900">Editar terminal y surtidores</summary>
                <div className="mt-3">
                    <TerminalForm branches={branches} pumps={pumps} terminal={terminal} onSaved={() => setPairing(null)} />
                </div>
            </details>
            <div className="flex flex-wrap items-center gap-3">
                <SecondaryButton type="button" disabled={generating || revoke.processing} onClick={generateCode}>
                    {terminal.status === 'paired' ? 'Desvincular y generar código' : 'Generar código'}
                </SecondaryButton>
                {terminal.status !== 'revoked' && (
                    <DangerButton type="button" disabled={generating || revoke.processing} onClick={revokeTerminal}>Revocar</DangerButton>
                )}
            </div>
            <InputError message={pairingError} />
            {pairing && (
                <div role="status" className="flex flex-wrap items-center gap-3 rounded-lg border border-orange-200 bg-orange-50 p-3 text-sm text-slate-800">
                    <span>Código de un solo uso</span>
                    <code className="font-mono text-lg font-semibold tracking-widest">{pairing.code}</code>
                    <span>Vence a las {new Date(pairing.expires_at).toLocaleTimeString()}</span>
                    <button className="underline" type="button" onClick={() => setPairing(null)}>Ocultar</button>
                </div>
            )}
        </section>
    );
}

export default function Terminals({ branches, pumps, terminals, flash }: Props) {
    return (
        <AuthenticatedLayout>
            <Head title="Terminales Fuel" />
            <div className="mx-auto max-w-5xl space-y-5 px-4 py-6 sm:px-6">
                <h1 className="text-2xl font-bold text-slate-900">Terminales Fuel</h1>
                {flash?.success && (
                    <p role="status" className="rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-800">{flash.success}</p>
                )}
                <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                    <h2 className="text-lg font-semibold text-slate-900">Nuevo terminal</h2>
                    <TerminalForm branches={branches} pumps={pumps} />
                </section>
                {terminals.length === 0 && <p className="text-sm text-slate-600">Aún no hay terminales en tus sucursales.</p>}
                {terminals.map((terminal) => <TerminalCard key={terminal.id} terminal={terminal} branches={branches} pumps={pumps} />)}
            </div>
        </AuthenticatedLayout>
    );
}
