import { getCurrentInstance, onBeforeUnmount, ref, shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue';
import { finished, isTicket, newer, nextDelay, openStream, pageRefusal, pageRequest, type DocketMode, type DocketRefusal, type DocketRequest, type DocketRun } from './run';

export type DocketRunState = {
    /** The live snapshot (or the ticket until the first poll answers). */
    run: Readonly<import('vue').ShallowRef<DocketRun | null>>;
    /** Set when the run can no longer be read (gone, expired, forbidden) or the network keeps failing. */
    unavailable: Readonly<import('vue').Ref<boolean>>;
    /** Set when the last retry was refused because the page was drawn for another person or workspace; reload the page. */
    refused: Readonly<import('vue').Ref<DocketRefusal | null>>;
    /** Follow another ticket or snapshot, e.g. the one a POST returned. */
    follow: (run: DocketRun | null) => void;
    /** Retry a failed, partial or cancelled run through its retry link and follow the new run. */
    retry: () => Promise<void>;
    stop: () => void;
};

export type DocketRunOptions = {
    /** `polling` (the default) reads the `poll` link on a timer; `streamed` listens to the run's event stream and polls if that fails. */
    mode?: DocketMode;
    /** Makes the poll and retry requests; `fetch` with the XSRF header when unset. */
    request?: DocketRequest;
};

/**
 * Follows a Docket run: polls its `poll` link at `poll_after_ms`, waits out a 429's Retry-After, ignores late responses and
 * stops once the run finishes or the component unmounts. Pass a ticket or snapshot, a ref of one, or a getter (an Inertia prop).
 * With `{ mode: 'streamed' }` it listens to the run's Server-Sent Events instead, and falls back to polling that run on any
 * stream error, or at once when the browser has no EventSource.
 */
export function useDocketRun(source: MaybeRefOrGetter<DocketRun | null | undefined> = null, options: DocketRunOptions = {}): DocketRunState {
    const mode = options.mode ?? 'polling';
    // Inertia's `$page` is the page shown now, so a retry sends that page's kit headers (none outside Inertia).
    const globals = getCurrentInstance()?.appContext.config.globalProperties;
    const request = options.request ?? pageRequest(() => (globals as { $page?: unknown } | undefined)?.$page);
    const run = shallowRef<DocketRun | null>(null);
    const unavailable = ref(false);
    const refused = ref<DocketRefusal | null>(null);
    let timer: ReturnType<typeof setTimeout> | null = null;
    let generation = 0;
    let failures = 0;
    let closeStream: (() => void) | null = null;

    const stop = () => {
        generation++;
        if (timer) clearTimeout(timer);
        timer = null;
        closeStream?.();
        closeStream = null;
    };

    /** Takes a snapshot that is newer than the one held, or the first snapshot for a ticket. */
    const accept = (incoming: DocketRun) => {
        if (newer(run.value, incoming) || (run.value !== null && isTicket(run.value) && incoming.id === run.value.id)) run.value = incoming;
    };

    const stream = (current: number) => {
        closeStream = openStream(run.value!, {
            snapshot: incoming => {
                if (current !== generation) return;
                accept(incoming);
                if (finished(run.value) && !isTicket(run.value!)) {
                    closeStream?.();
                    closeStream = null;
                }
            },
            fallback: () => {
                if (current !== generation) return;
                closeStream = null;
                void poll(current);
            },
        });
        if (!closeStream) void poll(current);
    };

    const schedule = (delay: number, current: number) => {
        timer = setTimeout(() => void poll(current), delay);
    };

    async function poll(current: number): Promise<void> {
        const snapshot = run.value;
        // A finished snapshot needs nothing more; a finished ticket still lacks its output and links, so it is read once.
        if (current !== generation || !snapshot || (finished(snapshot) && !isTicket(snapshot)) || !snapshot.links.poll) return;
        try {
            const response = await request('GET', snapshot.links.poll);
            if (current !== generation) return;
            if (response.status === 429) return schedule(nextDelay(snapshot, Number(response.headers.get('Retry-After'))), current);
            if (!response.ok) {
                unavailable.value = true;
                return;
            }
            failures = 0;
            const incoming = (await response.json()) as DocketRun;
            if (current !== generation) return;
            accept(incoming);
            if (!finished(run.value)) schedule(nextDelay(run.value!), current);
        } catch {
            if (current !== generation) return;
            failures++;
            if (failures >= 5) unavailable.value = true;
            else schedule(nextDelay(snapshot) * 2 ** failures, current);
        }
    }

    const follow = (next: DocketRun | null) => {
        stop();
        failures = 0;
        unavailable.value = false;
        run.value = next;
        if (next && (!finished(next) || isTicket(next))) {
            if (mode === 'streamed') stream(generation);
            else void poll(generation);
        }
    };

    async function retry(): Promise<void> {
        const link = run.value?.links.retry;
        if (!link) return;
        refused.value = null;
        const response = await request('POST', link);
        if (!response.ok) {
            refused.value = await pageRefusal(response);
            unavailable.value = response.status !== 409;
            return;
        }
        follow((await response.json()) as DocketRun);
    }

    watch(() => toValue(source) ?? null, next => {
        if (next && (!run.value || next.id !== run.value.id)) follow(next);
    }, { immediate: true });
    onBeforeUnmount(stop);

    return { run, unavailable, refused, follow, retry, stop };
}
