/**
 * Docket snapshot helpers with no framework: the composable and components build on these, and they are what the tests pin.
 * A ticket (what a controller returns) and a snapshot (what the poll link returns) share id, status, poll_after_ms and links.
 */
export type DocketStatus = 'queued' | 'running' | 'succeeded' | 'partial' | 'failed' | 'cancelled';

export type DocketStepStatus = 'pending' | 'active' | 'done' | 'failed';

/** One of the steps the work declared up front (`$run->steps([...])`), with where the run is. */
export type DocketStep = { key: string; label: string; status: DocketStepStatus; error?: string };

/** How a progress component looks: `bar` (the default), `stepper` (every step listed) or `minimal` (a spinner and the current step). */
export type DocketVariant = 'bar' | 'stepper' | 'minimal';

/** A step in the checklist shape: `state` is the step status, `reason` the server's failure reason. */
export type DocketChecklistItem = {
    key: string;
    label: string;
    state: 'pending' | 'active' | 'done' | 'failed' | 'skipped';
    detail: string | null;
    reason: string | null;
    /** The error code behind a failed step, for logs and support; not for display. Since 0.6.1. */
    code?: string | null;
    required: boolean;
    action: { label: string; url?: string | null; name?: string | null } | null;
};

export type DocketRun = {
    schema_version: number;
    id: string;
    token: string;
    name: string;
    status: DocketStatus;
    revision: number;
    step?: string | null;
    steps?: DocketStep[];
    progress?: { done: number; total: number | null; percent: number | null };
    counts?: { processed: number; succeeded: number; failed: number; skipped: number };
    error?: { code: string; params: Record<string, unknown> } | null;
    output?: { name: string; mime: string; size: number } | null;
    /** The steps as checklist items, ready for a server-driven checklist component (kit's `<Checklist :items>`). Since 0.6. */
    checklist?: DocketChecklistItem[];
    /** Why a failed run failed, once, for display: the failed step's label, the code and the reason to show (0.6.4). */
    failure?: { step: string | null; code: string | null; reason: string } | null;
    /** The run's direct children, counted, including those the viewer may not view. */
    children?: { total: number; running: number; succeeded: number; partial: number; failed: number };
    /** Direct children that failed, with their reasons (0.6.2). */
    failed_children?: Array<{ id: string; name: string; label: string; required: boolean; code: string | null; reason: string }>;
    /** The run has its final status, but its completion callbacks (which often record the output) are still running. Keep reading. */
    settling?: boolean;
    poll_after_ms: number | null;
    links: { poll?: string; cancel?: string; retry?: string; download?: string; view?: string; [key: string]: string | undefined };
};

/** Whether the run is over: a final status, and the server no longer reports it `settling`. */
export const finished = (run: Pick<DocketRun, 'status' | 'settling'> | null | undefined): boolean =>
    run != null && run.settling !== true && ['succeeded', 'partial', 'failed', 'cancelled'].includes(run.status);

/** A ticket (what a controller returns) carries only the run's identity and status; a snapshot (the poll link's answer) has its progress. */
export const isTicket = (run: DocketRun): boolean => !('progress' in run);

export const succeeded = (run: Pick<DocketRun, 'status' | 'settling'> | null | undefined): boolean => run?.status === 'succeeded' && run.settling !== true;

/** A determinate percentage only when the run knows its total; null asks for an indeterminate bar. */
export function percent(run: DocketRun | null | undefined): number | null {
    const progress = run?.progress;
    if (!progress || progress.total === null || progress.total <= 0) return finished(run) ? 100 : null;

    return Math.max(0, Math.min(100, progress.percent ?? Math.round((progress.done / progress.total) * 100)));
}

/** The wait before the next poll: the run's own hint, or the server's Retry-After on 429, never under 250 ms. */
export function nextDelay(run: DocketRun, retryAfterSeconds?: number | null): number {
    if (retryAfterSeconds != null && Number.isFinite(retryAfterSeconds)) return Math.max(250, retryAfterSeconds * 1000);

    return Math.max(250, run.poll_after_ms ?? 2000);
}

