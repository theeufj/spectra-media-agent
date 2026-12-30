import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router, usePage, usePoll } from '@inertiajs/react';
import Execution from '@/Pages/Agents/Execution';
import Workspace from '@/Pages/Agents/Workspace';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(), Head: () => null, usePage: vi.fn(() => ({ props: {} })), usePoll: vi.fn(),
}));

const business = { uuid: 'cycles', name: 'City Cycles', website: 'https://example.org' };
const channels = { google_ads: 'Google Ads campaign', wordpress: 'WordPress page', facebook: 'Facebook Page post', mailchimp: 'Mailchimp email' };
const review = {
    uuid: 'one', channel: 'wordpress', label: channels.wordpress, url: '/decide/one', status: 'review',
    created_at: '2026-12-27T01:00:00Z', expires_at: '2026-12-27T01:15:00Z',
    preview: { 'Current title': 'Services', 'New title': 'Bicycle repairs' },
};
const page = (props = {}) => <Execution business={business} channels={channels} previewUrl="/preview" draftsUrl="/drafts" workspaceUrl="/workspace" history={[]} {...props} />;
const json = (body, status = 200) => new globalThis.Response(JSON.stringify({ checked_at: review.created_at, ...body }), { status });
const drafts = { drafts: [{ id: 'd123', subject: 'Bike repairs', count: 17 }], limit: 25, more: false };
const button = (name) => screen.getByRole('button', { name });
const change = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const select = (channel) => change(/^Destination/, channel);

beforeEach(() => { vi.spyOn(router, 'post').mockImplementation(() => {}); });
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

