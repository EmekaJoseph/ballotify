/**
 * Keeps a floor election's state fresh on a page: refetches when Pusher says the meeting
 * changed (and, for organisers, when a vote comes in), and polls as a safety net, often
 * when the socket isn't connected (live updates off, or Pusher's connection limit full).
 *
 * Also keeps a clock offset to the server, so countdowns are right even on a phone
 * whose clock is a few minutes out.
 */
export function useFloorLive<T extends { server_time: string }>(opts: {
    fetch: () => Promise<T>;
    /** Event id for the channels; known after the first load. */
    eventId: () => number | null | undefined;
    /** Organiser pages: also listen on the private channel (votes coming in). */
    organiser?: boolean;
    /** Polling: ms between checks without / with a live connection. */
    pollMs?: number;
    pollConnectedMs?: number;
    /** While true, poll every pollMs even with a live connection (e.g. live counts during a vote). */
    fastWhen?: () => boolean;
}) {
    const state = ref<T | null>(null) as Ref<T | null>;
    const error = ref<unknown>(null);
    const loading = ref(false);
    /** server time − device time, in ms. */
    const offset = ref(0);
    const now = ref(Date.now());

    const { $live } = useNuxtApp();
    let echo: ReturnType<typeof $live.acquire> = null;
    let subscribedTo: number | null = null;
    let pollTimer: ReturnType<typeof setInterval> | undefined;
    let tick: ReturnType<typeof setInterval> | undefined;
    let debounce: ReturnType<typeof setTimeout> | undefined;
    let lastFetch = 0;
    let inFlight: Promise<void> | null = null;

    async function load(): Promise<void> {
        if (inFlight) return inFlight;
        loading.value = true;
        inFlight = (async () => {
            try {
                const started = Date.now();
                const data = await opts.fetch();
                const server = new Date(data.server_time).getTime();
                if (Number.isFinite(server)) offset.value = server - (started + Date.now()) / 2;
                state.value = data;
                error.value = null;
                lastFetch = Date.now();
                subscribe();
            } catch (e) {
                error.value = e;
            } finally {
                loading.value = false;
                inFlight = null;
            }
        })();
        return inFlight;
    }

    /** Batch bursts (e.g. many votes): one refetch, a moment later. */
    function soon(ms = 700) {
        if (debounce) return;
        debounce = setTimeout(() => { debounce = undefined; load(); }, ms);
    }

    function subscribe() {
        const id = opts.eventId();
        if (!id || subscribedTo === id) return;
        echo ??= $live.acquire();
        if (!echo) return;
        subscribedTo = id;
        try {
            // Random spread so a hall of phones doesn't refetch in the same instant.
            echo.channel(`evoting.floor.${id}`).listen('.floor.changed', () => soon(opts.organiser ? 200 : 300 + Math.random() * 1500));
            if (opts.organiser) echo.private(`evoting.admin.event.${id}`).listen('.vote.cast', () => soon(1000));
        } catch {
            // Polling still works.
        }
    }

    onMounted(() => {
        load();
        tick = setInterval(() => { now.value = Date.now(); }, 1000);
        const pollMs = opts.pollMs ?? 5000;
        const connectedMs = opts.pollConnectedMs ?? 30000;
        pollTimer = setInterval(() => {
            if (document.visibilityState !== 'visible') return;
            const gap = echo && $live.connected() && !opts.fastWhen?.() ? connectedMs : pollMs;
            if (Date.now() - lastFetch >= gap - 250) load();
        }, Math.min(pollMs, 5000));
        document.addEventListener('visibilitychange', onVisible);
    });

    function onVisible() {
        if (document.visibilityState === 'visible') load();
    }

    onBeforeUnmount(() => {
        clearInterval(pollTimer);
        clearInterval(tick);
        clearTimeout(debounce);
        document.removeEventListener('visibilitychange', onVisible);
        if (echo) {
            const id = subscribedTo;
            try {
                if (id) {
                    echo.leave(`evoting.floor.${id}`);
                    if (opts.organiser) echo.leave(`evoting.admin.event.${id}`);
                }
            } catch { /* already gone */ }
            $live.release();
            echo = null;
        }
    });

    /** Seconds left until a server time (0 when passed or none). */
    function secondsUntil(iso: string | null | undefined): number {
        if (!iso) return 0;
        const ms = new Date(iso).getTime() - (now.value + offset.value);
        return Number.isFinite(ms) ? Math.max(0, Math.ceil(ms / 1000)) : 0;
    }

    return { state, error, loading, load, secondsUntil, now };
}

/** 125 → "2:05". */
export function formatClock(seconds: number): string {
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return `${m}:${String(s).padStart(2, '0')}`;
}
