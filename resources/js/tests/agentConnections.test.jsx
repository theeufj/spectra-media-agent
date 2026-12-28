import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import { fetchJson } from '@/utils/http';
import Workspace from '@/Pages/Agents/Workspace';
import Connections from '@/Pages/Agents/Connections';
import AuthorizeConnection from '@/Pages/Agents/AuthorizeConnection';

vi.mock('@/utils/http', () => ({ fetchJson: vi.fn() }));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(),
    Head: () => null,
    usePage: () => ({ props: { auth: { user: { email: 'owner@example.com' } } } }),
}));

const agents = ['SEO Auditor', 'Tag Manager', 'Conversion Manager', 'Reporting Analyst', 'Paid Media Manager', 'Competitor Analyst', 'Ad Creative Producer']
    .map((name, index) => ({ uuid: 'hire-' + index, name, status: index === 0 ? 'paused' : 'active', studio: index === 6 }));
const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org', agents };
const second = { uuid: 'two', name: 'River Park', agents: [{ ...agents[1], uuid: 'river-tag' }] };
const consent = {
    businesses: [business], action: '/authorize', client: 'Claude',
    redirectUri: 'https://claude.ai/api/mcp/auth_callback', requestId: 'unique-request',
};
const setup = { business, tokenUrl: '/tokens', workspaceUrl: '/workspace', endpoint: 'https://example.org/mcp', connections: [] };
const button = (name) => screen.getByRole('button', { name });
const click = (name) => fireEvent.click(button(name));
const allow = 'Allow read-only access';
const creative = () => screen.getByRole('checkbox', { name: 'Allow Creative Studio' });
const investigations = () => screen.getByRole('checkbox', { name: 'Allow Marketing Manager investigations' });

beforeEach(() => {
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'delete').mockImplementation(() => {});
    vi.spyOn(router, 'reload').mockImplementation(() => {});
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    fetchJson.mockReset();
    vi.unstubAllGlobals();
});

