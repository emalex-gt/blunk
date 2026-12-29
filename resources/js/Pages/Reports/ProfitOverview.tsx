import { profitMoney, type CurrencyFormat } from '@/lib/profitMoney';
import { Link } from '@inertiajs/react';

export type ProfitData = {
    currency: string | null;
    expenseCurrency: string;
    revenue: number | null;
    cost: number | null;
    profit: number | null;
    margin: number | null;
    expenses: number;
    result: number | null;
    partialResult: number | null;
    distribution: number[] | null;
    sales: number;
    verified: number;
    lines: number;
    costedLines: number;
    unsupported: number | null;
    refunds: number | null;
    amountCoverage: number | null;
    salesCoverage: number | null;
    showCurrency: boolean;
    incompleteOnly: boolean;
};

export function profitTone(value: number | null) {
    return value === null || value === 0 ? 'text-slate-900' : value < 0 ? 'text-red-700' : 'text-emerald-700';
}

const percentage = (value: number | null) => value === null ? 'No determinado' : `${value.toFixed(2)} %`;
const count = (value: number) => value.toLocaleString('en-US');
const panel = 'rounded-xl border border-slate-200 bg-white p-4 shadow-sm';

export default function ProfitOverview({ data, format, filters, notice }: {
    data: ProfitData;
    format?: CurrencyFormat;
    filters: Record<string, string>;
    notice?: string | null;
}) {
    const money = (value: number | null) => profitMoney(value, data.currency, format);
    const partial = data.partialResult !== null;
    const result = data.result ?? data.partialResult;
    const incomplete = data.verified < data.sales;
    const cards = [
        { label: 'Ventas totales', value: money(data.revenue) },
        { label: 'Costo de mercadería vendida', value: money(data.cost) },
        { label: 'Utilidad bruta calculada', value: money(data.profit), tone: profitTone(data.profit) },
        { label: 'Margen bruto calculado', value: percentage(data.margin), tone: profitTone(data.margin) },
    ];
    const segments = [
        { label: 'Costo de mercadería', value: data.cost, color: 'bg-slate-500' },
        { label: 'Gastos operativos', value: data.expenses, color: 'bg-orange-500' },
        { label: partial ? 'Resultado parcial' : 'Resultado después de gastos', value: result, color: 'bg-emerald-600' },
        { label: 'Ventas sin información suficiente', value: data.unsupported, color: 'bg-slate-300' },
    ];
    const detailUrl = route('reports.profit', {
        date_from: filters.date_from, date_to: filters.date_to, branch_id: filters.branch_id,
        group_by: 'detail', ...(data.incompleteOnly ? {} : { coverage: 'incomplete' }),
    });

    return (
        <>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {cards.map((card, index) => (
                    <section key={card.label} className={panel}>
                        <h3 className="text-sm font-medium text-slate-600">{card.label}</h3>
                        <p className={`mt-2 break-words text-xl font-semibold tabular-nums ${card.tone ?? 'text-slate-900'}`}>{card.value}</p>
                        {incomplete && index > 0 && <p className="mt-1 text-xs text-slate-500">Solo ventas evaluables</p>}
                    </section>
                ))}
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
                <section className={panel}>
                    <h3 className="font-semibold text-slate-900">Resultado del negocio</h3>
                    <dl className="mt-3 space-y-3 text-sm tabular-nums">
                        <div className="flex flex-wrap justify-between gap-2"><dt>Utilidad bruta calculada</dt><dd>{money(data.profit)}</dd></div>
                        <div className="flex flex-wrap justify-between gap-2"><dt>Menos gastos operativos registrados</dt><dd>{profitMoney(data.expenses, data.expenseCurrency, format)}</dd></div>
                        <div className="flex flex-wrap justify-between gap-2 border-t border-slate-200 pt-3 font-semibold">
                            <dt>{partial ? 'Resultado parcial después de gastos' : 'Resultado después de gastos'}</dt>
                            <dd className={profitTone(result)}>{money(result)}</dd>
                        </div>
                    </dl>
                    {partial && <p className="mt-2 text-xs text-slate-600">El resultado del período sigue sin determinarse. El cálculo parcial resta todos los gastos a la utilidad de las ventas evaluables.</p>}
                    {data.showCurrency && <p className="mt-2 text-xs text-amber-800">La moneda fiscal difiere de la del negocio. Los importes de esas ventas se muestran sin conversión ni símbolo monetario.</p>}
                </section>
                <section className={panel}>
                    <h3 className="font-semibold text-slate-900">Distribución de ventas</h3>
                    {data.distribution ? (
                        <>
                            <div className="my-4 flex h-3 overflow-hidden rounded-full" aria-hidden="true">
                                {data.distribution.map((amount, index) => (
                                    <div key={segments[index].label} className={segments[index].color} style={{ flex: amount }} />
                                ))}
                            </div>
                            <dl className="grid gap-2 text-sm sm:grid-cols-2">
                                {segments.map(segment => (
                                    <div key={segment.label}>
                                        <dt className="flex items-center gap-2 text-xs text-slate-600">
                                            <span className={`h-2.5 w-2.5 shrink-0 rounded-sm ${segment.color}`} />{segment.label}
                                        </dt>
                                        <dd className="ml-4 font-medium tabular-nums">{money(segment.value)}</dd>
                                    </div>
                                ))}
                            </dl>
                        </>
                    ) : (
                        <div className="mt-3 space-y-2 text-sm text-slate-600">
                            <p>{data.currency === null ? 'Hay ventas en distintas monedas. Consulta los importes por venta.' :
                                data.refunds ? 'Las devoluciones sin desglose impiden distribuir las ventas.' :
                                result !== null && result < 0 ? 'Los gastos y costos superan las ventas evaluables.' :
                                'Los importes disponibles no permiten distribuir las ventas.'}</p>
                            <p>Ventas sin información suficiente · {money(data.unsupported)}</p>
                            <p>Devoluciones sin desglose · {money(data.refunds)}</p>
                        </div>
                    )}
                </section>
            </div>
            <section className={panel}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-sm font-semibold text-slate-900">Calidad de datos</h3>
                    {(incomplete || data.incompleteOnly) && <Link href={detailUrl} className="text-sm font-semibold text-orange-700 hover:underline">
                        {data.incompleteOnly ? 'Ver todas las ventas' : 'Ver ventas sin información suficiente'}
                    </Link>}
                </div>
                {incomplete && <p role="note" className="mt-1 text-sm text-amber-800">Falta información para calcular la utilidad de {count(data.sales - data.verified)} ventas.</p>}
                <dl className="mt-3 grid gap-3 text-xs text-slate-600 sm:grid-cols-2 xl:grid-cols-4">
                    <div><dt>Ventas evaluables</dt><dd className="font-semibold">{count(data.verified)} de {count(data.sales)} · {percentage(data.salesCoverage)} por cantidad</dd></div>
                    <div><dt>Cobertura por importe</dt><dd className="font-semibold">{percentage(data.amountCoverage)} · {money(data.unsupported)} sin información suficiente</dd></div>
                    <div><dt>Líneas con costo histórico</dt><dd className="font-semibold">{count(data.costedLines)} de {count(data.lines)}</dd></div>
                    <div><dt>Devoluciones sin desglose comercial</dt><dd className="font-semibold">{money(data.refunds)}</dd></div>
                </dl>
                <details className="mt-3 text-xs text-slate-600">
                    <summary className="cursor-pointer font-medium">Criterios de cálculo y límites fiscales</summary>
                    <p className="mt-2">{notice} El margen divide la utilidad bruta entre el importe de las ventas evaluables. La utilidad neta contable y fiscal requiere información adicional.</p>
                </details>
                {data.incompleteOnly && <p className="mt-2 text-sm font-medium">La tabla muestra solo ventas sin información suficiente. El resumen cubre todo el período.</p>}
            </section>
        </>
    );
}
