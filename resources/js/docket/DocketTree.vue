<script setup lang="ts">
import { computed } from 'vue';
import DocketProgress from './DocketProgress.vue';
import { type DocketRequest, type DocketRun } from './run';
import { childState, useDocketChildren } from './useDocketChildren';

/**
 * A run tree: the root's `DocketProgress` bar, then one row per direct child with its name, state, progress and latest log entry.
 * It reads the root's `links.children` page again whenever the root's revision changes, so follow the root with `useDocketRun`
 * and nothing else polls. Shows the first 100 children the viewer may view. Unstyled: style it through the data-docket-* hooks
 * (`data-status` on each row), or replace a row through the `child` slot.
 */
const props = withDefaults(defineProps<{
    run: DocketRun | null;
    /** Labels for child run names; an unlisted name shows as written. */
    names?: Record<string, string>;
    /** Text for the children's latest log codes; an unlisted code shows as written. */
    logs?: Record<string, string>;
    steps?: Record<string, string>;
    labels?: Partial<Record<'queued' | 'running' | 'succeeded' | 'partial' | 'failed' | 'cancelled' | 'unavailable' | 'retry', string>>;
    failures?: Record<string, string>;
    unavailable?: boolean;
    /** How to read the children page; defaults to `fetch` with the session cookie. */
    request?: DocketRequest;
}>(), { names: () => ({}), logs: () => ({}), steps: () => ({}), labels: () => ({}), failures: () => ({}), unavailable: false, request: undefined });
const emit = defineEmits<{ retry: [] }>();

const { children, more } = useDocketChildren(() => props.run, { request: props.request });
const total = computed(() => props.run?.children?.total ?? children.value.length);
</script>

<template>
    <div data-docket-tree>
        <DocketProgress :run="run" :steps="steps" :labels="labels" :failures="failures" :unavailable="unavailable" @retry="emit('retry')" />
        <ul v-if="children.length > 0" data-docket-tree-children>
            <li v-for="child in children" :key="child.id" data-docket-tree-child :data-status="child.status">
                <slot name="child" :child="child" :state="childState(child)">
                    <span data-docket-tree-child-name>{{ names[child.name] ?? child.name }}</span>
                    {{ ' ' }}<progress v-if="child.status === 'running' && child.progress.percent !== null" data-docket-tree-child-bar max="100" :value="child.progress.percent" :aria-label="`${names[child.name] ?? child.name}: ${child.progress.percent}%`" />
                    {{ ' ' }}<span data-docket-tree-child-state>{{ childState(child) }}</span>
                    <template v-if="child.latest_log">{{ ' ' }}<span data-docket-tree-child-log>{{ logs[child.latest_log.code] ?? child.latest_log.code }}</span></template>
                </slot>
            </li>
            <li v-if="more" data-docket-tree-more>First {{ children.length.toLocaleString() }} of {{ total.toLocaleString() }}</li>
        </ul>
    </div>
</template>
