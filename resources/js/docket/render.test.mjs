import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, existsSync, writeFileSync, unlinkSync } from 'node:fs';
import { registerHooks, stripTypeScriptTypes } from 'node:module';
import { fileURLToPath } from 'node:url';
import { parse, compileScript } from 'vue/compiler-sfc';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';

// Compile the published .vue files on import, and let their extensionless imports reach the .ts sources, so the tests render
// exactly the files an application publishes.
registerHooks({
    resolve(specifier, context, next) {
        if (specifier.startsWith('.') && !/\.\w+$/.test(specifier)) {
            const candidate = new URL(specifier + '.ts', context.parentURL);
            if (existsSync(fileURLToPath(candidate))) return next(candidate.href, context);
        }
        return next(specifier, context);
    },
    load(url, context, next) {
        if (!url.endsWith('.vue')) return next(url, context);
        const filename = fileURLToPath(url);
        const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
        const script = compileScript(descriptor, { id: filename, inlineTemplate: true, fs: { fileExists: existsSync, readFile: file => readFileSync(file, 'utf8') } });
        return { format: 'module', source: stripTypeScriptTypes(script.content), shortCircuit: true };
    },
});

const { default: DocketProgress } = await import('./DocketProgress.vue');
const { default: DocketRunModal } = await import('./DocketRunModal.vue');

const run = (overrides = {}) => ({
    schema_version: 1, id: 'r1', token: 't', name: 'report.build', status: 'running', revision: 3, step: 'render', poll_after_ms: 2000,
    progress: { done: 1, total: null, percent: null }, counts: { processed: 0, succeeded: 0, failed: 0, skipped: 0 }, links: {},
    steps: [
        { key: 'prepare', label: 'Preparing data', status: 'done' },
        { key: 'render', label: 'Rendering PDF', status: 'active' },
        { key: 'save', label: 'Saving', status: 'pending' },
    ],
    ...overrides,
});

// SSR fragment and v-if markers (<!--[-->, <!--v-if-->) are not markup; drop them so assertions read the elements.
const render = async (component, props, slots = {}) => (await renderToString(createSSRApp({ render: () => h(component, props, slots) }))).replace(/<!--[\s\S]*?-->/g, '');
// What a link that opens a new tab ends with: the arrow, hidden from screen readers, then the screen-reader text.
const NEW_TAB = String.raw`<svg data-docket-new-tab viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path [^>]*><\/path><\/svg><span class="sr-only"> \(opens in new tab\)<\/span>`;
const attr = (html, step) => html.match(new RegExp(`<li[^>]*data-status="(\\w+)"[^>]*>(?:(?!</li>).)*${step}`, 's'))?.[1];

test('bar is the default and keeps the existing markup', async () => {
    const html = await render(DocketProgress, { run: run() });
    assert.match(html, /data-variant="bar"/);
    assert.match(html, /<progress data-docket-bar/);
    assert.match(html, /Rendering PDF/);
    assert.doesNotMatch(html, /data-docket-steps/);
});

test('stepper lists every step: done with a check, active with a spinner, pending muted, and a final actions step', async () => {
    const html = await render(DocketProgress, { run: run(), variant: 'stepper' }, { actions: ({ enabled }) => h('button', { disabled: !enabled }, 'View') });
    assert.equal((html.match(/<li data-docket-step/g) ?? []).length, 4);
    assert.equal(attr(html, 'Preparing data'), 'done');
    assert.equal(attr(html, 'Rendering PDF'), 'active');
    assert.equal(attr(html, 'Saving'), 'pending');
    assert.match(html, /data-docket-check[\s\S]*Preparing data/);
    assert.match(html, /data-docket-spinner[\s\S]*<animateTransform[\s\S]*Rendering PDF/);
    assert.match(html, /aria-current="step"/);
    assert.match(html, /data-docket-step-final data-status="pending"><button disabled>View<\/button>/);
    assert.doesNotMatch(html, /<progress/);
});

