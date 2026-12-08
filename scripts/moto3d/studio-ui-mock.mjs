/** In-memory transport for the offline browser proof. No application URL ever reaches the network. */
export function installStudioMock(fixture) {
    const clone = (value) => JSON.parse(JSON.stringify(value));
    const studioId = '51000000-0000-4000-8000-000000000010';
    const oldDraft = clone(fixture.draft);
    oldDraft.title = 'Frozen older revision';
    oldDraft.scenes[0].id = 'S09';
    oldDraft.scenes[0].label = 'Scene belonging to older revision';
    const revisions = [
        { id: '51000000-0000-4000-8000-000000000022', revision: 2, draft_version: 3, draft: clone(fixture.draft), created_at: '2026-12-03 12:02:00' },
        { id: '51000000-0000-4000-8000-000000000021', revision: 1, draft_version: 2, draft: oldDraft, created_at: '2026-12-03 12:01:00' },
    ];
    const state = window.__studioFixture = { studioId, draft: clone(fixture.draft), version: 3, revisions, renders: [], calls: [], presets: [], conflictNextSave: false };
    const meta = () => ({ id: studioId, title: state.draft.title, draft_version: state.version, updated_at: '2026-12-03 12:03:00' });
    const viewRevisions = () => state.revisions.map(({ draft, ...rest }) => rest);
    const nativeFetch = window.fetch.bind(window);
    window.fetch = async (resource, init = {}) => {
        const url = new URL(typeof resource === 'string' ? resource : resource.url, location.href);
        if (url.origin !== location.origin) throw new Error('Offline proof blocks external fetch: ' + url.origin);
        if (!url.pathname.startsWith(fixture.base)) {
            if (!url.pathname.startsWith('/assets/')) throw new Error('Unexpected offline resource: ' + url.pathname);
            return nativeFetch(resource, init);
        }
        const method = init.method || 'GET';
        const path = url.pathname.slice(fixture.base.length);
        const body = init.body ? JSON.parse(init.body) : {};
        const call = { method, path, body: clone(body) };
        state.calls.push(call);
        const reply = (data, status = 200) => { call.status = status; return new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } }); };
        if (method === 'GET' && path === '') return reply({ catalogs: fixture.catalogs, model_points: fixture.model_points, studios: [meta()], presets: state.presets });
        if (method === 'GET' && path === `/${studioId}`) return reply({ studio: { ...meta(), draft: clone(state.draft) }, revisions: viewRevisions(), renders: clone(state.renders) });
        if (method === 'PUT' && path === `/${studioId}/draft`) {
            if (state.conflictNextSave || body.draft_version !== state.version) {
                state.conflictNextSave = false;
                return reply({ message: 'Bản nháp đã đổi ở cửa sổ khác — tải lại.' }, 409);
            }
            state.draft = JSON.parse(body.draft); state.version++;
            return reply({ studio: meta() });
        }
        if (method === 'GET' && path.startsWith(`/${studioId}/revisions/`)) {
            if (state.failNextRevision) {
                state.failNextRevision = false;
                return reply({ message: 'Offline fixture: revision read interrupted' }, 503);
            }
            const revision = state.revisions.find((r) => path.endsWith('/' + r.id));
            return revision ? reply({ revision: clone(revision) }) : reply({ message: 'Missing fixture revision' }, 404);
        }
        if (method === 'POST' && path === `/${studioId}/revisions`) {
            const number = state.revisions[0].revision + 1;
            const revision = { id: `51000000-0000-4000-8000-${String(number).padStart(12, '0')}`, revision: number, draft_version: state.version, draft: clone(state.draft), created_at: '2026-12-03 12:04:00' };
            state.revisions.unshift(revision);
            return reply({ revision: { id: revision.id, revision: number }, notes: [] });
        }
        if (method === 'POST' && path === '/preview') {
            // Preview engine/assets are real; compilation is covered separately by PHP/runtime fixture tests.
            state.previewDraft = JSON.parse(body.draft);
            return reply(fixture.preview);
        }
        if (method === 'POST' && path === '/compile') return reply({ result: fixture.preview.result });
        if (method === 'POST' && path === '/presets') {
            const preset = { id: 'offline-preset', label: body.label, base: body.settings.base, settings_json: body.settings };
            state.presets = [{ ...preset, settings: body.settings }];
            return reply({ preset });
        }
        if (method === 'POST' && path === `/${studioId}/renders`) {
            const matching = state.renders.filter((r) => r.revision_id === body.revision_id && r.output === body.output && r.scope === body.scope);
            const live = matching.find((r) => ['queued', 'running', 'succeeded'].includes(r.status));
            if (live) return reply({ render: clone(live) });
            const render = { id: 'offline-render-' + (state.renders.length + 1), revision_id: body.revision_id, output: body.output, scope: body.scope,
                attempt: matching.length + 1, status: 'queued', progress: { stage: 'launch', frame: 0, frames: 432 }, file_url: null };
            state.renders.unshift(render);
            return reply({ render });
        }
        if (method === 'POST' && path.endsWith('/cancel')) {
            const render = state.renders.find((r) => path === `/${studioId}/renders/${r.id}/cancel`);
            if (!render) return reply({ message: 'Missing mock render' }, 404);
            render.status = 'cancelled';
            return reply({ render: clone(render) });
        }
        return reply({ message: `Unexpected offline request ${method} ${path}` }, 501);
    };
}