describe('Agent connections', () => {
    it('distinguishes real list checks from general activity and limits the private draft check to approved clients', () => {
        const entry = { client: 'Review app', uuid: 'one', agents: ['SEO Auditor'], created_at: '2026-12-01T00:00:00Z',
            last_used_at: '2026-12-04T00:00:00Z', type: 'token', testUrl: '/check/one' };
        const { rerender } = render(<Connections {...setup} connections={[entry]} />);
        fireEvent.click(screen.getByText('Check access in your AI app'));
        expect(screen.getByText(/No successful agent list recorded yet/)).toBeVisible();
        expect(screen.queryByText(/Preview a private draft shared/)).toBeNull();
        rerender(<Connections {...setup} connections={[{ ...entry, can_create: true, agents: ['Ad Creative Producer'], last_listed_at: '2026-12-03T00:00:00Z' }]} />);
        expect(screen.getByText(/Review app · Agent list verified/)).toBeVisible();
        expect(screen.getByText(/Preview a private draft shared/)).toBeVisible();
        expect(screen.getByText(/temporary connection to test revocation/)).toBeVisible();
    });

    it('suggests evidence-based questions for the agents actually approved on each connection', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const entry = { uuid: 'connection', agents: ['Conversion Manager', 'Paid Media Manager'], client: 'Claude', created_at: '2026-01-01' };
        render(<Connections {...setup} connections={[entry]} />);
        fireEvent.click(screen.getByText('Questions to ask your AI'));
        const select = screen.getByLabelText('Agent to ask about');
        expect([...select.options].map((option) => option.value)).toEqual(entry.agents);
        expect(screen.getByLabelText('Report question').value).toContain('Which funnel step lost the most users');
        fireEvent.change(select, { target: { value: 'Paid Media Manager' } });
        click('Copy question');
        expect(await screen.findByText('Prompt copied.')).toBeVisible();
        expect(writeText).toHaveBeenCalledWith(expect.stringContaining('by provider without adding them together'));
        expect(fetchJson).not.toHaveBeenCalled();
    });

    it('offers investigation prompts only for the approved connection and keeps saved report prompts available', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const entry = { uuid: 'one', agents: ['Conversion Manager'], client: 'Claude', created_at: '2026-01-01' };
        const connections = [entry, { ...entry, uuid: 'two', can_investigate: true, client: 'ChatGPT' }];
        render(<Connections {...setup} connections={connections} />);
        const readOnly = within(screen.getByRole('heading', { name: entry.client }).closest('li'));
        const enabled = within(screen.getByRole('heading', { name: 'ChatGPT' }).closest('li'));
        expect(readOnly.getByText('Read-only access')).toBeVisible();
        expect(enabled.getByText('Reports & investigations')).toBeVisible();
        fireEvent.click(readOnly.getByText('Questions to ask your AI'));
        fireEvent.click(enabled.getByText('Questions to ask your AI'));
        expect(readOnly.queryByLabelText('Investigation question')).toBeNull();
        expect(readOnly.getByLabelText('Report question').value).toContain('latest completed');
        const prompt = enabled.getByLabelText('Investigation question').value;
        expect(prompt).toContain('ask_marketing_manager');
        expect(prompt).toContain('owner review link');
        expect(prompt).toContain('get_marketing_investigation');
        expect(prompt).toContain('investigation_uuid');
        fireEvent.click(enabled.getByRole('button', { name: 'Copy question' }));
        expect(await enabled.findByText('Prompt copied.')).toBeVisible();
        expect(writeText).toHaveBeenCalledWith(prompt);
        fireEvent.change(enabled.getByLabelText('Agent to ask about'), { target: { value: 'Conversion Manager' } });
        expect(enabled.getByLabelText('Report question').value).not.toContain('ask_marketing_manager');
        expect(fetchJson).not.toHaveBeenCalled();
    });

    it('offers the private preview prompt only for a Studio connection', () => {
        const entry = { uuid: 'one', agents: ['Ad Creative Producer'], client: 'Claude', created_at: '2026-01-01' };
        const connections = [entry, { ...entry, uuid: 'two', can_create: true, client: 'ChatGPT' }];
        render(<Connections {...setup} connections={connections} />);
        const reports = within(screen.getByRole('heading', { name: entry.client }).closest('li'));
        const studio = within(screen.getByRole('heading', { name: 'ChatGPT' }).closest('li'));
        fireEvent.click(reports.getByText('Questions to ask your AI'));
        fireEvent.click(studio.getByText('Questions to ask your AI'));
        expect(reports.queryByLabelText('Creative Studio question')).toBeNull();
        expect(studio.getByText('Reports & Creative Studio')).toBeVisible();
        const prompt = studio.getByLabelText('Creative Studio question').value;
        expect(prompt).toContain('open_creative_studio');
        expect(prompt).toContain('Do not generate, share or publish');
        fireEvent.change(studio.getByLabelText('Agent to ask about'), { target: { value: 'Ad Creative Producer' } });
        expect(studio.getByLabelText('Report question').value).toContain('latest completed');
        expect(fetchJson).not.toHaveBeenCalled();
    });

    it('keeps the workspace link behind the owner controls and server-provided URL', () => {
        const props = { business, enabled: true, canApprove: true, hires: [{ ...agents[0], role: 'seo_auditor', items: [] }] };
        const link = () => screen.queryByRole('link', { name: 'Connect your AI' });
        const { rerender } = render(<Workspace {...props} />);
        expect(link()).toBeNull();
        rerender(<Workspace {...props} connectionsUrl="/connections" />);
        expect(link()).toHaveAttribute('href', '/connections');
        rerender(<Workspace {...props} connectionsUrl="/connections" canApprove={false} />);
        expect(link()).toBeNull();
    });

    it('offers one MCP URL and refresh for ChatGPT, Claude and other compatible clients', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        render(<Connections {...setup} />);
        expect(screen.getByRole('link', { name: business.name })).toHaveAttribute('href', '/workspace');
        click('ChatGPT');
        expect(screen.queryByRole('button', { name: 'Personal token' })).toBeNull();
        expect(screen.getByRole('link', { name: 'ChatGPT Plugins' })).toHaveAttribute('href', 'https://chatgpt.com/plugins');
        click('Choose another app');
        click('Claude');
        expect(screen.getByRole('link', { name: 'Claude Connectors' })).toHaveAttribute('href', 'https://claude.ai/customize/connectors');
        expect(screen.getByText('Automatic registration (DCR)')).toBeVisible();
        expect(screen.getByText('agents:read agents:investigate')).toBeVisible();
        expect(screen.getByText('agents:read agents:creative')).toBeVisible();
        expect(screen.getByText(/No connections to show/)).toBeVisible();
        click('Copy URL');
        expect(await screen.findByRole('status')).toHaveTextContent('Server URL copied');
        expect(writeText).toHaveBeenCalledWith(setup.endpoint);
        click('Refresh');
        expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['connections', 'business'] }));
    });

    it('selects the public URL for manual copying when clipboard access is unavailable', async () => {
        render(<Connections {...setup} />);
        click('Other apps');
        expect(screen.getByText(/Use a remote MCP connection over Streamable HTTP/)).toBeVisible();
        click('Copy URL');
        expect(await screen.findByRole('status')).toHaveTextContent('Copy the selected URL manually');
        const input = screen.getByLabelText('MCP server URL');
        expect(input).toHaveFocus();
        expect(input.value.slice(input.selectionStart, input.selectionEnd)).toBe(setup.endpoint);
    });

    it('keeps Studio and investigation grants separate for a personal token', async () => {
        fetchJson.mockResolvedValueOnce({ uuid: 'private', token: 'test-token', can_create: true, expires_at: '2027-01-31T00:00:00Z' });
        render(<Connections {...setup} />);
        click('Other apps');
        click('Personal token');
        fireEvent.change(screen.getByLabelText('Connection name'), { target: { value: 'Design assistant' } });
        expect(creative()).toBeDisabled();
        fireEvent.click(screen.getByRole('checkbox', { name: 'Ad Creative Producer' }));
        expect(creative()).not.toBeChecked();
        fireEvent.click(creative());
        click('Create token with Creative Studio');
        expect(await screen.findByText(/spend credits on new drafts/)).toBeVisible();
        expect(fetchJson).toHaveBeenCalledWith('/tokens', {
            method: 'POST', json: { name: 'Design assistant', agents: ['hire-6'], days: 30, can_investigate: false, can_create: true },
        });
    });

    it('shows a token once, scopes it to selected hires and never places it in the download or router', async () => {
        const token = 'example-secret-never-in-download';
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        fetchJson.mockResolvedValueOnce({ uuid: 'private', token, expires_at: '2027-01-31T00:00:00Z' });
        const { rerender } = render(<Connections {...setup} />);
        click('Other apps');
        click('Personal token');
        expect(button('Create read-only token')).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Connection name'), { target: { value: '  My app  ' } });
        fireEvent.change(screen.getByLabelText('Expires in'), { target: { value: '7' } });
        expect(button('Create read-only token')).toBeDisabled();
        fireEvent.click(screen.getByRole('checkbox', { name: 'Tag Manager' }));
        click('Create read-only token');
        const field = await screen.findByLabelText('Personal access token');
        expect(field).toHaveAttribute('type', 'password');
        expect(fetchJson).toHaveBeenCalledWith('/tokens', {
            method: 'POST', json: { name: 'My app', agents: ['hire-1'], days: 7, can_investigate: false },
        });
        expect(router.post).not.toHaveBeenCalled();
        expect(JSON.stringify(router.reload.mock.calls)).not.toContain(token);
        expect(decodeURIComponent(screen.getByText('Download JSON').href)).not.toContain(token);
        click('Copy token');
        await screen.findByText(/Token copied/);
        expect(writeText).toHaveBeenCalledWith(token);
        click('I’ve saved my token');
        act(() => router.reload.mock.calls.at(-1)[0].onFinish());
        expect(screen.queryByLabelText('Personal access token')).toBeNull();
        const entry = { uuid: 'private', client: 'My app', agents: ['Tag Manager'], type: 'token',
            testUrl: '/mine', created_at: '2026-03-01T12:00:00Z' };
        rerender(<Connections {...setup} connections={[{ ...entry, uuid: 'older', testUrl: '/different' }, entry]} />);
        fetchJson.mockResolvedValueOnce({ revision: 2, agents: ['Tag Manager'] });
        click('Test connection');
        await screen.findByLabelText('Test prompt');
        expect(fetchJson).toHaveBeenLastCalledWith('/mine', expect.any(Object));
    });

    it('enables investigations on a personal token only after explicit consent and warns on the receipt', async () => {
        fetchJson.mockResolvedValueOnce({ uuid: 'private', token: 'secret', can_investigate: true, expires_at: '2027-01-31T00:00:00Z' });
        render(<Connections {...setup} />);
        click('Other apps');
        click('Personal token');
        fireEvent.change(screen.getByLabelText('Connection name'), { target: { value: 'Work' } });
        expect(investigations()).toBeDisabled();
        click('Select all');
        expect(investigations()).not.toBeChecked();
        fireEvent.click(investigations());
        click('Clear selection');
        expect(investigations()).not.toBeChecked();
        fireEvent.click(screen.getByRole('checkbox', { name: 'Conversion Manager' }));
        fireEvent.click(investigations());
        click('Create token with investigations');
        expect(await screen.findByText(/and start Marketing Manager investigations/)).toBeVisible();
        expect(fetchJson).toHaveBeenCalledWith('/tokens', {
            method: 'POST', json: { name: 'Work', agents: ['hire-2'], days: 30, can_investigate: true },
        });
    });

    it('discards token state when switching businesses and handles issuance errors', async () => {
        fetchJson.mockRejectedValueOnce({ status: 429 }).mockResolvedValueOnce({
            uuid: 'personal', token: 'single-use-display', expires_at: '2027-01-31T00:00:00Z',
        });
        const { rerender } = render(<Connections {...setup} />);
        click('Claude');
        click('Personal token');
        fireEvent.change(screen.getByLabelText('Connection name'), { target: { value: 'Work' } });
        click('Select all');
        click('Create read-only token');
        expect(await screen.findByRole('alert')).toHaveTextContent(/wait a minute/);
        click('Create read-only token');
        await screen.findByLabelText('Personal access token');
        rerender(<Connections {...setup} business={second} />);
        expect(screen.queryByLabelText('Personal access token')).toBeNull();
        expect(screen.getByText('Which app do you use?')).toBeVisible();
    });

    it('matches the chosen OAuth client and ignores other owners and same-named tokens', async () => {
        const entry = { client: 'ChatGPT', agents: ['SEO Auditor'], created_at: '2026-03-01T12:00:00Z', type: 'oauth' };
        const connections = [
            { ...entry, uuid: 'one', type: 'token', testUrl: '/token' },
            { ...entry, uuid: 'two', testUrl: null },
            { ...entry, uuid: 'three', client: 'Claude', testUrl: '/claude' },
        ];
        const { rerender } = render(<Connections {...setup} connections={connections} />);
        click('ChatGPT');
        click('I’ve connected my app');
        expect(router.reload).toHaveBeenCalled();
        act(() => router.reload.mock.calls[0][0].onFinish());
        expect(await screen.findByText(/No matching connection yet/)).toBeVisible();
        rerender(<Connections {...setup} connections={[...connections, { ...entry, uuid: 'four', testUrl: '/chatgpt' }]} />);
        fetchJson.mockResolvedValueOnce({ revision: 0, agents: ['SEO Auditor'] });
        click('Test connection');
        await screen.findByLabelText('Test prompt');
        expect(fetchJson).toHaveBeenCalledWith('/chatgpt', expect.any(Object));
    });

    it('requires confirmation and revokes only the selected connection', async () => {
        const entry = { uuid: 'a', client: 'Claude', agents: ['SEO Auditor'], created_at: '2026-03-01T12:00:00Z', revokeUrl: '/revoke/a' };
        render(<Connections {...setup} connections={[entry, { ...entry, client: 'other.example', uuid: 'b', agents: ['Tag Manager'], revokeUrl: '/revoke/b' }]} />);
        const item = screen.getByText('Tag Manager').closest('li');
        expect(within(item).getByText('Not used yet')).toBeVisible();
        fireEvent.click(within(item).getByRole('button', { name: 'Revoke' }));
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByText(/already received/)).toHaveTextContent('other.example');
        expect(dialog.getByText('Tag Manager')).toBeVisible();
        expect(dialog.queryByText('SEO Auditor')).toBeNull();
        expect(router.delete).not.toHaveBeenCalled();
        fireEvent.click(dialog.getByRole('button', { name: 'Revoke access' }));
        expect(router.delete).toHaveBeenCalledTimes(1);
        expect(router.delete.mock.calls[0][0]).toBe('/revoke/b');
    });
});

