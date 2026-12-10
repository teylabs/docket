<script setup lang="ts">
import { Badge, Button, Checklist, Meter, Spinner } from '@kit/ui';
import { computed } from 'vue';
import { checklistItems, currentStepLabel, finished, percent, succeeded, type DocketRun, type DocketVariant } from '../run';

/**
 * A run's progress drawn with tey/kit parts. `bar` (the default): the current step over a kit Meter when the total is known (a
 * spinner when it isn't), problem counts as badges, and Retry after an unsuccessful finish. `stepper`: the kit Checklist,
 * with the `actions` slot as its last row. `minimal`: the kit Spinner and the current step. Same props, events
 * and slots as the unstyled `DocketProgress`.
 */
const props = withDefaults(defineProps<{
    run: DocketRun | null;
    steps?: Record<string, string>;
    unavailable?: boolean;
    labels?: Partial<Record<'queued' | 'running' | 'succeeded' | 'partial' | 'failed' | 'cancelled' | 'unavailable' | 'retry', string>>;
    variant?: DocketVariant;
    failures?: Record<string, string>;
    retry?: boolean;
}>(), { steps: () => ({}), unavailable: false, labels: () => ({}), variant: 'bar', failures: () => ({}), retry: undefined });
const emit = defineEmits<{ retry: [] }>();

const text = computed(() => ({
    queued: 'Waiting to start…', running: 'Working…', succeeded: 'Done', partial: 'Finished with some problems',
    failed: 'Something went wrong', cancelled: 'Cancelled', unavailable: 'Progress is no longer available', retry: 'Try again',
    ...props.labels,
}));
const over = computed(() => finished(props.run) || props.unavailable);
const status = computed(() => (props.unavailable ? 'unavailable' : props.run?.status ?? 'queued'));
const step = computed(() => currentStepLabel(props.run, props.steps));
const message = computed(() => (status.value === 'running' || status.value === 'queued') && step.value ? step.value : text.value[status.value]);
const value = computed(() => percent(props.run));
const total = computed(() => props.run?.progress?.total ?? null);
const valueText = computed(() => `${value.value ?? 0}%`);
const count = computed(() => (total.value ? `${(props.run?.progress?.done ?? 0).toLocaleString()} of ${total.value.toLocaleString()}` : null));
const counts = computed(() => props.run?.counts);
/** Checklist items with the host's step labels and failure text; after an unsuccessful finish, only the steps up to the failed one. */
const items = computed(() => {
    const all = checklistItems(props.run).map(item => ({
        ...item,
        label: props.steps[item.key] ?? item.label,
        reason: item.state === 'failed' ? (item.code && props.failures[item.code]) ?? item.reason ?? text.value.failed : item.reason,
    }));
    const failedAt = all.findIndex(item => item.state === 'failed');

    return finished(props.run) && !succeeded(props.run) && failedAt >= 0 ? all.slice(0, failedAt + 1) : all;
});
const showRetry = computed(() => (props.retry ?? props.variant !== 'stepper') && over.value && !!props.run?.links.retry && status.value !== 'succeeded');
const tone = computed(() => (status.value === 'failed' || status.value === 'unavailable' ? 'text-destructive-text' : status.value === 'succeeded' ? 'text-success-text' : 'text-foreground'));
</script>

<template>
    <div class="grid gap-4" data-docket-progress :data-status="status" :data-variant="variant">
        <template v-if="variant === 'stepper'">
            <slot name="steps" :items="items" :run="run" :enabled="succeeded(run)" :finished="over">
                <Checklist :items="items" :label="message">
                    <template v-if="$slots.actions && !(over && !succeeded(run))" #actions><slot name="actions" :run="run" :enabled="succeeded(run)" :finished="over" /></template>
                </Checklist>
            </slot>
        </template>
        <p v-else-if="variant === 'minimal'" class="text-sm" role="status" aria-live="polite" data-docket-message>
            <Spinner v-if="!over" class="text-primary">{{ message }}</Spinner>
            <span v-else :class="tone">{{ message }}</span>
        </p>
        <template v-else>
            <Meter v-if="value !== null" :value="value" :label="message" :value-text="valueText" :tone="status === 'failed' ? 'danger' : status === 'succeeded' ? 'success' : null" />
            <p v-else class="text-sm font-medium" role="status" aria-live="polite" data-docket-message>
                <Spinner v-if="!over" class="text-primary">{{ message }}</Spinner>
                <span v-else :class="tone">{{ message }}</span>
            </p>
            <div v-if="count || (counts && (counts.failed || counts.skipped))" class="flex flex-wrap items-center gap-2" data-docket-problems>
                <span v-if="count" class="text-muted-foreground text-sm tabular-nums" data-docket-count>{{ count }}</span>
                <Badge v-if="counts?.failed" tone="danger">{{ counts?.failed.toLocaleString() }} failed</Badge>
                <Badge v-if="counts?.skipped" tone="warning">{{ counts?.skipped.toLocaleString() }} skipped</Badge>
            </div>
        </template>
        <slot v-if="over" name="final" :run="run" :status="status">
            <div v-if="showRetry"><Button variant="secondary" type="button" data-docket-retry @click="emit('retry')">{{ text.retry }}</Button></div>
        </slot>
    </div>
</template>
