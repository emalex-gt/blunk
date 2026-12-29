const FIRST_CHECK_MS = 7500;
const DEADLINE_MS = 10000;
const POLL_DELAY_MS = 250;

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
            if (!stopped && remaining() > POLL_DELAY_MS) {
                timer = window.setTimeout(verify, POLL_DELAY_MS);
            }
        },
        stop() {
            stopped = true;
            window.clearTimeout(timer);
        },
    };
}
