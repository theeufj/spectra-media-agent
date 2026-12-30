import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import Workspace from '@/Pages/Agents/Workspace';
import Discover from '@/Pages/Agents/Discover';
import Invitation from '@/Pages/Agents/Invitation';
import Operations from '@/Pages/Agents/Operations';

const fetchJson = vi.hoisted(() => vi.fn());
vi.mock('@/utils/http', () => ({ fetchJson }));
const post = vi.hoisted(() => vi.fn());
const poll = vi.hoisted(() => vi.fn());
const replaceProp = vi.hoisted(() => vi.fn());
const remove = vi.hoisted(() => vi.fn());
const usePage = vi.hoisted(() => vi.fn(() => ({ props: {} })));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }) => <a href={href}>{children}</a>,
    usePage,
    router: { post, replaceProp, delete: remove },
    usePoll: poll,
    useForm: (initial) => {
        const [data, update] = React.useState(initial);
        return {
            data, errors: {}, processing: false,
            clearErrors: () => {},
            setData: (key, value) => update(typeof key === 'string' ? { ...data, [key]: value } : key),
            post: (url) => post(url, data),
        };
    },
}));

const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org', timezone: 'Australia/Sydney' };
const request = { uuid: 'work', status: 'awaiting_approval', action: 'audit', target: business.website };
const report = { uuid: 'done', action: 'audit', status: 'completed', report: { title: 'Page audit', summary: 'Two missing descriptions.' } };
const hire = { uuid: 'abc', role: 'seo_auditor', name: 'SEO Auditor', status: 'active', items: [request, report], url: business.website };
const role = { key: 'seo_auditor', name: 'SEO Auditor', actions: ['audit', 'recheck'] };
const source = { uuid: 'store', name: 'Online bookings', kind: 'provider', currency: 'AUD' };
const sourceToken = { uuid: 'store', token: 'private-token' };
const connected = {
    ...hire, role: 'conversion_manager', name: 'Conversion Manager', managed: true, connected: true,
    settings: { period: 'daily' }, modes: { reconcile: 'automatic' }, version: 3, requestKey: 'once',
};
const missing = {
    ...request, action: 'reconcile', status: 'waiting_for_data', failure: 'Website feed is missing.', period: '20 Dec 2026',
};

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('route', (name, param) => '/' + name + (param ? '/' + param : ''));
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('operator-managed agent workspaces', () => {
    it('offers sign-in and no public self-service entry points', () => {
        render(<Discover />);
        expect(screen.getByRole('link', { name: 'Sign in' }).getAttribute('href')).toBe('/login');
        expect(screen.queryByText(/register|hire|set up SEO|checkout/i)).toBeNull();
    });

    it('explains optional read-only Google connections and links the privacy policy before sign-in', () => {
        render(<Discover />);
        expect(screen.getByText(/SiteToSpend’s AI agents/)).toHaveTextContent('check conversion tracking');
        expect(screen.getByRole('link', { name: 'Privacy policy' })).toHaveAttribute('href', '/privacy');
        expect(screen.getByRole('heading', { name: 'Optional Google connections' })).toBeInTheDocument();
        expect(screen.getByText(/Signing in with Google only confirms your identity/)).toHaveTextContent('Access is read-only');
        expect(screen.getByText('Google Analytics').nextElementSibling).toHaveTextContent('one GA4 property');
        expect(screen.getByText('Google Search Console').nextElementSibling).toHaveTextContent('one site');
        expect(screen.getByText('Google Tag Manager').nextElementSibling).toHaveTextContent('one container');
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('accepts a new business invitation through Google without collecting a password or requesting tool access', () => {
        render(<Invitation googleOnly email="owner@example.test" businessName="owner@example.test" token="invite" agents={['SEO Auditor', 'Tag Manager']} />);
        expect(screen.getByRole('heading')).toHaveTextContent('Meet your agents');
        expect(screen.getByText('SEO Auditor')).toBeInTheDocument();
        expect(screen.getByText('Tag Manager')).toBeInTheDocument();
        expect(screen.getByText(/Tool access starts read-only/)).toBeInTheDocument();
        expect(screen.queryByLabelText(/password/i)).toBeNull();
        expect(screen.queryByRole('textbox')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Sign in with Google' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.accept/invite', {});
    });

    it('only accepts the identity on an existing invitation', () => {
        render(<Invitation existing email="owner@example.test" businessName={business.name} token="invite" />);
        expect(screen.queryByRole('textbox')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Accept invitation' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.accept/invite', {});
    });

    it('shows an owner the saved report and only allows approval of the proposed request', () => {
        render(<Workspace enabled canApprove business={business} hires={[hire]} />);
        expect(screen.getByText('Page audit')).toBeTruthy();
        expect(screen.queryByText(/Assign agent|Edit assignment|Business access|Run audit|Pause/i)).toBeNull();
        fireEvent.click(screen.getByText('Approve once'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.decide/one,work', { approve: true }, expect.any(Object));
    });

    it('hides approval from ordinary members and preserves the latest report on failure', () => {
        const { rerender } = render(<Workspace enabled business={business} hires={[hire]} />);
        expect(screen.queryByText('Approve once')).toBeNull();
        rerender(<Workspace business={business} hires={[{ ...hire, items: [{ ...request, status: 'failed', failure: 'Fetch failed.' }, report] }]} />);
        expect(screen.getByText('Fetch failed.')).toBeTruthy();
        expect(screen.getByText('Page audit')).toBeTruthy();
        expect(screen.queryByText('Run audit')).toBeNull();
    });

    it('assigns a role in one click and keeps inviting the owner separate', () => {
        render(<Workspace enabled operator canInvite business={business} hires={[]} roles={[role]} />);
        fireEvent.click(screen.getByRole('button', { name: 'Assign SEO Auditor' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.assign/one', { role: 'seo_auditor' }, expect.any(Object));
        expect(screen.queryByLabelText('Public page URL')).toBeNull();
        post.mockClear();
        fireEvent.click(screen.getByText('Business access'));
        fireEvent.change(screen.getByLabelText('Owner email'), { target: { value: 'new@example.test' } });
        fireEvent.click(screen.getByText('Send invitation'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.invite/one', { email: 'new@example.test' });
    });

    it('offers team membership without defaulting a new reviewer to owner', () => {
        render(<Workspace enabled operator canInvite teamMembers={[]} business={business} hires={[]} />);
        fireEvent.click(screen.getByText('Business access'));
        expect(screen.getByLabelText('Workspace role')).toHaveValue('member');
        fireEvent.change(screen.getByLabelText('Team member email'), { target: { value: 'team@example.test' } });
        fireEvent.click(screen.getByText('Send invitation'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.invite/one', { email: 'team@example.test', role: 'member' });
    });

    it('adds Conversion Manager before website setup and never asks staff for source data', () => {
        const conversion = { key: 'conversion_manager', name: 'Conversion Manager', actions: ['reconcile'] };
        const props = { enabled: true, operator: true, business: { ...business, website: null }, roles: [role, conversion] };
        const first = { ...hire, ownerSetup: true, status: 'pending', managed: true, items: [] };
        const { rerender } = render(<Workspace {...props} hires={[first]} />);
        fireEvent.click(screen.getByText('Assign agent'));
        expect(screen.queryByRole('button', { name: 'Assign SEO Auditor' })).toBeNull();
        const add = screen.getByRole('button', { name: 'Assign Conversion Manager' });
        fireEvent.click(add);
        expect(add).toBeDisabled();
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.assign/one', { role: 'conversion_manager' }, expect.any(Object));
        const { onSuccess } = post.mock.calls[0][2];
        rerender(<Workspace {...props} hires={[first, { ...first, role: conversion.key, name: conversion.name, uuid: 'new' }]} />);
        act(() => onSuccess());
        expect(screen.getByRole('heading', { name: conversion.name })).toBeVisible();
        expect(screen.getByText(/Waiting for the business owner/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Data sources' })).toBeVisible();
        expect(screen.queryByText(/Add source|Edit assignment|CSV|Action permissions|No runs yet|Public page URL|Check conversions|Connect sources/)).toBeNull();
    });

    it('shows a failed assignment and lets the admin try again', () => {
        render(<Workspace enabled operator business={business} hires={[]} roles={[role]} />);
        const add = screen.getByRole('button', { name: 'Assign SEO Auditor' });
        fireEvent.click(add);
        const { onError, onFinish } = post.mock.calls[0][2];
        act(() => { onError({ role: 'This agent is already assigned.' }); onFinish(); });
        expect(screen.getByRole('alert')).toHaveTextContent('This agent is already assigned.');
        expect(add).toBeEnabled();
    });

    it('requires an explicit business invitation permission in operator mode', () => {
        render(<Workspace enabled operator business={business} hires={[hire]} />);
        expect(screen.queryByText('Business access')).toBeNull();
    });

    it('runs only eligible actions with the version and request key from this hire', () => {
        const managed = { ...hire, managed: true, modes: { audit: 'automatic', recheck: 'blocked' }, version: 4, items: [], requestKey: 'once' };
        render(<Workspace enabled operator business={business} hires={[managed]} roles={[role]} />);
        expect(screen.queryByText('Recheck page')).toBeNull();
        fireEvent.click(screen.getByText('Run audit'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.run/one,abc', { action: 'audit', version: 4, key: 'once' }, expect.any(Object));
    });

    it('refreshes progress while the worker is running', () => {
        render(<Workspace enabled business={business} hires={[{ ...hire, items: [{ ...request, status: 'running' }] }]} />);
        expect(poll).toHaveBeenCalledWith(4500, { only: ['hires', 'enabled', 'canApprove'] });
    });

    it('moves from activity to the exact report and back, including when the same report is opened again', () => {
        const latest = { ...report, requested: '2026-12-23T01:00:10Z', finished: '2026-12-23T01:00:47Z' };
        const earlier = { ...latest, uuid: 'earlier', finished: '2026-12-23T01:00:31Z', report: { ...report.report, summary: 'First run' } };
        render(<Workspace enabled business={business} hires={[{ ...hire, timezone: 'Australia/Sydney', items: [latest, earlier] }]} />);
        const article = screen.getByRole('article', { name: 'Page audit' });
        const row = screen.getByRole('button', { name: 'View report' });
        const scroll = vi.fn(() => article.querySelector('time').dateTime);
        article.scrollIntoView = scroll;
        row.scrollIntoView = vi.fn();
        expect(article).toHaveAccessibleDescription(/12:00:47/);
        expect(row).toHaveAccessibleDescription(/12:00:31/);
        expect(article).toHaveClass('scroll-mt-6');
        fireEvent.click(row);
        expect(article).toHaveFocus();
        expect(article).toHaveTextContent('First run');
        expect(article).toHaveAccessibleDescription(/12:00:31/);
        expect(scroll).toHaveBeenCalledExactlyOnceWith({ block: 'start' });
        expect(scroll).toHaveReturnedWith(earlier.finished);
        fireEvent.click(screen.getByRole('button', { name: 'Back to activity' }));
        expect(row).toHaveFocus();
        expect(row).toHaveAttribute('aria-current', 'true');
        expect(row.scrollIntoView).toHaveBeenCalledExactlyOnceWith({ block: 'start' });
        fireEvent.click(screen.getByRole('button', { name: 'Go to report' }));
        expect(scroll).toHaveBeenCalledTimes(2);
        expect(article).toHaveFocus();
        expect(post).not.toHaveBeenCalled();
    });

    it('does not scroll or steal focus when polling replaces the default report', () => {
        const running = { ...request, status: 'running' };
        const workspace = (item) => <Workspace enabled business={business} hires={[{ ...hire, items: [item, report] }]} />;
        const { rerender } = render(workspace(running));
        const article = screen.getByRole('article');
        article.scrollIntoView = vi.fn();
        const row = screen.getByRole('button', { name: 'Go to report' });
        row.focus();
        rerender(workspace({ ...running, status: 'completed', report: { title: 'A new audit' } }));
        expect(article).toHaveAccessibleName('A new audit');
        expect(row).toHaveFocus();
        expect(article.scrollIntoView).not.toHaveBeenCalled();
    });

    it('requires a verified Meta Ads mapping and locks an existing account and conversion goal', () => {
        const setup = { ...business, metaAds: { configured: true, account: null, currency: 'AUD' } };
        const { rerender } = render(<Workspace enabled operator business={setup} hires={[]} />);
        fireEvent.click(screen.getByText('Data sources'));
        fireEvent.click(screen.getByText(/Meta Ads reporting · Add/));
        const submit = screen.getByRole('button', { name: 'Verify and import Meta Ads' });
        fireEvent.change(screen.getByLabelText('Managed ad account ID'), { target: { value: 'act_1234' } });
        fireEvent.change(screen.getByLabelText('Website pixel conversion'), { target: { value: 'purchase' } });
        expect(submit).toBeDisabled();
        fireEvent.click(screen.getByLabelText(/I verified this ad account belongs to City Cycles/));
        fireEvent.click(submit);
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.sources.meta/one', {
            meta_account: 'act_1234', meta_goal: 'purchase', meta_confirmed: true,
        });
        rerender(<Workspace enabled operator business={{ ...setup, metaAds: { ...setup.metaAds, account: '1234' } }} hires={[]}
            sources={[{ ...source, native: true, kind: 'performance', metaGoal: 'purchase' }]} />);
        expect(screen.getByText(/Meta Ads reporting · Refresh/)).toBeInTheDocument();
        expect(screen.getByLabelText('Managed ad account ID')).toHaveAttribute('readonly');
        expect(screen.getByLabelText('Website pixel conversion')).toBeDisabled();
        expect(screen.queryByText('Rotate token')).toBeNull();
    });

    it('creates a source, removes the secret from Inertia history and never reveals it again after dismissal', () => {
        const props = { enabled: true, operator: true, business, hires: [connected] };
        const { rerender } = render(<Workspace {...props} />);
        fireEvent.click(screen.getByText('Data sources'));
        fireEvent.change(screen.getByLabelText('Source name'), { target: { value: source.name } });
        fireEvent.click(screen.getByText('Add source'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.sources.store/one', {
            name: source.name, kind: source.kind, currency: source.currency,
        });
        rerender(<Workspace {...props} sources={[source]} sourceToken={sourceToken} />);
        expect(replaceProp).toHaveBeenCalledExactlyOnceWith('sourceToken', null);
        rerender(<Workspace {...props} sources={[source]} />);
        expect(screen.queryByText('private-token')).toBeNull();
        fireEvent.click(screen.getByText('Reveal token'));
        expect(screen.getByText('private-token')).toBeInTheDocument();
        fireEvent.click(screen.getByText('Done'));
        expect(screen.queryByText('private-token')).toBeNull();
        expect(screen.queryByText('Reveal token')).toBeNull();
        expect(screen.getByText(/POST .*\/api\/agent-sources\/store\/days/)).toHaveTextContent('Bearer <token>');
    });

    it('requires explicit confirmation to rotate or revoke, with rotation unavailable on native imports', () => {
        const imported = { ...source, name: 'Campaign stats', uuid: 'native', kind: 'performance', native: true };
        render(<Workspace enabled operator business={business} hires={[]} sources={[source, imported]} />);
        fireEvent.click(screen.getByText('Data sources'));
        expect(screen.getByText(/imports this source directly/)).toBeInTheDocument();
        fireEvent.click(screen.getByText('Rotate token'));
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(screen.getByText('Confirm rotation'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.sources.rotate/one,store', {}, expect.any(Object));
        fireEvent.click(screen.getByText('Revoke source'));
        expect(remove).not.toHaveBeenCalled();
        fireEvent.click(screen.getByText('Confirm revoke'));
        expect(remove).toHaveBeenCalledExactlyOnceWith('/admin.agents.sources.revoke/one,native', expect.any(Object));
    });

    it('shows native import issues and lets the operator stop scheduling without revoking access', () => {
        const imported = { ...source, uuid: 'native', kind: 'performance', native: true,
            next_import: '2026-12-20T23:00:00Z', import_issue: 'Campaign data is missing.' };
        render(<Workspace enabled operator business={business} hires={[]} sources={[imported]} />);
        fireEvent.click(screen.getByText('Data sources'));
        expect(screen.getByText(/Next import/)).toHaveTextContent(/21 Dec 2026.*Australia\/Sydney/);
        expect(screen.getByRole('alert')).toHaveTextContent(imported.import_issue);
        fireEvent.click(screen.getByText('Stop scheduled imports'));
        expect(remove).not.toHaveBeenCalled();
        fireEvent.click(screen.getByText('Confirm stop'));
        expect(remove).toHaveBeenCalledExactlyOnceWith('/admin.agents.sources.schedule/one,native', expect.any(Object));
    });

    it('allows a manual backfill and time entry while another day waits for data', () => {
        render(<Workspace enabled operator business={business} hires={[{ ...connected, items: [{ ...missing, staff_minutes: 5 }] }]} />);
        expect(screen.getByText(missing.failure)).toBeInTheDocument();
        expect(poll).toHaveBeenCalledWith(60000, expect.any(Object));
        fireEvent.change(screen.getByLabelText('Period end (optional)'), { target: { value: '2026-12-18' } });
        fireEvent.click(screen.getByText('Check conversions'));
        expect(post).toHaveBeenCalledWith('/admin.agents.run/one,abc', {
            action: 'reconcile', key: 'once', version: 3, period_end: '2026-12-18',
        }, expect.any(Object));
        expect(screen.getByText('5 min of staff time')).toBeInTheDocument();
        fireEvent.click(screen.getByText('Log time'));
        fireEvent.change(screen.getByLabelText('Minutes to add'), { target: { value: '12' } });
        fireEvent.click(screen.getByText('Add minutes'));
        expect(post).toHaveBeenCalledWith('/admin.agents.minutes/one,work', { minutes: '12' });
    });

    it('opens an existing release returned for the requested period instead of the latest run', () => {
        const latest = { ...report, period: '20 Dec 2026', revision: 1, pdf_url: '/latest.pdf' };
        const older = { ...latest, period: '02 Dec 2026', uuid: 'older', pdf_url: '/older.pdf' };
        const props = { enabled: true, operator: true, business };
        const { rerender } = render(<Workspace {...props} hires={[{ ...connected, items: [latest] }]} />);
        fireEvent.change(screen.getByLabelText('Period end (optional)'), { target: { value: '2026-12-02' } });
        fireEvent.click(screen.getByText('Check conversions'));
        rerender(<Workspace {...props} requestedWork="older" hires={[{ ...connected, items: [latest, older] }]} />);
        act(() => post.mock.calls[0][2].onSuccess({ props: { requestedWork: 'older' } }));
        expect(screen.getByRole('link', { name: 'Download PDF' })).toHaveAttribute('href', '/older.pdf');
        expect(screen.getByLabelText('Period end (optional)')).toHaveValue('');
    });

    it('shows members a versioned PDF and an older approval without operator controls', () => {
        const latest = { ...report, period: '19 Dec 2026', revision: 2, pdf_url: '/corrected.pdf' };
        const previous = { ...latest, uuid: 'previous', revision: 1, outdated: true, pdf_url: '/first.pdf' };
        const items = [missing, latest, previous, { ...request, uuid: 'approval', period: '18 Dec 2026' }];
        render(<Workspace enabled canApprove business={business} hires={[{ ...connected, items }]} sources={[source]} sourceToken={sourceToken} />);
        expect(screen.queryByText(/Data sources|Log time|Check conversions|private-token|Reveal token/)).toBeNull();
        expect(screen.getByRole('link', { name: 'Download PDF' })).toHaveAttribute('href', '/corrected.pdf');
        expect(screen.getByText('19 Dec 2026 · Version 2')).toBeInTheDocument();
        fireEvent.click(screen.getByText('View report'));
        expect(screen.getByRole('link', { name: 'Download PDF' })).toHaveAttribute('href', '/first.pdf');
        expect(screen.getByText(/Check for a corrected version/)).toBeInTheDocument();
        fireEvent.click(screen.getByText('Approve once'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.decide/one,approval', { approve: true }, expect.any(Object));
    });

    it('enables automatic recovery only after selecting an admin and shows escalations', () => {
        const issue = { business: business.uuid, name: business.name, key: 'case-c', version: 2, status: 'failed',
            role: 'SEO Auditor', issue: 'The page was unavailable.', assignee: 12, due_at: '2026-11-11T17:00:00Z',
            recoveryReason: 'The automatic retry failed.', retries: [{ automatic: true, at: '2026-11-11T13:00:00Z', status: 'queued' }] };
        render(<Operations businesses={[business]} exceptions={[issue]} operators={[{ id: 12, name: 'Support lead' }]}
            recoverySettings={[{ business: business.uuid, name: business.name, admin: null }]} />);
        fireEvent.click(screen.getByText('Automatic report recovery'));
        const save = screen.getByRole('button', { name: 'Save recovery' });
        expect(save).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Report recovery for City Cycles'), { target: { value: '12' } });
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(save);
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.delivery.recovery/one', { admin: 12, previous: null });
        expect(screen.getByText('The automatic retry failed.')).toBeVisible();
        expect(screen.getByText(/Follow up by /)).toBeVisible();
        fireEvent.click(screen.getByText('Retry history (1)'));
        expect(screen.getByText(/Automatic recovery · Queued/)).toBeVisible();
    });

    it('routes delivery issues by business and offers retries only for eligible work', () => {
        const issues = [
            { key: 'case-a', version: 2, work: 'report-id', role: 'Reporting Analyst', issue: 'Missing figures', retry: 'report', status: 'failed',
                retries: [{ by: 12, at: '2026-11-11T13:00:00Z', status: 'failed' }] },
            { key: 'case-b', version: 0, role: 'Facebook', issue: 'Check with provider', status: 'unconfirmed' },
        ].map(item => ({ ...item, business: business.uuid, name: business.name }));
        render(<Operations businesses={[business]} exceptions={issues} operators={[{ id: 12, name: 'Support lead' }]}
            worker={{ healthy: false, stalled: 1, last: null }} />);
        expect(screen.getByRole('alert')).toHaveTextContent('Check the agent worker');
        expect(screen.getByRole('heading', { name: 'City Cycles · 2' })).toBeInTheDocument();
        expect(screen.getByText('Retry history (1)')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Retry report' }));
        expect(post).toHaveBeenCalledWith('/admin.agents.delivery.update/one,case-a',
            { version: 2, operation: 'retry', work: 'report-id' }, expect.any(Object));
        fireEvent.click(screen.getAllByText('Assign or set due date')[1]);
        fireEvent.change(screen.getAllByLabelText('Responsible person')[1], { target: { value: '12' } });
        fireEvent.click(screen.getAllByText('Save assignment')[1]);
        expect(post).toHaveBeenCalledWith('/admin.agents.delivery.update/one,case-b',
            { version: 0, operation: 'assign', work: null, assignee: '12', due: null }, expect.any(Object));
    });

    it('links unresolved work to the correct business and assignment', () => {
        render(<Operations businesses={[{ ...business, users_count: 1, active_count: 2 }]} exceptions={[{
            business: business.uuid, name: business.name, role: connected.name, hire: connected.uuid,
            issue: missing.failure, period: missing.period, status: missing.status,
        }]} />);
        expect(screen.getByRole('link', { name: /Website feed is missing/ })).toHaveAttribute('href', '/admin.agents.show/one#hire-abc');
    });
});

describe('monitored tag changes', () => {
    const plan = { title: 'Pause duplicate purchase', before: 'Active', after: 'Paused', version: '4',
        container_id: 'GTM-TEST', risk: 'May reduce sends.', recovery: 'Restore separately.' };
    const check = { ...report, action: 'inspect', pdf_url: '/report.pdf', proposal: plan,
        report: { title: 'Tag review', pages: [{ url: 'https://example.org/shop', result: 'Source HTML' }] } };
    const tags = { ...hire, managed: true, monitored: true, role: 'tag_manager', name: 'Tag Manager', version: 3,
        modes: { inspect: 'automatic' }, items: [check], monitorScope: { page_limit: 5, paths: '/shop' } };
    const publish = { ...request, action: 'publish_tag', proposal: plan };
    const delivery = { event: 'generate_lead', destination: 'G-TEST', issues: ['issue-id'], browser: 'passed', verified: false };
    const inspection = { ...check, proposal: null, receiptEligible: true, report: { ...check.report, delivery } };
    it('offers invited owners optional issue monitoring without granting publishing or changing scheduling', () => {
        render(<Workspace enabled canApprove business={business} hires={[{ ...tags, monitored: false, ownerSetup: true, monitorVersion: 3, monitorScope: null, items: [] }]} />);
        fireEvent.click(screen.getByText('Track issues and retest fixes'));
        fireEvent.change(screen.getByLabelText('Inspection scope'), { target: { value: 'monitor' } });
        expect(screen.queryByText('Review the managed GTM container')).toBeNull();
        expect(screen.queryByText('Frequency if scheduled')).toBeNull();
        fireEvent.change(screen.getByLabelText('Event name'), { target: { value: 'generate_lead' } });
        fireEvent.change(screen.getByLabelText('GA4 destination'), { target: { value: 'G-TEST' } });
        fireEvent.click(screen.getByText('Save changes and check'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.monitor/one,abc', expect.objectContaining({
            version: 3, monitor: true, event_name: 'generate_lead', destination: 'G-TEST',
        }));
    });
    it('keeps intercepted sends unverified and binds the receipt to the active report', () => {
        const scoped = { ...tags, ownerSetup: true, items: [inspection] };
        const { rerender } = render(<Workspace enabled canApprove business={business} hires={[scoped]} />);
        expect(screen.getByText(/Delivery unverified/)).toBeInTheDocument();
        fireEvent.click(screen.getByText('Record a GA4 receipt'));
        const submit = screen.getByRole('button', { name: 'Record receipt and retest' });
        expect(submit).toBeDisabled();
        const suffix = screen.getByLabelText('Last four characters of test reference');
        expect(suffix).toHaveAttribute('maxlength', '4');
        fireEvent.change(suffix, { target: { value: 'X124' } });
        fireEvent.click(screen.getByText(/I verified that generate_lead/));
        fireEvent.click(submit);
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.receipt/one,done', { confirmed: true, receipt_suffix: 'X124', retest: true });
        rerender(<Workspace enabled business={business} hires={[scoped]} />);
        expect(screen.queryByText('Record a GA4 receipt')).toBeNull();
        rerender(<Workspace enabled canApprove business={business} hires={[{ ...scoped, items: [{ ...inspection, outdated: true }] }]} />);
        expect(screen.queryByText('Record a GA4 receipt')).toBeNull();
        const verified = { ...delivery, issues: [], verified: true, retest: 'inspection-id',
            receipt: { reference: '••••X124', tester: 'Owner 4444', recorded_at: '2026-12-28', issues: ['issue-id'] } };
        rerender(<Workspace enabled canApprove business={business} hires={[{ ...scoped, items: [{ ...inspection, report: { delivery: verified } }] }]} />);
        expect(screen.getByText(/the retest passed/)).toBeInTheDocument();
        expect(screen.getByText(/••••X124/)).toHaveTextContent('issue-id');
        expect(screen.queryByText('Record a GA4 receipt')).toBeNull();
    });
    it('requests approval using only the saved report and assignment, with page evidence', () => {
        render(<Workspace enabled operator business={business} hires={[tags]} />);
        expect(screen.getByText('Source HTML')).toBeInTheDocument();
        expect(screen.getByText(/Page evidence/)).toBeInTheDocument();
        expect(screen.getByText('Download PDF').closest('a')).toHaveAttribute('href', '/report.pdf');
        fireEvent.click(screen.getByText('Request owner approval'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.change/one,done', { version: 3 }, expect.any(Object));
    });
    it('shows the business owner the exact proposed live change and distinguishes approval from inspection', () => {
        render(<Workspace enabled canApprove business={business} hires={[{ ...tags, items: [publish] }]} />);
        expect(screen.getByText('GTM-TEST · Live version 4')).toBeInTheDocument();
        expect(screen.getByText('Paused')).toBeInTheDocument();
        expect(screen.queryByText(/report or draft only|Request owner approval/)).toBeNull();
        fireEvent.click(screen.getByText('Approve live change'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.decide/one,work', { approve: true }, expect.any(Object));
    });
    it('prevents blind approval and overlapping publication while allowing a decline', () => {
        const { rerender } = render(<Workspace enabled canApprove business={business}
            hires={[{ ...tags, items: [{ ...publish, proposal: null }] }]} />);
        expect(screen.getByText('Approve live change')).toBeDisabled();
        rerender(<Workspace enabled canApprove business={business}
            hires={[{ ...tags, items: [publish, { uuid: 'in-flight', action: 'inspect', status: 'running' }] }]} />);
        expect(screen.getByText('Approve live change')).toBeDisabled();
        fireEvent.click(screen.getByText('Decline'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.decide/one,work', { approve: false }, expect.any(Object));
    });
});

describe('inviting a business', () => {
    const roles = [role, { key: 'tag_manager', name: 'Tag Manager' }, { key: 'reporting_analyst', name: 'Reporting Analyst' }];

    it('sends only the recipient and selected agent keys with no business or permission setup', () => {
        render(<Operations businesses={[]} roles={roles} />);
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Businesses');
        expect(screen.queryByRole('link', { name: /Admin console/ })).toBeNull();
        const send = screen.getByRole('button', { name: 'Send invitation' });
        expect(screen.queryByLabelText('Business name')).toBeNull();
        expect(screen.queryByLabelText('Website')).toBeNull();
        expect(send).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Owner email'), { target: { value: 'owner@example.test' } });
        expect(send).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Tag Manager'));
        fireEvent.click(screen.getByLabelText('SEO Auditor'));
        fireEvent.click(screen.getByLabelText('Reporting Analyst'));
        fireEvent.click(screen.getByLabelText('SEO Auditor'));
        fireEvent.click(send);
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.invitations.store', {
            email: 'owner@example.test', agents: ['tag_manager', 'reporting_analyst'],
        });
    });

    it('can select or clear the whole team before sending just the email and role keys', () => {
        const catalogue = roles.map((entry) => ({ ...entry, description: entry.name + ' details' }));
        render(<Operations businesses={[]} roles={catalogue} />);
        fireEvent.change(screen.getByLabelText('Owner email'), { target: { value: 'owner@example.test' } });
        expect(screen.getByText('SEO Auditor details')).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: 'Select all' }));
        expect(screen.getByLabelText('SEO Auditor')).toBeChecked();
        fireEvent.click(screen.getByRole('button', { name: 'Clear selection' }));
        expect(screen.getByRole('button', { name: 'Send invitation' })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Select all' }));
        fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.invitations.store', {
            email: 'owner@example.test', agents: roles.map(({ key }) => key),
        });
    });

    it('tracks only chosen clients and links to the next agent without counting a pending invitation', () => {
        const client = { ...business, agent_invite_only: true, users_count: 1, active_count: 1 };
        const clients = [client, { ...client, uuid: 'two', name: 'Sample shop' }, { ...client, uuid: 'three', name: 'New client' }];
        const { rerender } = render(<Operations businesses={clients} />);
        expect(screen.getByText('0 of 5 clients onboarded')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Track client City Cycles' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.pilot/one', { track: true });

        const agents = [{ uuid: 'seo', name: 'SEO Auditor', status: 'reported' }, { uuid: 'conversion', name: 'Conversion Manager', status: 'setup' }];
        rerender(<Operations businesses={clients} pilot={{
            one: { owner: 'accepted', agents },
            three: { owner: 'invited', agents },
        }} />);
        expect(screen.getByText('1 of 5 clients onboarded')).toBeInTheDocument();
        expect(screen.getByText('Owner verified · 2 assigned · 1 set up · 1 reporting')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Weekly review for City Cycles' })).toHaveAttribute('href', '/admin.agents.weekly-review/one');
        expect(screen.queryByRole('link', { name: 'Weekly review for Sample shop' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Ask the owner to connect sources · Conversion Manager/ }))
            .toHaveAttribute('href', '/admin.agents.show/one#hire-conversion');
        expect(screen.getByRole('link', { name: /Follow up on the owner invitation/ })).toHaveAttribute('href', '/admin.agents.show/three');
        fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'Sample' } });
        expect(screen.getByText('1 of 5 clients onboarded')).toBeInTheDocument();
        fireEvent.change(screen.getByRole('searchbox'), { target: { value: '' } });
        fireEvent.click(screen.getByRole('button', { name: 'Stop tracking City Cycles' }));
        expect(post).toHaveBeenLastCalledWith('/admin.agents.pilot/one', { track: false });
    });

    it('shows the invitation before manual setup and clears it when cancelled', () => {
        render(<Operations businesses={[{ ...business, users_count: 0, active_count: 0, pending_count: 2, website: null, agent_invite_only: true }]} roles={roles} />);
        expect(screen.getByText('Awaiting business setup')).toBeInTheDocument();
        expect(screen.getByText('2 awaiting setup')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Invite a business' }));
        fireEvent.click(screen.getByLabelText('Tag Manager'));
        fireEvent.click(screen.getByText('Cancel'));
        fireEvent.click(screen.getByRole('button', { name: 'Invite a business' }));
        expect(screen.getByLabelText('Tag Manager')).not.toBeChecked();
        fireEvent.click(screen.getByText('Create a workspace without inviting'));
        expect(screen.getByLabelText('Website')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });
});

describe('business tool permissions', () => {
    const analytics = {
        key: 'ga4', name: 'Google Analytics', reason: 'Read sessions', agents: ['SEO Auditor', 'Reporting Analyst'],
        resource: null, current: false,
    };
    const props = { business, operator: false, canApprove: true, enabled: true, hires: [hire], tools: [analytics] };

    it('takes the owner to Analytics and Clarity for a new conversion assignment even with other tools connected', () => {
        const conversion = { ...hire, name: 'Conversion Manager', role: 'conversion_manager', status: 'pending', items: [], ownerSetup: true };
        const clarity = { key: 'clarity', name: 'Microsoft Clarity', agents: [conversion.name] };
        const gtm = { key: 'gtm', name: 'Google Tag Manager', resource: 'Live', current: true, agents: [conversion.name] };
        render(<Workspace {...props} hires={[conversion]} tools={[gtm, { ...analytics, agents: [conversion.name] }, clarity]} />);
        expect(screen.getByText(/One is enough to start/)).toBeVisible();
        expect(screen.getAllByRole('heading', { level: 3 }).map((node) => node.textContent))
            .toEqual(['Google Analytics', 'Microsoft Clarity', 'Google Tag Manager']);
        fireEvent.click(screen.getByRole('button', { name: 'Connect Microsoft Clarity' }));
        expect(screen.getByRole('link', { name: 'Open Microsoft Clarity' })).toHaveAttribute('href', 'https://clarity.microsoft.com/');
        expect(screen.getByLabelText('Project API token')).toHaveAttribute('type', 'password');
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(screen.getByText('View reports'));
        fireEvent.click(screen.getByRole('button', { name: 'Connect sources' }));
        fireEvent.click(screen.getByRole('button', { name: 'Choose access for Google Analytics' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.start/one,ga4', {}, expect.any(Object));
    });

    it('lets the owner share the confirmed website with an added public check without another login', () => {
        render(<Workspace {...props} hires={[{ ...hire, status: 'pending', ownerSetup: true }]} />);
        fireEvent.click(screen.getByRole('button', { name: 'Use website for SEO Auditor' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.website/one,abc', { website: business.website, consent: true });
    });

    it('asks the business to confirm the website before requesting private resources', () => {
        render(<Workspace {...props} business={{ ...business, website: null }} />);
        expect(screen.queryByText('Google Analytics')).toBeNull();
        fireEvent.change(screen.getByLabelText('Business website'), { target: { value: 'citycycles.com' } });
        fireEvent.click(screen.getByText('Confirm and continue'));
        expect(post).toHaveBeenCalledWith('/agents.setup/one', expect.objectContaining({ website: 'citycycles.com' }));
    });

    it('requests a tool once for the listed agents and lets the owner skip to existing work', () => {
        render(<Workspace {...props} />);
        expect(screen.getByText('Read-only access')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'How we use Google data' }).getAttribute('href')).toContain('#google-data');
        expect(screen.getByText(/Google grants read access across the account for each tool/)).toBeTruthy();
        expect(screen.getByText('SEO Auditor · Reporting Analyst')).toBeTruthy();
        expect(screen.queryByText('Google Ads')).toBeNull();
        fireEvent.click(screen.getByRole('button', { name: 'Choose access for Google Analytics' }));
        expect(post).toHaveBeenCalledWith('/agents.google.start/one,ga4', {}, expect.anything());
        fireEvent.click(screen.getByText('View reports'));
        expect(screen.getByText('Manage tool access')).toBeTruthy();
    });

    it('never preselects a Google resource or sends credentials through the browser', () => {
        render(<Workspace {...props} choices={{ selection: 'once', tool: 'ga4', resources: [{ id: 'properties/1', name: 'City Cycles' }] }} />);
        expect(screen.getByText('Share read-only access')).toBeDisabled();
        fireEvent.change(screen.getByLabelText('GA4 property'), { target: { value: 'properties/1' } });
        fireEvent.click(screen.getByText('Share read-only access'));
        expect(post).toHaveBeenCalledWith('/agents.google.select/one,ga4', { selection: 'once', resource_id: 'properties/1' });
    });

    it('requires confirmation to remove an existing permission', () => {
        render(<Workspace {...props} tools={[{ ...analytics, resource: 'Web', current: true }]} />);
        fireEvent.click(screen.getByText('Manage tool access'));
        fireEvent.click(screen.getByRole('button', { name: 'Remove Google Analytics' }));
        expect(remove).not.toHaveBeenCalled();
        fireEvent.click(screen.getByText('Confirm removal'));
        expect(remove).toHaveBeenCalledWith('/agents.tools.disconnect/one,ga4', expect.anything());
    });

    it('keeps tool permissions out of the operator and non-owner interfaces', () => {
        const { rerender } = render(<Workspace {...props} operator={true} />);
        expect(screen.queryByText('Connect your data')).toBeNull();
        rerender(<Workspace {...props} canApprove={false} />);
        expect(screen.queryByText('Manage tool access')).toBeNull();
        expect(screen.queryByText('Connect your data')).toBeNull();
    });
});

describe('owner imports', () => {
    const source = (key, name, extra = {}) => ({ key, name, agents: ['Reporting Analyst'], recipientIds: ['reporting'], ...extra });
    const props = { business, canApprove: true, enabled: true, hires: [hire] };
    const click = (name) => fireEvent.click(screen.getByRole('button', { name }));
    const expanded = { insightAgents: ['SEO Auditor'], insightIds: ['reporting', 'abc'] };
    const scope = (name) => screen.getByRole('checkbox', { name: 'Expanded read-only insights for ' + name });
    const unshared = { agents: [], recipientIds: [], insightAgents: [], insightIds: [], hasRecipients: false, sharedWith: [], canRefresh: false };

    const mismatch = {
        status: 'mismatch', message: 'The saved property uses other.example instead of example.org.',
        recommendation: 'Select a property for example.org.', checked_at: '2026-12-28T08:00:00Z',
    };

    it('shows a site mismatch on a private connection even before a business has agents', () => {
        const tools = [source('ga4', 'Google Analytics', {
            ...unshared, current: true, resource: 'Store', website_check: mismatch, health: { state: 'partial' },
        }), source('gtm', 'Tag Manager', unshared)];
        render(<Workspace {...props} hires={[]} tools={tools} />);
        const check = screen.getByRole('status', { name: 'Google Analytics website check' });
        expect(check).toHaveTextContent('Website mismatch · excluded from new reports');
        expect(check).toHaveTextContent(mismatch.message);
        expect(check).toHaveTextContent(mismatch.recommendation);
        expect(check.querySelector('time')).toHaveAttribute('datetime', mismatch.checked_at);
        expect(screen.queryByText(/Check the report for missing data/)).toBeNull();
        click('Choose Google sources');
        expect(screen.getByRole('status', { name: 'Google Analytics website check' })).toHaveTextContent(mismatch.message);
        expect(screen.getByLabelText('Google Analytics')).not.toBeChecked();
        expect(post).not.toHaveBeenCalled();
    });

    it('shows owners a warning when an agent detects a mismatch and focuses the source for repair', () => {
        const analytics = source('ga4', 'Analytics', { current: true, resource: 'Store',
            website_check: { status: 'matched', message: 'The property includes example.org.' } });
        const running = { ...hire, items: [{ ...request, status: 'running' }] };
        const { rerender } = render(<Workspace {...props} hires={[running]} tools={[analytics]} />);
        expect(poll).toHaveBeenCalledWith(4500, { only: ['hires', 'enabled', 'canApprove', 'tools'] });
        expect(screen.queryByText('Review sources')).toBeNull();
        const tools = [
            source('search_console', 'Search Console', { current: true, resource: 'Site',
                website_check: { status: 'mixed', message: 'Other sites share this property.' } }),
            { ...analytics, website_check: mismatch },
        ];
        rerender(<Workspace {...props} tools={tools} />);
        expect(screen.getByText(/Agents exclude/)).toHaveTextContent('Analytics');
        expect(screen.getByText(/Data may include other websites/)).toHaveTextContent('Search Console');
        click('Review sources');
        const check = screen.getByRole('status', { name: 'Analytics website check' });
        expect(check.closest('li')).toHaveFocus();
        expect(screen.getByRole('button', { name: 'Change property for Analytics' })).toBeEnabled();
        expect(screen.getByRole('status', { name: 'Search Console website check' })).toHaveTextContent('Multiple data streams');
        expect(post).not.toHaveBeenCalled();
        rerender(<Workspace {...props} tools={[analytics]} />);
        expect(screen.getByRole('status', { name: 'Analytics website check' })).toHaveTextContent(analytics.website_check.message);
        expect(screen.queryByText(mismatch.message)).toBeNull();
        click('View reports');
        expect(screen.queryByText('Review sources')).toBeNull();
    });

    it('distinguishes unverified properties from a mismatch and hides owner checks from members', () => {
        const tool = source('ga4', 'Analytics', { current: true, resource: 'Store', website_check: {
            status: 'unverified', message: 'Google did not return a website.', checked_at: null,
        } });
        const { rerender } = render(<Workspace {...props} tools={[tool]} />);
        expect(screen.queryByText('Review sources')).toBeNull();
        click('Manage tool access');
        const check = screen.getByRole('status', { name: 'Analytics website check' });
        expect(check).toHaveTextContent('Website unconfirmed');
        expect(check.querySelector('time')).toBeNull();
        click('View reports');
        rerender(<Workspace {...props} canApprove={false} tools={[{ ...tool, website_check: mismatch }]} />);
        expect(screen.queryByText('Review sources')).toBeNull();
        expect(screen.queryByText(mismatch.message)).toBeNull();
    });

    it('starts one Google sign-in with only the selected sources, recipients and funnel', () => {
        const tools = [
            source('ga4', 'Google Analytics', expanded), source('search_console', 'Search Console', expanded),
            source('gtm', 'Tag Manager', { ...expanded, resource: 'Published container', current: true, insights: true }),
            source('google_ads', 'Google Ads', { ...expanded, directAvailable: true }), source('clarity', 'Microsoft Clarity'),
        ];
        render(<Workspace {...props} hires={[{ ...hire, status: 'pending' }]} tools={tools} />);
        click('Choose Google sources');
        expect(screen.queryByRole('button', { name: 'Choose access for Google Analytics' })).toBeNull();
        expect(screen.getByText('Saved · Published container')).toBeVisible();
        const boxes = screen.getAllByRole('checkbox');
        expect(boxes).toHaveLength(4);
        boxes.forEach((box) => expect(box).not.toBeChecked());
        const start = screen.getByRole('button', { name: 'Continue with Google' });
        expect(start).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Google Analytics'));
        expect(scope('Google Analytics')).not.toBeChecked();
        fireEvent.click(scope('Google Analytics'));
        fireEvent.change(screen.getByLabelText(/Conversion funnel/), { target: { value: 'shop' } });
        fireEvent.click(screen.getByLabelText('Search Console'));
        fireEvent.click(screen.getByLabelText('Google Ads'));
        expect(start).toHaveAccessibleDescription(/may grant edit permissions.*Google Ads Read-only user/);
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(start);
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.group.start/one', {
            consent: true, tools: {
                ga4: { insights: true, insightIds: expanded.insightIds, funnel: 'shop' },
                search_console: { recipientIds: ['reporting'] }, google_ads: { recipientIds: ['reporting'] },
            },
        });
    });

    it('keeps saved tools untouched by default and supports changing Google accounts with no active agents', () => {
        const tools = [
            source('ga4', 'Analytics', { ...unshared, current: true, resource: 'My store' }),
            source('gtm', 'Tag Manager', { ...unshared, current: true, resource: 'My tags' }),
            source('google_ads', 'Google Ads', { ...unshared, current: true, resource: 'Managed', directAvailable: false, account: '1234' }),
        ];
        const { rerender } = render(<Workspace {...props} hires={[]} tools={tools} googleGroupAvailable={false} />);
        expect(screen.queryByRole('button', { name: 'Choose Google sources' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Choose access for Analytics' })).toBeEnabled();
        rerender(<Workspace {...props} hires={[]} tools={tools} googleGroupAvailable />);
        click('Choose Google sources');
        expect(screen.queryByLabelText('Google Ads')).toBeNull();
        fireEvent.click(screen.getByLabelText('Tag Manager'));
        expect(screen.getByText('Saving replaces My tags')).toBeVisible();
        expect(screen.getByText(/Business only/)).toBeVisible();
        click('Cancel');
        expect(post).not.toHaveBeenCalled();
        click('Choose Google sources');
        expect(screen.getByLabelText('Tag Manager')).not.toBeChecked();
        fireEvent.click(screen.getByLabelText('Analytics'));
        click('Continue with Google');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.group.start/one', { consent: true, tools: { ga4: { recipientIds: [] } } });
    });

    it('offers available Google resources together and saves only the chosen subset after partial consent', () => {
        const tools = [
            source('ga4', 'Analytics', expanded), source('gtm', 'Tag Manager', { ...unshared, current: true, resource: 'My tags' }),
            source('google_ads', 'Google Ads', { directAvailable: true }), source('search_console', 'Search Console'),
        ];
        const choices = { tool: 'google_group', selection: 'once', sources: [
            { tool: 'ga4', resources: [{ id: 'properties/7', name: 'City Cycles' }], insights: true, funnel: 'lead' },
            { tool: 'gtm', resources: [{ id: 'accounts/1/containers/2', name: 'Tag set' }] },
            { tool: 'google_ads', resources: [{ id: '321', name: 'Shop · 321' }] },
            { tool: 'search_console', resources: [], error: 'Search Console access declined.' },
        ] };
        render(<Workspace {...props} tools={tools} choices={choices} />);
        expect(screen.getByText(/Search Console access declined/)).toBeVisible();
        expect(screen.queryByLabelText('Search Console site')).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.getByText(/Visit → Form start → Submit/)).toBeVisible();
        expect(screen.getByText(/Reporting Analyst · SEO Auditor/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Save selected sources' })).toBeDisabled();
        screen.getAllByRole('combobox').forEach((select) => expect(select).toHaveValue(''));
        fireEvent.change(screen.getByLabelText('GA4 property'), { target: { value: 'properties/7' } });
        fireEvent.change(screen.getByLabelText('Google Ads account'), { target: { value: '321' } });
        fireEvent.change(screen.getByLabelText('GTM container'), { target: { value: 'accounts/1/containers/2' } });
        fireEvent.change(screen.getByLabelText('GTM container'), { target: { value: '' } });
        expect(screen.getByText('Saved · My tags')).toBeVisible();
        expect(post).not.toHaveBeenCalled();
        click('Save selected sources');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.group.select/one', {
            selection: 'once', resources: { ga4: 'properties/7', google_ads: '321' },
        });
    });

    it('resets stale choices and enforces the same dual-ad permissions for a Google group', () => {
        const tools = [source('ga4', 'Analytics', expanded), source('google_ads', 'Google Ads', { ...expanded, directAvailable: true })];
        const microsoft = source('microsoft_ads', 'Microsoft Advertising', { ...expanded, current: true, resource: 'Microsoft account' });
        const { rerender } = render(<Workspace {...props} tools={[...tools, microsoft]} />);
        click('Manage tool access');
        click('Choose Google sources');
        expect(screen.getByLabelText('Google Ads')).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Analytics'));
        rerender(<Workspace {...props} tools={[...tools, { ...microsoft, insights: true }]} />);
        expect(screen.getByLabelText('Analytics')).not.toBeChecked();
        fireEvent.click(screen.getByLabelText('Google Ads'));
        expect(screen.getByRole('button', { name: 'Continue with Google' })).toBeDisabled();
        fireEvent.click(scope('Google Ads'));
        click('Continue with Google');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.group.start/one', {
            consent: true, tools: { google_ads: { insights: true, insightIds: expanded.insightIds } },
        });
    });

    it('surfaces Google group errors and lets the owner start again without saving', () => {
        usePage.mockReturnValue({ props: { errors: { 'resources.gtm': 'Choose a different container.', resources: 'Selection expired.' } } });
        try {
            const tools = [source('gtm', 'Tag Manager'), source('ga4', 'Analytics')];
            const { rerender } = render(<Workspace {...props} tools={tools} choices={{
                tool: 'google_group', selection: 'once', sources: [{ tool: 'gtm', resources: [] }],
            }} />);
            expect(screen.getByText('Selection expired.')).toBeVisible();
            expect(screen.getByText('Choose a different container.')).toBeVisible();
            expect(screen.getByRole('button', { name: 'Save selected sources' })).toBeDisabled();
            click('Change Google sources');
            expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.group.cancel/one', { selection: 'once' }, expect.anything());
            expect(screen.getByRole('button', { name: 'Cancel' })).toBeDisabled();
            usePage.mockReset();
            rerender(<Workspace {...props} tools={tools} />);
            act(() => post.mock.calls[0][2].onSuccess());
            expect(screen.getByRole('button', { name: 'Continue with Google' })).toBeDisabled();
            click('Cancel');
            expect(screen.getByRole('button', { name: 'Choose access for Analytics' })).toBeEnabled();
            expect(screen.queryByText('Review your Google sources')).toBeNull();
            expect(post).toHaveBeenCalledTimes(1);
        } finally {
            usePage.mockReset();
        }
    });

    it('discards pending Google authorisation without saving any chosen property on cancel', () => {
        const tools = [source('ga4', 'Analytics'), source('gtm', 'Tag Manager')];
        const { rerender } = render(<Workspace {...props} tools={tools} choices={{
            tool: 'google_group', selection: 'discard-me',
            sources: [{ tool: 'ga4', resources: [{ name: 'Store', id: 'properties/1' }] }],
        }} />);
        fireEvent.change(screen.getByLabelText('GA4 property'), { target: { value: 'properties/1' } });
        click('Cancel');
        expect(screen.getByRole('button', { name: 'Save selected sources' })).toBeDisabled();
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.group.cancel/one', { selection: 'discard-me' }, expect.anything());
        rerender(<Workspace {...props} tools={tools} />);
        act(() => post.mock.calls[0][2].onSuccess());
        expect(screen.getByRole('button', { name: 'Choose Google sources' })).toBeEnabled();
        expect(screen.queryByLabelText('GA4 property')).toBeNull();
    });

    it('offers business connections without agents and saves the chosen Google property privately', () => {
        const tools = [source('ga4', 'Google Analytics', unshared), source('hubspot', 'HubSpot', { ...unshared, oauth: true })];
        const config = { ...props, hires: [], tools };
        const { rerender } = render(<Workspace {...config} />);
        expect(screen.getByText(/Connect sources now, even without active agents/)).toBeVisible();
        expect(screen.queryByText('View reports')).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        click('Connect HubSpot');
        expect(post).toHaveBeenCalledWith('/agents.hubspot.start/one', { recipientIds: [] }, expect.anything());
        click('Choose access for Google Analytics');
        expect(post).toHaveBeenCalledWith('/agents.google.start/one,ga4', { recipientIds: [] }, expect.anything());
        rerender(<Workspace {...config} choices={{ selection: 'chosen', tool: 'ga4', resources: [{ id: 'properties/1', name: 'Store' }] }} />);
        expect(screen.getByLabelText('GA4 property')).toHaveAccessibleDescription('We’ll check the property against https://example.org when you save.');
        expect(screen.getByText(/Save this resource to your business/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Save connection' })).toBeDisabled();
        fireEvent.change(screen.getByLabelText('GA4 property'), { target: { value: 'properties/1' } });
        click('Save connection');
        expect(post).toHaveBeenCalledWith('/agents.google.select/one,ga4', { selection: 'chosen', resource_id: 'properties/1' });
    });

    it('lets an owner with only paused agents connect Clarity and does not offer to run or share it', () => {
        const paused = { ...hire, status: 'paused' };
        const clarity = source('clarity', 'Microsoft Clarity', unshared);
        const gtm = source('gtm', 'Tag Manager', {
            ...unshared, connected: true, current: true, resource: 'Site', hasRecipients: true, sharedWith: ['Tag Manager (paused)'],
        });
        const { rerender } = render(<Workspace {...props} hires={[paused]} tools={[clarity, gtm]} />);
        expect(screen.getByText('Shared with Tag Manager (paused)')).toBeVisible();
        expect(screen.getByText(/Updating this connection will remove access for Tag Manager/)).toBeVisible();
        click('Connect Microsoft Clarity');
        fireEvent.change(screen.getByLabelText('Project API token'), { target: { value: 'test-only' } });
        click('Save connection');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,clarity', { consent: true, recipientIds: [], tool_token: 'test-only' });
        rerender(<Workspace {...props} hires={[paused]} tools={[{ ...clarity, connected: true, current: true, connection: 'grant', resource: 'Store' }, gtm]} />);
        expect(screen.getByText('Saved to this business. No agent access.')).toBeVisible();
        expect(screen.queryByText('Refresh now')).toBeNull();
        expect(screen.queryByText('Share with agents')).toBeNull();
        expect(screen.getByRole('button', { name: 'Remove Microsoft Clarity' })).toBeEnabled();
    });

    it('uses a saved connection only after the owner confirms newly eligible recipients', () => {
        const analytics = source('ga4', 'Analytics', {
            ...expanded, resource: 'Store', connected: true, current: false, connection: 'first', sharedWith: [], canRefresh: false,
        });
        render(<Workspace {...props} tools={[analytics]} />);
        expect(screen.getByText('Share read-only data with Reporting Analyst')).toBeVisible();
        expect(post).not.toHaveBeenCalled();
        click('Share Analytics with agents');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.authorize/one,ga4', {
            connection: 'first', consent: true, recipientIds: ['reporting'],
        }, expect.anything());
        act(() => {
            const options = post.mock.calls[0][2];
            options.onError({ connection: 'Review this connection again.' });
            options.onFinish();
        });
        expect(screen.getByRole('alert')).toHaveTextContent('Review this connection again.');
    });

    it('requires explicit expanded consent to share saved data with an additional agent', () => {
        const analytics = source('ga4', 'Analytics', {
            ...expanded, resource: 'Store', connected: true, current: true, connection: 'first', sharedWith: ['Reporting Analyst'],
        });
        render(<Workspace {...props} tools={[analytics]} />);
        click('Manage tool access');
        expect(screen.queryByText('Share with agents')).toBeNull();
        fireEvent.click(scope('Analytics'));
        fireEvent.change(screen.getByLabelText(/Conversion funnel/), { target: { value: 'shop' } });
        expect(screen.getByText('Share read-only data with Reporting Analyst · SEO Auditor')).toBeVisible();
        click('Share Analytics with agents');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.authorize/one,ga4', {
            connection: 'first', consent: true, insights: true, insightIds: expanded.insightIds, funnel: 'shop',
        }, expect.anything());
    });

    it('does not require expanded access to save prelinked ad accounts without recipients', () => {
        const googleAds = source('google_ads', 'Google Ads', { ...unshared, connected: true, current: true, resource: 'Store', account: '999' });
        const microsoft = source('microsoft_ads', 'Microsoft Advertising', { ...unshared, account: '123:456' });
        render(<Workspace {...props} hires={[]} tools={[googleAds, microsoft]} />);
        expect(screen.queryByText('Refresh now')).toBeNull();
        click('Connect Microsoft Advertising');
        click('Save connection');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,microsoft_ads', {
            account: '123:456', consent: true, recipientIds: [],
        });
    });

    it('offers an optional aggregate funnel even without a conversion manager', () => {
        render(<Workspace {...props} tools={[source('ga4', 'Analytics', { ...expanded, resource: 'Store', current: true })]} />);
        click('Manage tool access');
        expect(scope('Analytics')).not.toBeChecked();
        expect(screen.queryByLabelText(/Conversion funnel/)).toBeNull();
        fireEvent.click(scope('Analytics'));
        expect(screen.getByText('Also share with SEO Auditor')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Refresh Analytics' })).toBeNull();
        const select = screen.getByLabelText(/Conversion funnel/);
        expect(select).toHaveValue('');
        expect(Array.from(select.options, (item) => item.value)).toEqual(['', 'lead', 'shop', 'signup']);
        fireEvent.change(select, { target: { value: 'shop' } });
        expect(post).not.toHaveBeenCalled();
        click('Choose access for Analytics');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.start/one,ga4', {
            insights: true, insightIds: expanded.insightIds, funnel: 'shop',
        }, expect.anything());
    });

    it('shows the exact approved agents and funnel when choosing a Google property', () => {
        render(<Workspace {...props} tools={[source('ga4', 'Analytics', expanded)]} choices={{
            selection: 'once', tool: 'ga4', insights: true, funnel: 'lead', resources: [{ id: 'properties/1', name: 'City Cycles' }],
        }} />);
        expect(screen.getByText('Reporting Analyst · SEO Auditor')).toBeInTheDocument();
        expect(screen.getByText(/Visit → Form start → Submit/)).toBeInTheDocument();
        expect(screen.queryByLabelText(/Expanded read-only insights/)).toBeNull();
        fireEvent.change(screen.getByLabelText('GA4 property'), { target: { value: 'properties/1' } });
        click('Share read-only access');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.select/one,ga4', { selection: 'once', resource_id: 'properties/1' });
    });

    it('clears the selected funnel and extra recipients when an owner returns to standard access', () => {
        const analytics = source('ga4', 'Analytics', { ...expanded, insights: true, funnel: 'signup', current: true, resource: 'Store' });
        render(<Workspace {...props} tools={[analytics]} />);
        click('Manage tool access');
        expect(screen.getByLabelText(/Conversion funnel/)).toHaveValue('signup');
        fireEvent.click(scope('Analytics'));
        expect(screen.queryByLabelText(/Conversion funnel/)).toBeNull();
        click('Choose access for Analytics');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.start/one,ga4', {}, expect.anything());
    });

    it('never shows extra agents as authorised during a standard Google selection', () => {
        render(<Workspace {...props} tools={[source('ga4', 'Analytics', expanded)]} choices={{
            selection: 'once', tool: 'ga4', insights: false, resources: [{ id: 'properties/1', name: 'City Cycles' }],
        }} />);
        const form = screen.getByLabelText('GA4 property').closest('form');
        expect(form).toHaveTextContent('Reporting Analyst');
        expect(form).not.toHaveTextContent('SEO Auditor');
    });

    it.each([
        ['gtm', 'Choose access for GTM', '/agents.google.start/one,gtm', 'GTM'],
        ['search_console', 'Choose access for Search Console', '/agents.google.start/one,search_console', 'Search Console'],
        ['hubspot', 'Connect HubSpot', '/agents.hubspot.start/one', 'HubSpot'],
    ])('can save %s unshared or explicitly grant expanded access', (key, action, url, name) => {
        render(<Workspace {...props} tools={[source(key, name, { ...expanded, agents: [], recipientIds: [], insightIds: ['abc'], oauth: true })]} />);
        expect(screen.getByRole('button', { name: action })).toBeEnabled();
        expect(screen.getByText('Share with SEO Auditor')).toBeInTheDocument();
        click(action);
        expect(post).toHaveBeenCalledExactlyOnceWith(url, { recipientIds: [] }, expect.anything());
        act(() => post.mock.calls[0][2].onFinish());
        post.mockClear();
        fireEvent.click(scope(name));
        click(action);
        expect(post).toHaveBeenCalledExactlyOnceWith(url, { insights: true, insightIds: ['abc'] }, expect.anything());
    });

    it('binds a Clarity import to the listed agents and requires a new approval if they change', () => {
        const tool = source('clarity', 'Clarity', { ...expanded, reason: 'Read aggregate session counts from the past 72 hours.' });
        const { rerender } = render(<Workspace {...props} tools={[tool]} />);
        expect(screen.getByText(/aggregate session counts from the past 72 hours/)).toBeVisible();
        expect(screen.getByText(/Recordings and heatmaps stay in Clarity/)).toHaveTextContent(/covers the entire project/);
        fireEvent.click(scope('Clarity'));
        click('Connect Clarity');
        expect(scope('Clarity')).toBeDisabled();
        expect(screen.getByText('Share read-only data with Reporting Analyst · SEO Auditor')).toBeInTheDocument();
        rerender(<Workspace {...props} tools={[{ ...tool, insightAgents: ['Tag Manager'], insightIds: ['reporting', 'tag'] }]} />);
        expect(scope('Clarity')).not.toBeChecked();
        expect(screen.queryByLabelText('Project API token')).toBeNull();
        fireEvent.click(scope('Clarity'));
        click('Connect Clarity');
        expect(screen.getByText('Share read-only data with Reporting Analyst · Tag Manager')).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Project API token'), { target: { value: 'test-only' } });
        click('Allow read-only import');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,clarity', {
            consent: true, tool_token: 'test-only', insights: true, insightIds: ['reporting', 'tag'],
        });
    });

    it('requires expanded permission on both managed ad accounts and keeps budget pacing off while both are connected', () => {
        const approved = { insights: true, current: true, resource: 'Store account' };
        const googleAds = source('google_ads', 'Google Ads', { ...approved, account: '999', insightIds: ['reporting'] });
        const microsoft = source('microsoft_ads', 'Microsoft Advertising', { account: '123:456', insightIds: ['reporting'] });
        const budget = source('budget', 'Daily target');
        const { rerender } = render(<Workspace {...props} tools={[googleAds, microsoft, budget]} />);
        click('Manage tool access');
        expect(scope('Google Ads')).toBeChecked();
        expect(screen.getByRole('button', { name: 'Connect Microsoft Advertising' })).toBeDisabled();
        expect(screen.getByText(/Reports keep providers separate/)).toBeInTheDocument();
        fireEvent.click(scope('Microsoft Advertising'));
        click('Connect Microsoft Advertising');
        expect(post).not.toHaveBeenCalled();
        click('Allow read-only import');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,microsoft_ads', {
            account: '123:456', consent: true, insights: true, insightIds: ['reporting'],
        });
        rerender(<Workspace {...props} tools={[googleAds, { ...microsoft, ...approved }, budget]} />);
        expect(scope('Google Ads')).toBeDisabled();
        expect(scope('Microsoft Advertising')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Set target Daily target' })).toBeNull();
        expect(screen.getByText(/Budget pacing requires one connected ad account/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Remove Google Ads' })).toBeEnabled();
    });

    it('privately compares the selected HubSpot account for the displayed dates and clears results on change', async () => {
        const tool = source('hubspot', 'HubSpot', {
            connected: true, current: true, resource: 'HubSpot deals', connection: 'saved', comparison: { start: '2026-12-01', end: '2026-12-07' },
        });
        const { rerender } = render(<Workspace {...props} tools={[tool]} />);
        click('Manage tool access');
        fireEvent.click(screen.getByText('Check HubSpot deal count'));
        expect(screen.getByText(/In this HubSpot account/)).toHaveTextContent('2026-12-01 to 2026-12-07 (Australia/Sydney)');
        const expected = screen.getByLabelText('Won deals in HubSpot');
        expect(screen.getByRole('button', { name: 'Compare count' })).toBeDisabled();
        fireEvent.change(expected, { target: { value: '0' } });
        fetchJson.mockResolvedValueOnce({ actual: 0, difference: 0 });
        click('Compare count');
        expect(await screen.findByText(/Both show 0 won deals/)).toBeVisible();
        expect(fetchJson).toHaveBeenCalledExactlyOnceWith('/agents.hubspot.compare/one', {
            method: 'POST', json: { expected: '0', connection: 'saved', end: '2026-12-07', timezone: 'Australia/Sydney' },
        });
        fireEvent.change(expected, { target: { value: '8' } });
        expect(screen.queryByText(/Both show/)).toBeNull();
        fetchJson.mockResolvedValueOnce({ actual: 6, difference: -2 });
        click('Compare count');
        expect(await screen.findByText(/6 deals .*2 fewer/)).toBeVisible();
        rerender(<Workspace {...props} tools={[{ ...tool, connection: 'other' }]} />);
        expect(screen.queryByText(/2 fewer/)).toBeNull();
        rerender(<Workspace {...props} tools={[{ ...tool, connection: null }]} />);
        expect(screen.queryByText('Check HubSpot deal count')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('imports through HubSpot OAuth when enabled and leaves CSV entry collapsed', () => {
        render(<Workspace {...props} tools={[
            source('hubspot', 'HubSpot', { oauth: true }),
            source('performance', 'Ad performance export'),
            source('events', 'Bookings or CRM export'),
        ]} />);
        expect(screen.getByText('Manual inputs and exports').closest('details')).not.toHaveAttribute('open');
        expect(screen.queryByLabelText(/Private app token/)).toBeNull();
        click('Connect HubSpot');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.hubspot.start/one', { recipientIds: ['reporting'] }, expect.anything());
    });

    it.each([
        ['clarity', 'Microsoft Clarity', 'Project API token'],
        ['hubspot', 'HubSpot', 'Private app token'],
    ])('uses the direct read-only API for %s only after confirmation', (key, name, label) => {
        render(<Workspace {...props} tools={[source(key, name)]} />);
        click('Connect ' + name);
        const token = screen.getByLabelText(label);
        expect(token).toHaveAttribute('type', 'password');
        fireEvent.change(token, { target: { value: 'test-only' } });
        expect(post).not.toHaveBeenCalled();
        click('Allow read-only import');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,' + key, { consent: true, recipientIds: ['reporting'], tool_token: 'test-only' });
    });

    it('clears an open confirmation when a new agent would receive the data', () => {
        const hubspot = source('hubspot', 'HubSpot');
        const { rerender } = render(<Workspace {...props} tools={[hubspot]} />);
        click('Connect HubSpot');
        fireEvent.change(screen.getByLabelText('Private app token'), { target: { value: 'test-only' } });
        rerender(<Workspace {...props} tools={[{
            ...hubspot, agents: ['Reporting Analyst', 'Conversion Manager'], recipientIds: ['reporting', 'conversion'],
        }]} />);
        expect(screen.queryByLabelText('Private app token')).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it.each([
        ['google_ads', 'Google Ads', 'Google', 'Google Ads Read-only user'],
        ['microsoft_ads', 'Microsoft Advertising', 'Microsoft', 'Microsoft Advertising Viewer'],
    ])('explains provider permissions and lets owners choose one %s account without a manager', (key, name, provider, role) => {
        const tools = [source(key, name, { ...expanded, directAvailable: true, account: null })];
        const { rerender } = render(<Workspace {...props} tools={tools} />);
        expect(screen.getByText('Read-only reporting')).toBeVisible();
        expect(screen.queryByText('Read-only access')).toBeNull();
        const signIn = screen.getByRole('button', { name: 'Sign in with ' + provider });
        expect(signIn).toHaveAccessibleDescription(/may grant edit permissions.*only lists accounts and reads reports/);
        expect(signIn).toHaveAccessibleDescription(expect.stringContaining(role));
        expect(scope(name)).not.toBeChecked();
        expect(screen.getByText('Reporting Analyst')).toBeVisible();
        fireEvent.click(signIn);
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.ads.start/one,' + key, { consent: true, recipientIds: ['reporting'] }, expect.anything());
        rerender(<Workspace {...props} tools={tools} choices={{ selection: 'once', tool: key, insights: false,
            resources: [{ id: 'store', name: 'City Cycles · store' }, { id: 'shop', name: 'River Cycles · shop' }],
        }} />);
        const select = screen.getByLabelText(name + ' account');
        expect(select).toHaveValue('');
        expect(screen.getByRole('option', { name: 'River Cycles · shop' })).toBeInTheDocument();
        expect(select.closest('form')).toHaveTextContent('Share reports with Reporting Analyst');
        expect(select.closest('form')).not.toHaveTextContent(/Google grants read access|SEO Auditor/);
        expect(screen.getByRole('button', { name: 'Share reports' })).toBeDisabled();
        expect(screen.queryByLabelText(/Expanded read-only insights/)).toBeNull();
        fireEvent.change(select, { target: { value: 'shop' } });
        click('Share reports');
        expect(post).toHaveBeenLastCalledWith('/agents.ads.select/one,' + key, { selection: 'once', resource_id: 'shop' });
    });

    it('lets owners save a direct Microsoft connection privately before any agent is assigned', () => {
        const tools = [source('microsoft_ads', 'Microsoft Advertising', { ...unshared, directAvailable: true })];
        const config = { ...props, tools, hires: [] };
        const { rerender } = render(<Workspace {...config} />);
        expect(screen.getByText(/without sharing it with any agents/)).toBeVisible();
        expect(screen.queryByRole('checkbox')).toBeNull();
        click('Sign in with Microsoft');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.ads.start/one,microsoft_ads', { consent: true, recipientIds: [] }, expect.anything());
        rerender(<Workspace {...config} choices={{ selection: 'once', tool: 'microsoft_ads', resources: [{ id: '123:456', name: 'City Cycles' }] }} />);
        expect(screen.getByText(/No agents will have access/)).toBeVisible();
        fireEvent.change(screen.getByLabelText('Microsoft Advertising account'), { target: { value: '123:456' } });
        click('Save connection');
        expect(post).toHaveBeenLastCalledWith('/agents.ads.select/one,microsoft_ads', { selection: 'once', resource_id: '123:456' });
    });

    it('only includes expanded recipients after opt-in and keeps direct account replacement explicit', () => {
        const tools = [source('google_ads', 'Google Ads', { ...expanded, direct: true, directAvailable: true, connected: true,
            current: true, resource: 'Old store', sharedWith: ['Reporting Analyst'], connection: 'grant',
        })];
        const { rerender } = render(<Workspace {...props} tools={tools} />);
        click('Manage tool access');
        expect(screen.getByText('Connected directly · Old store')).toBeVisible();
        fireEvent.click(scope('Google Ads'));
        expect(screen.getByText('Share read-only data with Reporting Analyst · SEO Auditor')).toBeVisible();
        click('Reconnect with Google');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.ads.start/one,google_ads', {
            consent: true, insights: true, insightIds: expanded.insightIds,
        }, expect.anything());
        rerender(<Workspace {...props} tools={tools} choices={{ selection: 'once', tool: 'google_ads', insights: true,
            resources: [{ id: 'new', name: 'New store' }],
        }} />);
        expect(screen.getByText('Share reports with Reporting Analyst · SEO Auditor')).toBeVisible();
        expect(screen.getByText(/Saving replaces your existing Google Ads connection/)).toBeVisible();
    });

    it('explains how to share both ad platforms and requires confirmation on each one', () => {
        const googleAds = source('google_ads', 'Google Ads', { ...expanded, direct: true, directAvailable: true,
            current: true, resource: 'Old store', sharedWith: ['Reporting Analyst'], connection: 'grant',
        });
        const microsoft = source('microsoft_ads', 'Microsoft Advertising', { ...expanded, directAvailable: true });
        const { rerender } = render(<Workspace {...props} tools={[googleAds, microsoft]} />);
        click('Manage tool access');
        expect(screen.getByText(/To use both, turn on Expanded read-only insights for Google Ads/)).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Sign in with Microsoft' })).toBeNull();
        fireEvent.click(scope('Google Ads'));
        click('Share Google Ads with agents');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.authorize/one,google_ads', {
            connection: 'grant', consent: true, insights: true, insightIds: expanded.insightIds,
        }, expect.anything());
        rerender(<Workspace {...props} tools={[{ ...googleAds, insights: true }, microsoft]} />);
        expect(screen.getByText(/To share both ad accounts/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Sign in with Microsoft' })).toBeDisabled();
        fireEvent.click(scope('Microsoft Advertising'));
        click('Sign in with Microsoft');
        expect(post).toHaveBeenLastCalledWith('/agents.ads.start/one,microsoft_ads', {
            consent: true, insights: true, insightIds: expanded.insightIds,
        }, expect.anything());
    });

    const portalAnalytics = source('ga4', 'Analytics', {
        connected: true, current: true, connection: 'grant', resource: 'Portal', onboardingReviewer: 'conversion',
        agents: ['Reporting Analyst', 'Conversion Manager'], recipientIds: ['reporting', 'conversion'],
        insightAgents: ['SEO Auditor'], insightIds: ['reporting', 'conversion', 'abc'],
    });
    const onboarding = () => screen.queryByRole('checkbox', { name: /Include SiteToSpend onboarding/ });

    it('shares only the onboarding sequence with Conversion Manager using standard access and allows withdrawal', () => {
        const { rerender } = render(<Workspace {...props} tools={[portalAnalytics]} />);
        click('Manage tool access');
        expect(onboarding()).not.toBeChecked();
        expect(onboarding()).toHaveAccessibleDescription(/active users who opted into analytics.*Several users can belong to one business/);
        fireEvent.click(screen.getByText('View the four onboarding events'));
        for (const step of ['invitation_accepted', 'business_setup_complete', 'source_connected', 'report_viewed']) {
            expect(screen.getByText(step)).toBeVisible();
        }
        fireEvent.click(onboarding());
        expect(scope('Analytics')).not.toBeChecked();
        expect(post).not.toHaveBeenCalled();
        click('Share Analytics with agents');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.authorize/one,ga4', {
            connection: 'grant', consent: true, recipientIds: ['reporting', 'conversion'], onboardingFunnelFor: 'conversion',
        }, expect.anything());
        rerender(<Workspace {...props} tools={[{ ...portalAnalytics, connection: 'approved', onboardingFunnel: true }]} />);
        expect(onboarding()).toBeChecked();
        fireEvent.click(onboarding());
        click('Share Analytics with agents');
        expect(post).toHaveBeenLastCalledWith('/agents.tools.authorize/one,ga4', {
            connection: 'approved', consent: true, recipientIds: ['reporting', 'conversion'],
        }, expect.anything());
    });

    it('allows expanded totals and onboarding together only after clearing any other funnel', () => {
        const analytics = { ...portalAnalytics, insights: true, funnel: 'signup' };
        render(<Workspace {...props} tools={[analytics]} />);
        click('Manage tool access');
        expect(onboarding()).toBeDisabled();
        expect(screen.getByText(/Select “No funnel analysis”/)).toBeVisible();
        fireEvent.change(screen.getByLabelText(/Conversion funnel/), { target: { value: '' } });
        fireEvent.click(onboarding());
        expect(screen.queryByLabelText(/Conversion funnel/)).toBeNull();
        expect(screen.getByText(/Clear SiteToSpend onboarding/)).toBeVisible();
        click('Share Analytics with agents');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.authorize/one,ga4', {
            connection: 'grant', consent: true, insights: true, insightIds: analytics.insightIds, onboardingFunnelFor: 'conversion',
        }, expect.anything());
    });

    it('requires a saved connection owned by the viewer and a current reviewer, and omits onboarding on reconnect', () => {
        const analytics = { ...portalAnalytics, onboardingFunnel: true };
        const { rerender } = render(<Workspace {...props} tools={[{ ...analytics, connection: null }]} />);
        click('Manage tool access');
        expect(onboarding()).toBeNull();
        rerender(<Workspace {...props} tools={[{ ...analytics, onboardingReviewer: null }]} />);
        expect(onboarding()).toBeNull();
        rerender(<Workspace {...props} tools={[analytics]} />);
        expect(onboarding()).toBeChecked();
        click('Choose access for Analytics');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.google.start/one,ga4', {}, expect.anything());
    });

    it('only opts the selected Paid Media Manager into campaign review on a saved direct Google Ads connection', () => {
        const ad = source('google_ads', 'Google Ads', {
            connected: true, current: true, connection: 'grant', directAvailable: true, direct: true, resource: 'Store',
            agents: ['Paid Media Manager'], recipientIds: ['paid'], campaignReviewer: 'paid',
        });
        const { rerender } = render(<Workspace {...props} tools={[ad]} />);
        click('Manage tool access');
        const checkbox = () => screen.getByRole('checkbox', { name: /Include campaign review/ });
        expect(checkbox()).not.toBeChecked();
        fireEvent.click(checkbox());
        expect(post).not.toHaveBeenCalled();
        click('Share Google Ads with agents');
        expect(post).toHaveBeenLastCalledWith('/agents.tools.authorize/one,google_ads', {
            connection: 'grant', consent: true, recipientIds: ['paid'], campaignReviewFor: 'paid',
        }, expect.anything());
        rerender(<Workspace {...props} tools={[{ ...ad, connection: 'approved', campaignReview: true }]} />);
        expect(checkbox()).toBeChecked();
        fireEvent.click(checkbox());
        click('Share Google Ads with agents');
        expect(post).toHaveBeenLastCalledWith('/agents.tools.authorize/one,google_ads', {
            connection: 'approved', consent: true, recipientIds: ['paid'],
        }, expect.anything());
        rerender(<Workspace {...props} tools={[{ ...ad, direct: false }]} />);
        expect(screen.queryByRole('checkbox', { name: /Include campaign review/ })).not.toBeInTheDocument();
    });

    it('shows the ad sign-in error even if another source is already connected', () => {
        usePage.mockReturnValue({ props: { errors: { ads_access: 'No advertising accounts found.' } } });
        try {
            render(<Workspace {...props} tools={[
                source('ga4', 'Analytics', { resource: 'Store', current: true }),
                source('google_ads', 'Google Ads', { directAvailable: true }),
            ]} />);
            expect(screen.getByRole('alert')).toHaveTextContent('No advertising accounts found.');
            expect(screen.getByRole('button', { name: 'Sign in with Google' })).toBeEnabled();
        } finally {
            usePage.mockReset();
        }
    });

    it('retains the linked managed account as an optional alternative to ad sign-in', () => {
        render(<Workspace {...props} tools={[source('google_ads', 'Google Ads', { directAvailable: true, account: '999' })]} />);
        expect(screen.getByRole('button', { name: 'Sign in with Google' })).toBeEnabled();
        click('Use managed account 999');
        expect(screen.getByText(/Google Ads account 999/)).toBeVisible();
        expect(post).not.toHaveBeenCalled();
        click('Allow read-only import');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,google_ads', { account: '999', consent: true, recipientIds: ['reporting'] });
    });

    it('explains unavailable ad sign-in and only offers verified managed accounts when direct access is disabled', () => {
        render(<Workspace {...props} tools={[
            source('microsoft_ads', 'Microsoft Advertising', { directAvailable: false, account: '123:456' }),
            source('google_ads', 'Google Ads', { directAvailable: false, ...expanded }),
        ]} />);
        expect(screen.queryByRole('button', { name: 'Connect Google Ads' })).toBeNull();
        expect(screen.queryByRole('button', { name: /Sign in with/ })).toBeNull();
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(screen.getByText(/Direct sign-in for Google Ads is unavailable/)).toBeInTheDocument();
        click('Connect Microsoft Advertising');
        expect(screen.getByText(/Microsoft Advertising account 123:456/)).toBeInTheDocument();
        expect(screen.queryByRole('textbox')).toBeNull();
        expect(post).not.toHaveBeenCalled();
        click('Allow read-only import');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,microsoft_ads', { account: '123:456', consent: true, recipientIds: ['reporting'] });
    });

    it('refreshes standard access without resending a grant or allowing two ad imports', () => {
        render(<Workspace {...props} tools={[
            source('microsoft_ads', 'Microsoft Advertising', { account: '123:456', ...expanded }),
            source('google_ads', 'Google Ads', { account: '999', resource: 'Store account', current: true, ...expanded }),
            source('performance', 'Ad performance export', { resource: 'Daily performance', current: true }),
        ]} />);
        click('Manage tool access');
        expect(screen.queryByRole('button', { name: 'Connect Microsoft Advertising' })).toBeNull();
        expect(screen.getByText(/Remove Google Ads first/)).toBeInTheDocument();
        expect(screen.getByText(/Agents use Google Ads for ad performance/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Update Ad performance export' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Remove Ad performance export' })).toBeInTheDocument();
        click('Refresh Google Ads');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.refresh/one,google_ads', {}, expect.objectContaining({ preserveScroll: true }));
        expect(screen.queryByRole('button', { name: 'Refresh Google Ads' })).toBeNull();
        act(() => {
            const options = post.mock.calls[0][2];
            options.onError({ refresh: 'No eligible agents.' });
            options.onFinish();
        });
        expect(screen.getByRole('alert')).toHaveTextContent('No eligible agents.');
    });

    it('explains discovery and shows shared terms before the owner chooses a competitor to compare', async () => {
        const url = 'https://rival.example.org/repairs';
        fetchJson.mockResolvedValueOnce({ competitors: [
            { name: 'Rival Cycles', url, matches: ['Bicycle', 'repairs'] },
            { name: 'City Bikes', url: 'https://city.example.org/', matches: [] },
        ] });
        render(<Workspace {...props} tools={[source('competitor', 'Competitor website')]} />);
        expect(screen.getByText(/your domain, offer and location from your public website/)).toHaveTextContent('AI provider');
        expect(fetchJson).not.toHaveBeenCalled();
        click('Find competitors');
        expect(screen.getByRole('status')).toHaveTextContent('Checking possible competitors');
        expect(fetchJson).toHaveBeenCalledExactlyOnceWith('/agents.import.competitors/one', { method: 'POST' });
        expect(await screen.findByText(url)).toBeInTheDocument();
        expect(screen.getByRole('group', { name: /Choose a possible competitor/ })).toBeInTheDocument();
        const rival = screen.getByRole('button', { name: /Rival Cycles/ });
        expect(rival).toHaveTextContent('Shared terms · Bicycle · repairs');
        expect(screen.getByRole('button', { name: /City Bikes/ })).not.toHaveTextContent('Shared terms');
        expect(screen.getByRole('button', { name: 'Compare this page' })).toBeDisabled();
        fireEvent.click(rival);
        expect(rival).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByLabelText('Competitor page')).toHaveValue(url);
        expect(post).not.toHaveBeenCalled();
        click('Compare this page');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,competitor', { competitor_url: url, consent: true, recipientIds: ['reporting'] });
    });

    it('keeps manual entry available when no sites have matching terms', async () => {
        fetchJson.mockResolvedValueOnce({ competitors: [] });
        render(<Workspace {...props} tools={[source('competitor', 'Competitor website')]} />);
        click('Find competitors');
        expect(await screen.findByRole('alert')).toHaveTextContent(/No matching sites found/);
        click('Enter a URL');
        expect(screen.getByLabelText('Competitor page')).toHaveValue('');
        expect(post).not.toHaveBeenCalled();
    });

    it('lets the owner compare a known page without requesting AI suggestions', () => {
        render(<Workspace {...props} tools={[source('competitor', 'Competitor website')]} />);
        click('Enter a URL');
        const url = 'https://rival.example.org/bikes';
        fireEvent.change(screen.getByLabelText('Competitor page'), { target: { value: url } });
        click('Compare this page');
        expect(fetchJson).not.toHaveBeenCalled();
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,competitor', { competitor_url: url, consent: true, recipientIds: ['reporting'] });
    });

    it('imports a draft from the approved site and submits only the owner’s edited text', async () => {
        fetchJson.mockResolvedValueOnce({ brief: 'City Cycles' });
        render(<Workspace {...props} tools={[source('brief', 'Creative brief')]} />);
        click('Import from website');
        expect(fetchJson).toHaveBeenCalledExactlyOnceWith('/agents.import.brief/one', { method: 'POST' });
        const brief = await screen.findByLabelText('Brief and brand guidelines');
        expect(brief).toHaveValue('City Cycles');
        fireEvent.change(brief, { target: { value: 'City Cycles repairs' } });
        expect(post).not.toHaveBeenCalled();
        click('Approve brief and draft');
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.tools.share/one,brief', { brief: 'City Cycles repairs', consent: true, recipientIds: ['reporting'] });
    });

    it('keeps an unavailable website import recoverable without sharing', async () => {
        fetchJson.mockRejectedValueOnce({ body: { errors: { brief: ['No usable website text.'] } } });
        render(<Workspace {...props} tools={[source('brief', 'Creative brief')]} />);
        click('Import from website');
        expect(await screen.findByRole('alert')).toHaveTextContent('No usable website text.');
        click('Write a brief');
        expect(screen.getByLabelText('Brief and brand guidelines')).toHaveValue('');
        expect(post).not.toHaveBeenCalled();
    });
});

describe('first five customer milestones', () => {
    const pilot = {
        today: '2026-12-29', start: '2026-12-22', end: '2026-12-28', timezone: business.timezone, currency: 'AUD',
        history: [], version: 0, choices: [{ id: 'key', label: 'SEO Auditor · City Cycles', daily: false }],
        reviewers: [{ email: 'pat@example.org', name: 'Pat' }],
    };

    it('flags website mismatches in admin onboarding without offering to change owner permissions', () => {
        const status = {
            owner: 'accepted', baseline: 'waiting', agents: [{ uuid: 'seo', name: 'SEO Auditor', status: 'retry' }],
            sources: [{ name: 'Search Console', resource: 'example.net', person: 'Pat', active: true, recipients: [],
                website_check: { status: 'mismatch', message: 'Search Console covers example.net. This workspace uses example.org.',
                    recommendation: 'Choose a domain that covers the workspace URL.' } }],
        };
        render(<Operations businesses={[{ ...business, agent_invite_only: true }]} pilot={{ one: status }} />);
        fireEvent.click(screen.getByText('Check website connections'));
        const check = screen.getByRole('status', { name: 'Search Console website check' });
        expect(check).toHaveTextContent(status.sources[0].website_check.message);
        expect(check).toHaveTextContent(status.sources[0].website_check.recommendation);
        expect(screen.queryByRole('button', { name: /Change property/ })).toBeNull();
        expect(post).not.toHaveBeenCalled();
    });

    it('keeps technical progress separate from baseline acceptance and shows the owner who can repair missing dates', () => {
        const status = {
            owner: 'accepted', baseline: 'waiting', agents: [{ uuid: 'seo', name: 'SEO Auditor', status: 'reported' }],
            sources: [{ name: 'Google Ads', resource: 'New store', person: 'Pat', active: true, recipients: [{ uuid: 'ads', name: 'Paid Media Manager' }],
                health: { state: 'partial', coverage: { start: pilot.start, end: pilot.end, missing: ['2026-12-24'] } } }],
        };
        const props = { businesses: [{ ...business, agent_invite_only: true, users_count: 1, active_count: 1 }] };
        const { rerender } = render(<Operations {...props} pilot={{ one: status }} />);
        expect(screen.getByText('1 of 5 clients onboarded')).toBeInTheDocument();
        expect(screen.getByText('0 of 5 baselines accepted')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Check baseline evidence/ })).toHaveAttribute('href', '/admin.agents.show/one#pilot-brief');
        fireEvent.click(screen.getByText('Shared sources · 1'));
        expect(screen.getByText('Missing dates · 2026-12-24')).toBeInTheDocument();
        expect(screen.getByText('Owner · Pat')).toBeInTheDocument();
        rerender(<Operations {...props} pilot={{ one: { ...status, baseline: 'accepted' } }} />);
        expect(screen.getByText('1 of 5 baselines accepted')).toBeInTheDocument();
    });

    it('creates a separate brief in the operator workspace without expanding the invitation', () => {
        render(<Workspace business={business} enabled operator roles={[role]} hires={[hire]} pilotBrief={pilot} />);
        fireEvent.change(screen.getByLabelText('Agreed business outcome'), { target: { value: 'Check landing page' } });
        fireEvent.change(screen.getByLabelText('Review due'), { target: { value: '2026-12-31' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save pilot brief' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/admin.agents.brief/one', {
            version: 0, outcome: 'Check landing page', source: 'key', reviewer: 'pat@example.org', start: pilot.today, end: pilot.today, due: '2026-12-31',
        });
    });

    it('binds owner acceptance to the named report and next action, then removes it when corrected', () => {
        const props = { business, enabled: true, canApprove: true, hires: [hire] };
        const data = { ...pilot, version: 2, canAccept: true, details: { outcome: 'Check landing page', reviewer: 'Pat' },
            report: { uuid: 'specific-work', title: 'Initial findings', metrics: [], finished: '2026-12-29T01:00:00Z' } };
        const { rerender } = render(<Workspace {...props} pilotBrief={data} />);
        expect(screen.getByRole('button', { name: 'Accept baseline' })).toBeDisabled();
        fireEvent.change(screen.getByLabelText('First follow-up'), { target: { value: 'Review page title' } });
        fireEvent.change(screen.getByLabelText('Person responsible'), { target: { value: 'Pat' } });
        fireEvent.change(screen.getByLabelText('Follow-up due'), { target: { value: '2026-12-31' } });
        fireEvent.click(screen.getByLabelText(/I accept this report/));
        fireEvent.click(screen.getByRole('button', { name: 'Accept baseline' }));
        expect(post).toHaveBeenCalledExactlyOnceWith('/agents.baseline.accept/one', {
            version: 2, work: 'specific-work', action: 'Review page title', assignee: 'Pat', due: '2026-12-31', confirm: true,
        });
        rerender(<Workspace {...props} pilotBrief={{ ...data, canAccept: false, report: null, reason: 'Evidence changed.' }} />);
        expect(screen.queryByRole('button', { name: 'Accept baseline' })).toBeNull();
        expect(screen.getByText('Evidence changed.')).toBeInTheDocument();
    });
});
