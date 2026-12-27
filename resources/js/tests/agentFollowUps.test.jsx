import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import FollowUps from '@/Pages/Agents/FollowUps';
import MarketingManager from '@/Pages/Agents/MarketingManager';

const { post, reload, usePoll } = vi.hoisted(() => ({ post: vi.fn(), reload: vi.fn(), usePoll: vi.fn() }));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null, Link: ({ href, children }) => <a href={href}>{children}</a>,
    router: { post, reload }, usePoll,
}));

const business = { name: 'City Cycles', uuid: 'city' };
const tracking = { role: 'tag_manager', name: 'Tag Manager' };
const creative = { role: 'ad_creative_producer', name: 'Ad Creative Producer' };
const tag = {
    role: tracking.role, title: 'Check consent', action: 'Verify tracking before adjusting ads.',
    priority: 1, evidence: 'No tag was found.', status: 'proposed',
    follow_up: { description: 'Check the page source for tags.', status: 'awaiting_approval', selection: 'tags-v1' },
};
const draft = {
    role: creative.role, title: 'Test headlines', priority: 3, evidence: 'Five headlines available.', status: 'proposed',
    follow_up: { description: 'Prepare a headline test.', status: 'awaiting_approval', selection: 'copy-v1' },
};
const brief = {
    uuid: 'study', status: 'completed', summary: 'Two reports available.', objective: 'Why are bookings down?',
    owner_review_url: '/review/study', created_at: '2026-12-27T01:10:00Z', via_mcp: true,
    tasks: [tracking, creative], priorities: [tag, draft], findings: [],
};
const page = (overrides = {}) => <FollowUps business={business} client="ChatGPT" workspaceUrl="/workspace" brief={{ ...brief, ...overrides }} />;
const check = (name) => screen.getByRole('checkbox', { name });
const submit = () => screen.getByRole('button', { name: 'Approve and assign selected tasks' });

beforeEach(() => vi.clearAllMocks());
afterEach(cleanup);