describe('MCP consent', () => {
    it('shows the ChatGPT return address and names the correct recipient', () => {
        const redirectUri = 'https://chatgpt.com/connector_platform_oauth_redirect';
        render(<AuthorizeConnection {...consent} client="ChatGPT" redirectUri={redirectUri} />);
        expect(screen.getByRole('heading', { name: 'Connect ChatGPT to SiteToSpend?' })).toBeVisible();
        expect(screen.getByText(redirectUri)).toBeVisible();
        expect(screen.getByText(/90 days, OpenAI’s ChatGPT/)).toBeVisible();
        expect(screen.queryByText(/Anthropic/)).toBeNull();
        expect(button(allow)).toBeDisabled();
    });

    it('warns about unverified apps and displays their exact return address as plain text', () => {
        const redirectUri = 'https://chatgpt.com.example.net/callback';
        render(<AuthorizeConnection {...consent} client="chatgpt.com.example.net" redirectUri={redirectUri} />);
        expect(screen.getByText('Unverified app')).toBeVisible();
        expect(screen.getByText(redirectUri).closest('a')).toBeNull();
        expect(screen.getByText(/90 days, chatgpt.com.example.net/)).toBeVisible();
        expect(screen.queryByText(/Anthropic|OpenAI/)).toBeNull();
        expect(button(allow)).toBeDisabled();
    });

    it('requires explicit selection, including for paused assignments, and explains report sharing', () => {
        render(<AuthorizeConnection {...consent} />);
        expect(screen.getByText(/owner@example.com/)).toBeVisible();
        expect(screen.getByText(/Generated text may reflect/)).toBeVisible();
        expect(screen.getByText(/90 days, Anthropic/)).toBeVisible();
        expect(screen.getByText(/Google Analytics, Search Console, Tag Manager/)).toBeVisible();
        expect(screen.getByText(/private guidance/)).toBeVisible();
        expect(button(allow)).toBeDisabled();
        expect(screen.getAllByRole('checkbox')).toHaveLength(7);
        click('Select all');
        expect(screen.getByRole('checkbox', { name: /SEO Auditor paused/ })).toBeChecked();
        click('Clear selection');
        expect(button(allow)).toBeDisabled();
        click('Select all');
        click(allow);
        expect(router.post).toHaveBeenCalledWith('/authorize', {
            decision: 'allow', request_id: consent.requestId, business: 'one', agents: agents.map((agent) => agent.uuid),
        }, expect.any(Object));
        expect(button(allow)).toBeDisabled();
    });

    it('requires independent Studio consent and clears it when the selected business or producer changes', () => {
        render(<AuthorizeConnection {...consent} businesses={[business, second]} creativeRequested investigationRequested />);
        const choose = (value) => fireEvent.change(screen.getByRole('combobox', { name: 'Business' }), { target: { value } });
        choose('one');
        expect(creative()).toBeDisabled();
        click('Select all');
        expect(creative()).not.toBeChecked();
        expect(screen.getByText(/private image previews, captions and reviewer feedback/)).toHaveTextContent('using your credits');
        fireEvent.click(creative());
        const producer = screen.getByRole('checkbox', { name: 'Ad Creative Producer' });
        fireEvent.click(producer);
        expect(creative()).toBeDisabled();
        fireEvent.click(producer);
        expect(creative()).not.toBeChecked();
        fireEvent.click(creative());
        choose('two');
        expect(screen.queryByRole('checkbox', { name: 'Allow Creative Studio' })).toBeNull();
        choose('one');
        fireEvent.click(screen.getByRole('checkbox', { name: 'Ad Creative Producer' }));
        expect(creative()).not.toBeChecked();
        fireEvent.click(creative());
        click('Allow reports and Creative Studio');
        expect(router.post).toHaveBeenCalledWith('/authorize', {
            decision: 'allow', request_id: consent.requestId, business: 'one', agents: ['hire-6'],
            can_investigate: false, can_create: true,
        }, expect.any(Object));
    });

    it('allows a read-only grant even when investigations are requested', () => {
        render(<AuthorizeConnection {...consent} investigationRequested />);
        click('Select all');
        expect(investigations()).not.toBeChecked();
        expect(screen.getByText(/use credits and create drafts/)).toBeVisible();
        click(allow);
        expect(router.post).toHaveBeenCalledWith('/authorize', expect.objectContaining({
            decision: 'allow', can_investigate: false,
        }), expect.any(Object));
    });

    it('resets investigation consent on business change and sends the explicit opt-in for this business only', () => {
        render(<AuthorizeConnection {...consent} businesses={[business, second]} investigationRequested />);
        const choose = (value) => fireEvent.change(screen.getByRole('combobox', { name: 'Business' }), { target: { value } });
        choose('one');
        click('Select all');
        fireEvent.click(investigations());
        expect(screen.getByText('Reports & investigations')).toBeVisible();
        choose('two');
        click('Select all');
        expect(investigations()).not.toBeChecked();
        fireEvent.click(investigations());
        click('Allow reports and investigations');
        expect(router.post).toHaveBeenCalledWith('/authorize', {
            decision: 'allow', request_id: consent.requestId, business: 'two', agents: ['river-tag'], can_investigate: true,
        }, expect.any(Object));
        expect(investigations()).toBeDisabled();
    });

    it('clears prior selections on business switch and submits only checked hires', () => {
        render(<AuthorizeConnection {...consent} businesses={[business, second]} />);
        const choose = (value) => fireEvent.change(screen.getByRole('combobox', { name: 'Business' }), { target: { value } });
        expect(screen.queryByRole('checkbox')).toBeNull();
        choose('one');
        click('Select all');
        choose('two');
        expect(button(allow)).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Tag Manager'));
        click(allow);
        expect(router.post).toHaveBeenCalledWith('/authorize', {
            decision: 'allow', request_id: consent.requestId, business: 'two', agents: ['river-tag'],
        }, expect.any(Object));
    });

    it('lets an owner deny without sharing selections, even if no assignments remain', () => {
        render(<AuthorizeConnection {...consent} businesses={[]} />);
        expect(button(allow)).toBeDisabled();
        click('Deny access');
        expect(router.post).toHaveBeenCalledWith('/authorize', {
            decision: 'deny', request_id: consent.requestId,
        }, expect.any(Object));
    });

    it('forgets selected hires when navigating to another consent request', () => {
        const { rerender } = render(<AuthorizeConnection {...consent} />);
        click('Select all');
        rerender(<AuthorizeConnection {...consent} requestId="another-request" />);
        expect(button(allow)).toBeDisabled();
    });
});