test('stepper shows a failed step with its error inline, and enables the actions once the run succeeds', async () => {
    const failed = await render(DocketProgress, { run: run({ status: 'failed', steps: [{ key: 'prepare', label: 'Preparing data', status: 'done' }, { key: 'render', label: 'Rendering PDF', status: 'failed', error: 'report.render_failed' }, { key: 'save', label: 'Saving', status: 'pending' }] }), variant: 'stepper' });
    assert.equal(attr(failed, 'Rendering PDF'), 'failed');
    assert.match(failed, /data-docket-cross[\s\S]*Rendering PDF[\s\S]*data-docket-step-error role="alert">Something went wrong\./);
    assert.doesNotMatch(failed, /report\.render_failed/);
    assert.doesNotMatch(failed, /data-docket-spinner/);

    const done = await render(DocketProgress, { run: run({ status: 'succeeded', steps: run().steps.map(step => ({ ...step, status: 'done' })) }), variant: 'stepper' }, { actions: ({ enabled }) => h('button', { disabled: !enabled }, 'View') });
    assert.match(done, /data-docket-step-final data-status="done"><button>View<\/button>/);
});

test('stepper uses the caller\'s labels for step keys', async () => {
    const html = await render(DocketProgress, { run: run(), variant: 'stepper', steps: { render: 'Drawing the report' } });
    assert.match(html, /Drawing the report/);
    assert.doesNotMatch(html, /Rendering PDF/);
});

test('minimal shows a spinner and the current step only, and drops the spinner once finished', async () => {
    const html = await render(DocketProgress, { run: run(), variant: 'minimal' });
    assert.match(html, /data-docket-spinner[\s\S]*Rendering PDF/);
    assert.doesNotMatch(html, /Preparing data|Saving|<progress|data-docket-steps/);

    const done = await render(DocketProgress, { run: run({ status: 'succeeded', steps: [] }), variant: 'minimal' });
    assert.doesNotMatch(done, /data-docket-spinner/);
    assert.match(done, /Done/);
});

test('the modal passes the variant through and puts Download and View in the stepper\'s last step', async () => {
    const running = await render(DocketRunModal, { run: run(), title: 'Building the report', variant: 'stepper', open: false });
    assert.match(running, /data-docket-steps/);
    assert.match(running, /data-docket-step-final[^>]*><div data-docket-output><button type="button" disabled data-docket-download>Download<\/button><button type="button" disabled data-docket-view>View<\/button>/);

    const succeeded = await render(DocketRunModal, { run: run({ status: 'succeeded', output: { name: 'r.pdf', mime: 'application/pdf', size: 3 }, links: { download: '/d', view: '/v' }, steps: run().steps.map(step => ({ ...step, status: 'done' })) }), title: 'Building the report', variant: 'stepper', open: false, autoDownload: false });
    assert.match(succeeded, new RegExp(String.raw`<button type="button" data-docket-download>Download<\/button><a href="\/v" target="_blank" rel="noopener" data-docket-view>View${NEW_TAB}<\/a>`));
    assert.equal((succeeded.match(/data-docket-output/g) ?? []).length, 1);

    const bar = await render(DocketRunModal, { run: run({ status: 'succeeded', output: { name: 'r.pdf', mime: 'application/pdf', size: 3 }, links: { download: '/d', view: '/v' } }), title: 'Building the report', open: false, autoDownload: false });
    assert.match(bar, new RegExp(String.raw`<a href="\/v" target="_blank" rel="noopener" data-docket-view>View${NEW_TAB}<\/a>`));
});

const { default: DocketRunsList } = await import('./DocketRunsList.vue');
const runsList = JSON.parse(readFileSync(new URL('../../../tests/Fixtures/runs-list.json', import.meta.url), 'utf8'));