describe('Owner live actions', () => {
    it('opens reports when an active agent runs from shared business feeds alone', () => {
        usePage.mockReturnValueOnce({props:{businessFeeds:{agents:[{uuid:'crm', shared:true}]}}});
        const hire = {uuid:'crm', role:'crm_lifecycle_manager', name:'CRM & Lifecycle Manager', status:'active', items:[]};
        render(<Workspace business={business} hires={[hire]} enabled canApprove tools={[]} />);
        expect(button('Manage tool access')).toBeVisible();
        expect(screen.getByRole('heading', {name:hire.name})).toBeVisible();
    });

    it('links the latest website-based brief directly to WordPress only when available', () => {
        const hire = {uuid:'assignment', role:'content_marketing_manager', ownerSetup:true, name:'Content Marketing Manager',
            status:'active', items:[{uuid:'work', status:'completed', action:'plan_content', report:{title:'Article brief'}}]};
        const workspace = props => <Workspace business={business} hires={[hire]} enabled canApprove tools={[]} executionUrl="/actions" {...props} />;
        const { rerender } = render(workspace());
        const link = () => screen.queryByRole('link', { name:'Review WordPress title and excerpt' });
        expect(screen.getByText(/WordPress previews require/)).toBeVisible();
        expect(link()).toBeNull();
        rerender(workspace({wordpressAvailable:true}));
        expect(link()).toHaveAttribute('href', '/actions?draft=work');
        rerender(workspace({wordpressAvailable:true, hires:[{...hire, items:[{uuid:'failed', status:'failed'}, ...hire.items]}]}));
        expect(link()).toBeNull();
    });

    it('selects WordPress without submitting or prefilling anything on a handoff', () => {
        render(page({pageDraft:{title:'Bicycle repairs'}, showPageDraft:true}));
        expect(screen.getByLabelText(/^Destination/)).toHaveValue('wordpress');
        expect(screen.getByLabelText('New page title')).toHaveValue('');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('prepares only the page fields explicitly picked from Content Marketing Manager', () => {
        const pageDraft = { title: 'Bicycle repairs', excerpt: 'Ask a mechanic about repairs.' };
        render(page({ pageDraft }));
        expect(screen.queryByText(pageDraft.excerpt)).toBeNull();
        select('wordpress');
        fireEvent.click(button('Use as page title'));
        expect(screen.getByLabelText('New page title')).toHaveValue(pageDraft.title);
        expect(screen.getByLabelText('New excerpt')).toHaveValue('');
        fireEvent.click(button('Use as excerpt'));
        expect(screen.getByLabelText('New excerpt')).toHaveValue(pageDraft.excerpt);
        expect(router.post).not.toHaveBeenCalled();
    });

    it('exposes the workspace link only in an enabled owner view with an eligible destination', () => {
        const workspace = (props = {}) => <Workspace business={business} hires={[]} enabled canApprove executionUrl="/actions" {...props} />;
        const { rerender } = render(workspace());
        const link = () => screen.queryByRole('link', { name: 'Live actions' });
        expect(link()).toHaveAttribute('href', '/actions');
        for (const props of [{ operator: true }, { canApprove: false }, { enabled: false }, { executionUrl: null }]) {
            rerender(workspace(props));
            expect(link()).toBeNull();
        }
    });

    it('clears previous channel fields and previews only the final destination without approval', async () => {
        vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(json(drafts));
        render(page());
        change(/^Campaign change/, 'ENABLED');
        change(/^Maximum acceptable/, '20');
        select('facebook');
        change('Post text', 'New opening hours');
        select('mailchimp');
        await screen.findByText(/Bike repairs · 17/);
        change(/^Mailchimp draft/, 'd123');
        select('google_ads');
        expect(screen.getByLabelText(/^Campaign change/)).toHaveValue('');
        expect(screen.queryByLabelText(/^Maximum acceptable/)).toBeNull();
        select('wordpress');
        change('New page title', 'Bike repairs');
        expect(screen.getByLabelText('New excerpt')).not.toBeRequired();
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Preview only'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'wordpress', input: { title: 'Bike repairs' }, task: null,
        }, expect.anything());
    });

    it('shows bound Mailchimp drafts and only previews an explicit selection', async () => {
        const get = vi.spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(json({ ...drafts, more: true }))
            .mockResolvedValueOnce(json({ ...drafts, drafts: [] }))
            .mockResolvedValueOnce(json(drafts));
        render(page());
        select('mailchimp');
        await screen.findByText(/Bike repairs · 17/);
        expect(get).toHaveBeenCalledWith('/drafts?page=1', expect.objectContaining({ cache: 'no-store' }));
        expect(button('Preview only')).toBeDisabled();
        change(/^Mailchimp draft/, 'd123');
        expect(button('Preview only')).toBeEnabled();
        fireEvent.click(button('Older drafts'));
        await screen.findByText(/No matching drafts/);
        expect(get).toHaveBeenCalledWith('/drafts?page=2', expect.anything());
        expect(button('Preview only')).toBeDisabled();
        fireEvent.click(button('Newer drafts'));
        await screen.findByText(/Bike repairs · 17/);
        expect(button('Preview only')).toBeDisabled();
        change(/^Mailchimp draft/, 'd123');
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Preview only'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'mailchimp', input: { campaign_id: 'd123' }, task: null,
        }, expect.anything());
    });

    it('reads delivery and engagement only when requested and drops old figures on errors', async () => {
        const get = vi.spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(json({ status: 'sending', sent: 5, count: 17 }))
            .mockResolvedValueOnce(json({ status: 'sent', sent: 17, hard: 1, soft: 0, clicks: 7, unsubscribed: 1, complaints: 0 }))
            .mockResolvedValueOnce(json({ message: 'private provider text' }, 404));
        render(page({ history: [{ ...review, status: 'succeeded', channel: 'mailchimp', label: channels.mailchimp, resultsUrl: '/receipt' }] }));
        expect(get).not.toHaveBeenCalled();
        fireEvent.click(button('Check email results'));
        await screen.findByText(/5 of 17 sent/);
        fireEvent.click(button('Refresh email results'));
        await screen.findByText('Unique clickers');
        expect(screen.getByText('7')).toBeInTheDocument();
        expect(screen.getByText('Not tracked')).toBeInTheDocument();
        fireEvent.click(button('Refresh email results'));
        expect(await screen.findByRole('alert')).toHaveTextContent('Could not read Mailchimp');
        expect(screen.queryByText('Unique clickers')).toBeNull();
        expect(screen.queryByText('private provider text')).toBeNull();
        expect(get.mock.calls.every(([url, init]) => url === '/receipt' && !init.method)).toBe(true);
        expect(router.post).not.toHaveBeenCalled();
    });

    it('links a recommendation to the preview and offers only destinations supplied for that task', () => {
        const context = { uuid: 'task', source: '/investigations/task', title: 'Repair shop visibility', status: 'completed' };
        render(page({ context, channels: { wordpress: channels.wordpress } }));
        expect(screen.getByRole('link', { name: 'Investigation' })).toHaveAttribute('href', context.source);
        expect(screen.getAllByRole('option')).toHaveLength(1);
        change('New excerpt', 'Book your next service.');
        fireEvent.click(button('Preview only'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'wordpress', input: { excerpt: 'Book your next service.' }, task: context.uuid,
        }, expect.anything());
    });

    it('lets the owner adapt a draft without submitting or approving it', () => {
        const context = { uuid: 'task', source: '/review', title: 'Repair shop visibility', step: 'search_snippet', status: 'completed',
            result: { evidence: ['Draft title — Repair shop', 'Draft description — Open daily'] } };
        render(page({ context, channels: { wordpress: channels.wordpress } }));
        fireEvent.click(button('Use as page title'));
        fireEvent.click(button('Use as excerpt'));
        expect(screen.getByLabelText('New page title')).toHaveValue('Repair shop');
        expect(screen.getByLabelText('New excerpt')).toHaveValue('Open daily');
        change('New page title', 'New shop');
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Preview only'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'wordpress', input: { title: 'New shop', excerpt: 'Open daily' }, task: 'task',
        }, expect.anything());
    });

    it('uses an approved test headline only as an editable post suggestion', () => {
        const context = { uuid: 'task', source: '/review', title: 'Headlines', step: 'test_headlines', status: 'completed',
            result: { evidence: ['A (Headline 1) “Repair shop”', 'B (Headline 2) “Book a repair”'] } };
        render(page({ context, channels: { facebook: channels.facebook } }));
        expect(screen.getByLabelText('Post text')).toHaveValue('');
        fireEvent.click(button('Use as post 2'));
        expect(screen.getByLabelText('Post text')).toHaveValue('Book a repair');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('checks one campaign on request and keeps a suggested reduction separate from owner permission', async () => {
        const week = {from:'2027-01-01', to:'2027-01-07', clicks:35, conversions:0, cost:'128.61'};
        const read = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(json({
            campaign:'Studio leads', budget:'50.00', currency:'AUD', timezone:'Australia/Sydney', status:'ENABLED',
            windows:{before:week, after:{...week, from:'2027-01-08', to:'2027-01-14'}},
            recommendation:'Check tracking.', suggest:'45.00',
        }));
        render(page({paid:{google_ads:{currency:'AUD', budget_limit:'60.00', performanceUrl:'/performance'}}}));
        expect(read).not.toHaveBeenCalled();
        fireEvent.click(button('Review the last two weeks'));
        await screen.findByText('Check tracking.');
        expect(read).toHaveBeenCalledWith('/performance', expect.objectContaining({cache: 'no-store'}));
        fireEvent.click(button('Use AUD 45.00 in the form'));
        expect(screen.getByLabelText(/^New daily/)).toHaveValue('45.00');
        expect(screen.getByLabelText(/^Maximum acceptable/)).toHaveValue('');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('only offers separately permitted adjustments and drops incompatible fields', () => {
        const { rerender } = render(page());
        expect(screen.queryByText('Change average daily budget')).toBeNull();
        rerender(page({paid: {google_ads: {currency: 'AUD', budget_limit: '100', bid_limit: '2', ad_group_id: '55'}}}));
        change(/^Campaign change/, 'BID');
        change(/^Default bid/, '1.22');
        change(/^Maximum acceptable/, '29');
        change(/^Campaign change/, 'BUDGET');
        expect(screen.queryByLabelText(/^Default bid/)).toBeNull();
        expect(screen.getByLabelText(/^Maximum acceptable/)).toHaveValue('');
        change(/^New daily/, '45.15');
        change(/^Maximum acceptable/, '50');
        change(/^Expected result/, 'Test delivery');
        fireEvent.click(button('Preview only'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'google_ads', input: {status:'BUDGET', daily_budget:'45.15', max_daily_budget:'50', hypothesis:'Test delivery'}, task:null,
        }, expect.anything());
    });

    it('brings current Search copy into a paused campaign without preauthorising spending or declarations', () => {
        const copy = {headlines:'Visit us\nOur offer\nBook today', descriptions:'Our first line\nOur second line'};
        render(page({channels: {google_search:'New Google Search campaign'}, paid: {google_search:{copy}}}));
        fireEvent.click(button('Use the latest copy from Ad Creative Producer'));
        expect(screen.getByLabelText(/^Headlines/)).toHaveValue(copy.headlines);
        expect(screen.getByLabelText(/^Descriptions/)).toHaveValue(copy.descriptions);
        expect(screen.getByLabelText(/^Average daily/)).toHaveValue('');
        expect(screen.getByRole('checkbox')).not.toBeChecked();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('requires the budget for enabling and drops it when switching back to pause', () => {
        render(page());
        change(/^Campaign change/, 'ENABLED');
        expect(screen.getByLabelText(/^Maximum acceptable/)).toBeRequired();
        change(/^Maximum acceptable/, '25.50');
        change(/^Campaign change/, 'PAUSED');
        fireEvent.click(button('Preview only'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', {
            channel: 'google_ads', input: { status: 'PAUSED' }, task: null,
        }, expect.anything());
    });

    it('discards a draft when permissions change and hides the form without an eligible destination', () => {
        const { rerender } = render(page({ channels: { facebook: channels.facebook } }));
        change('Post text', 'Do not publish');
        rerender(page({ channels: {} }));
        expect(screen.getByText(/No eligible destination/)).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Preview only' })).toBeNull();
        rerender(page({ channels: { facebook: channels.facebook } }));
        expect(screen.getByLabelText('Post text')).toHaveValue('');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('renders provider HTML as literal text, including links and remote tracking images', () => {
        const html = '<a href="https://example.org">Offer</a><img src="https://example.org/open"><script>bad()</script>';
        const { container } = render(page({ history: [{ ...review, channel: 'mailchimp', label: channels.mailchimp, preview: { HTML: html } }] }));
        expect(screen.getByText(html)).toBeVisible();
        expect(container.querySelector('article :is(a, img, iframe, script)')).toBeNull();
        expect(button('Send email')).toBeDisabled();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('requires confirmation for the exact review and locks both controls while approval is pending', () => {
        const { rerender } = render(page({ history: [review] }));
        const approve = () => button('Update published page');
        expect(approve()).toBeDisabled();
        fireEvent.click(approve());
        fireEvent.click(screen.getByRole('checkbox'));
        expect(approve()).toBeEnabled();
        rerender(page({ history: [{ ...review, uuid: 'two', url: '/decide/two' }] }));
        expect(approve()).toBeDisabled();
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('checkbox'));
        fireEvent.click(approve());
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/decide/two', { decision: 'approve', confirm: true }, expect.anything());
        act(() => { router.post.mock.calls[0][2].onStart(); });
        expect(approve()).toBeDisabled();
        expect(button('Cancel')).toBeDisabled();
    });

    it('shows the original receipt alongside verified recovery without offering replay', () => {
        render(page({ channels: {}, history: [{
            ...review, status: 'succeeded', receipt: { summary: 'Title updated', reference: 'Page 17' },
            recovery: { title: 'Rollback verified', detail: 'Previous values restored.', at: '2026-12-27T02:00:00Z' },
        }] }));
        expect(screen.getByText('Page 17')).toBeVisible();
        expect(screen.getByText('Rollback verified')).toBeVisible();
        expect(screen.getByText('Support reference · one')).toBeVisible();
        expect(screen.queryByRole('button')).toBeNull();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('allows cancellation while queued and never offers a retry when the outcome is unknown', () => {
        const { rerender } = render(page({ history: [{ ...review, status: 'queued' }] }));
        expect(usePoll).toHaveBeenCalledWith(5000, { only: ['history', 'channels', 'paid', 'landingEnabled'] });
        expect(screen.queryByRole('checkbox')).toBeNull();
        fireEvent.click(button('Cancel'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith(review.url, { decision: 'cancel', confirm: false }, expect.anything());
        rerender(page({ channels: {}, history: [{ ...review, status: 'unconfirmed' }] }));
        expect(screen.getByText(/Outcome unknown/)).toBeVisible();
        expect(screen.queryByRole('button')).toBeNull();
        expect(router.post).toHaveBeenCalledOnce();
    });
});
