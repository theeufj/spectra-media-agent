import { afterEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen } from '@testing-library/react';
import { mountCreativeStudio } from '@/mcp/creative-studio';
import view from '../../views/mcp/creative-studio.blade.php?raw';

const base = 'https://example.test';
const path = base + '/businesses/76c7410f-b0f3-48eb-8cbf-e949ee838117/agents';
const one = 'd5f4319b-028c-4530-95cc-4ca69296f3cf';
const two = 'd8661bf5-bbe4-4f99-93ae-091ea5a17be8';
const picture = 'data:image/jpeg;base64,/9j/4AAQSkZJRg==';
const item = (uuid, extra = {}) => ({
    uuid, format: 'square', status: 'ready', title: 'Spring campaign', caption: 'Try our new range',
    review_url: path + '/creative-reviews?asset=' + uuid, feedback: [], ...extra,
});
const result = (assets = [item(one)], extra = {}) => ({
    structuredContent: {
        business: 'Harbour Cycles', studio_url: path + '/studio', reviews_url: path + '/creative-reviews',
        formats: { square: { label: 'Square', width: 1080, height: 1080 } }, quota: { remaining: 6, limit: 100 },
        available_slots: 3, has_logo: true, assets, ...extra,
    },
    _meta: { previews: { [one]: picture, [two]: picture } },
});

const get = id => document.getElementById(id);
const click = id => fireEvent.click(get(id));
const field = name => get('composer').elements[name];
const tick = () => vi.advanceTimersByTimeAsync(0);

function start(initial, capabilities = { serverTools: {}, openLinks: {} }) {
    vi.useFakeTimers();
    const root = document.createElement('div');
    root.innerHTML = view.slice(view.indexOf('<main'), view.indexOf('</main>') + 7);
    document.body.append(root);
    const app = {
        onToolResult: fn => { app.receive = fn; },
        onToolCancelled: fn => { app.cancel = fn; },
        onTeardown: fn => { app.stop = fn; },
        getHostCapabilities: () => capabilities, callServerTool: vi.fn(), openLink: vi.fn().mockResolvedValue({}), autoResize: vi.fn(),
    };
    const studio = get('creative-studio');
    studio.dataset.portal = base;
    mountCreativeStudio(app, studio);
    app.receive(initial);
    return app;
}

afterEach(() => {
    vi.useRealTimers();
    document.body.replaceChildren();
});

