import { ReceiptHistoryPage, ReceiptHistoryPagination, receiptStatusLabel } from '@/Components/CreditReceiptHistory';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, usePage } from '@inertiajs/react';

type CreditReceipt = {
    id: number;
    receipt_number: number;
    created_at: string;
    status: string;
    subtotal: string | number;
    discount_amount: string | number;
    discount_reason: string | null;
    snapshot_version: number | null;
    total: string | number;
    pending_total: string | number;
    customer_name: string;
    customer_doc_number: string;
    notes: string | null;
    lines: {
        id: number;
        product_name: string;
        quantity: number | string;
        qty_pending: number | string;
        unit_price: string | number;
        discount_amount: string | number;
        line_discount_amount: string | number | null;
        general_discount_amount: string | number | null;
        line_discount_reason: string | null;
        line_total: string | number;
        status: string;
    }[];
};

type RelatedSale = {
    id: number;
    display_number: string;
    document_type: 'invoice' | 'receipt' | null;
    reversed: boolean;
};

export default function Show({
    receipt,
    related_sales,
    can_print,
}: {
    receipt: CreditReceipt;
    related_sales: ReceiptHistoryPage<RelatedSale> | null;
    can_print: boolean;
}) {
    const country = (usePage().props.business as { country?: string } | null)?.country ?? 'GT';

    return (
        <AuthenticatedLayout
            header={<h2 className="text-xl font-semibold leading-tight text-gray-800">Recibo CR-{receipt.receipt_number}</h2>}
        >
            <Head title={`CR-${receipt.receipt_number}`} />

            <div className="py-6">
                <div className="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                    <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                        <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h1 className="text-xl font-semibold text-slate-950">CR-{receipt.receipt_number}</h1>
                                <p className="text-sm text-slate-500">{new Date(receipt.created_at).toLocaleString()}</p>
                                <p className="mt-2 text-sm text-slate-700">{receipt.customer_name} · {receipt.customer_doc_number}</p>
                                <p className="mt-1 text-sm font-semibold text-slate-700">{receiptStatusLabel(receipt.status)}</p>
                            </div>
                            {can_print && (
                                <a href={route('credits.receipts.print', receipt.id)} target="_blank" rel="noopener noreferrer" className="rounded-lg bg-orange-600 px-4 py-2 text-sm font-semibold text-white">
                                    Imprimir
                                </a>
                            )}
                        </div>

                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-slate-200 text-sm">
                                <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                    <tr>
                                        <th className="px-4 py-3">Producto</th>
                                        <th className="px-4 py-3 text-right">Cantidad</th>
                                        <th className="px-4 py-3 text-right">Pendiente</th>
                                        <th className="px-4 py-3 text-right">Precio</th>
                                        <th className="px-4 py-3 text-right">Descuentos</th>
                                        <th className="px-4 py-3 text-right">Total</th>
                                        <th className="px-4 py-3">Estado</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {receipt.lines.map((line) => (
                                        <tr key={line.id}>
                                            <td className="px-4 py-3">
                                                {line.product_name}
                                                {line.line_discount_reason && <p className="text-xs text-slate-500">{line.line_discount_reason}</p>}
                                            </td>
                                            <td className="px-4 py-3 text-right">{line.quantity}</td>
                                            <td className="px-4 py-3 text-right">{line.qty_pending}</td>
                                            <td className="px-4 py-3 text-right">{formatCurrency(Number(line.unit_price), country)}</td>
                                            <td className="px-4 py-3 text-right">
                                                {formatCurrency(Number(line.discount_amount), country)}
                                                {Number(line.line_discount_amount) > 0 && Number(line.general_discount_amount) > 0 && (
                                                    <p className="text-xs text-slate-500">
                                                        Línea {formatCurrency(Number(line.line_discount_amount), country)} · General {formatCurrency(Number(line.general_discount_amount), country)}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right">{formatCurrency(Number(line.line_total), country)}</td>
                                            <td className="px-4 py-3">{receiptStatusLabel(line.status)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="mt-5 text-right">
                            <div>Subtotal <strong>{formatCurrency(Number(receipt.subtotal), country)}</strong></div>
                            {Number(receipt.discount_amount) > 0 && (
                                <div>
                                    {receipt.snapshot_version ? 'Descuento general' : 'Descuento'} <strong>{formatCurrency(Number(receipt.discount_amount), country)}</strong>
                                    {receipt.discount_reason && <p className="text-xs text-slate-500">{receipt.discount_reason}</p>}
                                </div>
                            )}
                            <div>Total original <strong>{formatCurrency(Number(receipt.total), country)}</strong></div>
                            <div>Importe pendiente <strong>{formatCurrency(Number(receipt.pending_total), country)}</strong></div>
                        </div>
                        {receipt.notes && <p className="mt-4 whitespace-pre-wrap text-sm text-slate-700">{receipt.notes}</p>}
                    </section>

                    {related_sales && (related_sales.data.length > 0 || related_sales.prev_page_url) && (
                        <section className="mt-5 rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                            <h2 className="mb-3 text-lg font-semibold text-slate-950">Documentos de venta relacionados</h2>
                            <ul className="divide-y divide-slate-100 text-sm">
                                {related_sales.data.map((sale) => (
                                    <li key={sale.id} className="flex items-center justify-between gap-3 py-2">
                                        <Link href={route('sales.show', sale.id)} className="font-semibold text-orange-600">
                                            {sale.document_type === 'invoice' ? 'Factura' : sale.document_type === 'receipt' ? 'Recibo' : 'Venta'} {sale.display_number}
                                        </Link>
                                        {sale.reversed && <span className="text-slate-500">Reversada</span>}
                                    </li>
                                ))}
                            </ul>
                            <ReceiptHistoryPagination page={related_sales} />
                        </section>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
