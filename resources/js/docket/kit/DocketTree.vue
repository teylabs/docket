<script setup lang="ts">
import { Badge, ColourDot, List, ListRow, Meter, Spinner } from '@kit/ui';
import { computed } from 'vue';
import { type DocketRequest, type DocketRun, type DocketStatus } from '../run';
import { childState, useDocketChildren, type DocketChild } from '../useDocketChildren';
import DocketProgress from './DocketProgress.vue';

/**
 * A run tree drawn with tey/kit parts: the kit `DocketProgress` bar for the root, then a kit List with one row per direct child,
 * a Meter in place of its name while it runs with a known percent, its latest log entry, and its state as a tone badge. Same props, events and slots as the
 * unstyled `DocketTree`.
 */
const props = withDefaults(defineProps<{
    run: DocketRun | null;
    names?: Record<string, string>;
    logs?: Record<string, string>;
    steps?: Record<string, string>;
    labels?: Partial<Record<'queued' | 'running' | 'succeeded' | 'partial' | 'failed' | 'cancelled' | 'unavailable' | 'retry', string>>;
    failures?: Record<string, string>;
    unavailable?: boolean;
    request?: DocketRequest;
}>(), { names: () => ({}), logs: () => ({}), steps: () => ({}), labels: () => ({}), failures: () => ({}), unavailable: false, request: undefined });
const emit = defineEmits<{ retry: [] }>();

const { children, more } = useDocketChildren(() => props.run, { request: props.request });
const total = computed(() => props.run?.children?.total ?? children.value.length);
const TONE: Record<DocketStatus, string> = { queued: 'neutral', running: 'info', succeeded: 'success', partial: 'warning', failed: 'danger', cancelled: 'neutral' };
const name = (child: DocketChild) => props.names[child.name] ?? child.name;
/** A running child with a known percent shows a Meter, which names it and gives the percent itself. */
const metered = (child: DocketChild) => child.status === 'running' && child.progress.percent !== null;
const badge = (child: DocketChild) => { const state = metered(child) ? 'running' : childState(child); return state.charAt(0).toUpperCase() + state.slice(1); };
</script>

<template>
    <div class="grid gap-4" data-docket-tree>
        <DocketProgress :run="run" :steps="steps" :labels="labels" :failures="failures" :unavailable="unavailable" @retry="emit('retry')" />
        <List v-if="children.length > 0" :label="run?.name" data-docket-tree-children>
            <ListRow v-for="child in children" :key="child.id" data-docket-tree-child :data-status="child.status">
                <template #leading>
                    <span class="flex size-5 items-center justify-center">
                        <Spinner v-if="child.status === 'running'" class="text-primary" />
                        <ColourDot v-else :tone="TONE[child.status]" />
                    </span>
                </template>
                <slot name="child" :child="child" :state="childState(child)">
                    <Meter v-if="metered(child)" :value="child.progress.percent ?? 0" :label="name(child)" :value-text="`${child.progress.percent}%`" data-docket-tree-child-bar />
                    <span v-else class="text-foreground truncate text-sm font-medium" data-docket-tree-child-name>{{ name(child) }}</span>
                    <span v-if="child.latest_log" class="text-muted-foreground truncate text-sm" data-docket-tree-child-log>{{ logs[child.latest_log.code] ?? child.latest_log.code }}</span>
                </slot>
                <template #meta><Badge :tone="TONE[child.status]" data-docket-tree-child-state>{{ badge(child) }}</Badge></template>
            </ListRow>
        </List>
        <p v-if="more" class="text-muted-foreground text-sm" data-docket-tree-more>First {{ children.length.toLocaleString() }} of {{ total.toLocaleString() }}</p>
    </div>
</template>