/** A newer revision replaces the snapshot; an older or equal one (a late response) is ignored. */
export const newer = (current: DocketRun | null, incoming: DocketRun): boolean =>
    current === null || current.id !== incoming.id || incoming.revision > current.revision || finished(incoming) && !finished(current);

/**
 * A GET form drops the query string of its action, so a signed URL becomes the form's path plus one hidden input per
 * query parameter. Submitting it downloads an attachment without leaving the page or opening a window.
 */
export function formFields(url: string): { action: string; fields: Array<[string, string]> } {
    const parsed = new URL(url, 'http://localhost');
    const action = /^https?:\/\//.test(url) ? `${parsed.origin}${parsed.pathname}` : parsed.pathname;

    return { action, fields: [...parsed.searchParams.entries()] };
}

/** The name of the hidden frame downloads go through: an error answer (an expired link) lands there, not over the page. */
export const DOWNLOAD_FRAME = 'docket-download';

/**
 * Makes sure the hidden download frame exists and returns its name. Call it before aiming any form at the frame: a form whose
 * target names a missing frame opens a new window, which the popup blocker stops when no click is behind it.
 */
export function ensureDownloadFrame(doc: Document = document): string {
    if (!doc.querySelector(`iframe[name="${DOWNLOAD_FRAME}"]`)) {
        const frame = doc.createElement('iframe');
        frame.name = DOWNLOAD_FRAME;
        frame.hidden = true;
        frame.title = 'Downloads';
        doc.body.append(frame);
    }

    return DOWNLOAD_FRAME;
}

/**
 * Starts a download of an attachment URL through a short-lived hidden GET form aimed at a hidden frame. The page and any
 * dialog stay put, and if the server answers with an error page instead of the file, the error stays out of sight.
 */
export function submitDownload(url: string, doc: Document = document): void {
    const { action, fields } = formFields(url);
    ensureDownloadFrame(doc);
    const form = doc.createElement('form');
    form.method = 'GET';
    form.action = action;
    form.target = DOWNLOAD_FRAME;
    form.hidden = true;
    for (const [name, value] of fields) {
        const input = doc.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.append(input);
    }
    doc.body.append(form);
    form.submit();
    form.remove();
}

/** What Docket reads from a response; a `fetch` `Response` satisfies it, and so does an adapter over an app's own HTTP client. */
export type DocketResponse = { ok: boolean; status: number; headers: { get(name: string): string | null }; json(): Promise<unknown> };

/** Makes Docket's HTTP calls: a GET to read a run or the runs list, a POST to retry a run. Pass one to route them through the app's own client. */
export type DocketRequest = (method: 'GET' | 'POST', url: string) => Promise<DocketResponse>;

function xsrfToken(): string | null {
    const match = typeof document === 'undefined' ? null : document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : null;
}

/** An id as a header carries it: a number or a non-empty string, else null. */
const pageId = (id: unknown): string | null => (typeof id === 'number' || (typeof id === 'string' && id !== '') ? String(id) : null);

type PageIds = { user?: unknown; workspace?: unknown };

/**
 * `X-Page-User` and `X-Page-Workspace` from an Inertia page's `pageSession` prop (tey/kit 0.187+ and Bakery apps), or its older
 * `kitSession` prop, each left out when the page has none. A server with a stale-page check refuses a write whose page was drawn for
 * another person or workspace than the session now has; other servers ignore them. The same ids also go as `X-Kit-Page-User` and
 * `X-Kit-Page-Workspace`, the names tey/kit 0.186 reads.
 */
export function pageHeaders(page: unknown): Record<string, string> {
    const props = (page as { props?: { pageSession?: PageIds; kitSession?: PageIds } } | null | undefined)?.props;
    const session = props?.pageSession ?? props?.kitSession;
    const headers: Record<string, string> = {};
    const user = pageId(session?.user);
    const workspace = pageId(session?.workspace);
    if (user !== null) headers['X-Page-User'] = headers['X-Kit-Page-User'] = user;
    if (workspace !== null) headers['X-Page-Workspace'] = headers['X-Kit-Page-Workspace'] = workspace;

    return headers;
}

