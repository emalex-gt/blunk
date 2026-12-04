import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';

type Fuel = { id: number; label: string; price_per_liter: string };
type Nozzle = { id: number; number: number; fuel_product_id: number; is_active: boolean };
type Pump = {
    id: number;
    number: number;
    name: string;
    is_active: boolean;
    supports_manual: boolean;
    supports_automatic: boolean;
    nozzles: Nozzle[];
};

type Props = {
    branch: { id: number; name: string; code: string | null };
    pumps: Pump[];
    fuelProducts: Fuel[];
    flash?: { success?: string | null };
};

function Toggle({ label, checked, onChange, error }: {
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    error?: string;
}) {
    return (
        <div>
            <InputLabel className="flex items-center gap-2">
                <Checkbox checked={checked} onChange={(event) => onChange(event.target.checked)} />
                {label}
            </InputLabel>
            <InputError message={error} />
        </div>
    );
}

function PumpForm({ pump }: { pump?: Pump }) {
    const form = useForm({
        number: pump ? String(pump.number) : '',
        name: pump?.name ?? '',
        supports_manual: pump?.supports_manual ?? true,
        supports_automatic: pump?.supports_automatic ?? false,
        is_active: pump?.is_active ?? true,
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (pump) {
            form.put(route('fuel.pumps.update', pump.id), { preserveScroll: true, errorBag: `pump-${pump.id}` });
        } else {
            form.post(route('fuel.pumps.store'), {
                preserveScroll: true,
                errorBag: 'new-pump',
                onSuccess: () => form.reset(),
            });
        }
    }

    return (
        <form onSubmit={submit}>
            <fieldset disabled={form.processing} className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-[8rem_minmax(0,1fr)]">
                    <div>
                        <InputLabel>
                            Número
                            <TextInput className="mt-1 block w-full" type="number" min={1} max={999} required
                                value={form.data.number} onChange={(event) => form.setData('number', event.target.value)} />
                        </InputLabel>
                        <InputError message={form.errors.number} />
                    </div>
                    <div>
                        <InputLabel>
                            Nombre
                            <TextInput className="mt-1 block w-full" maxLength={80} required
                                value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                        </InputLabel>
                        <InputError message={form.errors.name} />
                    </div>
                </div>
                <div className="flex flex-wrap gap-x-6 gap-y-3">
                    <Toggle label="Captura manual" checked={form.data.supports_manual} error={form.errors.supports_manual}
                        onChange={(checked) => form.setData('supports_manual', checked)} />
                    <Toggle label="Captura automática" checked={form.data.supports_automatic} error={form.errors.supports_automatic}
                        onChange={(checked) => form.setData('supports_automatic', checked)} />
                    {pump && (
                        <Toggle label="Surtidor activo" checked={form.data.is_active} error={form.errors.is_active}
                            onChange={(checked) => form.setData('is_active', checked)} />
                    )}
                </div>
                <PrimaryButton disabled={form.processing}>{pump ? 'Guardar surtidor' : 'Crear surtidor'}</PrimaryButton>
            </fieldset>
        </form>
    );
}

function NozzleForm({ pumpId, nozzle, fuelProducts }: { pumpId: number; nozzle?: Nozzle; fuelProducts: Fuel[] }) {
    const form = useForm({
        number: nozzle ? String(nozzle.number) : '',
        fuel_product_id: nozzle ? String(nozzle.fuel_product_id) : '',
        is_active: nozzle?.is_active ?? true,
    });
    const fuelUnavailable = nozzle && !fuelProducts.some((fuel) => fuel.id === nozzle.fuel_product_id);

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (nozzle) {
            form.put(route('fuel.pumps.nozzles.update', [pumpId, nozzle.id]), {
                preserveScroll: true,
                errorBag: `nozzle-${nozzle.id}`,
            });
        } else {
            form.post(route('fuel.pumps.nozzles.store', pumpId), {
                preserveScroll: true,
                errorBag: `new-nozzle-${pumpId}`,
                onSuccess: () => form.reset(),
            });
        }
    }

    return (
        <form onSubmit={submit}>
            <fieldset disabled={form.processing} className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-[8rem_minmax(0,1fr)]">
                    <div>
                        <InputLabel>
                            Número
                            <TextInput className="mt-1 block w-full" type="number" min={1} max={99} required
                                value={form.data.number} onChange={(event) => form.setData('number', event.target.value)} />
                        </InputLabel>
                        <InputError message={form.errors.number} />
                    </div>
                    <div>
                        <InputLabel>
                            Combustible
                            <select className="mt-1 block w-full rounded-xl border-slate-200 bg-white text-slate-900 focus:border-orange-400 focus:ring-orange-100"
                                value={form.data.fuel_product_id} required
                                onChange={(event) => form.setData('fuel_product_id', event.target.value)}>
                                <option value="">Selecciona un combustible</option>
                                {nozzle && fuelUnavailable && (
                                    <option value={nozzle.fuel_product_id}>Combustible actual no disponible</option>
                                )}
                                {fuelProducts.map((fuel) => (
                                    <option key={fuel.id} value={fuel.id}>{fuel.label} · Q{fuel.price_per_liter}/L</option>
                                ))}
                            </select>
                        </InputLabel>
                        <InputError message={form.errors.fuel_product_id} />
                    </div>
                </div>
                <Toggle label="Manguera activa" checked={form.data.is_active} error={form.errors.is_active}
                    onChange={(checked) => form.setData('is_active', checked)} />
                <PrimaryButton disabled={form.processing || (!nozzle && fuelProducts.length === 0)}>
                    {nozzle ? 'Guardar manguera' : 'Añadir manguera'}
                </PrimaryButton>
            </fieldset>
        </form>
    );
}

