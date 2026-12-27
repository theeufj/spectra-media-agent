import React from 'react';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import MarketingManager from '@/Pages/Agents/MarketingManager';
import MarketingPlan from '@/Pages/Agents/MarketingPlan';

const { post, usePoll } = vi.hoisted(() => ({ post: vi.fn(), usePoll: vi.fn() }));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null, Link: ({ href, children, ...props }) => <a href={href} {...props}>{children}</a>,
    router: { post }, usePoll,
}));

const names = ['Ad Creative Producer', 'SEO Auditor', 'Conversion Manager', 'Tag Manager', 'Paid Media Manager', 'Reporting Analyst', 'Competitor Analyst'];
const agents = names.map((name, index) => ({
    name, role: name.toLowerCase().replaceAll(' ', '_'), task: 'Work for ' + name, ref: index + ':1',
    available: true, mode: index === 1 ? 'approval' : 'automatic',
}));
const roles = agents.map(agent => agent.role);
const settings = {
    team: agents.map(agent => agent.ref), period: 'monthly', goal: 'overview', objective: 'Grow commercial leads',
    offer: null, budget: '4000.50', margin_percent: '17.5', promotions: [{ date: '2027-01-10', title: 'New year offer' }],
    channels: ['instagram'], weekday: 1, hour: 9,
};
const run = {
    uuid: 'week1', date: '2027-01-04', label: 'Check the new year offer', status: 'partial', review_url: '/follow-up',
    completed: 5, total: 7, priorities: 3, reason: 'Review paid spend', content_results: { instagram: 'drafted' },
};
const plan = {
    revision: 1, status: 'active', can_edit: true, can_run: true, next_at: '2027-01-10T22:00:00Z', settings,
    calendar: [{ date: '2027-01-11', goal: 'overview', label: 'What should we focus on?', focus: 'Check the whole team.', roles }],
    runs: [run], queue: [
        { title: 'Verify the tag', status: 'proposed', agent: 'Tag Manager', review_url: '/review/action' },
        { title: 'Measure the offer', status: 'implemented', agent: 'Reporting Analyst', outcome: 'worsened', metric: 'GA4 key events', baseline: '14', current: '0' },
    ],
    insights: ['Check paid spend.'], summary: { completed: 0, attention: 1, awaiting: 1 },
};
const props = {
    business: { uuid: 'one', name: 'City Works', timezone: 'Australia/Sydney', currency: 'AUD' },
    agents, goals: [{ key: 'overview', label: 'Overview', roles }, { key: 'visibility', label: 'Search', roles: [roles[1]] }],
    planUrl: '/marketing-plan', workspaceUrl: '/workspace', contentUrl: '/content', executionUrl: '/actions',
};
const page = (overrides = {}) => <MarketingPlan {...props} plan={plan} {...overrides} />;
const button = name => screen.getByRole('button', { name });
const link = name => screen.getByRole('link', { name });
const check = name => screen.getByRole('checkbox', { name });
const select = (name, value) => fireEvent.change(screen.getByLabelText(name), { target: { value } });

beforeEach(() => vi.clearAllMocks());
afterEach(cleanup);

