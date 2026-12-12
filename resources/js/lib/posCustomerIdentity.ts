export type PosCustomerIdentity = {
    customer_id: number;
    doc_type: 'NIT' | 'CUI';
    doc_number: string;
};

export type PosCustomerIdentityRecovery =
    | { status: 'verified'; name: string; tax_lookup_verified_at: string }
    | { status: 'unverified' | 'unavailable' };

export async function recoverPosCustomerIdentity(
    url: string,
    expected: PosCustomerIdentity,
    signal: AbortSignal,
    isCurrent: () => boolean,
): Promise<PosCustomerIdentityRecovery | null> {
    const query = new URLSearchParams({
        customer_id: String(expected.customer_id), doc_type: expected.doc_type, doc_number: expected.doc_number,
    });
    try {
        const response = await fetch(`${url}?${query}`, { headers: { Accept: 'application/json' }, signal });
        if (!isCurrent()) return null;
        if (response.status === 404) return { status: 'unverified' };
        if (!response.ok) return { status: 'unavailable' };

        const result = await response.json();
        if (!isCurrent()) return null;
        if (result?.identity === null) return { status: 'unverified' };
        const identity = result?.identity;
        if (!identity || identity.customer_id !== expected.customer_id || identity.doc_type !== expected.doc_type
            || identity.doc_number !== expected.doc_number || typeof identity.name !== 'string' || !identity.name.trim()
            || typeof identity.tax_lookup_verified_at !== 'string' || !identity.tax_lookup_verified_at) {
            return { status: 'unavailable' };
        }

        return { status: 'verified', name: identity.name, tax_lookup_verified_at: identity.tax_lookup_verified_at };
    } catch {
        return isCurrent() ? { status: 'unavailable' } : null;
    }
}
