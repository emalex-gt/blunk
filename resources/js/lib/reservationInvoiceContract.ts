export function reservationInvoiceContract(
    v2Available: boolean,
    hasSnapshot: boolean,
    existingVersion: 1 | 2 | null,
): 'classic' | 'v2' | 'blocked' {
    if (existingVersion === 1) return 'classic';
    if (existingVersion === 2) return v2Available ? 'v2' : 'blocked';

    return v2Available && hasSnapshot ? 'v2' : 'classic';
}
