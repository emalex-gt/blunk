import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ConfirmationLinks, financialStatuses, type ConfirmationRows } from '@/Pages/PaymentConfirmations/Shared';
import { formatCurrency } from '@/utils/currency';
import { Head, Link, usePage } from '@inertiajs/react';
import { creditPrimary, creditSecondary, paymentMethodLabel, type PaymentMethods } from './PaymentForm';

type Payment = {
    id: number; payment_number: number; amount: string; payment_method: string; status: string;
    created_at: string; applied_at: string | null; cancelled_at: string | null; reference: string | null; notes: string | null;
    cancellation_reason: string | null; customer: { id: number; name: string; doc_number: string | null };
    branch: { name: string } | null; createdBy: { name: string } | null;
};

export default function PaymentShow({ payment, methods, timezone, confirmationLinks, return_to }: {
    payment: Payment; methods: PaymentMethods; timezone: string; confirmationLinks: ConfirmationRows; return_to?: string | null;
}) {
    const page = usePage();
    const permissions = (page.props.auth as { permissions?: string[] }).permissions ?? [];
    const country = (page.props.business as { country?: string } | null)?.country ?? 'GT';
    const dateTime = new Intl.DateTimeFormat('es', { dateStyle: 'short', timeStyle: 'short', timeZone: timezone });
    const title = `Abono AB-${payment.payment_number}`;
    const fields = [
        ['Método', paymentMethodLabel(payment.payment_method, methods)],
        ['Estado financiero', financialStatuses[payment.status] ?? 'Estado sin identificar'],
        ['Fecha de registro', dateTime.format(new Date(payment.created_at))],
        ['Registrado por', payment.createdBy?.name ?? 'Usuario desconocido'],
        ['Sucursal', payment.branch?.name ?? 'No disponible'],
        ['Referencia', payment.reference ?? '—'],
        ...(payment.applied_at ? [['Fecha de aplicación', dateTime.format(new Date(payment.applied_at))]] : []),
        ...(payment.cancelled_at ? [['Fecha de anulación', dateTime.format(new Date(payment.cancelled_at))]] : []),
        ...(payment.cancellation_reason ? [['Motivo', payment.cancellation_reason]] : []),
        ...(payment.notes ? [['Observaciones', payment.notes]] : []),
    ];

    return <AuthenticatedLayout header={<h2 className="text-xl font-semibold text-slate-900">{title}</h2>}>
        <Head title={title} />
        <main className="mx-auto max-w-4xl space-y-4 px-4 py-6 sm:px-6">
            <nav aria-label="Acciones del abono" className="flex flex-wrap gap-2">
                <Link href={return_to ?? route('credits.payments.index')} className={creditSecondary}>{return_to ? 'Volver al origen' : 'Ver abonos'}</Link>
                {permissions.includes('credits.statement.view') && <Link href={route('credits.accounts.statement', payment.customer.id)} className={creditSecondary}>Estado de cuenta</Link>}
                <a href={route('credits.payments.print', payment.id)} target="_blank" rel="noreferrer" className={creditPrimary}>Imprimir comprobante</a>
            </nav>
            <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                <div className="flex flex-wrap items-start justify-between gap-3 border-b pb-4">
                    <div><h1 className="text-xl font-semibold">{payment.customer.name}</h1>{payment.customer.doc_number && <p className="text-sm text-slate-600">{payment.customer.doc_number}</p>}</div>
                    <strong className="text-xl">{formatCurrency(payment.amount, country)}</strong>
                </div>
                <dl className="grid gap-4 py-4 text-sm sm:grid-cols-2">
                    {fields.map(([label, value]) => <div key={label}><dt className="text-slate-600">{label}</dt><dd className="whitespace-pre-wrap font-semibold">{value}</dd></div>)}
                </dl>
                {payment.status === 'pending_application' && <p className="my-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">El cheque está registrado y su importe sigue pendiente de aplicación financiera.</p>}
                {confirmationLinks.length > 0 && <div className="border-t pt-3">
                    <h3 className="font-semibold">Control administrativo</h3>
                    <ConfirmationLinks records={confirmationLinks} returnTo={page.url} />
                </div>}
            </section>
        </main>
    </AuthenticatedLayout>;
}
