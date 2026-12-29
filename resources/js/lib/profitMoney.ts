export type CurrencyFormat = { code: string; symbol: string; position: 'before' | 'after' };

export function profitMoney(value: number | null, currency: string | null, format?: CurrencyFormat) {
    if (value === null || !currency) return 'No determinado';
    const amount = Math.abs(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const sign = value < 0 ? '−' : '';
    if (format?.code !== currency) return `${sign}${amount}\u00a0${currency}`;
    return format.position === 'after'
        ? `${sign}${amount}\u00a0${format.symbol}`
        : `${sign}${format.symbol}\u00a0${amount}`;
}
