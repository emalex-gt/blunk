import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm, usePage } from '@inertiajs/react';
import { Method, types } from './Shared';

export default function Settings({ enabled, selected, methods }: { enabled: boolean; selected: Record<string, string[]>; methods: Record<string, Method[]> }) {
    const form = useForm({ enabled, methods: selected });
    const message = (usePage().props.flash as { success?: string })?.success;

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Configurar confirmaciones de pagos</h2>}>
        <Head title="Configurar confirmaciones" />
        <form className="mx-auto max-w-3xl space-y-5 p-6" onSubmit={event => { event.preventDefault(); form.put(route('payment-confirmations.settings.save')); }}>
            <label className="flex gap-2 rounded-xl bg-white p-4"><input type="checkbox" checked={form.data.enabled} onChange={event => form.setData('enabled', event.target.checked)} /> Habilitar el control para operaciones nuevas</label>
            {Object.entries(methods).map(([type, options]) => <fieldset key={type} className="space-y-2 rounded-xl bg-white p-4">
                <legend className="font-semibold">{types[type]}</legend>
                {options.map(method => <label key={method.id} className="flex gap-2"><input type="checkbox" checked={(form.data.methods[type] ?? []).includes(method.id)}
                    onChange={event => {
                        const previous = form.data.methods[type] ?? [];
                        form.setData('methods', { ...form.data.methods, [type]: event.target.checked ? [...previous, method.id] : previous.filter(id => id !== method.id) });
                    }} />{method.label}</label>)}
            </fieldset>)}
            {message && <p role="status">{message}</p>}{Object.values(form.errors).map(error => <p key={error} role="alert" className="text-red-700">{error}</p>)}
            <button disabled={form.processing} className="rounded bg-orange-600 px-4 py-2 text-white">Guardar configuración</button>
        </form>
    </AuthenticatedLayout>;
}
