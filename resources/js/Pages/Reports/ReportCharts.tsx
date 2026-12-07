import { Area, AreaChart, Bar, BarChart, CartesianGrid, Legend, Line, LineChart, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type ProductPoint = { name: string; label: string; amount: number; quantity: number };
type YearSeries = 'current' | 'prior' | 'older';
export type ReportChart =
    | { kind: 'pareto'; points: { position: number; value: number }[] }
    | { kind: 'products'; points: ProductPoint[]; currency: string; unit: string | null }
    | { kind: 'global-sales'; points: ({ name: string } & Record<YearSeries, number | null>)[];
        years: Record<YearSeries, number>; unit: string; indicator: string };

const historicalSeries = { current: '#ea580c', prior: '#2563eb', older: '#64748b' } as const;

export default function ReportCharts({ chart }: { chart: ReportChart }) {
    if (chart.kind === 'pareto') {
        return (
            <section className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm" aria-label="Participación acumulada por clientes">
                <h3 className="mb-4 text-sm font-semibold text-slate-900">Participación acumulada por clientes</h3>
                <ResponsiveContainer width="100%" height={280}>
                    <AreaChart data={chart.points} margin={{ top: 8, right: 12, bottom: 8, left: 0 }}>
                        <CartesianGrid stroke="#e2e8f0" vertical={false} />
                        <XAxis type="number" dataKey="position" domain={['dataMin', 'dataMax']} allowDecimals={false} />
                        <YAxis type="number" domain={[0, 100]} unit="%" width={48} />
                        <ReferenceLine y={80} stroke="#64748b" strokeDasharray="4 4" />
                        <Tooltip labelFormatter={(value) => `${value} clientes`} formatter={(value) => [`${value}%`, 'Participación acumulada']} />
                        <Area dataKey="value" stroke="#ea580c" fill="#fed7aa" isAnimationActive={false} />
                    </AreaChart>
                </ResponsiveContainer>
            </section>
        );
    }

    if (chart.kind === 'global-sales') {
        const title = `${chart.indicator} por mes · ${chart.unit}`;
        return (
            <section className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm" aria-label={title}>
                <h3 className="mb-4 text-sm font-semibold text-slate-900">{title}</h3>
                <ResponsiveContainer width="100%" height={280}>
                    <LineChart data={chart.points} margin={{ top: 8, right: 12, bottom: 8, left: 0 }}>
                        <CartesianGrid stroke="#e2e8f0" vertical={false} />
                        <XAxis dataKey="name" tick={{ fontSize: 11 }} />
                        <YAxis width={48} />
                        <Tooltip formatter={(value) => Number(value).toLocaleString('es', { maximumFractionDigits: 4 })} />
                        <Legend />
                        {(Object.keys(historicalSeries) as YearSeries[]).map((key) => (
                            <Line key={key} type="linear" dataKey={key} name={String(chart.years[key])} stroke={historicalSeries[key]}
                                strokeWidth={2} dot={{ r: 3 }} connectNulls={false} isAnimationActive={false} />
                        ))}
                    </LineChart>
                </ResponsiveContainer>
            </section>
        );
    }

    return (
        <div className={chart.unit ? 'grid gap-4 xl:grid-cols-2' : undefined}>
            <ProductChart points={chart.points} metric="amount" title={`Importe registrado · ${chart.currency}`} />
            {chart.unit && <ProductChart points={chart.points} metric="quantity" title={`Cantidad registrada · ${chart.unit}`} />}
        </div>
    );
}

function ProductChart({ points, metric, title }: { points: ProductPoint[]; metric: 'amount' | 'quantity'; title: string }) {
    const names = new Map(points.map(({ label, name }) => [label, name]));
    return (
        <section className="min-w-0 rounded-xl border border-slate-200 bg-white p-4 shadow-sm" aria-label={title}>
            <h3 className="mb-4 text-sm font-semibold text-slate-900">{title}</h3>
            <ResponsiveContainer width="100%" height={Math.max(180, points.length * 28 + 35)}>
                <BarChart data={points} layout="vertical" margin={{ top: 4, right: 8, bottom: 0, left: 0 }}>
                    <CartesianGrid stroke="#e2e8f0" horizontal={false} />
                    <XAxis type="number" />
                    <YAxis type="category" dataKey="label" width={110} tick={{ fontSize: 11 }}
                        tickFormatter={(value) => {
                            const name = names.get(String(value)) ?? String(value);
                            return name.length > 17 ? `${name.slice(0, 16)}…` : name;
                        }} />
                    <Tooltip formatter={(value) => [value, metric === 'amount' ? 'Importe' : 'Cantidad']} />
                    <Bar dataKey={metric} fill="#ea580c" radius={[0, 4, 4, 0]} isAnimationActive={false} />
                </BarChart>
            </ResponsiveContainer>
        </section>
    );
}
