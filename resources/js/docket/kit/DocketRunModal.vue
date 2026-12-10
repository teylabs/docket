<script setup lang="ts">
import { ActionGroup, Alert, Button, Modal } from '@kit/ui';
import { ref, watch, type MaybeRefOrGetter } from 'vue';
import ExternalLinkIcon from '../ExternalLinkIcon.vue';
import { claimAutoDownload, freshDownloadLink, submitDownload, succeeded, type DocketMode, type DocketRequest, type DocketRun, type DocketVariant } from '../run';
import { useDocketRun } from '../useDocketRun';
import DocketProgress from './DocketProgress.vue';

/**
 * A run's progress in the kit Modal (opened locally with `v-model:open`). When the run succeeds with an output, the footer offers
 * Download (primary) and View, and unless `autoDownload` is off the download starts at once. Same props, events and slots as the
 * unstyled `DocketRunModal`.
 */
const props = withDefaults(defineProps<{
    run: MaybeRefOrGetter<DocketRun | null | undefined>;
    title: string;
    description?: string;
    steps?: Record<string, string>;
    autoDownload?: boolean;
    download?: (url: string) => void;
    labels?: Partial<Record<'download' | 'view' | 'close' | 'expired', string>>;
    mode?: DocketMode;
    variant?: DocketVariant;
    /** Makes the component's HTTP calls through the app's own client; `fetch` when unset. */
    request?: DocketRequest;
}>(), { request: undefined, description: undefined, steps: () => ({}), autoDownload: true, download: undefined, labels: () => ({}), mode: 'polling', variant: 'bar' });
const open = defineModel<boolean>('open', { default: true });
const emit = defineEmits<{ finished: [run: DocketRun] }>();

const { run, unavailable, retry } = useDocketRun(() => props.run as DocketRun | null | undefined, { mode: props.mode, request: props.request });
const expired = ref(false);
const text = { download: 'Download', view: 'View', close: 'Close', expired: 'This file is no longer available.', ...props.labels };

async function startDownload() {
    if (!run.value) return;
    const link = await freshDownloadLink(run.value, props.request && (url => props.request!('GET', url)));
    expired.value = link === null;
    if (link) (props.download ?? submitDownload)(link);
}

watch(run, current => {
    if (!current || !succeeded(current)) return;
    emit('finished', current);
    if (props.autoDownload && current.links.download && claimAutoDownload(current.id)) (props.download ?? submitDownload)(current.links.download);
});
</script>

<template>
    <Modal v-model:open="open" :title="title" :description="description" size="md" data-docket-modal>
        <div class="grid gap-4">
            <DocketProgress :run="run" :steps="steps" :unavailable="unavailable" :variant="variant" @retry="retry">
                <template #final="slotProps"><slot name="final" v-bind="slotProps" :retry="retry" /></template>
                <template v-if="variant === 'stepper' && $slots.steps" #steps="slotProps"><slot name="steps" v-bind="slotProps" :download="startDownload" :retry="retry" /></template>
            </DocketProgress>
            <Alert v-if="expired" variant="warning" live="alert" data-docket-expired>{{ text.expired }}</Alert>
        </div>
        <template #footer>
            <ActionGroup class="w-full justify-end" data-docket-modal-actions>
                <slot name="complete" :run="run" :download="startDownload" :enabled="succeeded(run)">
                    <Button v-if="succeeded(run) && run?.links.view" variant="secondary" :href="run.links.view" target="_blank" external data-docket-view>{{ text.view }}<ExternalLinkIcon /></Button>
                    <Button v-if="succeeded(run) && run?.output" type="button" data-docket-download @click="startDownload">{{ text.download }}</Button>
                </slot>
                <Button :variant="succeeded(run) && run?.output ? 'ghost' : 'secondary'" type="button" data-docket-close @click="open = false">{{ text.close }}</Button>
            </ActionGroup>
        </template>
    </Modal>
</template>
