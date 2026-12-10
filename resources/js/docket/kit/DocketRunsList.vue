<script setup lang="ts">
import { ActionGroup, Badge, Button, ColourDot, EmptyState, List, ListRow, SectionHeader, Spinner } from '@kit/ui';
import ExternalLinkIcon from '../ExternalLinkIcon.vue';
import type { DocketRunRow } from '../runs';

/**
 * Run rows drawn with tey/kit parts, exactly as the server described them: a kit List of rows with the label, the step and the
 * server's message, the state as a tone badge, a failure's reason and failed children, and the server's links as link buttons.
 * It decides nothing. Same props and slots as the unstyled `DocketRunsList`.
 */
withDefaults(defineProps<{
    rows: DocketRunRow[];
    title?: string | null;
    empty?: string | null;
    hideWhenEmpty?: boolean;
}>(), { title: null, empty: null, hideWhenEmpty: true });

const STATE: Record<string, string> = { queued: 'Queued', running: 'Running', slow: 'Slow', timed_out: 'Timed out', finishing: 'Finishing', succeeded: 'Done', partial: 'Partly done', failed: 'Failed', cancelled: 'Cancelled' };
</script>

<template>
    <section v-if="rows.length > 0 || !hideWhenEmpty" class="grid gap-3" data-docket-runs :aria-label="title ?? undefined">
        <SectionHeader v-if="title" :title="title" :count="rows.length || null" :level="2" />
        <List v-if="rows.length > 0" :label="title ?? undefined" role="status" aria-live="polite" data-docket-runs-list>
            <ListRow v-for="row in rows" :key="row.id" data-docket-run :data-state="row.state" :data-tone="row.tone">
                <template #leading>
                    <span class="flex size-5 items-center justify-center">
                        <Spinner v-if="row.active" class="text-primary" />
                        <ColourDot v-else :tone="row.tone" />
                    </span>
                </template>
                <slot name="row" :row="row">
                    <span class="text-foreground truncate text-sm font-medium" data-docket-run-label>{{ row.label }}</span>
                    <span v-if="row.step || row.message !== STATE[row.state]" class="text-muted-foreground text-sm" data-docket-run-message><template v-if="row.step">{{ row.step.label }}<template v-if="row.message !== STATE[row.state]"> · </template></template><template v-if="row.message !== STATE[row.state]">{{ row.message }}</template></span>
                    <span v-if="row.reason" class="text-destructive-text text-sm" data-docket-run-reason>{{ row.reason }}</span>
                    <ul v-if="row.failed_children?.length" class="text-muted-foreground mt-1 grid gap-0.5 text-sm" data-docket-run-failed-children>
                        <li v-for="child in row.failed_children" :key="child.id" data-docket-run-failed-child :data-required="child.required ? 'true' : 'false'">
                            <span class="text-foreground font-medium">{{ child.label }}</span>: {{ child.reason }}
                        </li>
                    </ul>
                    <ActionGroup v-if="row.links.output || row.links.help" as="span" class="mt-1 gap-x-4">
                        <Button v-if="row.links.output" variant="link" size="sm" :href="row.links.output.url" target="_blank" external class="h-auto px-0" data-docket-run-output>{{ row.links.output.label }}<ExternalLinkIcon /></Button>
                        <Button v-if="row.links.help" variant="link" size="sm" :href="row.links.help.url" target="_blank" external class="h-auto px-0" data-docket-run-help>{{ row.links.help.label }}<ExternalLinkIcon /></Button>
                    </ActionGroup>
                </slot>
                <template #meta><Badge :tone="row.tone" data-docket-run-state>{{ STATE[row.state] ?? row.status }}</Badge></template>
            </ListRow>
        </List>
        <EmptyState v-else :title="empty ?? 'Nothing running'" compact data-docket-runs-empty />
    </section>
</template>
