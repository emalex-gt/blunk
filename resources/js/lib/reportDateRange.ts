const invalidDateMessage = 'Ingresa una fecha válida en formato AAAA-MM-DD.';
const maxRangeMessage = 'El rango máximo permitido es de 3 meses.';

function daysInMonth(year: number, month: number): number {
    if (month === 2) return year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0) ? 29 : 28;
    return [4, 6, 9, 11].includes(month) ? 30 : 31;
}

function parseDate(value: string) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    if (!match) return null;
    const [year, month, day] = match.slice(1).map(Number);
    if (month < 1 || month > 12 || day < 1 || day > daysInMonth(year, month)) return null;
    return { year, month, day };
}

export function reportDateErrors(from: string, to: string): { date_from?: string; date_to?: string } {
    const start = parseDate(from);
    const end = parseDate(to);
    if (!start || !end) {
        return {
            ...(!start && from ? { date_from: invalidDateMessage } : {}),
            ...(!end && to ? { date_to: invalidDateMessage } : {}),
        };
    }

    if (to < from) return { date_to: 'La fecha Hasta debe ser igual o posterior a la fecha Desde.' };
    const monthIndex = start.month - 1 + 3;
    const year = start.year + Math.floor(monthIndex / 12);
    const month = monthIndex % 12 + 1;
    const day = Math.min(start.day, daysInMonth(year, month));
    if (end.year * 10000 + end.month * 100 + end.day > year * 10000 + month * 100 + day) {
        return { date_from: maxRangeMessage, date_to: maxRangeMessage };
    }

    return {};
}
