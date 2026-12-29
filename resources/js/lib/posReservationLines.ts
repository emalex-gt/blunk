type Discount = { type: 'fixed' | 'percent'; value: string; reason: string };
type Changes = { unit_price?: string; line_discount?: Discount };
type Line = {
    cart_line_id: string;
    credit_line_id?: number | null;
    reservation_commercial?: Changes;
    line_discount_amount?: string;
    line_discount_reason?: string;
};

export function reservationLineKey(id: number, used: Set<string>): string | null {
    if (!Number.isSafeInteger(id) || id <= 0) return null;
    const key = `credit-${id}`;
    if (used.has(key)) return null;
    used.add(key);
    return key;
}

export function reservationDraftPrices(item: {
    unit_price?: string;
    original_price?: string;
    price_source?: string;
    price_type_id?: number | null;
    manual_price?: boolean;
}) {
    const original = item.original_price ?? item.unit_price;
    if (typeof original !== 'string' || !/^\d+(?:\.\d{1,2})?$/.test(original)) return null;
    if (item.manual_price || item.price_source === 'manual') {
        if (!item.original_price || !item.unit_price || !/^\d+(?:\.\d{1,2})?$/.test(item.unit_price)
            || Number(item.unit_price) <= 0) return null;
        return { unit_price: item.unit_price, original_price: original, price_source: 'manual' as const };
    }
    if (item.price_source === 'price_list' && item.price_type_id != null) {
        if (!item.unit_price || !/^\d+(?:\.\d{1,2})?$/.test(item.unit_price)) return null;
        return { unit_price: item.unit_price, original_price: original, price_source: 'price_list' as const };
    }
    if (item.unit_price != null && Number(item.unit_price) !== Number(original)) return null;
    return { unit_price: original, original_price: original, price_source: 'credit_reservation' as const };
}

export function lineDiscountFormFor(item: Line, inherited?: string) {
    const override = item.reservation_commercial?.line_discount;
    return {
        lineId: item.cart_line_id,
        amount: override?.value ?? inherited ?? item.line_discount_amount ?? '',
        reason: override?.reason ?? item.line_discount_reason ?? '',
        type: override?.type ?? 'fixed' as const,
    };
}

export function editReservationLine<T extends Line>(items: T[], lineId: string, patch: Changes): T[] {
    return items.map((item) => {
        if (item.cart_line_id !== lineId || item.credit_line_id == null) return item;
        const changes = { ...item.reservation_commercial, ...patch };
        if (changes.unit_price === undefined) delete changes.unit_price;
        if (changes.line_discount === undefined) delete changes.line_discount;
        return { ...item, reservation_commercial: Object.keys(changes).length ? changes : undefined };
    });
}

// Only ordinary items have no reservation plan. Their order is part of the checkout fingerprint.
export function matchReservationPreview<T extends {
    plan: { credit_line_id: number; product_id: number; quantity: string } | null;
}>(
    items: { credit_line_id: number | null; product_id: number; quantity: string }[],
    lines: T[],
    sameQuantity: (left: string, right: string) => boolean,
): T[] | null {
    if (items.length !== lines.length) return null;
    const byId = new Map<number, T>();
    for (const line of lines) {
        if (line.plan === null) continue;
        if (!line.plan || byId.has(line.plan.credit_line_id)) return null;
        byId.set(line.plan.credit_line_id, line);
    }
    const matched: T[] = [];
    for (const [index, item] of items.entries()) {
        if (item.credit_line_id === null) {
            if (lines[index].plan !== null) return null;
            matched.push(lines[index]);
            continue;
        }
        const line = byId.get(item.credit_line_id);
        if (!line?.plan || line.plan.product_id !== item.product_id
            || !sameQuantity(line.plan.quantity, item.quantity)) return null;
        matched.push(line);
        byId.delete(item.credit_line_id);
    }
    return byId.size === 0 ? matched : null;
}