test('the runs list renders each row\'s server copy, state and links as given', async () => {
    const html = await render(DocketRunsList, { rows: runsList.runs, title: 'Reports in progress' });
    const rows = html.match(/<li data-docket-run[\s\S]*?<\/li>/g);
    assert.equal(rows.length, 4);
    assert.match(html, /<h2 data-docket-runs-title>Reports in progress<\/h2>/);
    assert.match(rows[0], /data-state="slow" data-tone="warning"[\s\S]*data-docket-spinner[\s\S]*Monthly report[\s\S]*data-docket-run-step>Rendering PDF[\s\S]*data-docket-run-message>Taking longer than usual/);
    assert.match(rows[1], new RegExp(String.raw`data-state="timed_out" data-tone="danger"[\s\S]*Timed out[\s\S]*data-docket-run-reason>This is taking much longer than expected. It may have stopped.[\s\S]*<a href="https:\/\/example.test\/help" target="_blank" rel="noopener" data-docket-run-help>Get help${NEW_TAB}<\/a>`));
    assert.match(rows[2], /data-state="failed"[\s\S]*Something went wrong[\s\S]*It stopped responding./);
    assert.doesNotMatch(rows[2], /data-docket-spinner/);
    assert.match(rows[3], new RegExp(String.raw`data-state="succeeded"[\s\S]*Done[\s\S]*<a href="\/docket\/runs\/a4\/output\/view\?expires=1&amp;signature=s" target="_blank" rel="noopener" data-docket-run-output>Open${NEW_TAB}<\/a>`));
});

test('the runs list renders the server\'s copy even when it differs from the defaults', async () => {
    const row = { ...runsList.runs[0], message: 'Still crunching', label: 'Quarterly export' };
    const html = await render(DocketRunsList, { rows: [row] });
    assert.match(html, /Quarterly export[\s\S]*Still crunching/);
    assert.doesNotMatch(html, /Taking longer than usual/);
});

test('an empty runs list is hidden by default, or shows the server\'s empty copy', async () => {
    assert.equal(await render(DocketRunsList, { rows: [] }), '');
    assert.match(await render(DocketRunsList, { rows: [], hideWhenEmpty: false, empty: 'Nothing running.' }), /data-docket-runs-empty>Nothing running.<\/p>/);
});

test('the widget compiles, and renders nothing on the server until the browser reads the list', async () => {
    const { default: DocketRunsWidget } = await import('./DocketRunsWidget.vue');
    assert.equal(await render(DocketRunsWidget, { filter: { name: 'report.build' }, title: 'Reports' }), '');
    assert.match(await render(DocketRunsWidget, { filter: { name: 'report.build' }, hideWhenEmpty: false }), /data-docket-runs-empty/);
});

test('a succeeded run that is still settling keeps its last step active and shows no actions state yet', async () => {
    const settling = run({ status: 'succeeded', settling: true, poll_after_ms: 2000, steps: [{ key: 'prepare', label: 'Preparing data', status: 'done' }, { key: 'render', label: 'Rendering PDF', status: 'done' }, { key: 'save', label: 'Saving', status: 'active' }] });
    const html = await render(DocketProgress, { run: settling, variant: 'stepper' }, { actions: ({ enabled, finished }) => h('button', { disabled: !enabled, 'data-finished': String(finished) }, 'View') });
    assert.equal(attr(html, 'Saving'), 'active');
    assert.match(html, /data-docket-spinner[\s\S]*Saving/);
    assert.match(html, /data-docket-step-final data-status="pending"><button disabled data-finished="false">View<\/button>/);
    assert.doesNotMatch(html, /data-docket-retry/);
});

