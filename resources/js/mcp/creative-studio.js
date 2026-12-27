// Inlined in the MCP App. Laravel's bundled SDK owns the handshake and parent-frame transport.
const OPEN = 'open_creative_studio';
const CREATE = 'create_creative_drafts';
const UUID = /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i;
const PREVIEW = /^data:image\/jpeg;base64,[a-zA-Z0-9+/]+={0,2}$/;
const statuses = { ready: 'Ready', queued: 'Queued', running: 'Creating…', failed: 'Failed' };

// Only open signed-in pages on the configured deployment for this exact workspace and draft.
function portalLinks(base, studioUrl) {
    const studio = new URL(studioUrl);
    const parts = studio.pathname.split('/');
    if (studio.protocol !== 'https:' || studio.origin !== new URL(base).origin || studio.username || studio.password
        || !UUID.test(parts[2]) || studio.pathname !== '/businesses/' + parts[2] + '/agents/studio') {
        throw new Error('Invalid studio location');
    }
    return { studio: studio.origin + studio.pathname, reviews: new URL('creative-reviews', studio).href };
}

export function mountCreativeStudio(app, root) {
    const el = name => root.querySelector('#' + name);
    const form = el('composer');
    const fields = form.elements;
    const capabilities = app.getHostCapabilities();
    const canCall = Boolean(capabilities?.serverTools);
    let data, links, selected, reference, retry, timer;
    let polls = 0;
    let epoch = 0;
    let stopped = false;
    let busy = false;

    function notice(text, error = false) {
        el('notice').textContent = text;
        el('notice').classList.toggle('error', error);
        el('address').hidden = true;
        el('address').value = '';
    }

    async function openLink(url) {
        notice('');
        try {
            if (capabilities?.openLinks && !(await app.openLink(url))?.isError) return;
        } catch {
            // Hosts may decline navigation. Display the validated, non-secret URL for manual opening.
        }
        if (stopped || !data) return;
        notice('Open this link in your browser and sign in to SiteToSpend.');
        el('address').value = url;
        el('address').hidden = false;
        el('address').select();
    }

    // A sandboxed MCP App can allow scripts but block all form submissions.
    function clearComposer() {
        el('revision-feedback').replaceChildren();
        el('revision-feedback').hidden = true;
        fields.prompt.value = fields.caption.value = fields.title.value = '';
        fields.count.value = '1';
        fields.logo.checked = false;
    }

    function available() {
        return Math.min(3, data.available_slots, data.quota.remaining);
    }

    function controls() {
        const count = Number(fields.count.value);
        for (const id of ['new', 'edit', 'older', 'refresh', 'latest', 'cancel']) {
            el(id).disabled = busy || !canCall;
        }
        el('generate').disabled = busy || !canCall || available() < count;
        el('new').hidden = !canCall || !form.hidden;
        el('older').hidden = !canCall || !data.next_before_uuid;
        el('latest').hidden = el('refresh').hidden = !canCall;
        if (!data.quota.remaining) {
            el('cost').textContent = 'This workspace has used all its attempts this month.';
        } else if (!data.available_slots) {
            el('cost').textContent = 'Other images are being created. Cancel and refresh the studio to check again.';
        } else if (count > available()) {
            el('cost').textContent = 'Select fewer versions. You can create up to ' + available() + ' right now.';
        } else {
            el('cost').textContent = 'Uses ' + count + ' of ' + data.quota.remaining + ' remaining monthly attempts. Failed attempts count. Prompts and references go to the image provider. Drafts stay private.';
        }
    }

    function enlarge(enabled) {
        el('assets').classList.toggle('enlarged', enabled);
        el('zoom').setAttribute('aria-expanded', String(enabled));
        el('zoom').textContent = enabled ? 'Back to drafts' : 'Enlarge preview';
    }

    function select(asset) {
        selected = asset;
        for (const [index, button] of [...el('assets').children].entries()) {
            button.setAttribute('aria-pressed', String(asset === data.assets[index]));
        }
        el('selection').hidden = !asset;
        el('zoom').hidden = !el('assets').querySelector('[aria-pressed="true"] img');
        if (el('zoom').hidden) enlarge(false);
        if (!asset) return;
        el('selected-title').textContent = asset.title || 'Untitled draft';
        el('caption').textContent = asset.caption || '';
        el('caption').hidden = !asset.caption;
        const feedback = el('feedback');
        feedback.replaceChildren();
        for (const item of asset.feedback ?? []) {
            const entry = document.createElement('p');
            const verdict = document.createElement('strong');
            verdict.textContent = item.status.at(0).toUpperCase() + item.status.slice(1).replaceAll('_', ' ');
            entry.append(verdict);
            if ((item.caption ?? '') !== (asset.caption ?? '')) {
                entry.append('\n' + (item.caption ? 'Reviewed copy — ' + item.caption : 'Shared without a caption'));
            }
            if (item.comment) entry.append('\n' + item.comment);
            feedback.append(entry);
        }
        feedback.hidden = !feedback.childElementCount;
        const ready = asset.status === 'ready';
        const shareable = ready && asset.review_url === links.reviews + '?asset=' + asset.uuid;
        el('edit').hidden = !ready || !canCall;
        el('review').hidden = el('review-help').hidden = !shareable;
        el('review').onclick = shareable ? () => openLink(asset.review_url) : null;
    }

    function card(asset, previews) {
        const button = el('card').content.firstElementChild.cloneNode(true);
        button.querySelector('.title').textContent = asset.title || 'Untitled draft';
        button.querySelector('small').textContent = [data.formats[asset.format]?.label, statuses[asset.status]].filter(Boolean).join(' · ');
        const image = button.querySelector('.image');
        const src = previews?.[asset.uuid];
        if (asset.status === 'ready' && typeof src === 'string' && PREVIEW.test(src)) {
            const img = document.createElement('img');
            img.alt = '';
            img.onerror = () => { image.textContent = 'No preview'; };
            img.src = src;
            image.append(img);
        } else {
            image.textContent = asset.status === 'ready' ? 'No preview' : statuses[asset.status];
        }
        button.onclick = () => select(asset);
        return button;
    }

    function schedule() {
        clearTimeout(timer);
        const pending = data.assets.some(a => ['queued', 'running'].includes(a.status));
        if (!pending || !canCall || !form.hidden || stopped) return;
        if (polls >= 36) {
            notice('Still waiting for your images. Refresh to check progress.');
            return;
        }
        const seconds = Math.min(15, Math.max(4, Number(data.next_call?.after_seconds) || 4));
        timer = setTimeout(() => {
            polls++;
            refresh();
        }, seconds * 1000);
    }

    function reset(message) {
        epoch++;
        clearTimeout(timer);
        busy = false;
        data = links = selected = reference = retry = null;
        clearComposer();
        form.hidden = el('workspace').hidden = el('new').hidden = true;
        for (const id of ['assets', 'feedback', 'business', 'caption', 'selected-title']) el(id).replaceChildren();
        el('review').onclick = null;
        notice(message, true);
    }

    function receive(result, keepSelection = false) {
        if (stopped) return;
        try {
            const studio = result?.structuredContent;
            if (result?.isError || !Array.isArray(studio?.assets) || studio.assets.length > 3
                || studio.assets.some(a => !UUID.test(a.uuid) || !Object.hasOwn(statuses, a.status))) {
                reset('Studio unavailable. Check access in SiteToSpend and reopen Creative Studio.');
                return;
            }
            const location = portalLinks(root.dataset.portal, studio.studio_url);
            if (links && links.studio !== location.studio) throw new Error('Workspace changed');
            links = location;
            // A targeted status refresh omits the cursor of the current library page.
            data = keepSelection && data.next_before_uuid
                ? { ...studio, next_before_uuid: data.next_before_uuid } : studio;
            if (!keepSelection) enlarge(false);
            clearComposer();
            form.hidden = true;
            reference = retry = null;
            busy = false;
            el('business').textContent = studio.business;
            el('workspace').hidden = el('gallery').hidden = false;
            el('quota').textContent = studio.quota.remaining + ' of ' + studio.quota.limit + ' monthly attempts left';
            el('assets').replaceChildren(...data.assets.map(a => card(a, result._meta?.previews)));
            el('empty').hidden = data.assets.length > 0;
            controls();
            select(data.assets.find(a => keepSelection && a.uuid === selected?.uuid) ?? data.assets[0]);
            notice(canCall ? '' : 'Ask your AI assistant to create or refresh drafts, or open the full studio.');
            schedule();
        } catch {
            reset('Could not display this result. Reopen Creative Studio in your AI assistant.');
        }
    }

    async function call(name, args, keepSelection = false) {
        if (busy || stopped || !canCall || !data) return;
        clearTimeout(timer);
        const current = ++epoch;
        busy = true;
        controls();
        notice(name === CREATE ? 'Submitting your draft request…' : '');
        let deadline;
        try {
            const result = await Promise.race([
                app.callServerTool(name, args),
                new Promise((_, reject) => { deadline = setTimeout(reject, 60000); }),
            ]);
            if (current !== epoch) return;
            if (name === CREATE && result?.isError) {
                notice(result.content?.find(c => c.type === 'text')?.text || 'Could not queue drafts. Review your inputs and access.', true);
            } else {
                receive(result, keepSelection);
            }
        } catch {
            if (current === epoch) notice(name === CREATE
                ? 'Could not confirm the request. Retry unchanged to check the same request.'
                : 'Could not refresh. Check your connection and try again.', true);
        } finally {
            clearTimeout(deadline);
            if (current === epoch && data) {
                busy = false;
                controls();
                select(selected);
            }
        }
    }

    function refresh() {
        const uuids = data.assets.map(a => a.uuid);
        return call(OPEN, uuids.length ? { asset_uuids: uuids } : {}, true);
    }

    function compose(parent = null) {
        clearTimeout(timer);
        reference = parent;
        notice('');
        clearComposer();
        form.hidden = false;
        el('gallery').hidden = true;
        el('mode').textContent = parent ? 'Revise “' + (parent.title || 'Untitled draft') + '”' : 'Create private drafts';
        if (parent && !el('feedback').hidden) {
            el('revision-feedback').replaceChildren(...[...el('feedback').children].map(item => item.cloneNode(true)));
            el('revision-feedback').hidden = false;
        }
        el('prompt-label').textContent = parent ? 'What should change? Your original stays in the library.' : 'Image prompt';
        fields.format.replaceChildren(...Object.entries(data.formats).map(([value, format]) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = format.label + ' (' + format.width + ' × ' + format.height + ')';
            return option;
        }));
        if (parent && Object.hasOwn(data.formats, parent.format)) fields.format.value = parent.format;
        fields.caption.value = parent?.caption || '';
        el('logo').hidden = !data.has_logo;
        controls();
        fields.prompt.focus();
    }

    fields.count.onchange = controls;
    el('generate').onclick = () => {
        if (![...fields].every(field => field.reportValidity())) return;
        const prompt = fields.prompt.value.trim();
        if (busy || !data || !canCall || form.hidden || Number(fields.count.value) > available()) return;
        if (prompt.length < 5) {
            notice('Enter at least five characters for the image prompt.', true);
            fields.prompt.focus();
            return;
        }
        const args = {
            prompt, count: Number(fields.count.value), format: fields.format.value,
            use_logo: data.has_logo && fields.logo.checked,
            ...(reference && { parent_uuid: reference.uuid }),
            ...(fields.title.value.trim() && { title: fields.title.value.trim() }),
            ...(fields.caption.value.trim() && { caption: fields.caption.value.trim() }),
        };
        const signature = JSON.stringify(args);
        if (retry?.signature !== signature) retry = { signature, id: crypto.randomUUID() };
        polls = 0;
        call(CREATE, { ...args, request_id: retry.id });
    };

    el('new').onclick = () => compose();
    el('edit').onclick = () => compose(selected);
    el('zoom').onclick = () => enlarge(!el('assets').classList.contains('enlarged'));
    el('cancel').onclick = () => {
        clearComposer();
        form.hidden = true;
        el('gallery').hidden = false;
        notice('');
        controls();
        select(selected);
        schedule();
    };
    el('refresh').onclick = () => { polls = 0; refresh(); };
    el('older').onclick = () => { polls = 0; call(OPEN, { before_uuid: data.next_before_uuid }); };
    el('latest').onclick = () => { polls = 0; call(OPEN, {}); };
    el('portal').onclick = () => openLink(links.studio);
    el('inbox').onclick = () => openLink(links.reviews);
    app.onToolResult(result => {
        epoch++;
        polls = 0;
        receive(result);
    });
    app.onToolCancelled(() => reset('Creative Studio was cancelled. Ask your AI assistant to reopen it.'));
    app.onTeardown(() => { stopped = true; reset(''); });
    app.autoResize();
}
