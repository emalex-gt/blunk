import { ConfirmationLinks, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import Toast from '@/Components/Toast';
import { useToast } from '@/hooks/useToast';
import { makeOperationKey } from '@/lib/idempotency';
import { formatCurrency } from '@/utils/currency';
import { formatQuantity } from '@/utils/quantity';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useRef, useState } from 'react';

type SaleDetail = {
    id: number;
    business_number: number | null;
    display_number: string;
    status: 'completed' | 'cancelled';
    document_type: 'receipt' | 'invoice';
    created_at_local: string | null;
    cancelled_at_local: string | null;
    cancellation_reason: string | null;
    fel_cancellation_label: string | null;
    fel_cancellation_closure_pending: boolean;
    total: number;
    subtotal_before_discount: number;
    discount_type: 'fixed' | 'percent' | null;
    discount_value: number;
    discount_amount: number;
    discount_reason: string | null;
    payment_method: string;
    note: string | null;
    certification_status: string | null;
    fel_uuid: string | null;
    fel_series: string | null;
    fel_number: string | null;
    fel_internal_reference: string | null;
    fel_issued_at: string | null;
    fel_certified_at: string | null;
    has_fel_xml: boolean;
    has_fel_html: boolean;
    has_fel_pdf: boolean;
    created_by: string | null;
    cancelled_by: string | null;
    customer: {
        name: string;
        doc_type: string | null;
        doc_number: string | null;
        address: string | null;
        phone: string | null;
    } | null;
    items: {
        id: number;
        product_name: string;
        code: string | null;
        quantity: string;
        unit_price: number;
        price_type_name: string | null;
        price_source: 'price_list' | 'last_customer_price' | 'manual' | null;
        manual_price: boolean;
        discount_amount: number;
        total_before_discount: number;
        total_after_discount: number;
        total: number;
    }[];
    payments: {
        id: number;
        method: string;
        amount: number;
        reference: string | null;
        details: Record<string, string>;
    }[];
    electronic_document: {
        id: number;
        status: string;
        uuid: string | null;
        series: string | null;
        number: string | null;
        internal_reference: string | null;
        issued_at: string | null;
        certification_date: string | null;
        error_message: string | null;
        cancelled_at: string | null;
        has_printable_document: boolean;
        technical_response: Record<string, unknown> | null;
    } | null;
    fel_attempts: {
        id: number;
        status: string;
        internal_reference: string;
        issued_at: string | null;
        started_at: string | null;
        finished_at: string | null;
        error_message: string | null;
    }[];
    fel_incidents: {
        id: number;
        type: string;
        severity: string;
        status: string;
        message: string;
        created_at: string | null;
    }[];
};

const paymentLabels: Record<string, string> = {
    cash: 'Efectivo',
    card: 'Tarjeta',
    transfer: 'Transferencia',
    check: 'Cheque',
    mercadopago: 'MercadoPago',
    bizum: 'Bizum',
    other: 'Otro',
};

const priceSourceLabels: Record<string, string> = {
    price_list: 'Lista',
    last_customer_price: 'Ultimo cliente',
    manual: 'Manual',
};

function priceSourceLabel(source: SaleDetail['items'][number]['price_source']) {
    return source ? (priceSourceLabels[source] ?? source) : '-';
}

type ContingencyOffer = { request_id: number; status: 'rejected' | 'unknown'; code: string | number | null; message: string | null };

