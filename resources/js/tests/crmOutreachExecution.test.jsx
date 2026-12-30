import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import Execution from '@/Pages/Agents/Execution';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async original => ({
    ...await original(), Head: () => null, usePage: vi.fn(() => ({ props: {} })), usePoll: vi.fn(),
}));

const renderPage = channels => render(<Execution business={{ uuid: 'bicycle', name: 'Cycles' }} channels={channels}
    previewUrl="/preview" hubspotUrl="/deals" draftsUrl="/drafts" workspaceUrl="/workspace" history={[]} />);
const json = body => new globalThis.Response(JSON.stringify({ checked_at: '2026-12-27T01:00:00Z', ...body }));
const deals = { portal_id: '1', owner_id: '33', pipeline_id: 'default', deals: [
    { id: '99', action: 'assign' }, { id: '22', action: 'follow_up' },
] };

beforeEach(() => { vi.spyOn(router, 'post').mockImplementation(() => {}); });
afterEach(() => { cleanup(); vi.restoreAllMocks(); vi.clearAllMocks(); });

describe('CRM & Lifecycle Manager', () => {
    it('requires the owner to choose a deal and submits only its proposed change for preview', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(json(deals));
        renderPage({ hubspot: 'HubSpot deal follow-up' });
        await screen.findByText(/Deal #99 · Assign to owner #33/);
        const field = screen.getByLabelText('Open HubSpot deals');
        expect(field).toHaveValue('');
        expect(field).toBeRequired();
        fireEvent.change(field, { target: { value: '22' } });
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('button', { name: 'Preview only' }));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'hubspot', input: { deal_id: '22', action: 'follow_up' }, task: null,
        }, expect.anything());
    });

    it('forgets stale choices on refresh', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(json(deals)).mockResolvedValueOnce(json({ ...deals, deals: [] }));
        renderPage({ hubspot: 'HubSpot deal follow-up' });
        await screen.findByText(/Deal #99/);
        const field = screen.getByLabelText('Open HubSpot deals');
        fireEvent.change(field, { target: { value: '99' } });
        fireEvent.click(screen.getByRole('button', { name: 'Refresh deals' }));
        await screen.findByText(/No unassigned deals/);
        expect(field).toHaveValue('');
        expect(screen.queryByText(/Deal #99/)).not.toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('shows the sequence waiting state instead of telling the owner to create an unrelated draft', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(json({ drafts: [], series: 'Wait until tomorrow before step two.' }));
        renderPage({ mailchimp: 'Mailchimp email' });
        await screen.findByText(/Wait until tomorrow/);
        expect(screen.queryByText(/No matching drafts/)).not.toBeInTheDocument();
        expect(screen.queryByLabelText(/Mailchimp draft/)).not.toBeInTheDocument();
        expect(router.post).not.toHaveBeenCalled();
    });
});
