import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import Workspace from '@/Pages/Agents/Workspace';
import Connections from '@/Pages/Agents/Connections';
import AuthorizeConnection from '@/Pages/Agents/AuthorizeConnection';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(),
    Head: () => null,
    usePage: () => ({ props: { auth: { user: { email: 'owner@example.com' } } } }),
}));

const agents = ['SEO Auditor', 'Tag Manager', 'Conversion Manager', 'Reporting Analyst', 'Paid Media Manager', 'Competitor Analyst', 'Ad Creative Producer']
    .map((name, index) => ({ uuid: 'hire-' + index, name, status: index === 0 ? 'paused' : 'active' }));
const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org', agents };
const second = { uuid: 'two', name: 'River Park', agents: [{ ...agents[1], uuid: 'river-tag' }] };
const consent = {
    businesses: [business], action: '/authorize', client: 'Claude',
    redirectUri: 'https://claude.ai/api/mcp/auth_callback', requestId: 'unique-request',
};
const setup = { business, workspaceUrl: '/workspace', endpoint: 'https://example.org/mcp', connections: [] };
const button = (name) => screen.getByRole('button', { name });
const click = (name) => fireEvent.click(button(name));
const allow = 'Allow read-only access';

beforeEach(() => {
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'delete').mockImplementation(() => {});
    vi.spyOn(router, 'reload').mockImplementation(() => {});
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('Agent connections', () => {
    it('keeps the workspace link behind the owner controls and server-provided URL', () => {
        const props = { business, enabled: true, canApprove: true, hires: [{ ...agents[0], role: 'seo_auditor', items: [] }] };
        const link = () => screen.queryByRole('link', { name: 'Connections' });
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
        expect(screen.getByRole('link', { name: 'ChatGPT Plugins' })).toHaveAttribute('href', 'https://chatgpt.com/plugins');
        expect(screen.getByRole('link', { name: 'Claude Connectors' })).toHaveAttribute('href', 'https://claude.ai/customize/connectors');
        expect(screen.getByText(/Streamable HTTP and OAuth/)).toBeVisible();
        expect(screen.getByText('Automatic registration (DCR)')).toBeVisible();
        expect(screen.getByText(/No connections to show/)).toBeVisible();
        click('Copy URL');
        expect(await screen.findByRole('status')).toHaveTextContent('Server URL copied');
        expect(writeText).toHaveBeenCalledWith(setup.endpoint);
        click('Refresh');
        expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['connections'] }));
    });

    it('selects the public URL for manual copying when clipboard access is unavailable', async () => {
        render(<Connections {...setup} />);
        click('Copy URL');
        expect(await screen.findByRole('status')).toHaveTextContent('Copy the selected URL manually');
        const input = screen.getByLabelText('MCP server URL');
        expect(input).toHaveFocus();
        expect(input.value.slice(input.selectionStart, input.selectionEnd)).toBe(setup.endpoint);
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
