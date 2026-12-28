import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import Workspace from '@/Pages/Agents/Workspace';

const { post, remove, poll } = vi.hoisted(() => ({ post: vi.fn(), remove: vi.fn(), poll: vi.fn() }));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null, Link: ({ href, children }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: {} }), router: { post, delete: remove }, useForm: () => ({ errors: {} }), usePoll: poll,
}));

const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org', timezone: 'Australia/Sydney' };
const conversion = { role: 'conversion_manager', name: 'Conversion Manager', task: 'Check funnel losses.', available: true };
const tagging = { role: 'tag_manager', name: 'Tag Manager', task: 'Review tags.', available: true };
const hires = [
    { ...conversion, uuid: 'conversions', status: 'active', items: ['current', 'old'].map((uuid) => ({
        uuid, action: 'reconcile', status: 'completed', report: { title: uuid + ' report', summary: 'Three missing events' },
    })) },
    { ...tagging, uuid: 'tags', status: 'active', items: [] },
];
const goal = {
    key: 'conversion', label: 'Why aren’t visitors converting?', description: 'Compare tracking and funnel losses.',
    team: ['conversions:1', 'tags:2'], specialists: [conversion, tagging],
};
const unavailable = { key: 'visibility', label: 'How can customers find us?', team: [],
    specialists: [{ role: 'seo_auditor', name: 'SEO Auditor', available: false }] };
const manager = { goals: [unavailable, goal], suggestion: { goal: 'conversion', reason: 'Check booking events' }, investigations: [] };
const brief = {
    uuid: 'first', created_at: '2026-12-27T01:10:00Z', label: goal.label, goal: goal.key, status: 'waiting',
    summary: 'Waiting for the Tag Manager report.', share_with_ai: true, objective: 'More enquiries',
    tasks: [
        { ...conversion, status: 'completed', agent_uuid: 'conversions', work_uuid: 'old', reused: true },
        { ...tagging, status: 'awaiting_approval', agent_uuid: 'tags', work_uuid: 'inspect' },
    ], priorities: [], findings: [],
};
const page = (props = {}) => <Workspace business={business} enabled canApprove hires={hires} manager={manager} {...props} />;
const button = (name) => screen.getByRole('button', { name });
const open = () => fireEvent.click(button(/^Marketing Manager/));
const panel = () => within(screen.getByRole('region', { name: 'Marketing Manager' }));
const sharing = () => panel().getByRole('checkbox', { name: 'Share this brief with connected AI apps' });

beforeEach(() => { vi.clearAllMocks(); });
afterEach(cleanup);

