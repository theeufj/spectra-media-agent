import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import Workspace from '@/Pages/Agents/Workspace';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(), Head: () => null, usePage: () => ({ props: {} }), usePoll: vi.fn(),
}));

const empty = { live: 0, posts: {}, drafts: {} };
const hire = { uuid: 'one', role: 'seo_auditor', status: 'active', name: 'SEO Auditor', items: [] };
const second = { uuid: 'two', role: 'reporting_analyst', status: 'active', name: 'Reporting Analyst', items: [
    { uuid: 'pending', action: 'report', status: 'awaiting_approval', deadline: '2099-01-06T01:00:00Z' },
] };
const view = (props = {}) => <Workspace business={{ uuid: 'cycles', name: 'City Cycles', website: 'https://example.org' }}
    operator={false} enabled canApprove hires={[hire]} ownerReviews={empty} contentUrl="/content" executionUrl="/live" {...props} />;
const review = () => screen.queryByRole('region', { name: 'For your review' });
beforeEach(() => {
    vi.stubGlobal('route', (route) => '/' + route);
    vi.spyOn(router, 'post').mockImplementation(() => {});
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('owner review shortcuts', () => {
    it('shows nothing without a current decision, or outside an owner workspace', () => {
        const { rerender } = render(view({ hires: [{ ...second, items: [{ ...second.items[0], deadline: '2001-01-01T00:00:00Z' }] }] }));
        expect(review()).toBeNull();
        for (const state of [{ operator: true }, { enabled: false }, { canApprove: false }, { ownerReviews: null }]) {
            rerender(view({ hires: [second], ownerReviews: { ...empty, live: 1 }, ...state }));
            expect(review()).toBeNull();
        }
    });

    it('opens and focuses the existing agent request without authorising work', () => {
        render(view({ hires: [hire, second] }));
        fireEvent.click(within(review()).getByRole('button', { name: /Reporting Analyst/ }));
        expect(screen.getByText(/needs business approval/).closest('section')).toHaveFocus();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('prioritises live decisions, links to the correct calendar month and keeps drafts separate', () => {
        const task = { follow_up: { status: 'awaiting_approval' } };
        const brief = { tasks: [], owner_review_url: '/review', label: 'Search', priorities: [task] };
        render(view({ ownerReviews: { live: 2, posts: { '2027-01': 1 }, drafts: { '2027-02': 3 } },
            manager: { investigations: [brief, { ...brief, owner_review_url: null }, { ...brief, owner_review_url: '/done', priorities: [] }] } }));
        const panel = within(review());
        const links = panel.getAllByRole('link', { hidden: true });
        expect(links.map(a => a.getAttribute('href'))).toEqual(['/live', '/content?month=2027-01', '/review', '/content?month=2027-02']);
        expect(links[0]).toHaveTextContent('2 Live actions');
        expect(links[1]).toHaveTextContent('Post approvals');
        expect(links[3]).toHaveTextContent('Private drafts');
        expect(router.post).not.toHaveBeenCalled();
    });
});
