const FIRST_CHECK_MS = 7500;
const DEADLINE_MS = 10000;
const POLL_DELAY_MS = 250;

export function parkedFelKey(scope: string, key: string) {
    return `${scope}:parked-fel:${encodeURIComponent(key)}`;
}

export function parkedFelKeys(storage: Storage, scope: string) {
    const prefix = parkedFelKey(scope, '');
    const keys: string[] = [];
    for (let index = 0; index < storage.length; index++) {
        const key = storage.key(index);
        if (key?.startsWith(prefix)) keys.push(key);
    }
    return keys.sort();
}

// Each operation owns an immutable snapshot. No shared list needs a read-modify-write.
export function parkFelSnapshot(storage: Storage, scope: string, key: string, snapshot: string) {
    const target = parkedFelKey(scope, key);
    const existing = storage.getItem(target);
    if (existing !== null && existing !== snapshot) throw new Error('La operación ya tiene otro borrador guardado.');
    if (existing === null) storage.setItem(target, snapshot);
    if (storage.getItem(target) !== snapshot) throw new Error('No se pudo verificar el borrador guardado.');
    return target;
}

export function conflictsWithParkedFel(
    pending: { idempotency_key?: string | null; cart: { credit_line_id?: number | null }[] },
    current: { idempotency_key?: string | null; cart: { credit_line_id?: number | null }[] },
) {
    if (pending.idempotency_key && pending.idempotency_key === current.idempotency_key) return true;
    const held = new Set(pending.cart.map(item => item.credit_line_id).filter(id => id != null));
    return current.cart.some(item => item.credit_line_id != null && held.has(item.credit_line_id));
}

export function editableClassicFelDraft<T extends { idempotency_key?: string | null; failed_submission?: boolean }>(
    draft: T,
    status: { status: string; safe_to_edit?: boolean },
    restored: boolean,
    newKey: () => string,
) {
    if (status.safe_to_edit !== true || !['failed', 'fiscal_rejected'].includes(status.status)) return null;
    const originalKey = draft.idempotency_key;
    if (!originalKey?.trim()) return null;
    const reuseKey = status.status === 'failed' && !restored;
    const key = reuseKey ? originalKey : newKey();
    if (!key.trim()) return null;
    return {
        ...draft,
        idempotency_key: key,
        failed_submission: reuseKey,
        pending_v2_submission: false,
        pending_json_checkout: false,
    };
}

// Only reads the original operation. A timer never authorizes a sale or a retry.
export function watchClassicFel(startedAt: number, check: () => void) {
    const remaining = () => Math.max(0, DEADLINE_MS - (performance.now() - startedAt));
    let stopped = false;
    let timer: number | undefined;
    const verify = () => {
        window.clearTimeout(timer);
        if (!stopped) check();
    };
    timer = window.setTimeout(verify, Math.max(0, remaining() - (DEADLINE_MS - FIRST_CHECK_MS)));

    return {
        verify,
        remaining,
        observe(status: { status: string; can_accept_provisional?: boolean; provisional_accepted?: boolean }) {
            window.clearTimeout(timer);
            const pending = ['not_found', 'unresolved', 'fiscal_pending', 'fiscal_certified'].includes(status.status)
                || (status.status === 'fiscal_unknown' && !status.can_accept_provisional && !status.provisional_accepted);
            if (!pending) stopped = true;
            // A completed request can precede the rollback record. Recheck without
            // turning an early unresolved response into a tight polling loop.
            const delay = status.status === 'unresolved' && remaining() > 1250 ? 1000 : POLL_DELAY_MS;
            if (!stopped && remaining() > delay) {
                timer = window.setTimeout(verify, delay);
            }
        },
        stop() {
            stopped = true;
            window.clearTimeout(timer);
        },
    };
}
