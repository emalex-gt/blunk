import { useForm } from '@inertiajs/react';
import { PayablesLayout, primaryClass } from './Shared';

export default function Settings({ enabled }: { enabled: boolean }) {
    const form = useForm({ enabled });

    return <PayablesLayout title="Configuración de cuentas por pagar">
        <form className="space-y-4 rounded-xl bg-white p-5 shadow-sm" onSubmit={event => {
            event.preventDefault();
            form.patch(route('supplier-payables.settings.update'));
        }}>
            <label className="flex items-center gap-3">
                <input type="checkbox" checked={form.data.enabled} onChange={event => form.setData('enabled', event.target.checked)} />
                Habilitar cuentas por pagar para esta empresa
            </label>
            <p className="text-sm text-slate-600">Las compras a crédito finalizadas a partir de la habilitación generarán deuda.</p>
            <button className={primaryClass} disabled={form.processing}>Guardar configuración</button>
        </form>
    </PayablesLayout>;
}
