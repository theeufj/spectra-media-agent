import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import Workspace from '@/Pages/Agents/Workspace';

const post = vi.hoisted(() => vi.fn());
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null, Link: ({ href, children }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: {} }), router: { post }, useForm: () => ({ errors: {} }),
}));

const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org' };
const step = {
    key: 'missing_events', title: 'Check booking events', status: 'proposed', priority: 1, confidence: 'high', effort: 'medium',
    action: 'Send a test booking.', impact: 'Detect missed bookings.', evidence: 'Three events were missing.',
    observations: 2, last_seen: '2026-12-27T02:10:00Z', due_at: '2026-12-28T02:10:00Z', decisions: ['approve', 'dismiss', 'focus'],
};
const plan = { work_uuid: 'current', revision: 8, checked_at: step.last_seen, stale: false, actions: [step] };
const hire = {
    uuid: 'manager', role: 'conversion_manager', name: 'Conversion Manager', timezone: 'Australia/Sydney',
    status: 'active', items: ['current', 'old'].map((uuid) => ({
        uuid, action: 'reconcile', status: 'completed', report: { title: uuid + ' report', summary: 'Three missing events' },
    })), plan,
};
const show = (changes = {}, props = {}) => render(<Workspace business={business} hires={[{ ...hire, ...changes }]}
    enabled canApprove operator={false} {...props} />);
const panel = () => within(screen.getByRole('region', { name: 'Next steps' }));

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-29T02:10:00Z'));
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

describe('agent next steps', () => {
    it('keeps the latest plan separate from report history and records only the current revision', () => {
        show();
        expect(screen.getByRole('navigation')).toHaveTextContent('1 overdue');
        expect(panel().getByText(/Overdue/)).toHaveTextContent(/28 Dec 2026, 1:10 pm/i);
        expect(panel().getByText(step.action)).toBeVisible();
        expect(panel().getByText(/Three events/)).toHaveTextContent(step.impact);
        expect(panel().getByText(/Seen in 2 checks/)).toHaveTextContent('high confidence');
        expect(panel().getByText(/Seen in 2 checks/)).toHaveTextContent('Estimated effort medium');
        expect(panel().getByText(/Approval records/)).toHaveTextContent('Your team makes the change');
        fireEvent.click(screen.getByRole('button', { name: 'View report' }));
        expect(panel().getByText(/latest plan/)).toBeVisible();
        const approve = panel().getByRole('button', { name: 'Approve step' });
        fireEvent.click(approve);
        expect(approve).toBeDisabled();
        expect(post).toHaveBeenCalledExactlyOnceWith('/__route__/agents.plan.decide/one,current',
            { revision: 8, key: step.key, decision: 'approve' }, expect.objectContaining({ preserveScroll: true }));
        act(() => post.mock.calls[0][2].onSuccess({ props: {} }));
        expect(screen.getByRole('heading', { name: 'old report' })).toBeVisible();
    });

    it.each([
        ['operator', {}, { operator: true }], ['viewer', {}, { canApprove: false }],
        ['disabled', {}, { enabled: false }], ['paused', { status: 'paused' }, {}],
        ['stale', { plan: { ...plan, stale: true } }, {}],
    ])('keeps the plan read-only when %s', (_, changes, props) => {
        show(changes, props);
        expect(panel().getByText(step.title)).toBeVisible();
        expect(panel().queryByRole('button', { hidden: true })).toBeNull();
        if (changes.plan?.stale) expect(panel().getByRole('status')).toHaveTextContent('fresh check');
    });

    it('shows automatic measurement separately from the owner’s outcome decision', () => {
        show({ plan: { ...plan, actions: [{
            ...step, status: 'implemented', metric: 'Missing website event', baseline: '3', current: '0',
            outcome: 'improved', decisions: ['confirm', 'no_improvement'],
        }] } });
        expect(panel().getByText(/Missing website event/).parentElement).toHaveTextContent('Baseline 3 · Latest 0');
        expect(panel().getByText('Improved')).toBeVisible();
        expect(panel().getByText(/Other factors/)).toBeVisible();
        expect(panel().queryByRole('button', { name: 'Approve step' })).toBeNull();
        fireEvent.click(panel().getByRole('button', { name: 'No improvement' }));
        expect(post.mock.calls[0][1]).toEqual({ revision: 8, key: step.key, decision: 'no_improvement' });
    });

    it.each([
        [false, 'focus', 'Make priority'], [true, 'unfocus', 'Clear priority'],
    ])('offers the server-provided priority decision when focused is %s', (focused, decision, label) => {
        show({ plan: { ...plan, actions: [{ ...step, focused, decisions: [decision] }] } });
        expect(!!panel().queryByText('Your priority')).toBe(focused);
        expect(panel().getAllByRole('button')).toHaveLength(1);
        fireEvent.click(panel().getByRole('button', { name: label }));
        expect(post.mock.calls[0][1]).toEqual({ revision: 8, key: step.key, decision });
    });

    it.each([
        [true, null, 'Awaiting owner assessment'],
        [true, 'Duplicate rows', 'Awaiting owner assessment'],
        [false, 'GA4 key events', 'Waiting for a comparable reading'],
    ])('describes the expected follow-up for manual=%s and metric=%s', (manual, metric, label) => {
        show({ plan: { ...plan, actions: [{
            ...step, status: 'implemented', manual, metric, outcome: 'awaiting_data', decisions: ['confirm', 'no_improvement'],
        }] } });
        expect(panel().getByText(label)).toBeVisible();
        if (manual) expect(panel().queryByText(/comparable reading/)).toBeNull();
    });

    it('allows only offered decisions, displays validation errors and restores controls', () => {
        show({ plan: { ...plan, actions: [{ ...step, status: 'approved', decisions: ['implement', 'publish_tag'] }] } });
        expect(panel().getAllByRole('button')).toHaveLength(1);
        const done = panel().getByRole('button', { name: 'Mark done' });
        fireEvent.click(done);
        const [, data, callbacks] = post.mock.calls[0];
        expect(data.decision).toBe('implement');
        act(() => { callbacks.onError({ revision: 'Review the latest plan first.' }); callbacks.onFinish(); });
        expect(screen.getByRole('alert')).toHaveTextContent('Review the latest plan first.');
        expect(done).toBeEnabled();
    });

    it('keeps dismissed items out of the open count and lets the owner reopen them', () => {
        show({ plan: { ...plan, actions: [{ ...step, status: 'dismissed', decisions: ['reopen'] }] } });
        expect(screen.getByRole('navigation')).not.toHaveTextContent(/overdue/);
        expect(panel().getByText(step.title)).not.toBeVisible();
        fireEvent.click(panel().getByText(/Closed and dismissed/));
        fireEvent.click(panel().getByText(step.title));
        fireEvent.click(panel().getByRole('button', { name: 'Reopen' }));
        expect(post.mock.calls[0][1].decision).toBe('reopen');
    });

    it('leaves earlier reports accessible without a plan', () => {
        show({ plan: null });
        expect(screen.queryByRole('region', { name: 'Next steps' })).toBeNull();
        expect(screen.getByRole('heading', { name: 'current report' })).toBeVisible();
    });
});
