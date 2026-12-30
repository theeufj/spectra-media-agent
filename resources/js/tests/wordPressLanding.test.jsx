import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import Execution from '@/Pages/Agents/Execution';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(), Head: () => null, usePoll: vi.fn(),
}));

const business = { uuid: 'cycles', name: 'City Cycles' };
const page = (props = {}) => <Execution business={business} channels={{ wordpress: 'WordPress page' }} previewUrl="/preview"
    workspaceUrl="/workspace" history={[]} {...props} />;
const change = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const click = name => fireEvent.click(screen.getByRole('button', { name }));

beforeEach(() => { vi.spyOn(router, 'post').mockImplementation(() => {}); });
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

it('keeps existing destinations limited to the title and excerpt', () => {
    render(page({ pageDraft: { landing_copy: 'New paragraph draft' } }));
    expect(screen.getByLabelText('New page title')).toBeVisible();
    expect(screen.queryByText('New paragraph draft')).toBeNull();
    expect(screen.queryByLabelText(/^Page change/)).toBeNull();
});

it('keeps landing drafts separate from metadata and submits a preview without approving it', () => {
    const landing_copy = 'Ask a mechanic about your bicycle.';
    render(page({ landingEnabled: true, pageDraft: { title: 'Services', landing_copy } }));
    click('Use as page title');
    change(/^Page change/, 'landing');
    expect(screen.queryByLabelText('New page title')).toBeNull();
    expect(screen.getByLabelText('New paragraph')).toHaveValue('');
    click('Use Content Marketing Manager’s paragraph');
    change('Link text', 'Book a tune-up');
    change('Link path on this website', '/book');
    change('Experiment goal (private)', 'More bookings');
    expect(router.post).not.toHaveBeenCalled();
    click('Preview only');
    expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
        channel: 'wordpress', input: { landing_copy, cta_label: 'Book a tune-up', cta_path: '/book', experiment_goal: 'More bookings' }, task: null,
    }, expect.anything());
});

it('reads aggregate results only on request and previews a separate removal', async () => {
    const get = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(new globalThis.Response(JSON.stringify({
        status: 'measured', before: { start: '2026-12-01', end: '2026-12-07', entrants: 70, completed: 7, rate: 10 },
        after: { start: '2026-12-09', end: '2026-12-15', entrants: 100, completed: 15, rate: 15 }, message: 'Up five percentage points.',
    })));
    render(page({ landingEnabled: true, history: [{
        uuid: 'published', channel: 'wordpress', status: 'succeeded', label: 'WordPress page',
        created_at: '2026-12-08T03:14:00Z', experimentUrl: '/results', preview: { 'Experiment goal': 'More bookings' },
    }] }));
    expect(get).not.toHaveBeenCalled();
    click('Check conversion results');
    expect(await screen.findByText('Up five percentage points.')).toBeVisible();
    expect(screen.getByText(/7 of 70 completed/)).toBeVisible();
    expect(screen.getByText(/15 of 100 completed/)).toBeVisible();
    expect(router.post).not.toHaveBeenCalled();
    click('Preview removal of this section');
    expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
        channel: 'wordpress', input: { restore_uuid: 'published' },
    }, expect.anything());
});