describe('Recurring marketing plans', () => {
    it('keeps another owner’s plan private and requires the correct revision to replace an abandoned schedule', () => {
        const { rerender } = render(page({ plan: null, otherOwner: true, replacementRevision: null }));
        expect(screen.getByText(/Another owner manages/)).toBeVisible();
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(screen.queryByRole('button')).toBeNull();
        rerender(page({ plan: null, otherOwner: false, replacementRevision: 9 }));
        expect(screen.getByRole('alert')).toHaveTextContent(/replaces the previous owner/);
        select('What do you want to achieve?', settings.objective);
        fireEvent.click(button('Save and preview'));
        expect(post).toHaveBeenCalledExactlyOnceWith(props.planUrl, expect.objectContaining({ revision: 9 }), expect.any(Object));
    });

    it('describes follow-up progress separately from the underlying investigation', () => {
        const labels = { completed: 'Check complete', needs_input: 'Needs your input', failed: 'Failed', expired: 'Expired', queued: 'Queued', running: 'In progress', cancelled: 'Cancelled' };
        const queue = Object.keys(labels).map(status => ({ ...plan.queue[0], status }));
        render(page({ plan: { ...plan, queue, runs: [{ ...run, status: 'completed' }] } }));
        expect(screen.getByText('Completed')).toBeVisible();
        Object.values(labels).forEach(label => expect(screen.getByText('Tag Manager · ' + label)).toBeVisible());
    });

    it('requires a fresh review after an access change even if assignment references match', () => {
        render(page({ plan: { ...plan, status: 'draft', access_changed: true } }));
        expect(screen.getByRole('alert')).toHaveTextContent(/access changed/);
        expect(screen.queryByRole('button', { name: 'Activate plan' })).toBeNull();
        fireEvent.click(button('Edit plan'));
        expect(screen.getByText(/Review the current team/)).toBeVisible();
    });

    it('surfaces plans in the manager without offering external sharing for scheduled work', () => {
        const brief = { ...run, created_at: plan.next_at, via_plan: true, priorities: [], findings: [], tasks: [] };
        render(<MarketingManager business={props.business} formatTime={() => '11 Jan'} manager={{
            plan: { ...plan, url: props.planUrl }, goals: [], investigations: [brief],
        }} />);
        expect(link(/Marketing plan/)).toHaveAttribute('href', props.planUrl);
        expect(screen.getByText(/Next investigation · 11 Jan/)).toBeVisible();
        expect(screen.getByText(/Scheduled by your marketing plan/)).toBeVisible();
        expect(screen.queryByText(/Brief sharing/)).toBeNull();
    });

    it('previews a seven-agent plan with a single goal and saves only a draft', () => {
        render(page({ plan: null }));
        expect(button('Save and preview')).toBeDisabled();
        select('What do you want to achieve?', settings.objective);
        expect(screen.getByText('Choose agents · 7 selected')).toBeVisible();
        expect(check('Facebook')).not.toBeChecked();
        expect(screen.queryByRole('button', { name: 'Activate plan' })).toBeNull();
        fireEvent.click(button('Save and preview'));
        expect(post).toHaveBeenCalledExactlyOnceWith(props.planUrl, expect.objectContaining({
            revision: 0, team: settings.team, channels: [], period: 'monthly', weekday: 1, hour: 9, goal: 'overview', objective: settings.objective,
        }), expect.any(Object));
        expect(button('Saving…')).toBeDisabled();
        const callbacks = post.mock.calls[0][2];
        act(() => { callbacks.onError({ team: 'Review the assignments.' }); callbacks.onFinish(); });
        expect(screen.getByRole('alert')).toHaveTextContent('Review the assignments.');
        expect(button('Save and preview')).toBeEnabled();
    });

    it('sends a local weekly schedule, decimal amounts and promotion dates, never a publishing permission', () => {
        render(page({ plan: null }));
        select('What do you want to achieve?', settings.objective);
        select('Planning period', 'quarterly');
        select('Weekly check', '4');
        select('Start time', '14');
        fireEvent.click(screen.getByText(/Offer, budget and promotion dates/));
        select('Monthly budget (AUD)', '1234.56');
        select('Margin (%)', '20');
        fireEvent.click(button('Add promotion'));
        select('Promotion 1', 'Spring open day');
        select('Date', '2027-09-12');
        fireEvent.click(check('Instagram'));
        fireEvent.click(check('Google Business Profile'));
        fireEvent.click(screen.getByText(/Choose agents · 7 selected/));
        fireEvent.click(check('SEO Auditor'));
        expect(check('Google Business Profile')).toBeDisabled();
        expect(check('Google Business Profile')).not.toBeChecked();
        select('Weekly focus', 'visibility');
        expect(button('Save and preview')).toBeDisabled();
        select('Weekly focus', 'overview');
        fireEvent.click(button('Save and preview'));
        expect(post.mock.calls[0][1]).toMatchObject({
            period: 'quarterly', weekday: 4, hour: 14, budget: '1234.56', margin_percent: '20',
            promotions: [{ title: 'Spring open day', date: '2027-09-12' }], channels: ['instagram'],
            team: settings.team.filter(ref => ref !== agents[1].ref),
        });
    });

    it('requires an explicit activation of the reviewed revision with cost and approval boundaries visible', () => {
        render(page({ plan: { ...plan, status: 'draft', next_at: null, runs: [], queue: [] } }));
        expect(screen.getByText(/Normal generation costs/)).toBeVisible();
        expect(screen.getByText(/separate approval to publish/)).toBeVisible();
        expect(screen.getByText(/Needs approval/)).toBeVisible();
        expect(screen.getByText(/New year offer/)).toBeVisible();
        expect(screen.getByText('Check the whole team.')).toBeVisible();
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(button('Activate plan'));
        expect(button('Activate plan')).toBeDisabled();
        expect(post).toHaveBeenCalledExactlyOnceWith('/marketing-plan/activate', { revision: 1 }, expect.any(Object));
    });

    it('links to existing reviews and draft tools and shows outcomes separately from activity', () => {
        render(page());
        expect(screen.getByText(/Next investigation · 11 Jan 2027/)).toBeVisible();
        expect(screen.getByText(/5 of 7 reports complete/)).toBeVisible();
        expect(screen.getByText(/Instagram · Draft ready/)).toBeVisible();
        expect(link('Content Studio')).toHaveAttribute('href', '/content');
        expect(link('Live actions')).toHaveAttribute('href', '/actions');
        expect(link('Review follow-ups')).toHaveAttribute('href', '/follow-up');
        expect(link('Review Verify the tag')).toHaveAttribute('href', '/review/action');
        expect(screen.getByText('Worsened')).toBeVisible();
        expect(screen.getByText('GA4 key events · 14 → 0')).toBeVisible();
        expect(post).not.toHaveBeenCalled();
        expect(usePoll).not.toHaveBeenCalled();
    });

    it('confirms the exact early slot and forgets confirmation after the slot advances', () => {
        const { rerender } = render(page());
        fireEvent.click(button('Run next check now'));
        expect(post).not.toHaveBeenCalled();
        const next_at = '2027-01-17T22:00:00Z';
        rerender(page({ plan: { ...plan, next_at } }));
        expect(screen.queryByRole('button', { name: /Confirm early run/ })).toBeNull();
        fireEvent.click(button('Run next check now'));
        fireEvent.click(button('Confirm early run'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/marketing-plan/run', { revision: 1, next_at }, expect.any(Object));
        expect(button('Confirm early run')).toBeDisabled();
    });

    it('does not transfer consent when access changes and makes saving an active plan explicit', () => {
        const revised = agents.map((agent, i) => i === 0 ? { ...agent, ref: '0:2' } : agent);
        render(page({ agents: revised }));
        expect(screen.queryByRole('button', { name: 'Run next check now' })).toBeNull();
        fireEvent.click(button('Edit plan'));
        expect(screen.getByText(/Saving stops the current schedule/)).toBeVisible();
        expect(check('Ad Creative Producer')).not.toBeChecked();
        expect(check('Instagram')).toBeDisabled();
        fireEvent.click(check('Ad Creative Producer'));
        expect(check('Instagram')).toBeEnabled();
        expect(check('Instagram')).not.toBeChecked();
        fireEvent.click(check('Ad Creative Producer'));
        fireEvent.click(button('Save and preview'));
        expect(post.mock.calls[0][1]).toMatchObject({ revision: 1, channels: [], team: settings.team.slice(1) });
    });

    it('blocks unavailable teams and offers the edit flow when access changes', () => {
        const unready = agents.map(agent => ({ ...agent, ref: null, available: false }));
        const { rerender } = render(page({ plan: null, agents: unready }));
        select('What do you want to achieve?', settings.objective);
        expect(button('Save and preview')).toBeDisabled();
        expect(screen.getByText(/You need an active agent/)).toBeVisible();
        rerender(page({ agents: unready, plan: { ...plan, status: 'blocked', reason: 'Review agent access.', next_at: null } }));
        expect(screen.getByRole('alert')).toHaveTextContent('Review agent access.');
        expect(button('Edit plan')).toBeEnabled();
        expect(screen.queryByRole('button', { name: /Activate|Resume|Run next/ })).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('allows pausing and resuming, stops polling and keeps read-only users out of controls', () => {
        const { rerender } = render(page({ plan: { ...plan, runs: [{ ...run, status: 'running' }] } }));
        expect(usePoll).toHaveBeenCalledWith(10000, { only: ['plan'] });
        fireEvent.click(button('Pause plan'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/marketing-plan/pause', { revision: 1 }, expect.any(Object));
        vi.clearAllMocks();
        rerender(page({ plan: { ...plan, revision: 2, status: 'paused', next_at: null } }));
        expect(usePoll).not.toHaveBeenCalled();
        fireEvent.click(button('Resume plan'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/marketing-plan/activate', { revision: 2 }, expect.any(Object));
        rerender(page({ plan: { ...plan, can_edit: false, queue: [], runs: [] } }));
        expect(within(screen.getByRole('main')).queryAllByRole('button')).toHaveLength(0);
    });

    it('keeps pending private drafts separate from a completed investigation and stops refreshing once resolved', () => {
        const { rerender } = render(page({ plan: { ...plan, runs: [{ ...run, status: 'completed', content_results: null }] } }));
        expect(usePoll).toHaveBeenCalledWith(60000, { only: ['plan'] });
        expect(screen.getByText(/Waiting for the private draft/)).toBeVisible();
        vi.clearAllMocks();
        rerender(page({ plan: { ...plan, runs: [{ ...run, status: 'completed', content_results: { instagram: 'needs_copy' } }] } }));
        expect(usePoll).not.toHaveBeenCalled();
        expect(screen.getByText(/Instagram · Needs fresh copy/)).toBeVisible();
    });
});

describe('Marketing plan permissions', () => {
    const actions = agents.map((agent, i) => ({ id: 'action-' + i, description: 'Check for ' + agent.name }));
    const team = agents.map((agent, i) => ({ ...agent, actions: [actions[i]] }));
    const budgetTarget = { ref: 'binding-1', account: '123', campaign: '456', currency: 'AUD' };
    const guarded = {
        ...settings,
        automation: { actions: [actions[0].id], max_follow_ups: 3, blocked_terms: ['Guaranteed'], required_terms: ['Conditions apply'] },
        budget_guard: { ...budgetTarget, pause_above: '75.25' },
    };
    const draft = { ...plan, status: 'draft', settings: guarded, next_at: null, runs: [], queue: [] };
    const permissions = overrides => page({ agents: team, budgetTarget, plan: null, ...overrides });
    const prepare = () => {
        render(permissions());
        select('What do you want to achieve?', settings.objective);
    };
    const follow = () => check('Run selected follow-ups automatically');
    const pause = () => check('Allow Paid Media Manager to pause this campaign');

    it('keeps each type of permission off by default, including when a campaign is eligible', () => {
        prepare();
        expect(follow()).not.toBeChecked();
        expect(pause()).not.toBeChecked();
        fireEvent.click(button('Save and preview'));
        const saved = post.mock.calls[0][1];
        for (const field of ['automation', 'budget_guard', 'budget_target', 'pause_above', 'approve_pause', 'approve_automatic']) {
            expect(saved).not.toHaveProperty(field);
        }
    });

    it('sends selected task identifiers, per-run maximum and distinct brand phrases without a campaign grant', () => {
        prepare();
        fireEvent.click(follow());
        expect(button('Save and preview')).toBeDisabled();
        expect(screen.queryByText('Check for SEO Auditor')).not.toBeInTheDocument();
        fireEvent.click(screen.getByText('Ad Creative Producer', { selector: 'summary' }));
        fireEvent.click(check('Check for Ad Creative Producer'));
        select('Maximum automatic follow-ups per investigation', '3');
        fireEvent.click(screen.getByText(/Brand rules for private copy/));
        select('Must include', ' Conditions apply  \n');
        select('Must avoid', 'Guaranteed\n\nFree forever');
        fireEvent.click(button('Save and preview'));
        const saved = post.mock.calls[0][1];
        expect(saved.automation).toEqual({ ...guarded.automation, blocked_terms: ['Guaranteed', 'Free forever'] });
        expect(saved).not.toHaveProperty('budget_target');
        expect(saved).not.toHaveProperty('approve_automatic');
    });

    it('clears permissions when the corresponding agents get removed and never reselects them', () => {
        render(permissions({ plan: draft }));
        fireEvent.click(button('Edit plan'));
        expect(follow()).toBeChecked();
        expect(pause()).toBeChecked();
        fireEvent.click(screen.getByText(/Choose agents · 7 selected/));
        for (const name of ['Ad Creative Producer', 'Paid Media Manager']) {
            fireEvent.click(check(name));
            fireEvent.click(check(name));
        }
        expect(follow()).not.toBeChecked();
        expect(pause()).not.toBeChecked();
        fireEvent.click(button('Save and preview'));
        const saved = post.mock.calls[0][1];
        expect(saved.automation).toEqual({ required_terms: ['Conditions apply'], blocked_terms: ['Guaranteed'], actions: [] });
        expect(saved).not.toHaveProperty('budget_guard');
        expect(saved).not.toHaveProperty('budget_target');
        expect(saved).not.toHaveProperty('pause_above');
    });

    it('allows selecting more tasks than the investigation limit and clearing a single group', () => {
        const all = Array.from({ length: 21 }, (_, i) => ({ id: 'action-' + i, description: 'Unique task ' + i }));
        render(permissions({ agents: team.map((agent, i) => i === 0 ? { ...agent, actions: all } : agent) }));
        select('What do you want to achieve?', settings.objective);
        fireEvent.click(follow());
        fireEvent.click(screen.getByText('Ad Creative Producer', { selector: 'summary' }));
        fireEvent.click(button('Select all Ad Creative Producer tasks'));
        expect(screen.getByText('21 selected')).toBeVisible();
        fireEvent.click(button('Clear Ad Creative Producer tasks'));
        expect(button('Save and preview')).toBeDisabled();
        fireEvent.click(button('Select all Ad Creative Producer tasks'));
        select('Maximum automatic follow-ups per investigation', '20');
        fireEvent.click(button('Save and preview'));
        expect(post.mock.calls[0][1].automation).toMatchObject({ actions: all.map(task => task.id), max_follow_ups: 20 });
    });

    it('supports a separate budget check using the exact bound target and decimal string', () => {
        prepare();
        expect(screen.getByText(/Google Ads account 123 · Campaign 456/)).toBeVisible();
        fireEvent.click(pause());
        select('Pause above (AUD)', '75.25');
        expect(screen.getByText(/Actual charges can exceed/)).toBeVisible();
        fireEvent.click(button('Save and preview'));
        const saved = post.mock.calls[0][1];
        expect(saved).toMatchObject({ budget_target: budgetTarget.ref, pause_above: '75.25' });
        expect(saved).not.toHaveProperty('automation');
        expect(saved).not.toHaveProperty('approve_pause');
    });

    it.each([['draft', 'Activate plan'], ['paused', 'Resume plan']])('requires both confirmations for a %s plan', (status, name) => {
        render(permissions({ plan: { ...draft, status } }));
        for (const text of [/Up to 3 per investigation/, /Check for Ad Creative Producer/, /Pause campaign above AUD 75.25/,
            /Actual charges can be higher/, /Must include · Conditions apply/, /Must avoid · Guaranteed/]) {
            expect(screen.getByText(text)).toBeVisible();
        }
        expect(button(name)).toBeDisabled();
        fireEvent.click(check(/Allow these follow-ups/));
        expect(button(name)).toBeDisabled();
        fireEvent.click(check(/Allow Paid Media Manager/));
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(button(name));
        expect(post).toHaveBeenCalledExactlyOnceWith('/marketing-plan/activate',
            { revision: 1, approve_automatic: true, approve_pause: true }, expect.any(Object));
    });

    it('blocks activation after a task definition or the reviewed destination changes', () => {
        const changedTask = team.map((agent, i) => i === 0 ? { ...agent, actions: [{ ...actions[i], id: 'changed' }] } : agent);
        const { rerender } = render(permissions({ agents: changedTask, plan: draft }));
        expect(screen.queryByText('Activate plan')).toBeNull();
        rerender(permissions({ budgetTarget: { ...budgetTarget, ref: 'binding-2' }, plan: draft }));
        expect(screen.queryByText('Activate plan')).toBeNull();
        fireEvent.click(button('Edit plan'));
        expect(pause()).not.toBeChecked();
        expect(screen.queryByLabelText('Pause above (AUD)')).toBeNull();
    });

    it('separates automatic activity and outstanding decisions, including delayed campaign results', () => {
        const result = {
            ...run, status: 'completed', automation: { status: 'processed', assigned: 2, review: 1 },
            budget_result: 'queued', content_results: { instagram: 'brand_review' },
        };
        const queue = [
            { ...plan.queue[0], automatic: true, status: 'needs_input' },
            { ...plan.queue[1], reason: 'Automatic task limit reached.' },
        ];
        const { rerender } = render(permissions({ plan: { ...plan, settings: guarded, queue, runs: [result] } }));
        expect(usePoll).toHaveBeenCalledWith(10000, { only: ['plan'] });
        for (const text of [/Needs your input · Automatic follow-up/, /Automatic task limit reached/, /2 assigned · 1 left for review/,
            /Google Ads · Pause queued/, /Instagram · Review copy against your brand rules/]) expect(screen.getByText(text)).toBeVisible();
        usePoll.mockClear();
        rerender(permissions({ plan: { ...plan, settings: guarded, queue, runs: [{ ...result, budget_result: 'unconfirmed' }] } }));
        expect(screen.getByText(/Pause unconfirmed/)).toBeVisible();
        expect(usePoll).not.toHaveBeenCalled();
        fireEvent.click(button('Pause plan'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/marketing-plan/pause', { revision: 1 }, expect.any(Object));
    });
});