export default function Show({ sale, canCancel, contingencyOffer, paymentConfirmations, return_to }: {
    sale: SaleDetail; canCancel?: boolean; contingencyOffer?: ContingencyOffer | null; paymentConfirmations?: ConfirmationRows; return_to?: string | null;
}) {
    const page = usePage();
    const business = page.props.business as { country?: string | null } | null;
    const auth = page.props.auth as {
        user?: {
            role?: string | null;
            is_super_admin?: boolean | null;
        } | null;
        permissions?: string[];
    };
    const country = business?.country ?? 'GT';
    const [showCancelModal, setShowCancelModal] = useState(false);
    const [showContingencyModal, setShowContingencyModal] = useState(false);
    const [showTechnicalModal, setShowTechnicalModal] = useState(false);
    const [cancelKey, setCancelKey] = useState(() => makeOperationKey('sale-cancel'));
    const cancelLockedRef = useRef(false);
    const cancelForm = useForm({ idempotency_key: cancelKey, reason: '' });
    const contingencyForm = useForm({ reason: '', confirmed: false });
    const retryForm = useForm({});
    const toast = useToast();
    const isCancelled = sale.status === 'cancelled';
    const felStatus = sale.certification_status ?? sale.electronic_document?.status ?? null;
    const canRetryFel = sale.document_type === 'invoice' && ['unknown', 'failed'].includes(felStatus ?? '');
    const canViewFelDocuments = Boolean(auth.user?.is_super_admin)
        || (auth.permissions ?? []).includes('fel.documents.view');

    function printSale() {
        if (
            sale.electronic_document &&
            ['certified', 'cancelled'].includes(sale.electronic_document.status) &&
            sale.electronic_document.has_printable_document
        ) {
            if (!canViewFelDocuments) {
                toast.error('No tienes permisos para ver documentos FEL.');
                return;
            }

            if (sale.fel_uuid) {
                window.open(route('sales.fel-document', sale.id), '_blank');
                return;
            }

            window.open(route('sales.invoice-document', sale.id), '_blank');
            return;
        }

        if (sale.document_type === 'receipt') {
            window.open(route('sales.receipt', sale.id), '_blank');
            return;
        }

        if (!canViewFelDocuments) {
            toast.error('No tienes permisos para ver documentos FEL.');
            return;
        }

        if (sale.fel_uuid) {
            window.open(route('sales.fel-document', sale.id), '_blank');
            return;
        }

        toast.info('No hay documento imprimible disponible.');
    }

    function submitCancel(event: FormEvent) {
        event.preventDefault();

        if (cancelLockedRef.current || cancelForm.processing) {
            return;
        }

        cancelLockedRef.current = true;
        cancelForm.setData('idempotency_key', cancelKey);
        cancelForm.post(route('sales.cancel', sale.id), {
            preserveScroll: true,
            onSuccess: () => {
                const nextKey = makeOperationKey('sale-cancel');
                setCancelKey(nextKey);
                setShowCancelModal(false);
                cancelForm.setData({ idempotency_key: nextKey, reason: '' });
                toast.success('Venta anulada correctamente.');
            },
            onError: (errors) => {
                if (errors.sale) setShowContingencyModal(true);
                toast.error(errors.sale ?? errors.reason ?? Object.values(errors)[0] ?? 'No se pudo anular la venta.');
            },
            onFinish: () => {
                cancelLockedRef.current = false;
            },
        });
    }

    function submitContingency(event: FormEvent) {
        event.preventDefault();
        if (!contingencyOffer || !contingencyForm.data.confirmed || contingencyForm.processing) return;

        contingencyForm.transform((data) => ({ ...data, request_id: contingencyOffer.request_id }));
        contingencyForm.post(route('sales.fel-contingency', sale.id), {
            preserveScroll: true,
            onSuccess: () => {
                contingencyForm.reset();
                setShowContingencyModal(false);
                setShowCancelModal(false);
            },
        });
    }

    function retryFelCertification() {
        retryForm.post(route('sales.fel.retry', sale.id), {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = page.props.flash as { fel_print_url?: string | null; fel_success_message?: string | null } | undefined;
                toast.success(flash?.fel_success_message ?? 'Factura FEL certificada correctamente.', { persistent: true });

                if (flash?.fel_print_url) {
                    window.open(flash.fel_print_url, '_blank');
                }
            },
            onError: (errors) => {
                toast.error(Object.values(errors)[0] ?? 'No se pudo certificar la factura.');
            },
        });
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-950">Venta {sale.display_number}</h2>}>
            <ConfirmationLinks records={paymentConfirmations} />
            <Head title={`Venta ${sale.display_number}`} />
            <Toast toasts={toast.toasts} onClose={toast.removeToast} />

            <div className="py-5">
                <div className="mx-auto max-w-[1800px] space-y-5 px-5 sm:px-6">
                    <section className="rounded-2xl border border-slate-200/80 bg-white/95 p-5 shadow-[0_8px_30px_rgba(15,23,42,0.06)]">
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <div className="flex flex-wrap items-center gap-3">
                                    <h1 className="text-2xl font-bold text-slate-950">Venta {sale.display_number}</h1>
                                    <StatusBadge status={sale.status} />
                                </div>
                                <div className="mt-2 space-y-1 text-sm text-slate-500">
                                    <p>Fecha: {sale.created_at_local ?? '-'}</p>
                                    <p>Usuario: {sale.created_by ?? '-'}</p>
                                    {sale.customer && (
                                        <p>
                                            Cliente: {sale.customer.name}
                                            {sale.customer.doc_number ? ` · ${sale.customer.doc_type ?? 'Documento'} ${sale.customer.doc_number}` : ''}
                                        </p>
                                    )}
                                    {sale.customer?.address && (
                                        <p>Dirección: {sale.customer.address}</p>
                                    )}
                                </div>
                            </div>

                            <div className="text-right">
                                <div className="text-xs font-semibold uppercase tracking-wide text-slate-500">Total</div>
                                <div className="mt-1 whitespace-nowrap text-3xl font-bold text-slate-950">
                                    {formatCurrency(sale.total, country)}
                                </div>
                                <div className="mt-4 flex justify-end gap-2">
                                    <Link
                                        href={return_to ?? route('reports.sales')}
                                        className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50"
                                    >
                                        Volver
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={printSale}
                                        className="rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-orange-700"
                                    >
                                        Imprimir
                                    </button>
                                    {canCancel && (
                                        <button
                                            type="button"
                                            onClick={() => contingencyOffer ? setShowContingencyModal(true) : setShowCancelModal(true)}
                                            className="rounded-xl bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-red-700"
                                        >
                                            {contingencyOffer ? 'Anular internamente' : 'Anular venta'}
                                        </button>
                                    )}
                                </div>
                            </div>
                        </div>

                        {isCancelled && (
                            <div className="mt-5 rounded-2xl border border-red-100 bg-red-50 p-4 text-sm text-red-800">
                                <div className="font-semibold">{sale.fel_cancellation_label ?? 'Venta anulada'}</div>
                                <div className="mt-1">Motivo: {sale.cancellation_reason}</div>
                                <div className="mt-1">
                                    Anulada el {sale.cancelled_at_local ?? '-'} por {sale.cancelled_by ?? '-'}
                                </div>
                            </div>
                        )}
                        {!isCancelled && sale.fel_cancellation_label && (
                            <p className="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{sale.fel_cancellation_label}</p>
                        )}

                        {sale.discount_amount > 0 && (
                            <div className="mt-5 rounded-2xl border border-orange-100 bg-orange-50 p-4 text-sm text-orange-900">
                                <div className="font-semibold">Descuento aplicado</div>
                                <div className="mt-2 grid gap-2 sm:grid-cols-4">
                                    <div>
                                        <span className="block text-xs font-semibold uppercase text-orange-500">Total antes</span>
                                        <strong>{formatCurrency(sale.subtotal_before_discount, country)}</strong>
                                    </div>
                                    <div>
                                        <span className="block text-xs font-semibold uppercase text-orange-500">Tipo</span>
                                        <strong>{sale.discount_type === 'percent' ? 'Porcentaje' : 'Monto fijo'}</strong>
                                    </div>
                                    <div>
                                        <span className="block text-xs font-semibold uppercase text-orange-500">Valor</span>
                                        <strong>
                                            {sale.discount_type === 'percent'
                                                ? `${sale.discount_value}%`
                                                : formatCurrency(sale.discount_value, country)}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="block text-xs font-semibold uppercase text-orange-500">Descuento</span>
                                        <strong>{formatCurrency(sale.discount_amount, country)}</strong>
                                    </div>
                                </div>
                                {sale.discount_reason && (
                                    <div className="mt-2">
                                        <span className="font-semibold">Motivo:</span> {sale.discount_reason}
                                    </div>
                                )}
                                <div className="mt-1">
                                    <span className="font-semibold">Aplicado por:</span> {sale.created_by ?? '-'}
                                </div>
                            </div>
                        )}

                        {canRetryFel && (
                            <div className="mt-5 rounded-2xl border border-amber-100 bg-amber-50 p-4 text-sm text-amber-900">
                                <div className="font-semibold">No se pudo confirmar la certificación FEL.</div>
                                <div className="mt-1">Puedes reintentar la certificación sin crear una factura duplicada.</div>
                                <button
                                    type="button"
                                    disabled={retryForm.processing}
                                    onClick={retryFelCertification}
                                    className="mt-3 rounded-xl bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-orange-700 disabled:cursor-not-allowed disabled:opacity-60"
                                >
                                    {retryForm.processing ? 'Reintentando...' : 'Reintentar certificación'}
                                </button>
                            </div>
                        )}

                        {canViewFelDocuments && sale.electronic_document && (
                            <div className="mt-5 rounded-2xl border border-orange-100 bg-orange-50 p-4 text-sm text-orange-900">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <div className="font-semibold">Factura electrónica FEL</div>
                                    {sale.fel_uuid && (
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                onClick={printSale}
                                                className="rounded-xl bg-orange-600 px-3 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-orange-700"
                                            >
                                                Ver / imprimir factura FEL
                                            </button>
                                            {sale.has_fel_xml && (
                                                <button
                                                    type="button"
                                                    onClick={() => window.open(route('sales.fel-download', [sale.id, 'xml']), '_blank')}
                                                    className="rounded-xl border border-orange-200 bg-white px-3 py-2 text-xs font-semibold text-orange-700 transition hover:bg-orange-50"
                                                >
                                                    Descargar XML
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                onClick={() => window.open(route('sales.fel-download', [sale.id, 'pdf']), '_blank')}
                                                className="rounded-xl border border-orange-200 bg-white px-3 py-2 text-xs font-semibold text-orange-700 transition hover:bg-orange-50"
                                            >
                                                Descargar PDF
                                            </button>
                                        </div>
                                    )}
                                </div>
                                <div className="mt-1 font-semibold">Estado FEL: {sale.fel_cancellation_closure_pending ? 'Anulación confirmada, cierre administrativo pendiente' : felStatusLabel(sale.electronic_document.status)}</div>
                                {sale.electronic_document.status === 'cancelled' && (
                                    <div className="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
                                        <div className="font-semibold">FACTURA FEL ANULADA</div>
                                        <div>Fecha: {sale.electronic_document.cancelled_at ?? sale.cancelled_at_local ?? '-'}</div>
                                        {sale.cancellation_reason && <div>Motivo: {sale.cancellation_reason}</div>}
                                    </div>
                                )}
                                <div className="mt-2 grid gap-2 md:grid-cols-2">
                                    <div>UUID: {sale.electronic_document.uuid ?? '-'}</div>
                                    {auth.user?.is_super_admin && (
                                        <>
                                            <div>Referencia interna: {sale.electronic_document.internal_reference ?? sale.fel_internal_reference ?? '-'}</div>
                                            <div>Fecha emisión FEL: {sale.electronic_document.issued_at ?? sale.fel_issued_at ?? '-'}</div>
                                        </>
                                    )}
                                    <div>Serie: {sale.electronic_document.series ?? '-'}</div>
                                    <div>Número: {sale.electronic_document.number ?? '-'}</div>
                                    <div>Fecha certificación: {sale.electronic_document.certification_date ?? '-'}</div>
                                    <div>Fecha anulación: {sale.electronic_document.cancelled_at ?? '-'}</div>
                                </div>
                                {sale.electronic_document.status === 'certified' && !sale.electronic_document.has_printable_document && (
                                    <div className="mt-2 rounded-xl border border-amber-100 bg-amber-50 px-3 py-2 text-amber-700">
                                        No hay documento imprimible disponible.
                                    </div>
                                )}
                                {sale.electronic_document.error_message && (
                                    <div className="mt-2 rounded-xl border border-red-100 bg-red-50 px-3 py-2 text-red-700">
                                        {sale.electronic_document.error_message}
                                    </div>
                                )}
                                {sale.electronic_document.technical_response && (
                                    <button
                                        type="button"
                                        onClick={() => setShowTechnicalModal(true)}
                                        className="mt-3 rounded-xl border border-orange-200 bg-white px-3 py-2 text-xs font-semibold text-orange-700 transition hover:bg-orange-50"
                                    >
                                        Ver respuesta técnica
                                    </button>
                                )}
                                {auth.user?.is_super_admin && (sale.fel_attempts.length > 0 || sale.fel_incidents.length > 0) && (
                                    <div className="mt-4 grid gap-3 lg:grid-cols-2">
                                        <div className="rounded-xl border border-orange-100 bg-white p-3">
                                            <div className="font-semibold">Intentos FEL</div>
                                            <div className="mt-2 space-y-2 text-xs">
                                                {sale.fel_attempts.length === 0 ? (
                                                    <div className="text-slate-500">Sin intentos registrados.</div>
                                                ) : sale.fel_attempts.map((attempt) => (
                                                    <div key={attempt.id} className="rounded-lg bg-slate-50 p-2">
                                                        <div className="font-semibold">{attempt.status} · {attempt.internal_reference}</div>
                                                        <div>Inicio: {attempt.started_at ?? '-'}</div>
                                                        <div>Fin: {attempt.finished_at ?? '-'}</div>
                                                        {attempt.error_message && <div className="text-red-600">{attempt.error_message}</div>}
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                        <div className="rounded-xl border border-orange-100 bg-white p-3">
                                            <div className="font-semibold">Incidencias internas</div>
                                            <div className="mt-2 space-y-2 text-xs">
                                                {sale.fel_incidents.length === 0 ? (
                                                    <div className="text-slate-500">Sin incidencias.</div>
                                                ) : sale.fel_incidents.map((incident) => (
                                                    <div key={incident.id} className="rounded-lg bg-slate-50 p-2">
                                                        <div className="font-semibold">{incident.status} · {incident.type}</div>
                                                        <div>{incident.message}</div>
                                                        <div>{incident.created_at ?? '-'}</div>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}
                    </section>

                    <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white/95 shadow-[0_8px_30px_rgba(15,23,42,0.06)]">
                        <div className="border-b border-slate-100 p-5">
                            <h3 className="text-lg font-semibold text-slate-950">Artículos</h3>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="min-w-full text-sm">
                                <thead>
                                    <tr className="bg-slate-50/80 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <th className="px-4 py-3">Producto</th>
                                        <th className="px-4 py-3">Código</th>
                                        <th className="px-4 py-3 text-right">Cantidad</th>
                                        <th className="px-4 py-3 text-right">Precio unitario</th>
                                        <th className="px-4 py-3">Lista / origen</th>
                                        {sale.discount_amount > 0 && (
                                            <th className="px-4 py-3 text-right">Descuento</th>
                                        )}
                                        <th className="px-4 py-3 text-right">Subtotal</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {sale.items.map((item) => (
                                        <tr key={item.id} className="transition-colors hover:bg-orange-50/30">
                                            <td className="px-4 py-3 font-semibold text-slate-950">{item.product_name}</td>
                                            <td className="px-4 py-3 text-slate-600">{item.code ?? '-'}</td>
                                            <td className="px-4 py-3 text-right text-slate-700">{formatQuantity(item.quantity)}</td>
                                            <td className="whitespace-nowrap px-4 py-3 text-right text-slate-700">
                                                {formatCurrency(item.unit_price, country)}
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">
                                                <div className="font-semibold text-slate-800">{item.price_type_name ?? '-'}</div>
                                                <div className="mt-1 text-xs text-slate-500">{priceSourceLabel(item.price_source)}</div>
                                            </td>
                                            {sale.discount_amount > 0 && (
                                                <td className="whitespace-nowrap px-4 py-3 text-right text-orange-700">
                                                    {formatCurrency(item.discount_amount, country)}
                                                </td>
                                            )}
                                            <td className="whitespace-nowrap px-4 py-3 text-right font-semibold text-slate-950">
                                                {formatCurrency(item.total, country)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white/95 shadow-[0_8px_30px_rgba(15,23,42,0.06)]">
                        <div className="border-b border-slate-100 p-5">
                            <h3 className="text-lg font-semibold text-slate-950">Pagos</h3>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="min-w-full text-sm">
                                <thead>
                                    <tr className="bg-slate-50/80 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                        <th className="px-4 py-3">Método</th>
                                        <th className="px-4 py-3">Referencia</th>
                                        <th className="px-4 py-3">Detalle</th>
                                        <th className="px-4 py-3 text-right">Monto</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {sale.payments.map((payment) => (
                                        <tr key={payment.id} className="transition-colors hover:bg-orange-50/30">
                                            <td className="px-4 py-3 font-semibold text-slate-950">
                                                {paymentLabels[payment.method] ?? payment.method}
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">{payment.reference ?? '-'}</td>
                                            <td className="px-4 py-3 text-slate-600">
                                                <PaymentDetails method={payment.method} details={payment.details ?? {}} />
                                            </td>
                                            <td className="whitespace-nowrap px-4 py-3 text-right font-semibold text-slate-950">
                                                {formatCurrency(payment.amount, country)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            </div>

            {showCancelModal && !(showContingencyModal && contingencyOffer) && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm">
                    <form onSubmit={submitCancel} className="w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-5 shadow-[0_20px_60px_rgba(15,23,42,0.25)]">
                        <h3 className="text-lg font-semibold text-slate-950">Anular venta</h3>
                        <p className="mt-1 text-sm text-slate-500">
                            Esta acción restaura el stock vendido y marca la venta como anulada.
                        </p>

                        <label className="mt-5 block">
                            <span className="text-sm font-medium text-slate-700">Motivo de anulación</span>
                            <textarea
                                value={cancelForm.data.reason}
                                onChange={(event) => cancelForm.setData('reason', event.target.value)}
                                rows={4}
                                className="mt-1 w-full rounded-xl border-slate-200 bg-white text-slate-900 shadow-sm focus:border-orange-400 focus:ring-4 focus:ring-orange-100"
                                placeholder="Escribe el motivo"
                            />
                        </label>
                        {cancelForm.errors.reason && (
                            <p className="mt-2 text-sm text-red-600">{cancelForm.errors.reason}</p>
                        )}

                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setShowCancelModal(false)}
                                className="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50"
                            >
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                disabled={cancelForm.processing}
                                className="rounded-xl bg-red-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                Confirmar anulación
                            </button>
                        </div>
                    </form>
                </div>
            )}

            {contingencyOffer && (
                <Modal show={showContingencyModal} onClose={() => {
                    if (!contingencyForm.processing) {
                        setShowContingencyModal(false);
                        setShowCancelModal(false);
                    }
                }}>
                    <form onSubmit={submitContingency} className="space-y-4 p-5 sm:p-6">
                        <h3 className="text-lg font-semibold text-slate-950">Anulación interna de contingencia</h3>
                        <p className="text-sm font-medium">{sale.display_number} · {formatCurrency(sale.total, country)}</p>
                        <p className="break-words text-sm text-slate-700">
                            {contingencyOffer.status === 'rejected' ? 'Rechazo informado' : 'Resultado fiscal incierto'}
                            {contingencyOffer.code != null && ` · Código ${contingencyOffer.code}`}
                            {contingencyOffer.message && ` · ${contingencyOffer.message}`}
                        </p>
                        <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                            Esta operación revertirá los efectos comerciales de la venta en Blunk. La anulación fiscal de la factura continuará pendiente de resolución. Se registrará una incidencia urgente para su seguimiento.
                        </p>
                        <label className="block text-sm font-medium">Motivo
                            <textarea required minLength={3} maxLength={500} rows={3} value={contingencyForm.data.reason}
                                onChange={(event) => contingencyForm.setData('reason', event.target.value)}
                                className="mt-1 w-full rounded-xl border-slate-200" />
                        </label>
                        <label className="flex items-start gap-2 text-sm"><input type="checkbox" required checked={contingencyForm.data.confirmed}
                            onChange={(event) => contingencyForm.setData('confirmed', event.target.checked)} />
                            Confirmo la reversión comercial con anulación fiscal pendiente.
                        </label>
                        {Object.values(contingencyForm.errors).map((error) => <p key={error} role="alert" className="text-sm text-red-700">{error}</p>)}
                        <div className="flex flex-wrap justify-end gap-2">
                            <button type="button" disabled={contingencyForm.processing} onClick={() => {
                                setShowContingencyModal(false);
                                setShowCancelModal(false);
                            }} className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold">Volver</button>
                            <button type="submit" disabled={contingencyForm.processing || !contingencyForm.data.confirmed}
                                className="rounded-xl bg-red-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">Anular internamente</button>
                        </div>
                    </form>
                </Modal>
            )}

            {showTechnicalModal && sale.electronic_document?.technical_response && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/40 p-4 backdrop-blur-sm">
                    <section className="flex max-h-[85vh] w-full max-w-4xl flex-col rounded-2xl border border-slate-200 bg-white shadow-[0_20px_60px_rgba(15,23,42,0.25)]">
                        <div className="flex items-center justify-between border-b border-slate-100 p-5">
                            <h3 className="text-lg font-semibold text-slate-950">Respuesta técnica Digifact</h3>
                            <button
                                type="button"
                                onClick={() => setShowTechnicalModal(false)}
                                className="rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                            >
                                Cerrar
                            </button>
                        </div>
                        <pre className="overflow-auto p-5 text-xs leading-relaxed text-slate-700">
                            {JSON.stringify(sale.electronic_document.technical_response, null, 2)}
                        </pre>
                    </section>
                </div>
            )}
        </AuthenticatedLayout>
    );
}

function StatusBadge({ status }: { status: string }) {
    const cancelled = status === 'cancelled';

    return (
        <span className={[
            'inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold',
            cancelled
                ? 'border-red-100 bg-red-50 text-red-700'
                : 'border-emerald-100 bg-emerald-50 text-emerald-700',
        ].join(' ')}>
            {cancelled ? 'Anulada' : 'Completada'}
        </span>
    );
}

function PaymentDetails({ method, details }: { method: string; details: Record<string, string> }) {
    const rows = paymentDetailRows(method, details);

    if (rows.length === 0) {
        return <span>-</span>;
    }

    return (
        <div className="space-y-1">
            {rows.map(([label, value]) => (
                <div key={label}>
                    <span className="font-semibold text-slate-700">{label}:</span> {value}
                </div>
            ))}
        </div>
    );
}

function paymentDetailRows(method: string, details: Record<string, string>): [string, string][] {
    const fields: Record<string, [string, string][]> = {
        card: [
            ['Autorización', details.authorization],
        ],
        transfer: [
            ['Banco', details.bank],
            ['Referencia', details.transfer_reference],
        ],
        check: [
            ['Banco', details.bank],
            ['Cheque', details.check_number],
        ],
        mercadopago: [
            ['Referencia', details.mercadopago_reference],
        ],
    };

    return (fields[method] ?? []).filter(([, value]) => Boolean(value));
}

function felStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        pending: 'Pendiente',
        certified: 'Certificada',
        failed: 'Error',
        unknown: 'Sin confirmar',
        cancellation_pending: 'Anulación pendiente',
        cancelled: 'Anulada',
        cancellation_failed: 'Anulación fallida',
    };

    return labels[status] ?? status;
}
