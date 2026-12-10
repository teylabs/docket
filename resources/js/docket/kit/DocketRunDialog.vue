<script setup lang="ts">
import { ActionGroup, Alert, Button, Checklist } from '@kit/ui';
import { computed, ref } from 'vue';
import ExternalLinkIcon from '../ExternalLinkIcon.vue';
import { checklistItems, finished, freshDownloadLink, submitDownload, succeeded, type DocketMode, type DocketRequest, type DocketRun } from '../run';
import { useDocketRun } from '../useDocketRun';

/**
 * The body of a dialog that follows one run, drawn with tey/kit parts, for a modal the host opens (an InertiaUI modal with the
 * kit Modal, say) with the run's snapshot as a prop. The steps are a kit Checklist; a failure is a kit Alert with Retry; a
 * finished file offers Download (primary) and View. Same props and slots as the unstyled `DocketRunDialog`.
 */
const props = withDefaults(defineProps<{
    run: DocketRun | null;
    mode?: DocketMode;
    download?: (url: string) => void;
    labels?: Partial<Record<'download' | 'view' | 'retry' | 'expired' | 'progress', string>>;
    /** Makes the component's HTTP calls through the app's own client; `fetch` when unset. */
    request?: DocketRequest;
}>(), { request: undefined, mode: 'streamed', download: undefined, labels: () => ({}) });

const { run, unavailable, retry } = useDocketRun(() => props.run, { mode: props.mode, request: props.request });
const text = computed(() => ({ download: 'Download', view: 'View', retry: 'Try again', expired: 'This file is no longer available.', progress: 'Progress', ...props.labels }));
const expired = ref(false);
const failed = computed(() => run.value?.status === 'failed' && finished(run.value));
const items = computed(() => {
    const all = checklistItems(run.value);

    return failed.value ? all.filter(item => item.state === 'failed').map(item => ({ ...item, reason: null })) : all;
});
const reason = computed(() => run.value?.failure?.reason ?? 'Something went wrong.');

async function startDownload(): Promise<void> {
    if (!run.value) return;
    const link = await freshDownloadLink(run.value, props.request && (url => props.request!('GET', url)));
    expired.value = link === null;
    if (link) (props.download ?? submitDownload)(link);
}
</script>

<template>
    <div class="grid gap-5" data-docket-run-dialog :data-status="unavailable ? 'unavailable' : run?.status ?? 'queued'">
        <slot name="steps" :items="items" :enabled="succeeded(run)" :finished="finished(run)" :run="run">
            <Checklist v-if="items.length" :items="items" :label="text.progress" />
        </slot>
        <slot name="actions" :run="run" :enabled="succeeded(run)" :failed="failed" :download="startDownload" :retry="retry">
            <Alert v-if="failed" variant="danger" live="alert" data-docket-failure>
                {{ reason }}
                <template v-if="run?.links.retry" #actions><Button type="button" data-docket-retry @click="retry">{{ text.retry }}</Button></template>
            </Alert>
            <ActionGroup v-else-if="succeeded(run) && run?.output" data-docket-output>
                <Button type="button" data-docket-download @click="startDownload">{{ text.download }}</Button>
                <Button v-if="run.links.view" variant="secondary" :href="run.links.view" target="_blank" external data-docket-view>{{ text.view }}<ExternalLinkIcon /></Button>
            </ActionGroup>
        </slot>
        <Alert v-if="expired" variant="warning" live="alert" data-docket-expired>{{ text.expired }}</Alert>
    </div>
</template>
