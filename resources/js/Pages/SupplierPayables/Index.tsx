import { Link, usePage } from '@inertiajs/react';
import { Filters, PayablesLayout, Summary, Table, inputClass, linkClass, usePayables, type Money, type Page } from './Shared';

type Account = { id: number; name: string; current_balance: Money; purchase_debt: Money; overdue: Money; due_soon: Money };

export default function Index({ accounts, summary, filters }: {
    accounts: Page<Account>;
    summary: { due_balance: Money; credit_balance: Money; purchase_debt: Money; overdue: Money; due_soon: Money };
    filters: { search: string; balance: string };
}) {
    const { can, enabled, money } = usePayables();
    const returnTo = usePage().url;

    return <PayablesLayout title="Cuentas por pagar">
        <Summary metrics={[
            { label: 'Saldo contable por pagar', value: money(summary.due_balance) },
            { label: 'Saldo a favor', value: money(summary.credit_balance) },
            { label: 'Compras vencidas', value: money(summary.overdue) },
            { label: 'Vencen en 7 días', value: money(summary.due_soon) },
        ]} />
        <Filters action={route('supplier-payables.index')} filters={filters} search="Proveedor o número de factura">
            <select name="balance" aria-label="Saldo" defaultValue={filters.balance} className={inputClass}>
                <option value="all">Todos los saldos</option>
                <option value="pending">Por pagar</option>
                <option value="zero">Saldo cero</option>
                <option value="credit">A favor</option>
            </select>
        </Filters>
        <Table headers={['Proveedor', 'Saldo global por pagar', 'Saldo global a favor', 'Compras pendientes visibles', 'Vencidas', 'Próximas a vencer', 'Acciones']}
            links={accounts.links} rows={accounts.data.map(account => ({ id: account.id, cells: [
                <Link className={linkClass} href={route('supplier-payables.statement', { supplier: account.id, return_to: returnTo })}>{account.name}</Link>,
                money(Number(account.current_balance) > 0 ? account.current_balance : 0),
                money(Number(account.current_balance) < 0 ? String(account.current_balance).replace(/^-/, '') : 0),
                money(account.purchase_debt), money(account.overdue), money(account.due_soon),
                <div className="flex flex-wrap gap-x-3 gap-y-1">
                    {enabled && can('pay') && Number(account.current_balance) > 0 && <Link className={linkClass}
                        href={route('supplier-payables.statement', { supplier: account.id, tab: 'payments', action: 'payment', return_to: returnTo })}>Registrar abono</Link>}
                    <Link className={linkClass} href={route('supplier-payables.statement', { supplier: account.id, tab: 'payments', return_to: returnTo })}>Ver abonos</Link>
                </div>,
            ] }))} />
    </PayablesLayout>;
}
