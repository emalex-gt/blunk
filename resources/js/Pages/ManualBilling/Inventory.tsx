import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent } from 'react';

type InventoryRow = {
    product: { id: number; name: string };
    physical_stock: string;
    pending: string;
    adjustments_net: string;
    stock_control: string;
    confirmed: string;
    not_invoiced: string;
};

type Adjustment = {
    id: number;
    product_id: number;
    quantity: string;
    reason: string;
    created_at: string;
    reversal_of_id: number | null;
    reversal_exists: boolean;
};

export default function Inventory({ rows, adjustments, branch, filters, canAdjust }: {
    rows: InventoryRow[];
    adjustments: Adjustment[];
    branch: { name: string };
    filters: { search: string };
    canAdjust: boolean;
}) {
    const errors = Object.values((usePage().props.errors ?? {}) as Record<string, string>);

    function adjust(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        router.post(route('manual-billing.adjust'), {
            product_id: form.get('product_id'),
            quantity: form.get('quantity'),
            reason: form.get('reason'),
            idempotency_key: crypto.randomUUID(),
        }, { preserveScroll: true });
    }

    function reverse(adjustment: Adjustment) {
        const reason = window.prompt('Motivo de reversión');
        if (reason?.trim()) {
            router.post(route('manual-billing.adjustments.reverse', adjustment.id), {
                reason,
                idempotency_key: crypto.randomUUID(),
            }, { preserveScroll: true });
        }
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Inventario de control</h2>}>
            <Head title="Inventario de control" />
            <div className="mx-auto max-w-7xl space-y-4 p-6">
                {errors.length > 0 && <p role="alert" className="text-red-700">{errors.join(' ')}</p>}
                <form onSubmit={event => {
                    event.preventDefault();
                    const form = new FormData(event.currentTarget);
                    router.get(route('manual-billing.inventory'), { search: form.get('search') });
                }} className="flex flex-wrap items-center gap-3">
                    <input name="search" defaultValue={filters.search} placeholder="Producto, código o barras" className="rounded border" />
                    <button type="submit">Buscar</button>
                    <a href={route('manual-billing.inventory.export', filters)}>CSV</a>
                    <button type="button" onClick={() => window.print()}>Imprimir</button>
                </form>
                {canAdjust && rows.length > 0 && <form onSubmit={adjust} className="flex flex-wrap gap-2">
                    <select name="product_id" aria-label="Producto">{rows.map(row => <option value={row.product.id} key={row.product.id}>{row.product.name}</option>)}</select>
                    <input name="quantity" placeholder="Cantidad (+/-)" required />
                    <input name="reason" placeholder="Motivo" required />
                    <button>Ajustar</button>
                </form>}
                <p>Sucursal {branch.name}. Stock de control = físico + pendiente + ajustes netos.</p>
                <div className="overflow-x-auto">
                    <table className="min-w-full bg-white">
                        <thead><tr>{['Producto', 'Físico', 'Pendiente', 'Ajustes', 'Virtual', 'Facturada', 'No factura'].map(label => <th key={label}>{label}</th>)}</tr></thead>
                        <tbody>{rows.map(row => <tr key={row.product.id}>
                            <td>{row.product.name}</td><td>{row.physical_stock}</td><td>{row.pending}</td><td>{row.adjustments_net}</td>
                            <td>{row.stock_control}</td><td>{row.confirmed}</td><td>{row.not_invoiced}</td>
                        </tr>)}</tbody>
                    </table>
                </div>
                <section className="space-y-2">
                    <h3 className="font-semibold">Últimos ajustes</h3>
                    {adjustments.map(adjustment => <div key={adjustment.id}>
                        #{adjustment.id} · producto {adjustment.product_id} · {adjustment.quantity} · {adjustment.reason} · {adjustment.created_at}
                        {adjustment.reversal_of_id !== null && <span> · Compensa #{adjustment.reversal_of_id}</span>}
                        {adjustment.reversal_exists && <span> · Revertido</span>}
                        {canAdjust && !adjustment.reversal_exists && adjustment.reversal_of_id === null && (
                            <button type="button" className="ml-3 underline" onClick={() => reverse(adjustment)}>Revertir</button>
                        )}
                    </div>)}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