test('the stepper hands the server\'s checklist items to a steps slot, so an app can draw them with its own checklist', async () => {
    const checklist = [
        { key: 'prepare', label: 'Preparing data', state: 'done', detail: null, reason: null, required: true, action: null },
        { key: 'render', label: 'Rendering PDF', state: 'failed', detail: null, reason: 'The renderer timed out.', required: true, action: null },
    ];
    const seen = [];
    const html = await render(DocketProgress, { run: run({ status: 'failed', checklist }), variant: 'stepper' }, { steps: props => (seen.push(props), h('ol', { 'data-host-checklist': '' }, props.items.map(item => h('li', { 'data-state': item.state }, `${item.label} ${item.reason ?? ''}`)))) });
    assert.deepEqual(seen[0].items, checklist);
    assert.equal(seen[0].enabled, false);
    assert.equal(seen[0].finished, true);
    assert.match(html, /data-host-checklist[\s\S]*data-state="failed">Rendering PDF The renderer timed out./);
    assert.doesNotMatch(html, /data-docket-steps/);
});

test('a partial row lists its failed children with the server\'s reasons', async () => {
    const row = { ...runsList.runs[3], state: 'partial', status: 'partial', message: 'Finished with some problems', failed_children: [{ id: 'c1', name: 'reading', label: 'Reading the message', required: false, code: 'mail.unreadable', reason: 'The message could not be read.' }] };
    const html = await render(DocketRunsList, { rows: [row] });
    assert.match(html, /data-docket-run-failed-child data-required="false"><span data-docket-run-failed-child-label>Reading the message<\/span> <span data-docket-run-failed-child-reason>The message could not be read.<\/span>/);
    assert.doesNotMatch(html, /mail\.unreadable/);
});

// A host that publishes the list and runs Prettier (whitespace "css") gets each inline span on its own line, and Vue's condense
// mode then drops the whitespace-only text between them. The spaces are explicit text, so they survive the reformat.
test('the runs list keeps the spaces between its inline spans after a host formatter puts each on its own line', async () => {
    const source = readFileSync(new URL('./DocketRunsList.vue', import.meta.url), 'utf8')
        .replace(/(<\/span>|<\/template>|\}\}|<template[^>]*>)[ \t]*(?=<span|<template|\{\{)/g, '$1\n                    ');
    const copy = new URL(`./.reformatted-${process.pid}.vue`, import.meta.url);
    writeFileSync(copy, source);
    try {
        const { default: Reformatted } = await import(copy.href);
        const row = { ...runsList.runs[1], step: { key: 'render', label: 'Rendering PDF' }, failed_children: [{ id: 'c1', name: 'reading', label: 'Reading the message', required: false, code: 'mail.unreadable', reason: 'The message could not be read.' }] };
        const text = (await render(Reformatted, { rows: [row] })).replace(/<[^>]+>/g, '').replace(/\s+/g, ' '); // a browser collapses runs of white space
        assert.match(text, new RegExp(`${row.label} Rendering PDF ${row.message} ${row.reason.replace(/[.?]/g, '\\$&')}`));
        assert.match(text, /Reading the message The message could not be read\./);
    } finally {
        unlinkSync(copy);
    }
});

const { default: DocketRunDialog } = await import('./DocketRunDialog.vue');
const dialogItems = states => [['prepare', 'Preparing data'], ['render', 'Rendering PDF'], ['save', 'Saving']].map(([key, label], i) => ({ key, label, state: states[i], detail: null, reason: null, code: null, required: true, action: null }));

test('the run dialog paints the first snapshot\'s steps through the steps slot while running, with no actions yet', async () => {
    const seen = [];
    const html = await render(DocketRunDialog, { run: run({ checklist: dialogItems(['done', 'active', 'pending']) }) }, { steps: props => (seen.push(props), h('ol', { 'data-host': '' }, props.items.map(item => h('li', { 'data-state': item.state }, item.label)))) });
    assert.deepEqual(seen[0].items.map(item => item.state), ['done', 'active', 'pending']);
    assert.equal(seen[0].enabled, false);
    assert.equal(seen[0].finished, false);
    assert.doesNotMatch(html, /data-docket-download|data-docket-retry|role="alert"|<h\d/);
});

