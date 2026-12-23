import { canonicalQuantity, compareQuantity } from './quantity';

export const integerQuantityMessage = 'La cantidad debe ser un número entero.';
export const decimalQuantityMessage = 'La cantidad debe ser mayor que cero y tener como máximo cuatro decimales.';

export function normalizeQuantity(value: number | string | null | undefined) {
    return String(value ?? '').trim().replace(',', '.');
}

export function quantityError(value: number | string | null | undefined, allowDecimal = false) {
    const normalized = normalizeQuantity(value);

    if (allowDecimal) {
        // The persisted quantity is NUMERIC(18,4).
        return /^(?:(?:0|[1-9]\d{0,13})(?:\.\d{1,4})?|\.\d{1,4})$/.test(normalized) && compareQuantity(normalized, '0') === 1
            ? null
            : decimalQuantityMessage;
    }

    return /^[1-9]\d*$/.test(normalized) ? null : integerQuantityMessage;
}

export function confirmPosDecimalQuantity(text: string): string | null {
    return quantityError(text, true) ? null : canonicalQuantity(normalizeQuantity(text));
}