/** Why a write was refused because the page was drawn for another person (`session_changed`) or workspace (`workspace_changed`). */
export type DocketRefusal = 'session_changed' | 'workspace_changed';

/** What the run UI says when a retry is refused for a stale page, keyed by refusal; `reload` labels the button that reloads the page. */
export const REFUSAL_TEXT: Record<DocketRefusal | 'reload', string> = {
    session_changed: "You're signed in as someone else in another tab, so this wasn't retried. Reload the page to continue.",
    workspace_changed: "You opened another workspace in another tab, so this wasn't retried. Reload the page, check the workspace, then try again.",
    reload: 'Reload',
};

/**
 * The refusal a 409 carries when a tey/kit (or Bakery) server turned a write away for a stale page: its JSON `code`. Null for any
 * other answer, including Docket's own 409 for a run that can't be retried, which has no code.
 */
export async function pageRefusal(response: DocketResponse): Promise<DocketRefusal | null> {
    if (response.status !== 409) return null;
    try {
        const code = ((await response.json()) as { code?: unknown } | null)?.code;

        return code === 'session_changed' || code === 'workspace_changed' ? code : null;
    } catch {
        return null;
    }
}

/** Reloads the page in full, so it is drawn again for the session's person and workspace. */
export const reloadPage = (): void => window.location.reload();

/** `fetchRequest` that also sends the page headers of the page `page()` returns now on a POST. */
export const pageRequest = (page: () => unknown): DocketRequest => (method, url) => send(method, url, method === 'POST' ? pageHeaders(page()) : {});

/** The default `DocketRequest`: `fetch` with the session cookie, asking for JSON, and the `XSRF-TOKEN` cookie as `X-XSRF-TOKEN` on a POST. */
export const fetchRequest: DocketRequest = (method, url) => send(method, url, {});

function send(method: 'GET' | 'POST', url: string, extra: Record<string, string>): Promise<DocketResponse> {
    const headers: Record<string, string> = { Accept: 'application/json', ...extra };
    const token = method === 'POST' ? xsrfToken() : null;
    if (token) headers['X-XSRF-TOKEN'] = token;
    // Each flagged word sits on its own short statement under its own marker, so an app formatter that rewraps a published copy cannot move it out of reach.
    // inertia.pure: package marks Docket's requests as XHR so Laravel answers them as JSON
    headers['X-Requested-With'] = 'XMLHttpRequest';

    // inertia.pure: package Docket's run and runs-list endpoints; an app that routes requests through its own client passes `request`
    return fetch(url, { method, headers, credentials: 'same-origin' });
}

/**
 * The download link to use now. Signed links expire, and a finished run is no longer polled, so read the run once more for a
 * freshly signed link; if that read fails (rate limited, offline), fall back to the link already held.
 */
export async function freshDownloadLink(run: DocketRun, read: (url: string) => Promise<DocketResponse> = url => fetchRequest('GET', url)): Promise<string | null> {
    if (run.links.poll) {
        try {
            const response = await read(run.links.poll);
            if (response.ok) return ((await response.json()) as DocketRun).links.download ?? null;
            if (response.status === 404 || response.status === 403) return null;
        } catch {
            // Offline or blocked: the held link may still be valid.
        }
    }

    return run.links.download ?? null;
}

const downloadedRuns = new Set<string>();

/** Whether the automatic download for this run has already started on this page, across remounts of the dialog. Marks it. */
export function claimAutoDownload(runId: string): boolean {
    if (downloadedRuns.has(runId)) return false;
    downloadedRuns.add(runId);

    return true;
}

/** How a watcher follows a run: `polling` reads the `poll` link on a timer; `streamed` listens to its Server-Sent Events. */
export type DocketMode = 'streamed' | 'polling';

/** The run's event stream, next to its `poll` link; null when the run has no routes. */
export const streamUrl = (run: Pick<DocketRun, 'links'>): string | null => (run.links.poll ? `${run.links.poll}/stream` : null);

export type EventSourceLike = {
    addEventListener(type: string, listener: (event: { data: string }) => void): void;
    onerror: ((event: unknown) => void) | null;
    close(): void;
};