test('a failed run shows only the failed step, one alert with the server\'s reason and Retry, and no download', async () => {
    const failed = run({
        status: 'failed', output: { name: 'r.pdf', mime: 'application/pdf', size: 3 }, links: { retry: '/r', download: '/d' },
        checklist: [...dialogItems(['done', 'failed', 'pending']).slice(0, 1), { ...dialogItems(['', 'failed'])[1], reason: 'The renderer timed out.', code: 'report.render_failed' }, dialogItems(['', '', 'pending'])[2]],
        failure: { step: 'Rendering PDF', code: 'report.render_failed', reason: 'The renderer timed out.' },
    });
    const html = await render(DocketRunDialog, { run: failed });
    assert.equal((html.match(/<li data-docket-step/g) ?? []).length, 1);
    assert.match(html, /data-status="failed"[^>]*><span data-docket-step-label>Rendering PDF<\/span><\/li>/);
    assert.equal((html.match(/The renderer timed out\./g) ?? []).length, 1);
    assert.equal((html.match(/role="alert"/g) ?? []).length, 1);
    assert.match(html, /<button type="button" data-docket-retry>Try again<\/button>/);
    assert.doesNotMatch(html, /data-docket-download|Preparing data|Saving|report\.render_failed|<h\d/);
});

test('a done run enables the steps slot and offers Download and View through the actions', async () => {
    const done = run({ status: 'succeeded', output: { name: 'r.pdf', mime: 'application/pdf', size: 3 }, links: { download: '/d', view: '/v' }, checklist: dialogItems(['done', 'done', 'done']) });
    const seen = [];
    const html = await render(DocketRunDialog, { run: done }, { steps: props => (seen.push(props), h('ol')) });
    assert.equal(seen[0].enabled, true);
    assert.match(html, new RegExp(String.raw`<button type="button" data-docket-download>Download<\/button><a href="\/v" target="_blank" rel="noopener" data-docket-view>View${NEW_TAB}<\/a>`));
    assert.doesNotMatch(html, /role="alert"|data-docket-retry/);

    const settling = await render(DocketRunDialog, { run: { ...done, settling: true } });
    assert.doesNotMatch(settling, /data-docket-download/);
});

const failedRun = (extra = {}) => run({ status: 'failed', links: { retry: '/r' }, steps: [{ key: 'prepare', label: 'Preparing data', status: 'done' }, { key: 'render', label: 'Rendering PDF', status: 'failed', error: 'report.render_failed' }, { key: 'save', label: 'Saving', status: 'pending' }], ...extra });

test('the stepper leaves Retry to the host by default, and shows it when asked; the bar keeps it', async () => {
    assert.doesNotMatch(await render(DocketProgress, { run: failedRun(), variant: 'stepper' }), /data-docket-retry/);
    assert.match(await render(DocketProgress, { run: failedRun(), variant: 'stepper', retry: true }), /data-docket-retry/);
    assert.match(await render(DocketProgress, { run: failedRun() }), /<button type="button" data-docket-retry>Try again<\/button>/);
});

test('after a failure the stepper lists only the steps up to the failed one, without the actions step', async () => {
    const html = await render(DocketProgress, { run: failedRun(), variant: 'stepper' }, { actions: () => h('button', 'View') });
    assert.equal((html.match(/<li data-docket-step/g) ?? []).length, 2);
    assert.doesNotMatch(html, /Saving|data-docket-step-final|>View</);

    const running = await render(DocketProgress, { run: run(), variant: 'stepper' }, { actions: () => h('button', 'View') });
    assert.match(running, /Saving[\s\S]*data-docket-step-final/);
});

