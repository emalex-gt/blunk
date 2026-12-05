import { formatCurrency } from '@/utils/currency';
import { formatQuantity } from '@/utils/quantity';
import { reportDateErrors } from '@/lib/reportDateRange';
import { Link, router, usePage } from '@inertiajs/react';
import { memo, useEffect, useMemo, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type ExecutiveDashboardProps = {
    data: any;
    country: string;
};

type DateRange = { from: string; to: string };
type RangeSection = 'indicator' | 'trend';
type TrendPoint = { date: string; label: string; total: number; count: number };

export default function ExecutiveDashboard({ data, country }: ExecutiveDashboardProps) {
    const props = usePage().props;
    const indicators = props.executiveIndicators ?? data;
    const trend = props.executiveTrend ?? data;
    const errors = props.errors as Record<string, string | undefined>;
    const [loadingSection, setLoadingSection] = useState<RangeSection | null>(null);

    function applyRange(section: RangeSection, range: DateRange) {
        const indicatorRange = section === 'indicator' ? range : indicators.indicator_range;
        const trendRange = section === 'trend' ? range : trend.trend_range;
        setLoadingSection(section);
        router.get(route('dashboard'), {
            indicator_from: indicatorRange.from,
            indicator_to: indicatorRange.to,
            trend_from: trendRange.from,
            trend_to: trendRange.to,
        }, {
            only: [section === 'indicator' ? 'executiveIndicators' : 'executiveTrend', 'errors'],
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setLoadingSection(null),
        });
    }

    const singleDay = indicators.indicator_range.from === indicators.indicator_range.to;
    const kpis = [
        indicators.sales_today && { label: singleDay ? 'Ventas del día' : 'Ventas del período', value: formatCurrency(indicators.sales_today.total, country), detail: `${indicators.sales_today.count} ventas · Ticket ${formatCurrency(indicators.sales_today.average_ticket, country)}`, change: indicators.sales_today.change_percent },
        indicators.sales_previous && { label: singleDay ? 'Ventas del día anterior' : 'Ventas del período anterior', value: formatCurrency(indicators.sales_previous.total, country), detail: `${indicators.sales_previous.count} ventas · Ticket ${formatCurrency(indicators.sales_previous.average_ticket, country)}` },
        indicators.margin_today && { label: singleDay ? 'Margen del día' : 'Margen del período', value: formatCurrency(indicators.margin_today.amount, country), detail: indicators.margin_today.percent === null ? 'Sin ventas' : `${indicators.margin_today.percent}% sobre ventas`, tone: 'emerald' },
        indicators.sales_today && { label: 'Ticket promedio', value: formatCurrency(indicators.sales_today.average_ticket, country), detail: `${indicators.sales_today.count} ventas`, tone: 'slate' },
        data.receivable && { label: 'Por cobrar', value: formatCurrency(data.receivable.amount, country), detail: `${data.receivable.count} cuenta(s)`, tone: 'amber' },
        data.inventory_value
            ? { label: 'Valor inventario', value: formatCurrency(data.inventory_value.amount, country), detail: `${data.inventory_value.sku_count} SKU activos`, tone: 'slate' }
            : indicators.purchases_period && { label: singleDay ? 'Compras del día' : 'Compras del período', value: formatCurrency(indicators.purchases_period.total, country), detail: `${indicators.purchases_period.count} compras · Promedio ${formatCurrency(indicators.purchases_period.average, country)}`, tone: 'slate' },
    ].filter(Boolean) as Array<{ label: string; value: string; detail: string; change?: number | null; tone?: string }>;

    const operation = useMemo(() => [
        data.cash && { label: 'Caja', value: data.cash.status === 'open' ? 'Abierta' : 'Cerrada', detail: data.cash.status === 'open' ? `Esperado ${formatCurrency(data.cash.expected_cash ?? 0, country)}` : 'Sin sesión abierta', tone: data.cash.status === 'open' ? 'emerald' : 'slate' },
        data.stock && { label: 'Sin existencias', value: String(data.stock.out_of_stock_count), detail: 'Productos agotados', tone: data.stock.out_of_stock_count > 0 ? 'red' : 'slate' },
        data.stock && { label: 'Stock bajo', value: String(data.stock.low_stock_count), detail: 'Productos por reabastecer', tone: data.stock.low_stock_count > 0 ? 'amber' : 'slate' },
        data.purchases_month && { label: 'Compras', value: formatCurrency(data.purchases_month.total, country), detail: 'Acumulado del mes', tone: 'slate' },
    ].filter(Boolean) as Array<{ label: string; value: string; detail: string; tone?: string }>, [data, country]);

    return (
        <section data-dashboard-widget="executive.overview" className="space-y-5 sm:col-span-2 xl:col-span-3">
            <div className="flex flex-wrap items-end justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
                <h3 className="text-sm font-semibold text-slate-950">Indicadores generales</h3>
                <ExecutiveRangeFilter section="indicator" range={indicators.indicator_range} errors={errors}
                    busy={loadingSection !== null} onApply={applyRange} />
            </div>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
                {kpis.map((kpi) => <ExecutiveKpi key={kpi.label} {...kpi} />)}
            </div>

            <div className="grid gap-5 xl:grid-cols-12">
                <SalesTrendChart trend={trend.sales_trend} country={country}>
                    <ExecutiveRangeFilter section="trend" range={trend.trend_range} errors={errors}
                        busy={loadingSection !== null} onApply={applyRange} />
                </SalesTrendChart>
                <StableAttentionPanel attention={data.attention} />
            </div>

            <div className="grid gap-5 lg:grid-cols-2 2xl:grid-cols-3">
                {indicators.payment_mix?.length > 0 && <PaymentMix rows={indicators.payment_mix} country={country} />}
                {indicators.top_products?.length > 0 && <RankingList title="Top productos" rows={indicators.top_products} country={country} kind="products" />}
                {indicators.top_customers?.length > 0 && <RankingList title="Top clientes" rows={indicators.top_customers} country={country} kind="customers" />}
            </div>

            <div className="grid gap-5 xl:grid-cols-2">
                <StableRecentActivity rows={data.recent_activity} country={country} />
                <StableOperationPanel operation={operation} routes={data.routes} />
            </div>
        </section>
    );
}

function ExecutiveKpi({ label, value, detail, change, tone = 'slate' }: { label: string; value: string; detail: string; change?: number | null; tone?: string }) {
    const changeTone = change === undefined || change === null ? 'text-slate-500' : change >= 0 ? 'text-emerald-700' : 'text-red-700';
    const valueTone = tone === 'emerald' ? 'text-emerald-700' : tone === 'amber' ? 'text-amber-700' : tone === 'red' ? 'text-red-700' : 'text-slate-950';

    return (
        <article className="min-w-0 rounded-xl border border-slate-200/80 bg-white p-4 shadow-[0_8px_24px_rgba(15,23,42,0.05)]">
            <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">{label}</p>
            <p className={`mt-2 truncate text-2xl font-bold tracking-tight ${valueTone}`}>{value}</p>
            <div className="mt-2 flex min-h-5 items-center justify-between gap-2 text-xs">
                <span className="truncate text-slate-500">{detail}</span>
                {change !== undefined && <span className={`shrink-0 font-semibold ${changeTone}`}>{change === null ? '—' : `${change >= 0 ? '↑' : '↓'} ${Math.abs(change)}%`}</span>}
            </div>
        </article>
    );
}

function ExecutiveRangeFilter({ section, range, errors, busy, onApply }: {
    section: RangeSection;
    range: DateRange;
    errors: Record<string, string | undefined>;
    busy: boolean;
    onApply: (section: RangeSection, range: DateRange) => void;
}) {
    const [dates, setDates] = useState(range);
    const [checked, setChecked] = useState(false);
    useEffect(() => {
        setDates({ from: range.from, to: range.to });
        setChecked(false);
    }, [range.from, range.to]);

    const dateErrors = reportDateErrors(dates.from, dates.to);
    function submit(event: FormEvent) {
        event.preventDefault();
        setChecked(true);
        if (busy || Object.keys(dateErrors).length > 0) return;
        onApply(section, dates);
    }

    return (
        <form onSubmit={submit} className="flex w-full flex-wrap items-start gap-2 sm:w-auto"
            aria-label={section === 'indicator' ? 'Rango de indicadores' : 'Rango de tendencia'}>
            {(['from', 'to'] as const).map((field) => {
                const error = (checked ? dateErrors[`date_${field}`] : undefined) ?? errors[`${section}_${field}`];
                return (
                    <label key={field} className="min-w-[7.5rem] flex-1 text-xs font-medium text-slate-600 sm:flex-none">
                        {field === 'from' ? 'Desde' : 'Hasta'}
                        <input type="date" required aria-invalid={Boolean(error)} value={dates[field]}
                            onChange={(event) => setDates((current) => ({ ...current, [field]: event.target.value }))}
                            className={`mt-1 block w-full rounded-lg border px-2 py-1 text-sm ${error ? 'border-red-500' : 'border-slate-200'}`} />
                        {error && <span className="block text-red-700">{error}</span>}
                    </label>
                );
            })}
            <button type="submit" disabled={busy}
                className="mt-5 rounded-lg bg-orange-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-orange-700 disabled:opacity-60">
                Aplicar
            </button>
        </form>
    );
}

function SalesTrendChart({ trend, country, children }: { trend: TrendPoint[]; country: string; children: ReactNode }) {
    return (
        <section className="rounded-xl border border-slate-200/80 bg-white p-4 shadow-[0_8px_24px_rgba(15,23,42,0.05)] xl:col-span-8">
            <div className="flex flex-wrap items-baseline justify-between gap-3">
                <h3 className="text-sm font-semibold text-slate-950">Tendencia de ventas</h3>
                {children}
            </div>
            <SalesTrendGraph trend={trend} country={country} />
        </section>
    );
}

const SalesTrendGraph = memo(function SalesTrendGraph({ trend, country }: { trend: TrendPoint[]; country: string }) {
    return (
            <div className="mt-4 h-[270px]">
                <ResponsiveContainer width="100%" height="100%">
                    <AreaChart data={trend} margin={{ top: 8, right: 8, left: -12, bottom: 0 }}>
                        <defs>
                            <linearGradient id="executive-sales-area" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="5%" stopColor="#ea580c" stopOpacity={0.28} />
                                <stop offset="95%" stopColor="#ea580c" stopOpacity={0.02} />
                            </linearGradient>
                        </defs>
                        <CartesianGrid stroke="#e2e8f0" strokeDasharray="3 3" vertical={false} />
                        <XAxis dataKey="label" tickLine={false} axisLine={false} tick={{ fill: '#64748b', fontSize: 11 }} minTickGap={18} />
                        <YAxis tickLine={false} axisLine={false} tick={{ fill: '#64748b', fontSize: 11 }} width={52} tickFormatter={(value) => formatCompactMoney(value, country)} />
                        <Tooltip content={<SalesTrendTooltip country={country} />} />
                        <Area type="monotone" dataKey="total" stroke="#ea580c" strokeWidth={2.5} fill="url(#executive-sales-area)" />
                    </AreaChart>
                </ResponsiveContainer>
            </div>
    );
});

function SalesTrendTooltip({ active, payload, label, country }: any) {
    if (!active || !payload?.[0]) return null;
    const point = payload[0].payload;

    return (
        <div className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs shadow-lg">
            <p className="font-semibold text-slate-800">{label}</p>
            <p className="mt-1 text-slate-600">{formatCurrency(point.total, country)}</p>
            <p className="text-slate-500">{point.count} venta(s)</p>
        </div>
    );
}

function AttentionPanel({ attention }: { attention: Array<{ key: string; severity: 'critical' | 'warning' | 'info'; title: string; detail: string; href?: string | null }> }) {
    const tones = {
        critical: 'border-red-200 bg-red-50 text-red-800',
        warning: 'border-amber-200 bg-amber-50 text-amber-800',
        info: 'border-slate-200 bg-slate-50 text-slate-700',
    };

    return (
        <section className="rounded-xl border border-slate-200/80 bg-white p-4 shadow-[0_8px_24px_rgba(15,23,42,0.05)] xl:col-span-4">
            <h3 className="text-sm font-semibold text-slate-950">Requiere tu atención</h3>
            {attention.length === 0 ? (
                <div className="mt-4 rounded-lg border border-emerald-100 bg-emerald-50 p-4">
                    <p className="text-sm font-semibold text-emerald-800">Todo en orden</p>
                    <p className="mt-1 text-xs text-emerald-700">No hay alertas que requieran atención inmediata.</p>
                </div>
            ) : (
                <div className="mt-3 space-y-2">
                    {attention.map((item) => (
                        <div key={item.key} className={`rounded-lg border p-3 ${tones[item.severity]}`}>
                            <p className="text-sm font-semibold">{item.title}</p>
                            <p className="mt-1 text-xs opacity-80">{item.detail}</p>
                            {item.href && <Link href={item.href} className="mt-2 inline-block text-xs font-semibold underline underline-offset-2">Ver detalle</Link>}
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

function PaymentMix({ rows, country }: { rows: Array<{ method: string; label: string; total: number; count: number; percentage: number }>; country: string }) {
    return (
        <Panel title="Formas de pago">
            <div className="space-y-3">
                {rows.map((row) => (
                    <div key={row.method}>
                        <div className="flex items-center justify-between gap-3 text-sm">
                            <span className="font-medium text-slate-700">{row.label}</span>
                            <span className="text-right font-semibold text-slate-900">{formatCurrency(row.total, country)} · {row.percentage}%</span>
                        </div>
                        <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-orange-500" style={{ width: `${Math.min(100, row.percentage)}%` }} /></div>
                    </div>
                ))}
            </div>
        </Panel>
    );
}

function RankingList({ title, rows, country, kind }: { title: string; rows: any[]; country: string; kind: 'products' | 'customers' }) {
    return (
        <Panel title={title}>
            <ol className="space-y-2">
                {rows.map((row, index) => (
                    <li key={row.product_id ?? row.customer_id} className="flex min-w-0 items-center gap-3 rounded-lg bg-slate-50 px-3 py-2">
                        <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-white text-xs font-bold text-slate-500">{index + 1}</span>
                        <div className="min-w-0 flex-1"><p className="truncate text-sm font-semibold text-slate-800">{row.name}</p><p className="text-xs text-slate-500">{kind === 'products' ? `${formatQuantity(row.quantity)} unidades` : `${row.sales_count} ventas`}</p></div>
                        <span className="shrink-0 text-sm font-semibold text-slate-900">{formatCurrency(row.total, country)}</span>
                    </li>
                ))}
            </ol>
        </Panel>
    );
}

function RecentActivity({ rows, country }: { rows: Array<{ key: string; type: string; title: string; detail: string; amount: number; at: string; href?: string | null }>; country: string }) {
    return (
        <Panel title="Actividad reciente">
            {rows.length === 0 ? <p className="text-sm text-slate-500">No hay actividad reciente disponible.</p> : <div className="divide-y divide-slate-100">{rows.map((row) => {
                const content = <><div className="min-w-0"><p className="truncate text-sm font-semibold text-slate-800">{row.title}</p><p className="truncate text-xs text-slate-500">{row.detail} · {row.at}</p></div><span className="shrink-0 text-sm font-semibold text-slate-900">{formatCurrency(row.amount, country)}</span></>;
                return row.href ? <Link key={row.key} href={row.href} className="flex items-center justify-between gap-3 py-3 hover:text-orange-700">{content}</Link> : <div key={row.key} className="flex items-center justify-between gap-3 py-3">{content}</div>;
            })}</div>}
        </Panel>
    );
}

function OperationPanel({ operation, routes }: { operation: Array<{ label: string; value: string; detail: string; tone?: string }>; routes?: Record<string, number> | null }) {
    return (
        <Panel title="Operación">
            <div className="grid gap-2 sm:grid-cols-2">
                {operation.map((item) => <CompactOperation key={item.label} {...item} />)}
                {routes && <>
                    <CompactOperation label="Jornadas abiertas" value={String(routes.open_work_days ?? 0)} detail="Operación de rutas" />
                    <CompactOperation label="Visitas pendientes" value={String(routes.pending_visits ?? 0)} detail="Por realizar" />
                    <CompactOperation label="Preventas" value={String(routes.operational_pre_sales ?? 0)} detail="Operativas" />
                    <CompactOperation label="Entregas pendientes" value={String(routes.pending_delivery_stops ?? 0)} detail="Por completar" />
                </>}
            </div>
        </Panel>
    );
}

function CompactOperation({ label, value, detail, tone = 'slate' }: { label: string; value: string; detail: string; tone?: string }) {
    const valueTone = tone === 'emerald' ? 'text-emerald-700' : tone === 'amber' ? 'text-amber-700' : tone === 'red' ? 'text-red-700' : 'text-slate-900';
    return <div className="rounded-lg bg-slate-50 p-3"><p className="text-xs font-semibold text-slate-500">{label}</p><p className={`mt-1 text-lg font-bold ${valueTone}`}>{value}</p><p className="mt-1 text-xs text-slate-500">{detail}</p></div>;
}

const StableAttentionPanel = memo(AttentionPanel);
const StableRecentActivity = memo(RecentActivity);
const StableOperationPanel = memo(OperationPanel);

function Panel({ title, children }: { title: string; children: ReactNode }) {
    return <section className="rounded-xl border border-slate-200/80 bg-white p-4 shadow-[0_8px_24px_rgba(15,23,42,0.05)]"><h3 className="text-sm font-semibold text-slate-950">{title}</h3><div className="mt-4">{children}</div></section>;
}

function formatCompactMoney(value: number, country: string): string {
    if (Math.abs(value) >= 1000) return `${Math.round(value / 1000)}k`;

    return formatCurrency(value, country);
}
