import { onBeforeUnmount, ref, shallowRef, toValue, watch, type MaybeRefOrGetter, type Ref, type ShallowRef } from 'vue';
import { fetchRequest, type DocketRequest, type DocketRun, type DocketStatus } from './run';

/** One row of a run's `links.children` page: the child's ticket fields plus its progress and latest log entry. */
export type DocketChild = {
    id: string;
    name: string;
    status: DocketStatus;
    revision: number;
    step: string | null;
    progress: { done: number; total: number | null; percent: number | null };
    counts: { processed: number; succeeded: number; failed: number; skipped: number };
    /** The child's own children, counted. */
    children: { total: number; running: number; succeeded: number; partial: number; failed: number };
    latest_log: { code: string; params: Record<string, unknown>; created_at: string } | null;
    links: { poll?: string; logs?: string; cancel?: string; retry?: string };
};

export type DocketChildrenState = {
    /** The first page of children (up to 100) the viewer may view, oldest first. */
    children: Readonly<ShallowRef<DocketChild[]>>;
    /** True when the run has more children than the first page holds. */
    more: Readonly<Ref<boolean>>;
};

/**
 * Reads a run's direct children from its `links.children` page, and reads it again whenever the run's revision changes: a child's
 * progress rolls up into its parent and bumps the parent's revision, so following the parent (with `useDocketRun`) is enough,
 * with no timer of its own. Stops reading once the run has finished and its last page is in.
 */
export function useDocketChildren(source: MaybeRefOrGetter<DocketRun | null | undefined>, options: { request?: DocketRequest } = {}): DocketChildrenState {
    const request = options.request ?? fetchRequest;
    const children = shallowRef<DocketChild[]>([]);
    const more = ref(false);
    let generation = 0;

    async function read(link: string, current: number): Promise<void> {
        try {
            const response = await request('GET', link);
            if (current !== generation || !response.ok) return;
            const page = (await response.json()) as { data: DocketChild[]; links: { next: string | null } };
            if (current !== generation) return;
            children.value = page.data;
            more.value = page.links.next !== null;
        } catch {
            // Keep the rows already shown; the next revision reads again.
        }
    }

    watch(
        () => {
            const run = toValue(source);
            return run?.links.children ? `${run.id}:${run.revision}:${run.status}:${run.links.children}` : null;
        },
        key => {
            generation++;
            const link = toValue(source)?.links.children;
            if (key === null || !link) {
                children.value = [];
                more.value = false;
                return;
            }
            void read(link, generation);
        },
        { immediate: true },
    );
    onBeforeUnmount(() => generation++);

    return { children, more };
}

/** How far a child got, for its row: `done`, `failed at 41%`, a running percent, or its status. */
export function childState(child: Pick<DocketChild, 'status' | 'progress'>): string {
    const percent = child.progress?.percent;
    switch (child.status) {
        case 'succeeded': return 'done';
        case 'partial': return 'finished with problems';
        case 'failed': return percent === null || percent === undefined ? 'failed' : `failed at ${percent}%`;
        case 'cancelled': return 'cancelled';
        case 'running': return percent === null || percent === undefined ? 'working' : `${percent}%`;
        default: return 'queued';
    }
}