test('a failed step shows the failures label for its code, else the server\'s reason, never the code', async () => {
    const mapped = await render(DocketProgress, { run: failedRun(), variant: 'stepper', failures: { 'report.render_failed': 'The PDF could not be drawn.' } });
    assert.match(mapped, /data-docket-step-error role="alert">The PDF could not be drawn\.</);

    const checklist = [{ key: 'prepare', label: 'Preparing data', state: 'done', detail: null, reason: null, code: null, required: true, action: null }, { key: 'render', label: 'Rendering PDF', state: 'failed', detail: null, reason: 'The renderer timed out.', code: 'report.render_failed', required: true, action: null }];
    const server = await render(DocketProgress, { run: failedRun({ checklist }), variant: 'stepper' });
    assert.match(server, /data-docket-step-error role="alert">The renderer timed out\.</);
    assert.doesNotMatch(server, /report\.render_failed/);
});

test('every published link that opens a new tab ends with the external-link icon', () => {
    const dir = new URL('./', import.meta.url);
    const links = readdirSync(dir).filter(file => file.endsWith('.vue')).flatMap(file => [...readFileSync(new URL(file, dir), 'utf8').matchAll(/<a\b[^>]*target="_blank"[^>]*>[\s\S]*?<\/a>/g)].map(([link]) => [file, link]));
    assert.equal(links.length, 5);
    for (const [file, link] of links) {
        assert.match(link, /rel="noopener"/, file);
        assert.match(link, /<ExternalLinkIcon \/><\/a>$/, file);
    }
});

const { useDocketRun } = await import('./useDocketRun.ts');
const { useDocketRuns } = await import('./useDocketRuns.ts');

// A request that records each call and answers from a queue, as an app's own HTTP client adapter would.
const recording = answers => {
    const calls = [];
    const request = async (method, url) => {
        calls.push([method, url]);
        const body = answers.shift();
        return { ok: true, status: 200, headers: { get: () => null }, json: async () => body };
    };
    return { calls, request };
};
const settle = () => new Promise(resolve => setTimeout(resolve, 0));

test('useDocketRun polls and retries through the request option, never fetch', async () => {
    const realFetch = globalThis.fetch;
    globalThis.fetch = () => { throw new Error('fetch was called'); };
    try {
        const failed = run({ revision: 4, status: 'failed', links: { poll: '/docket/runs/t', retry: '/docket/runs/t/retry' } });
        const retried = run({ id: 'r2', revision: 1, status: 'succeeded', links: {} });
        const { calls, request } = recording([failed, retried]);
        const state = useDocketRun(run({ links: { poll: '/docket/runs/t' } }), { request });
        await settle();
        assert.equal(state.run.value.status, 'failed');
        await state.retry();
        state.stop();
        assert.deepEqual(calls, [['GET', '/docket/runs/t'], ['POST', '/docket/runs/t/retry']]);
        assert.equal(state.run.value.id, 'r2');
    } finally {
        globalThis.fetch = realFetch;
    }
});

test('a retry by default sends the kit page headers of the Inertia page shown now, and a poll sends none', async () => {
    const realFetch = globalThis.fetch;
    const sent = [];
    const failed = run({ revision: 4, status: 'failed', links: { poll: '/docket/runs/t', retry: '/docket/runs/t/retry' } });
    const answers = [failed, run({ id: 'r2', status: 'failed', links: { retry: '/docket/runs/t2/retry' } }), run({ id: 'r3', status: 'succeeded', links: {} })];
    globalThis.fetch = async (url, init) => {
        sent.push([init.method, url, init.headers]);
        return { ok: true, status: 200, headers: { get: () => null }, json: async () => answers.shift() };
    };
    try {
        // A kit 0.187 page shares both props; pageSession wins. A kit 0.186 page shares only kitSession.
        let current = { props: { pageSession: { user: 7, workspace: 3, path: '/session' }, kitSession: { user: 1, workspace: 1 } } };
        let state;
        const app = createSSRApp({ setup() { state = useDocketRun(run({ links: { poll: '/docket/runs/t' } })); return () => h('div'); } });
        // As Inertia's plugin does: `$page` is a getter for the page shown now.
        Object.defineProperty(app.config.globalProperties, '$page', { get: () => current });
        await renderToString(app);
        await settle();
        await state.retry();
        current = { props: { kitSession: { user: 8, workspace: null } } };
        await state.retry();
        state.stop();
        const kit = headers => Object.fromEntries(Object.entries(headers).filter(([name]) => /^X-(Kit-)?Page-/.test(name)));
        assert.deepEqual(sent.map(([method, url, headers]) => [method, url, kit(headers)]), [
            ['GET', '/docket/runs/t', {}],
            ['POST', '/docket/runs/t/retry', { 'X-Page-User': '7', 'X-Kit-Page-User': '7', 'X-Page-Workspace': '3', 'X-Kit-Page-Workspace': '3' }],
            ['POST', '/docket/runs/t2/retry', { 'X-Page-User': '8', 'X-Kit-Page-User': '8' }],
        ]);
    } finally {
        globalThis.fetch = realFetch;
    }
});

