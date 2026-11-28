import { Link } from '@inertiajs/react';
import { Filters, PayablesLayout, Summary, Table, inputClass, linkClass, usePayables, type Money, type Page } from './Shared';

type Account = { id: number; name: string; current_balance: Money; purchase_debt: Money; overdue: Money; due_soon: Money };

export default function Index({ accounts, summary, filters }: {
    accounts: Page<Account>;
    summary: { due_balance: Money; credit_balance: Money; purchase_debt: Money; overdue: Money; due_soon: Money };
    filters: { search: string; balance: string };
}) {
    const { money } = usePayables();

    return <PayablesLayout title="Cuentas por pagar">
        <Summary metrics={[
            { label: 'Saldo contable por pagar', value: money(summary.due_balance) },
            { label: 'Saldo a favor', value: money(summary.credit_balance) },
            { label: 'Compras vencidas', value: money(summary.overdue) },
            { label: 'Vencen en 7 días', value: money(summary.due_soon) },
        ]} />
        <Filters action={route('supplier-payables.index')} filters={filters} search>
            <select name="balance" aria-label="Saldo" defaultValue={filters.balance} className={inputClass}>
                <option value="all">Todos los saldos</option>
                <option value="pending">Por pagar</option>
                <option value="zero">Saldo cero</option>
                <option value="credit">A favor</option>
            </select>
        </Filters>
        <Table headers={['Proveedor', 'Saldo contable global', 'Compras pendientes visibles', 'Vencidas', 'Próximas a vencer']}
            links={accounts.links} rows={accounts.data.map(account => ({ id: account.id, cells: [
                <Link className={linkClass} href={route('supplier-payables.statement', account.id)}>{account.name}</Link>,
                money(account.current_balance), money(account.purchase_debt), money(account.overdue), money(account.due_soon),
            ] }))} />
    </PayablesLayout>;
}