describe('Marketing Manager', () => {
    it('keeps the source report and prior outcome together and submits only a reviewed weekly choice', () => {
        const weekly = {
            week: '2026-12-21', today: '2026-12-27', coverage: '1 of 2 assigned reports available.', role: conversion.role,
            title: 'Check booking events', action: 'Inspect three missing events.', confidence: 'medium', evidence: 'A gap appeared on Tuesday.',
            selection: 'current-review', previous: { title: 'Fix checkout', metric: 'Bookings', baseline: '2', current: '4', outcome: 'improved' },
        };
        const { rerender } = render(page({ manager: { ...manager, investigations: [{ ...brief, weekly }] } }));
        open();
        const review = within(screen.getByRole('region', { name: 'Weekly decision' }));
        expect(review.getByText(/Bookings · Baseline 2 · Current 4/)).toBeVisible();
        expect(review.getByText(/Fix checkout · Improved/)).toBeVisible();
        expect(review.getByLabelText('Due or revisit date')).toHaveAttribute('min', weekly.today);
        fireEvent.change(review.getByLabelText('Assigned to'), { target: { value: 'Alex' } });
        fireEvent.change(review.getByLabelText('Due or revisit date'), { target: { value: '2026-12-29' } });
        fireEvent.click(button('Defer'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/__route__/agents.investigations.decide/one,first',
            { choice: 'defer', selection: 'current-review', assignee: 'Alex', due: '2026-12-29' },
            expect.objectContaining({ preserveScroll: true }));
        expect(button('Accept')).toBeDisabled();
        const callbacks = post.mock.calls[0][2];
        act(() => { callbacks.onError({ selection: 'Review changed' }); callbacks.onFinish(); });
        expect(review.getByRole('alert')).toHaveTextContent('Review changed');
        const record = { choice: 'accept', assignee: 'Alex', at: brief.created_at, due: '2026-12-29' };
        rerender(page({ manager: { ...manager, investigations: [{ ...brief, weekly: { ...weekly, selection: null, record } }] } }));
        expect(panel().getByText(/Alex · Due 2026-12-29/)).toBeVisible();
        expect(panel().queryByRole('button', { name: 'Decline' })).toBeNull();
        fireEvent.click(button('Source report · Conversion Manager'));
        expect(screen.getByRole('heading', { name: 'old report' })).toBeVisible();
    });

    it('shows the owner which question came from an AI app without a portal share toggle', () => {
        const direct = { ...brief, via_mcp: true, share_with_ai: false, objective: 'Why are bookings down?' };
        render(page({ manager: { ...manager, investigations: [direct] } }));
        open();
        expect(panel().getByText('Asked via MCP · Why are bookings down?')).toBeVisible();
        expect(panel().getByText(/Only the AI connection that asked/)).toBeVisible();
        expect(panel().queryByText('Brief sharing is off')).not.toBeInTheDocument();
        expect(panel().queryByRole('button', { name: 'Stop sharing' })).not.toBeInTheDocument();
    });

    it('previews the suggested team without starting work and submits only an explicit, retry-safe request', () => {
        render(page());
        expect(screen.getByRole('heading', { name: 'current report' })).toBeVisible();
        open();
        expect(panel().getByRole('combobox')).toHaveValue('conversion');
        expect(panel().getByText(/Suggested · Check booking events/)).toBeVisible();
        expect(panel().getByText(conversion.task)).toBeVisible();
        expect(panel().getByText(tagging.task)).toBeVisible();
        expect(sharing()).not.toBeChecked();
        const note = panel().getByRole('textbox', { name: /Private goal/ });
        expect(note).toHaveAttribute('maxlength', '240');
        fireEvent.change(note, { target: { value: ' More enquiries ' } });
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(button('Start investigation'));
        expect(button('Starting…')).toBeDisabled();
        expect(post).toHaveBeenCalledExactlyOnceWith('/__route__/agents.investigations.store/one', {
            goal: 'conversion', objective: 'More enquiries', team: goal.team,
            request_id: expect.stringMatching(/^[a-f0-9-]{36}$/i), share_with_ai: false,
        }, expect.objectContaining({ preserveScroll: true }));
        const [, payload, callbacks] = post.mock.calls[0];
        act(() => {
            callbacks.onError({ investigation: 'Review the specialist assignments.' });
            callbacks.onFinish();
        });
        expect(panel().getByRole('alert')).toHaveTextContent('Review the specialist assignments.');
        fireEvent.click(button('Start investigation'));
        expect(post.mock.calls[1][1]).toEqual(payload);
    });

    it('clears opt-in on team or question changes and disables questions without available agents', () => {
        const { rerender } = render(page());
        open();
        fireEvent.click(sharing());
        expect(sharing()).toBeChecked();
        const changed = { ...goal, team: ['conversions:2', 'tags:2'] };
        rerender(page({ manager: { ...manager, goals: [unavailable, changed] } }));
        expect(sharing()).not.toBeChecked();
        fireEvent.click(sharing());
        fireEvent.change(panel().getByRole('combobox'), { target: { value: 'visibility' } });
        expect(panel().getByText(/Unavailable · SEO Auditor/)).toBeVisible();
        expect(button('Start investigation')).toBeDisabled();
        fireEvent.change(panel().getByRole('combobox'), { target: { value: 'conversion' } });
        expect(sharing()).not.toBeChecked();
        fireEvent.click(sharing());
        fireEvent.click(button('Start investigation'));
        expect(post.mock.calls[0][1]).toMatchObject({ team: changed.team, share_with_ai: true });
    });

    it('uses the existing poll and sends the owner to the specialist for approval without granting anything', () => {
        const pending = { ...hires[1], items: [{ action: 'inspect', uuid: 'inspect', status: 'awaiting_approval' }] };
        const { rerender } = render(page({ hires: [hires[0], pending], manager: { ...manager, investigations: [brief] } }));
        const options = { only: ['hires', 'enabled', 'canApprove', 'manager'] };
        expect(poll).toHaveBeenCalledExactlyOnceWith(60000, options);
        open();
        expect(panel().getByText('Needs approval')).toBeVisible();
        fireEvent.click(button('Review request from Tag Manager'));
        expect(screen.getByRole('heading', { name: 'Tag check needs business approval' })).toBeVisible();
        expect(button('Approve once')).toBeEnabled();
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(button(/Back to Marketing Manager/));
        rerender(page({ manager: { ...manager, investigations: [{ ...brief, status: 'running' }] } }));
        expect(panel().getByRole('status')).toHaveTextContent('Investigating');
        expect(poll).toHaveBeenLastCalledWith(4500, options);
    });

    it('preserves the selected brief and opens its exact report, even from a different report deep link', () => {
        const earlier = {
            ...brief, uuid: 'earlier', share_with_ai: false, status: 'partial', summary: 'Only some agents could report.',
            tasks: [brief.tasks[0], { ...tagging, agent_uuid: 'tags', work_uuid: null, status: 'stale' }, { role: 'seo_auditor', name: 'SEO Auditor', status: 'paused' },
                { role: 'reporting_analyst', name: 'Reporting Analyst', status: 'failed' }],
            findings: [{ title: 'Tracking gaps', detail: 'Check missing events.', roles: [conversion.role] }],
            priorities: [{ role: conversion.role, priority: 1, title: 'Check bookings', action: 'Test the form.',
                evidence: 'Three events were missing.', impact: 'Reduce errors.', confidence: 'high', effort: 'low',
                status: 'implemented', outcome: 'improved', focused: true, due_at: '2026-12-28T02:10:00Z' }],
        };
        render(page({ requestedWork: 'current', manager: { ...manager, investigations: [brief, earlier] } }));
        open();
        fireEvent.change(panel().getByLabelText('Recent investigations'), { target: { value: 'earlier' } });
        for (const label of ['Paused', 'Partial results', 'Outdated', 'Failed', 'Existing work', 'Tracking gaps', '1. Check bookings']) {
            expect(panel().getByText(label)).toBeVisible();
        }
        expect(panel().getByText(/Three events/)).toHaveTextContent('Reduce errors.');
        expect(panel().getByText(/high confidence/)).toHaveTextContent('Improved');
        expect(button('Open Conversion Manager')).toBeEnabled();
        fireEvent.click(button('View Conversion Manager report'));
        expect(screen.getByRole('heading', { name: 'old report' })).toBeVisible();
        fireEvent.click(button(/Back to Marketing Manager/));
        expect(panel().getByLabelText('Recent investigations')).toHaveValue('earlier');
        fireEvent.click(button('Open Tag Manager'));
        expect(screen.getByRole('heading', { name: 'Tag Manager' })).toBeVisible();
        fireEvent.click(button(/Back to Marketing Manager/));
        expect(panel().getByLabelText('Recent investigations')).toHaveValue('earlier');
        fireEvent.click(button('Open Conversion Manager plan'));
        expect(screen.getByRole('heading', { name: 'Conversion Manager' })).toBeVisible();
        expect(post).not.toHaveBeenCalled();
    });

    it('links the displayed specialist report to each investigation that used it, without duplicating the return link', () => {
        const other = { ...brief, uuid: 'second', label: 'Which channels are bringing results?' };
        render(page({ manager: { ...manager, investigations: [other, brief] } }));
        const related = () => screen.queryByRole('list', { name: 'Related investigations' });
        expect(related()).toBeNull();
        fireEvent.click(button('View report'));
        expect(screen.getByRole('article', { name: 'old report' })).toContainElement(related());
        expect(within(related()).getAllByRole('button')).toHaveLength(2);
        fireEvent.click(within(related()).getByRole('button', { name: /View investigation · Why aren’t visitors converting/ }));
        expect(panel().getByLabelText('Recent investigations')).toHaveValue('first');
        fireEvent.click(button('Open Conversion Manager'));
        expect(button(/Back to Marketing Manager/)).toBeVisible();
        expect(related()).toBeNull();
        fireEvent.click(button(/^Conversion Manager/));
        expect(related()).toBeVisible();
        fireEvent.click(button('View report'));
        expect(related()).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('excludes stale reports, mismatched assignments and ineligible viewers from investigation links', () => {
        const task = { ...brief.tasks[0], work_uuid: 'current' };
        const matching = { ...manager, investigations: [{ ...brief, tasks: [task] }] };
        const links = () => screen.queryByRole('list', { name: 'Related investigations' });
        const { rerender } = render(page({ manager: matching }));
        expect(links()).toBeVisible();
        rerender(page({ manager: { ...manager, investigations: [{ ...brief, tasks: [
            { ...task, status: 'stale' }, { ...task, agent_uuid: 'other' }, { ...task, work_uuid: null },
        ] }] } }));
        expect(links()).toBeNull();
        rerender(page({ manager: matching, hires: [{ ...hires[0], items: [{ ...hires[0].items[0], outdated: true }] }] }));
        expect(links()).toBeNull();
        rerender(page({ manager: matching, canApprove: false }));
        expect(links()).toBeNull();
        rerender(page({ manager: matching, operator: true }));
        expect(links()).toBeNull();
    });

    it('opens a started investigation on success and shows results as the team finishes', () => {
        const lastRun = { ...brief, status: 'completed' };
        const { rerender } = render(page({ manager: { ...manager, investigations: [lastRun] } }));
        open();
        fireEvent.click(button('New investigation'));
        fireEvent.click(button('Start investigation'));
        const runningRun = { ...brief, uuid: 'next', summary: 'Specialists are checking.', status: 'running', share_with_ai: false };
        rerender(page({ manager: { ...manager, investigations: [runningRun, lastRun] } }));
        act(() => { post.mock.calls[0][2].onSuccess(); post.mock.calls[0][2].onFinish(); });
        expect(panel().getByLabelText('Recent investigations')).toHaveValue('next');
        expect(panel().getByText(runningRun.summary)).toBeVisible();
        const finished = { ...runningRun, summary: 'Both specialists finished.', status: 'completed' };
        rerender(page({ manager: { ...manager, investigations: [finished, lastRun] } }));
        expect(panel().getByText(finished.summary)).toBeVisible();
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('allows withdrawal without starting a new run and makes every new brief private by default', () => {
        render(page({ manager: { ...manager, investigations: [{ ...brief, status: 'completed' }] } }));
        open();
        fireEvent.click(button('Stop sharing'));
        expect(remove).toHaveBeenCalledExactlyOnceWith('/__route__/agents.investigations.sharing.destroy/one,first',
            expect.objectContaining({ preserveScroll: true }));
        act(() => { remove.mock.calls[0][1].onError({}); remove.mock.calls[0][1].onFinish(); });
        expect(panel().getByRole('alert')).toHaveTextContent(/Could not stop sharing/);
        fireEvent.click(button('New investigation'));
        expect(sharing()).not.toBeChecked();
        expect(panel().getByRole('textbox')).toHaveValue('');
        expect(post).not.toHaveBeenCalled();
    });

    it.each([{ canApprove: false }, { operator: true }, { enabled: false }, { manager: null }])(
        'hides manager and preserves the agent workspace after access changes %j', (props) => {
            const { rerender } = render(page());
            open();
            rerender(page(props));
            expect(screen.queryByRole('button', { name: /^Marketing Manager/ })).toBeNull();
            expect(screen.queryByRole('region', { name: 'Marketing Manager' })).toBeNull();
            expect(screen.getByRole('heading', { name: 'current report' })).toBeVisible();
        },
    );
});