describe('MCP Apps Creative Studio', () => {
    it('shows only the selected feedback and opens the exact review composer through the host', async () => {
        const app = start(result([item(one), item(two, {
            title: 'Alternative', feedback: [{ status: 'changes_requested', caption: 'Edited copy', comment: '<b>Green please</b>' }],
        })]));
        expect(document.querySelectorAll('img')).toHaveLength(2);
        expect(get('feedback')).not.toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: /Alternative/ }));
        expect(get('feedback')).toHaveTextContent('<b>Green please</b>');
        expect(get('feedback')).toHaveTextContent('Edited copy');
        expect(get('feedback').querySelector('b')).toBeNull();
        click('zoom');
        expect(get('zoom')).toHaveAttribute('aria-expanded', 'true');
        click('edit');
        expect(get('revision-feedback')).toHaveTextContent('<b>Green please</b>');
        expect(field('prompt')).toHaveValue('');
        click('cancel');
        click('new');
        expect(get('revision-feedback')).toBeEmptyDOMElement();
        click('cancel');
        click('review');
        expect(app.openLink).toHaveBeenCalledWith(item(two).review_url);
        expect(app.callServerTool).not.toHaveBeenCalled();
        app.openLink.mockResolvedValueOnce({ isError: true });
        click('inbox');
        await tick();
        expect(get('address')).toHaveValue(path + '/creative-reviews');
    });

    it('sends an explicit private revision once, polls only the resulting IDs and replaces previews', async () => {
        const app = start(result());
        app.callServerTool.mockResolvedValueOnce(result([item(two, { status: 'queued', review_url: null })], {
            next_call: { name: 'create_creative_drafts', arguments: { untrusted: true }, after_seconds: 5 },
        })).mockResolvedValueOnce(result([item(two, { title: 'Revision' })]));
        click('edit');
        expect(field('caption')).toHaveValue('Try our new range');
        field('prompt').value = '  Use a green backdrop.  ';
        field('caption').value = 'New season';
        field('logo').checked = true;
        click('generate');
        click('generate');
        expect(app.callServerTool).toHaveBeenCalledTimes(1);
        expect(app.callServerTool).toHaveBeenCalledWith('create_creative_drafts', {
            request_id: expect.stringMatching(/^[a-f0-9-]{36}$/), prompt: 'Use a green backdrop.',
            caption: 'New season', format: 'square', parent_uuid: one, count: 1, use_logo: true,
        });
        await tick();
        expect(get('review')).not.toBeVisible();
        expect(document.querySelector('img')).toBeNull();
        await vi.advanceTimersByTimeAsync(5000);
        expect(app.callServerTool).toHaveBeenLastCalledWith('open_creative_studio', { asset_uuids: [two] });
        expect(get('selected-title')).toHaveTextContent('Revision');
        expect(document.querySelector('img')).toHaveAttribute('src', picture);
        await vi.advanceTimersByTimeAsync(10000);
        expect(app.callServerTool).toHaveBeenCalledTimes(2);
    });

    it('reuses a request ID on an uncertain retry and enforces slots and monthly limits before submitting', async () => {
        const app = start(result([], { available_slots: 2, quota: { remaining: 1, limit: 100 }, has_logo: false }));
        app.callServerTool.mockRejectedValue(new Error('Timeout'));
        click('new');
        expect(get('logo')).not.toBeVisible();
        expect(get('cost')).toHaveTextContent('1 of 1');
        field('prompt').value = 'A pair of mountain bikes';
        fireEvent.change(field('count'), { target: { value: '2' } });
        expect(get('generate')).toBeDisabled();
        expect(get('cost')).toHaveTextContent('Select fewer versions');
        click('generate');
        expect(app.callServerTool).not.toHaveBeenCalled();
        fireEvent.change(field('count'), { target: { value: '1' } });
        click('generate');
        await tick();
        expect(get('notice')).toHaveTextContent('Retry unchanged');
        click('generate');
        await tick();
        expect(app.callServerTool.mock.calls[1]).toEqual(app.callServerTool.mock.calls[0]);
        expect(app.callServerTool.mock.calls[0][1]).not.toHaveProperty('parent_uuid');
        field('prompt').value = 'A different bicycle';
        click('generate');
        expect(app.callServerTool.mock.calls[2][1].request_id).not.toBe(app.callServerTool.mock.calls[0][1].request_id);
        app.receive(result([], { available_slots: 0 }));
        click('new');
        expect(get('generate')).toBeDisabled();
    });

    it('rejects foreign locations, mismatched draft IDs and remote previews', () => {
        const modified = result([item(one, { review_url: item(two).review_url })]);
        modified._meta.previews[one] = 'https://example.invalid/pixel.jpg';
        const app = start(modified);
        expect(get('review')).not.toBeVisible();
        expect(document.querySelector('img')).toBeNull();
        app.receive(result([item(one, { review_url: 'javascript:alert(1)' })]));
        click('review');
        expect(app.openLink).not.toHaveBeenCalled();
        app.receive(result([], { studio_url: 'https://another.test/businesses/' + one + '/agents/studio' }));
        expect(get('workspace')).not.toBeVisible();
        expect(get('assets')).toBeEmptyDOMElement();
    });

    it('preserves pagination on targeted refresh and removes previews after access loss', async () => {
        const app = start(result([item(one)], { next_before_uuid: one }));
        app.callServerTool.mockResolvedValueOnce(result([item(one)], { next_before_uuid: null }))
            .mockResolvedValueOnce(result([item(two, { title: 'Older version' })]))
            .mockResolvedValueOnce({ isError: true });
        click('refresh');
        await tick();
        expect(app.callServerTool).toHaveBeenLastCalledWith('open_creative_studio', { asset_uuids: [one] });
        expect(get('older')).toBeVisible();
        click('older');
        await tick();
        expect(app.callServerTool).toHaveBeenLastCalledWith('open_creative_studio', { before_uuid: one });
        expect(get('selected-title')).toHaveTextContent('Older version');
        expect(get('older')).not.toBeVisible();
        click('latest');
        await tick();
        expect(app.callServerTool).toHaveBeenLastCalledWith('open_creative_studio', {});
        expect(get('workspace')).not.toBeVisible();
        expect(get('assets')).toBeEmptyDOMElement();
    });

    it('stops polling and ignores late results after teardown', async () => {
        const app = start(result([item(one, { status: 'running' })]));
        app.stop();
        await vi.advanceTimersByTimeAsync(5000);
        expect(app.callServerTool).not.toHaveBeenCalled();
        app.receive(result());
        expect(get('workspace')).not.toBeVisible();
        expect(get('business')).toBeEmptyDOMElement();
    });

    it('supports hosts with neither server tools nor automatic navigation', async () => {
        const app = start(result(), {});
        expect(get('new')).not.toBeVisible();
        expect(get('edit')).not.toBeVisible();
        click('review');
        expect(get('address')).toHaveValue(item(one).review_url);
        expect(app.openLink).not.toHaveBeenCalled();
        app.cancel();
        expect(get('workspace')).not.toBeVisible();
        expect(get('address')).toHaveValue('');
    });
});