test('a retry refused for a stale page sets refused from its code; Docket\'s own 409 does not', async () => {
    const failed = run({ revision: 4, status: 'failed', links: { poll: '/docket/runs/t', retry: '/docket/runs/t/retry' } });
    const answers = [
        { ok: true, status: 200, body: failed },
        { ok: false, status: 409, body: { message: 'This page is out of date.', code: 'workspace_changed' } },
        { ok: false, status: 409, body: { message: 'Conflict' } },
    ];
    const request = async () => { const { ok, status, body } = answers.shift(); return { ok, status, headers: { get: () => null }, json: async () => body }; };
    const state = useDocketRun(run({ links: { poll: '/docket/runs/t' } }), { request });
    await settle();
    await state.retry();
    assert.equal(state.refused.value, 'workspace_changed');
    assert.equal(state.unavailable.value, false);
    await state.retry();
    state.stop();
    assert.equal(state.refused.value, null);
    assert.equal(state.unavailable.value, false);
    assert.equal(state.run.value.status, 'failed');
});

test('a refused retry shows why, with Reload in place of Try again', async () => {
    const failedRun = run({ status: 'failed', links: { retry: '/r' } });
    const html = await render(DocketProgress, { run: failedRun, refused: 'session_changed' });
    assert.match(html, /<p role="alert" data-docket-refused data-code="session_changed">You&#39;re signed in as someone else in another tab, so this wasn&#39;t retried\. Reload the page to continue\.<\/p>/);
    assert.match(html, /<button type="button" data-docket-reload>Reload<\/button>/);
    assert.doesNotMatch(html, /data-docket-retry/);
    assert.match(await render(DocketProgress, { run: failedRun }), /data-docket-retry/);
});

test('useDocketRuns reads the list through the request option', async () => {
    const list = { schema_version: 1, runs: [], active: false, empty: 'Nothing running', poll_after_ms: 60000, generated_at: new Date().toISOString() };
    const { calls, request } = recording([list]);
    // Outside a browser it starts nothing on its own, so read the list once by hand.
    const state = useDocketRuns({ name: 'import', limit: 5 }, { request, prefix: 'ops/docket' });
    await state.refresh();
    state.stop();
    assert.deepEqual(calls, [['GET', '/ops/docket/runs?name=import&limit=5']]);
    assert.equal(state.list.value.empty, 'Nothing running');
});

const { useDocketChildren, childState } = await import('./useDocketChildren.ts');
const { default: DocketTree } = await import('./DocketTree.vue');
const { ref, nextTick } = await import('vue');

const child = (overrides = {}) => ({
    schema_version: 1, id: 'c1', token: 'ct', name: 'shard.1', status: 'running', revision: 2, step: null, poll_after_ms: 2000,
    progress: { done: 41, total: 100, percent: 41 }, counts: { processed: 0, succeeded: 0, failed: 0, skipped: 0 },
    children: { total: 0, running: 0, succeeded: 0, partial: 0, failed: 0 }, latest_log: null, links: {}, ...overrides,
});
const page = (data, next = null) => ({ data, links: { next, prev: null } });

test('useDocketChildren reads the children page once per root revision, and again when the revision moves', async () => {
    const root = ref(run({ links: { poll: '/docket/runs/t', children: '/docket/runs/t/children' } }));
    const { calls, request } = recording([page([child()]), page([child({ status: 'succeeded', progress: { done: 100, total: 100, percent: 100 } })])]);
    const { children, more } = useDocketChildren(root, { request });
    await settle();
    assert.deepEqual(children.value.map(c => c.status), ['running']);
    root.value = { ...root.value };
    await nextTick(); await settle();
    assert.equal(calls.length, 1, 'the same revision does not read again');
    root.value = { ...root.value, revision: 4 };
    await nextTick(); await settle();
    assert.deepEqual(calls, [['GET', '/docket/runs/t/children'], ['GET', '/docket/runs/t/children']]);
    assert.deepEqual(children.value.map(c => c.status), ['succeeded']);
    assert.equal(more.value, false);
});

test('useDocketChildren keeps the newest page when an older read answers last, and says when more children exist', async () => {
    const root = ref(run({ links: { children: '/c' } }));
    let release;
    const answers = [
        new Promise(resolve => { release = resolve; }),
        Promise.resolve(page([child({ id: 'new' })], '/c?cursor=x')),
    ];
    const request = async () => { const body = await answers.shift(); return { ok: true, status: 200, headers: { get: () => null }, json: async () => body }; };
    const { children, more } = useDocketChildren(root, { request });
    root.value = { ...root.value, revision: 4 };
    await nextTick(); await settle();
    release(page([child({ id: 'old' })]));
    await settle(); await settle();
    assert.deepEqual(children.value.map(c => c.id), ['new']);
    assert.equal(more.value, true);
});

test('useDocketChildren reads nothing for a run without children, and clears the rows when the run changes to one', async () => {
    const root = ref(run({ links: { children: '/c' } }));
    const { calls, request } = recording([page([child()])]);
    const { children } = useDocketChildren(root, { request });
    await settle();
    assert.equal(children.value.length, 1);
    root.value = run({ id: 'r9', links: {} });
    await nextTick(); await settle();
    assert.equal(calls.length, 1);
    assert.deepEqual(children.value, []);
});

test('childState words a child\'s row from its status and percent', () => {
    assert.equal(childState(child()), '41%');
    assert.equal(childState(child({ progress: { done: 3, total: null, percent: null } })), 'working');
    assert.equal(childState(child({ status: 'failed' })), 'failed at 41%');
    assert.equal(childState(child({ status: 'failed', progress: { done: 0, total: null, percent: null } })), 'failed');
    assert.equal(childState(child({ status: 'succeeded' })), 'done');
    assert.equal(childState(child({ status: 'queued', progress: { done: 0, total: null, percent: null } })), 'queued');
});

test('the tree draws the root\'s bar and no children list before the children page is read', async () => {
    const html = await render(DocketTree, { run: run({ progress: { done: 57, total: 100, percent: 57 }, links: {} }) });
    assert.match(html, /^<div data-docket-tree><div data-docket-progress data-status="running" data-variant="bar">/);
    assert.match(html, /<progress data-docket-bar max="100" value="57"/);
    assert.doesNotMatch(html, /data-docket-tree-children/);
});

test('the component-free barrel loads without the components and exports the composables', async () => {
    const headless = await import('./headless.ts');
    for (const name of ['useDocketRun', 'useDocketRuns', 'useDocketChildren', 'childState', 'pageHeaders', 'pageRefusal', 'REFUSAL_TEXT', 'fetchRequest', 'runsUrl', 'finished']) {
        assert.equal(typeof headless[name] === 'undefined', false, name);
    }
    assert.equal(Object.keys(headless).some(name => /^Docket[A-Z]/.test(name)), false);
});