/** The browser's EventSource, or a stand-in with the same surface (tests). */
export type EventSourceConstructor = new (url: string, init?: { withCredentials?: boolean }) => EventSourceLike;

const defaultSource = (): EventSourceConstructor | undefined => (globalThis as { EventSource?: EventSourceConstructor }).EventSource;

/**
 * Listens to a Docket event stream at `url`. Each `event` event's JSON goes to `message`. The server ends a stream with an `end`
 * event: `finished` closes it, `timeout` reconnects at once, and `unavailable`, any connection error or a garbled event closes it
 * for good and calls `fallback` once, so the caller can poll instead. Returns a function that closes the stream, or null when
 * streaming isn't possible (no EventSource), in which case the caller should poll. Runs and run lists share this transport.
 */
export function openEventStream<T>(
    url: string,
    event: string,
    handlers: { message: (payload: T) => void; fallback: () => void },
    Source: EventSourceConstructor | undefined = defaultSource(),
): (() => void) | null {
    if (typeof Source !== 'function') return null;
    let source: EventSourceLike | null = null;
    let closed = false;

    const close = () => {
        closed = true;
        source?.close();
    };
    const fail = () => {
        if (closed) return;
        close();
        handlers.fallback();
    };
    const connect = () => {
        const current = new Source(url, { withCredentials: true });
        source = current;
        current.addEventListener(event, message => {
            try {
                handlers.message(JSON.parse(message.data) as T);
            } catch {
                fail();
            }
        });
        current.addEventListener('end', message => {
            let reason: unknown = null;
            try {
                reason = (JSON.parse(message.data) as { reason?: unknown }).reason;
            } catch {
                // An unreadable end is treated as unavailable.
            }
            if (reason === 'timeout' && !closed) {
                current.close();
                connect();
            } else if (reason === 'finished') {
                close();
            } else {
                fail();
            }
        });
        // EventSource would reconnect by itself after an error; polling is the safer fallback (a proxy that buffers or cuts streams).
        current.onerror = () => fail();
    };

    connect();

    return close;
}

/**
 * Listens to a run's event stream: each `snapshot` event goes to `snapshot`, with the reconnect and fallback rules of
 * `openEventStream`. Returns null when streaming isn't possible (no EventSource, or no routes); the caller should poll.
 */
export function openStream(
    run: Pick<DocketRun, 'links'>,
    handlers: { snapshot: (run: DocketRun) => void; fallback: () => void },
    Source: EventSourceConstructor | undefined = defaultSource(),
): (() => void) | null {
    const url = streamUrl(run);
    if (!url) return null;

    return openEventStream<DocketRun>(url, 'snapshot', { message: handlers.snapshot, fallback: handlers.fallback }, Source);
}

/** The run's declared steps, each label replaced by the caller's own for that key when given. Empty when the work declared none. */
export function stepList(run: DocketRun | null | undefined, labels: Record<string, string> = {}): DocketStep[] {
    return (run?.steps ?? []).map(step => ({ ...step, label: labels[step.key] ?? step.label }));
}

/** The label of the step the run is on: the active (or failed) declared step, else its `step` key through `labels`; null before any step. */
export function currentStepLabel(run: DocketRun | null | undefined, labels: Record<string, string> = {}): string | null {
    const current = stepList(run, labels).find(step => step.status === 'active' || step.status === 'failed');
    if (current) return current.label;

    return run?.step ? labels[run.step] ?? run.step : null;
}

/**
 * The run's steps as checklist items: the server's `checklist` when sent, else its `steps` mapped (`state` is `status`, `reason`
 * is `error`) for a server older than 0.6. Empty when the work declared none.
 */
export function checklistItems(run: DocketRun | null | undefined): DocketChecklistItem[] {
    if (run?.checklist) return run.checklist;

    return (run?.steps ?? []).map(step => ({ key: step.key, label: step.label, state: step.status, detail: null, reason: step.error ? 'Something went wrong.' : null, code: step.error ?? null, required: true, action: null }));
}