describe('Marketing Manager follow-ups', () => {
    it('keeps plan follow-ups private and requires explicit selections', () => {
        render(<FollowUps business={business} client={null} workspaceUrl="/plan" brief={{ ...brief, via_mcp: false }} />);
        expect(screen.getByRole('link', { name: 'Back to marketing plan' })).toHaveAttribute('href', '/plan');
        expect(screen.getByText(/Marketing plan ·/)).toBeVisible();
        expect(screen.getByText(/These follow-up results stay in SiteToSpend/)).toBeVisible();
        expect(screen.queryByText(/can read the results/)).not.toBeInTheDocument();
        expect(submit()).toBeDisabled();
        fireEvent.click(check(/Test headlines/));
        fireEvent.click(submit());
        expect(post).toHaveBeenCalledExactlyOnceWith('/review/study', { selections: ['copy-v1'] }, expect.any(Object));
        const options = post.mock.calls[0][2];
        act(() => { options.onSuccess(); options.onFinish(); });
        expect(screen.getByRole('status')).toHaveTextContent('You can review agent results here');
    });

    it('shows plan findings and expands missing or outdated agent checks without changing the MCP view', () => {
        const gaps = {
            status: 'partial', summary: 'One report available.', priorities: [],
            tasks: [
                { ...tracking, status: 'completed', task: 'Check for duplicate tags.' },
                { ...creative, status: 'stale', task: 'Draft alternatives for the offer.' },
                { role: 'seo_auditor', name: 'SEO Auditor', status: 'partial', task: 'Check search visibility.' },
            ],
            findings: [{ title: 'Evidence is still missing', detail: 'Review the outstanding assignments.', roles: [creative.role, 'seo_auditor'] }],
        };
        const { rerender } = render(<FollowUps business={business} client={null} workspaceUrl="/plan" brief={{ ...brief, ...gaps }} />);
        expect(screen.getByRole('heading', { name: 'Evidence is still missing' })).toBeVisible();
        for (const label of ['Review the outstanding assignments.', 'Ad Creative Producer · SEO Auditor',
            'Check for duplicate tags.', 'Report available', 'Outdated report', 'Partial results']) {
            expect(screen.getByText(label)).toBeVisible();
        }
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
        rerender(page(gaps));
        expect(screen.queryByText('Evidence is still missing')).not.toBeInTheDocument();
        expect(screen.queryByText('Outdated report')).not.toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('labels automatic work, explains skipped tasks and only offers manual approval for the latter', () => {
        const priorities = [
            { ...tag, follow_up: { ...tag.follow_up, status: 'completed', automatic: true } },
            { ...draft, follow_up: { ...draft.follow_up, reason: 'Automatic task limit reached.' } },
        ];
        render(<FollowUps business={business} client={null} workspaceUrl="/plan" brief={{ ...brief, via_mcp: false, priorities }} />);
        expect(screen.getByText('Automatically assigned by your marketing plan')).toBeVisible();
        expect(screen.getByText('Automatic task limit reached.')).toBeVisible();
        expect(screen.getAllByRole('checkbox')).toHaveLength(1);
        fireEvent.click(check(/Test headlines/));
        fireEvent.click(submit());
        expect(post).toHaveBeenCalledExactlyOnceWith('/review/study', { selections: ['copy-v1'] }, expect.any(Object));
    });

    it('refreshes in-progress plan checks and collapses the list when every report is current', () => {
        const plan = status => <FollowUps business={business} client={null} workspaceUrl="/plan" brief={{
            ...brief, tasks: [{ ...tracking, status, task: 'Check the page.' }], priorities: [],
        }} />;
        const { rerender } = render(plan('queued'));
        expect(usePoll).toHaveBeenCalledWith(4000, { only: ['brief'] });
        expect(screen.getByText('Check the page.')).toBeVisible();
        usePoll.mockClear();
        rerender(plan('completed'));
        expect(usePoll).not.toHaveBeenCalled();
        expect(screen.getByText('Check the page.')).not.toBeVisible();
        fireEvent.click(screen.getByText('Agent checks · 1'));
        expect(screen.getByText('Report available')).toBeVisible();
    });

    it('only links to the owner review when the server offers it', () => {
        const panel = (entry) => <MarketingManager manager={{ goals: [], investigations: [entry] }}
            business={business} formatTime={() => 'Dec 27'} />;
        const { rerender } = render(panel(brief));
        expect(screen.getByRole('link', { name: 'Review agent follow-ups' })).toHaveAttribute('href', brief.owner_review_url);
        rerender(panel({ ...brief, owner_review_url: null }));
        expect(screen.queryByRole('link')).not.toBeInTheDocument();
    });

    it('starts empty, describes the permission and submits only explicitly selected work', () => {
        render(page());
        expect(screen.getByRole('link', { name: business.name })).toHaveAttribute('href', '/workspace');
        expect(screen.getByText(/ChatGPT can read the results/)).toBeVisible();
        expect(screen.getByText(/Approval won’t publish/)).toBeVisible();
        expect(check(/Check consent/)).toHaveAccessibleDescription('Check the page source for tags.');
        expect(check(/Check consent/)).not.toBeChecked();
        expect(check(/Test headlines/)).not.toBeChecked();
        expect(submit()).toBeDisabled();
        fireEvent.click(check(/Check consent/));
        fireEvent.click(check(/Test headlines/));
        expect(screen.getByText('2 of 2 selected')).toBeVisible();
        fireEvent.click(check(/Check consent/));
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(submit());
        expect(post).toHaveBeenCalledExactlyOnceWith('/review/study', { selections: ['copy-v1'] }, expect.any(Object));
        expect(check(/Test headlines/)).toBeDisabled();
        const options = post.mock.calls[0][2];
        act(() => { options.onSuccess(); options.onFinish(); });
        expect(screen.getByRole('status')).toHaveTextContent('Approval recorded');
        expect(submit()).toBeDisabled();
    });

    it('keeps unchanged selections across a refresh without transferring consent to a changed task or business', () => {
        const { rerender } = render(page());
        fireEvent.click(check(/Check consent/));
        fireEvent.click(check(/Test headlines/));
        fireEvent.click(screen.getByRole('button', { name: 'Refresh status' }));
        const refreshed = { priorities: [draft, { ...tag, follow_up: { ...tag.follow_up, selection: 'tags-v2' } }] };
        const options = reload.mock.calls[0][0];
        act(() => { options.onSuccess({ props: { brief: refreshed } }); options.onFinish(); });
        rerender(page(refreshed));
        expect(check(/Check consent/)).not.toBeChecked();
        expect(check(/Test headlines/)).toBeChecked();
        rerender(page({ uuid: 'another' }));
        expect(submit()).toBeDisabled();
        expect(post).not.toHaveBeenCalled();
    });

    it('updates pending results automatically and stops once tasks settle', () => {
        const { rerender } = render(page());
        expect(usePoll).not.toHaveBeenCalled();
        const work = (status) => page({ priorities: [{ ...tag, follow_up: { ...tag.follow_up, status } }, draft] });
        fireEvent.click(check(/Test headlines/));
        rerender(work('queued'));
        expect(usePoll).toHaveBeenCalledWith(4000, { only: ['brief'] });
        expect(screen.getByRole('status')).toHaveTextContent('1 task in progress');
        rerender(work('running'));
        expect(check(/Test headlines/)).toBeChecked();
        usePoll.mockClear();
        rerender(work('completed'));
        expect(screen.queryByText(/update automatically/)).not.toBeInTheDocument();
        expect(usePoll).not.toHaveBeenCalled();
        expect(post).not.toHaveBeenCalled();
    });

    it('renders queued work, manual steps and evidence for blockers without offering a second approval', () => {
        render(page({ priorities: [
            { ...tag, follow_up: { ...tag.follow_up, status: 'queued' } },
            { ...draft, follow_up: { ...draft.follow_up, status: 'needs_input',
                result: { summary: 'Terms need review.', evidence: ['Price missing from page.'], next_step: 'Confirm the offer.' } } },
            { ...tag, title: 'Review consent', follow_up: null },
        ] }));
        for (const label of ['Queued', 'Needs your input', 'Manual follow-up', 'Terms need review.', 'Price missing from page.']) {
            expect(screen.getByText(label)).toBeVisible();
        }
        expect(screen.getByText(/Confirm the offer/)).toBeVisible();
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Approve/ })).not.toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('keeps completed work distinct from an implemented change, and flags expired tasks', () => {
        render(page({ priorities: [
            { ...draft, follow_up: { ...draft.follow_up, status: 'completed', finished_at: brief.created_at,
                result: { summary: 'Two variants are ready.', evidence: ['A is the control.'], next_step: 'Obtain launch approval.' } } },
            { ...tag, follow_up: { ...tag.follow_up, status: 'expired' } },
        ] }));
        expect(screen.getByText('Completed')).toBeVisible();
        expect(screen.getByText('Two variants are ready.')).toBeVisible();
        expect(screen.getByText('Expired')).toBeVisible();
        expect(screen.getByText(/No result is available/)).toBeVisible();
        expect(screen.queryByText('Marked implemented')).not.toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('surfaces a rejected stale submission without retrying automatically', () => {
        render(page());
        fireEvent.click(check(/Test headlines/));
        fireEvent.click(submit());
        const options = post.mock.calls[0][2];
        act(() => { options.onError({ selections: 'The plan changed.' }); options.onFinish(); });
        expect(screen.getByRole('alert')).toHaveTextContent('The plan changed.');
        expect(submit()).toBeDisabled();
        expect(post).toHaveBeenCalledOnce();
    });
});
