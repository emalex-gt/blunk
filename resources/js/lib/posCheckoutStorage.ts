type CheckoutScope = {
    businessId: number;
    userId: number;
    branchId: number;
};

export type FrozenPosCheckout = {
    scope: CheckoutScope;
    key: string;
    documentType: 'receipt' | 'invoice';
    body: string;
    digest: string;
};

async function digestBody(body: string): Promise<string> {
    const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(body));
    return Array.from(new Uint8Array(bytes), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

export async function persistPosCheckout(storageKey: string, scope: CheckoutScope, body: string): Promise<FrozenPosCheckout> {
    if (![scope.businessId, scope.userId, scope.branchId].every((id) => Number.isSafeInteger(id) && id > 0)) {
        throw new Error('Falta el contexto de la operación.');
    }
    const payload = JSON.parse(body);
    const envelope: FrozenPosCheckout = {
        scope, key: payload.idempotency_key, documentType: payload.document_type, body, digest: await digestBody(body),
    };
    const serialized = JSON.stringify(envelope);
    return navigator.locks.request(storageKey, () => {
        if (localStorage.getItem(storageKey) !== null) throw new Error('Ya existe un envío pendiente en esta sucursal.');
        localStorage.setItem(storageKey, serialized);
        if (localStorage.getItem(storageKey) !== serialized) throw new Error('No se pudo conservar el envío original.');
        return envelope;
    });
}

export async function readPosCheckout(storageKey: string, scope: CheckoutScope): Promise<FrozenPosCheckout | null> {
    const data = localStorage.getItem(storageKey);
    if (data === null) return null;
    const envelope = JSON.parse(data) as FrozenPosCheckout | null;
    if (!envelope || typeof envelope.body !== 'string' || typeof envelope.key !== 'string'
        || envelope.scope?.businessId !== scope.businessId || envelope.scope?.userId !== scope.userId
        || envelope.scope?.branchId !== scope.branchId || await digestBody(envelope.body) !== envelope.digest) {
        throw new Error('El envío guardado requiere revisión.');
    }

    const payload = JSON.parse(envelope.body);
    if (payload.idempotency_key !== envelope.key || payload.branch_id !== scope.branchId
        || payload.checkout_context?.business_id !== scope.businessId || payload.checkout_context?.user_id !== scope.userId
        || !['receipt', 'invoice'].includes(envelope.documentType) || payload.document_type !== envelope.documentType) {
        throw new Error('El envío guardado requiere revisión.');
    }
    return envelope;
}

export async function forgetPosCheckout(storageKey: string, envelope: FrozenPosCheckout): Promise<boolean> {
    return navigator.locks.request(storageKey, () => {
        const current = localStorage.getItem(storageKey);
        if (current === null) return true;
        const saved = JSON.parse(current) as FrozenPosCheckout;
        if (saved.key === envelope.key && saved.body === envelope.body && saved.digest === envelope.digest) {
            localStorage.removeItem(storageKey);
            return localStorage.getItem(storageKey) === null;
        }
        return false;
    });
}