function PumpCard({ pump, fuelProducts }: { pump: Pump; fuelProducts: Fuel[] }) {
    return (
        <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="break-words text-lg font-semibold text-slate-900">{pump.number} · {pump.name}</h2>
                <span className="text-sm text-slate-600">{pump.is_active ? 'Activo' : 'Inactivo'}</span>
            </div>
            <details>
                <summary className="cursor-pointer text-sm font-medium text-slate-900">Editar surtidor</summary>
                <div className="mt-3"><PumpForm pump={pump} /></div>
            </details>
            <div className="space-y-2 border-t border-slate-200 pt-4">
                <h3 className="text-sm font-semibold text-slate-900">Mangueras</h3>
                {pump.nozzles.length === 0 && <p className="text-sm text-slate-600">Este surtidor aún no tiene mangueras.</p>}
                {pump.nozzles.map((nozzle) => (
                    <details key={nozzle.id} className="rounded-lg border border-slate-200 p-3">
                        <summary className="cursor-pointer break-words text-sm text-slate-800">
                            Manguera {nozzle.number} · {fuelProducts.find((fuel) => fuel.id === nozzle.fuel_product_id)?.label ?? 'Combustible no disponible'}
                            {' · '}{nozzle.is_active ? 'Activa' : 'Inactiva'}
                        </summary>
                        <div className="mt-3"><NozzleForm pumpId={pump.id} nozzle={nozzle} fuelProducts={fuelProducts} /></div>
                    </details>
                ))}
            </div>
            <details>
                <summary className="cursor-pointer text-sm font-medium text-slate-900">Nueva manguera</summary>
                <div className="mt-3"><NozzleForm pumpId={pump.id} fuelProducts={fuelProducts} /></div>
            </details>
        </section>
    );
}

export default function Pumps({ branch, pumps, fuelProducts, flash }: Props) {
    return (
        <AuthenticatedLayout>
            <Head title="Surtidores Fuel" />
            <div key={branch.id} className="mx-auto max-w-5xl space-y-5 px-4 py-6 sm:px-6">
                <header>
                    <h1 className="text-2xl font-bold text-slate-900">Surtidores y mangueras</h1>
                    <p className="mt-1 text-sm text-slate-600">
                        Sucursal activa · <strong>{branch.name}</strong>{branch.code && ` (${branch.code})`}
                    </p>
                </header>
                {flash?.success && (
                    <p role="status" className="rounded-xl border border-green-200 bg-green-50 p-3 text-sm text-green-800">
                        {flash.success}
                    </p>
                )}
                {fuelProducts.length === 0 && (
                    <p className="text-sm text-slate-600">Esta sucursal no tiene combustibles disponibles para asignar.</p>
                )}
                <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                    <h2 className="text-lg font-semibold text-slate-900">Nuevo surtidor</h2>
                    <PumpForm />
                </section>
                {pumps.length === 0 && <p className="text-sm text-slate-600">Aún no hay surtidores en esta sucursal.</p>}
                {pumps.map((pump) => <PumpCard key={pump.id} pump={pump} fuelProducts={fuelProducts} />)}
            </div>
        </AuthenticatedLayout>
    );
}
