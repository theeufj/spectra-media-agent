import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router, usePoll } from '@inertiajs/react';
import BusinessKnowledge from '@/Pages/Agents/BusinessKnowledge';
import { fetchJson } from '@/utils/http';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(), Head: () => null, usePage: () => ({ props: {} }), usePoll: vi.fn(),
}));
vi.mock('@/utils/http', () => ({ fetchJson: vi.fn() }));

const knowledge = {
    business: { uuid: 'bike', name: 'City Cycles' }, workspaceUrl: '/workspace', sources: [],
    urls: { store: '/save', preview: '/preview' },
    agents: [
        { uuid: 'seo-hire', role: 'seo_auditor', name: 'SEO Auditor' },
        { uuid: 'creative-hire', role: 'ad_creative_producer', name: 'Ad Creative Producer' },
    ],
    categories: [{ key: 'brand', label: 'Brand', roles: ['ad_creative_producer'] }, { key: 'measurement', label: 'Measurement', roles: ['seo_auditor'] }],
};
const google = { name: 'Google Drive', key: 'google', configured: true, viewer: 'business@example.com', connectUrl: '/google/connect' };
const microsoft = { name: 'OneDrive', key: 'onedrive', configured: true, connectUrl: '/onedrive/connect' };
const notion = { name: 'Notion', key: 'notion', configured: true, connectUrl: '/notion/connect' };
const linked = (provider) => ({
    ...provider, connection: 'link', browseUrl: '/link/browse', importUrl: '/link/import', disconnectUrl: '/link/disconnect',
});
const item = { id: 'opaque', title: 'Spring campaign', folder: false };
const source = {
    uuid: 'one', title: item.title, category: 'brand', roles: [], kind: 'document', enabled: false, version: 2, status: 'ready',
    filename: 'Spring.pdf', updateUrl: '/edit', deleteUrl: '/remove', cloud: { name: 'Google Drive', lastSyncedAt: '2026-12-23T05:10:00Z', syncUrl: '/sync' },
};
const click = (name) => fireEvent.click(screen.getByRole('button', { name }));
const input = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

beforeEach(() => {
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'delete').mockImplementation(() => {});
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
    fetchJson.mockReset().mockResolvedValue({ items: [item] });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

describe('Cloud documents', () => {
    it('shows the dedicated Google address and asks for Viewer permission before connecting', async () => {
        render(<BusinessKnowledge {...knowledge} cloud={[google, microsoft, notion]} />);
        expect(screen.getByText('Read only')).toBeVisible();
        expect(fetchJson).not.toHaveBeenCalled();
        click(/Google Drive Connect/);
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByLabelText('Google Drive Viewer address')).toHaveValue(google.viewer);
        expect(dialog.getByText('Viewer')).toBeVisible();
        expect(dialog.getByText(/Allow downloads/)).toBeVisible();
        expect(router.post).not.toHaveBeenCalled();
        click('Connect Google Drive');
        expect(router.post).toHaveBeenCalledExactlyOnceWith(google.connectUrl, {}, expect.anything());
    });

    it.each([[microsoft, /across your OneDrive/], [notion, /read access to child pages/]])(
        'discloses access before redirecting to $name', async (provider, warning) => {
            render(<BusinessKnowledge {...knowledge} cloud={[provider]} />);
            click(provider.name + ' Connect');
            const dialog = within(await screen.findByRole('dialog'));
            expect(dialog.getByText(warning)).toBeVisible();
            click('Connect ' + provider.name);
            expect(router.post).toHaveBeenCalledExactlyOnceWith(provider.connectUrl, {}, expect.anything());
        }
    );

    it('keeps unavailable services honest and offers the upload fallback', async () => {
        render(<BusinessKnowledge {...knowledge} cloud={[{ ...notion, configured: false }]} />);
        click('Notion Setup needed');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByText(/Ask SiteToSpend to enable Notion/)).toBeVisible();
        expect(dialog.queryByRole('button', { name: 'Connect Notion' })).toBeNull();
        expect(fetchJson).not.toHaveBeenCalled();
    });

    it('browses only after connection and defaults imports to private even with active agents', async () => {
        render(<BusinessKnowledge {...knowledge} cloud={[linked(notion)]} cloudConnected="notion" />);
        fireEvent.click(await screen.findByRole('button', { name: /Spring campaign Select/ }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Sync document' }));
        expect(dialog.getByLabelText('Source title')).toHaveValue(item.title);
        expect(dialog.getByText(/hourly, even as a private draft/)).toBeVisible();
        expect(dialog.getByLabelText('Ad Creative Producer')).not.toBeChecked();
        expect(dialog.getByLabelText('Enable for new work')).not.toBeChecked();
        expect(dialog.getByLabelText('Search by meaning')).not.toBeChecked();
        expect(dialog.queryByLabelText('Document')).toBeNull();
        click('Save private draft');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/link/import', {
            selection: item.id, title: item.title, category: 'brand', enabled: false, semantic: false, roles: [], assignments: [],
        }, expect.anything());
    });

    it('carries the folder and search through pagination and requires explicit agent sharing', async () => {
        fetchJson.mockResolvedValueOnce({ items: [{ id: 'folder', folder: true, title: 'Spring' }] })
            .mockResolvedValueOnce({ items: [] })
            .mockResolvedValueOnce({ items: [], cursor: 'next' });
        render(<BusinessKnowledge {...knowledge} cloud={[linked(microsoft)]} />);
        click('OneDrive Choose file');
        fireEvent.click(await screen.findByRole('button', { name: 'Spring' }));
        expect(await screen.findByText(/No supported documents/)).toBeVisible();
        input('Search files', 'campaign');
        click('Search');
        fireEvent.click(await screen.findByRole('button', { name: 'Next page' }));
        fireEvent.click(await screen.findByRole('button', { name: /Spring campaign Select/ }));
        expect(fetchJson).toHaveBeenLastCalledWith('/link/browse', expect.objectContaining({
            method: 'POST', json: { folder: 'folder', query: 'campaign', cursor: 'next' },
        }));
        const dialog = within(await screen.findByRole('dialog', { name: 'Sync document' }));
        input('Source title', 'Brand workbook');
        fireEvent.click(dialog.getByLabelText('Enable for new work'));
        expect(dialog.getByRole('button', { name: 'Save source' })).toBeDisabled();
        fireEvent.click(dialog.getByLabelText('SEO Auditor'));
        input('Category', 'measurement');
        expect(dialog.getByLabelText('Ad Creative Producer')).toBeDisabled();
        fireEvent.click(dialog.getByLabelText('Search by meaning'));
        click('Save source');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/link/import', {
            selection: item.id, title: 'Brand workbook', category: 'measurement', enabled: true, semantic: true, roles: ['seo_auditor'], assignments: ['seo-hire'],
        }, expect.anything());
    });

    it('can retry a failed list request without exposing provider errors', async () => {
        fetchJson.mockRejectedValueOnce(new Error('private provider URL'));
        render(<BusinessKnowledge {...knowledge} cloud={[linked(google)]} />);
        click('Google Drive Choose file');
        expect(await screen.findByRole('alert')).toHaveTextContent(/Could not load/);
        expect(screen.queryByText(/private provider/)).toBeNull();
        click('Refresh list');
        expect(await screen.findByRole('button', { name: /Spring campaign Select/ })).toBeVisible();
    });

    it('discards a selection when a connection changes, restricts browsing and confirms disconnect', async () => {
        const { rerender } = render(<BusinessKnowledge {...knowledge} cloud={[linked(microsoft)]} />);
        click('OneDrive Choose file');
        fireEvent.click(await screen.findByRole('button', { name: /Spring campaign Select/ }));
        await screen.findByText('Sync document');
        rerender(<BusinessKnowledge {...knowledge} cloud={[{ ...linked(microsoft), connection: 'new', browseUrl: null, importUrl: null }]} />);
        expect(await screen.findByText(/Only the owner/)).toBeVisible();
        expect(screen.queryByText('Save private draft')).toBeNull();
        expect(fetchJson).toHaveBeenCalledTimes(1);
        click('Disconnect OneDrive');
        expect(await screen.findByText(/removes all OneDrive sources/)).toHaveTextContent('original documents stay unchanged');
        expect(router.delete).not.toHaveBeenCalled();
        click('Disconnect OneDrive');
        expect(router.delete).toHaveBeenCalledExactlyOnceWith('/link/disconnect', expect.anything());
    });

    it('distinguishes syncing a cloud document from citing its new version in a report', () => {
        const shared = { ...source, enabled: true, roles: ['ad_creative_producer'] };
        const { rerender } = render(<BusinessKnowledge {...knowledge} sources={[shared]} />);
        expect(screen.getByText(/No citation for v2/)).toHaveTextContent('Run the agent again');
        const cited = { ...shared, cloud: { ...shared.cloud, citedRoles: ['ad_creative_producer'] } };
        rerender(<BusinessKnowledge {...knowledge} sources={[cited]} />);
        expect(screen.getByText(/Cited in the latest completed report · v2/)).toHaveTextContent('Ad Creative Producer');
        rerender(<BusinessKnowledge {...knowledge} sources={[{ ...cited, status: 'failed' }]} />);
        expect(screen.queryByText(/completed report · v2/)).toBeNull();
    });

    it('checks private imports in progress and uses the current source version when refreshing', () => {
        const { rerender } = render(<BusinessKnowledge {...knowledge} sources={[{ ...source, status: 'processing' }]} />);
        expect(usePoll).toHaveBeenCalledWith(4000, { only: ['sources'] });
        expect(screen.getByRole('button', { name: /Sync Spring campaign now/ })).toBeDisabled();
        rerender(<BusinessKnowledge {...knowledge} sources={[{ ...source, version: 3, cloud: { ...source.cloud, issue: 'Source unavailable.' } }]} />);
        expect(screen.getByText(/Last synced/)).toBeVisible();
        expect(screen.getByRole('alert')).toHaveTextContent('Source unavailable.');
        click('Sync Spring campaign now');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/sync', { version: 3 }, expect.anything());
    });

    it('polls after a manual refresh until the same document has been checked', async () => {
        router.post.mockImplementationOnce((url, data, options) => options.onSuccess());
        const { rerender } = render(<BusinessKnowledge {...knowledge} sources={[source]} />);
        expect(usePoll).not.toHaveBeenCalled();
        await act(async () => click('Sync Spring campaign now'));
        expect(usePoll).toHaveBeenCalledWith(4000, { only: ['sources'] });
        expect(screen.getByRole('button', { name: 'Sync Spring campaign now' })).toBeDisabled();
        rerender(<BusinessKnowledge {...knowledge} sources={[{ ...source, cloud: { ...source.cloud, lastSyncedAt: '2026-12-23T06:10:00Z' } }]} />);
        expect(screen.getByRole('button', { name: 'Sync Spring campaign now' })).toBeEnabled();
    });

    it('hides another owner’s edit and sync controls while retaining local delete', () => {
        render(<BusinessKnowledge {...knowledge} sources={[{ ...source, cloud: { ...source.cloud, syncUrl: null } }]} />);
        expect(screen.queryByRole('button', { name: 'Sync Spring campaign now' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Edit Spring campaign' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Delete Spring campaign' })).toBeVisible();
    });

    it('withdraws sharing and semantic search when saving a cloud source as private', async () => {
        const shared = { ...source, enabled: true, semantic: true, roles: ['seo_auditor'] };
        render(<BusinessKnowledge {...knowledge} sources={[shared]} />);
        click('Edit Spring campaign');
        const dialog = within(await screen.findByRole('dialog'));
        fireEvent.click(dialog.getByLabelText('Enable for new work'));
        expect(dialog.getByLabelText('SEO Auditor')).not.toBeChecked();
        expect(dialog.getByLabelText('Search by meaning')).not.toBeChecked();
        click('Save private draft');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/edit', expect.objectContaining({
            enabled: false, semantic: false, roles: [], assignments: [],
        }), expect.anything());
    });

    it('does not transfer approval to a replacement hire while the dialog is open', async () => {
        const shared = { ...source, enabled: true, roles: ['seo_auditor'] };
        const { rerender } = render(<BusinessKnowledge {...knowledge} sources={[shared]} />);
        click('Edit Spring campaign');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByLabelText('SEO Auditor')).toBeChecked();
        rerender(<BusinessKnowledge {...knowledge} agents={[{ ...knowledge.agents[0], uuid: 'replacement' }]} sources={[shared]} />);
        expect(dialog.getByRole('alert')).toHaveTextContent('agent assignments changed');
        const submit = dialog.getByRole('button', { name: 'Save changes' });
        expect(submit).toBeDisabled();
        fireEvent.submit(submit.form);
        expect(router.post).not.toHaveBeenCalled();
    });

    it('keeps cloud files linked while editing and does not allow a replacement upload', async () => {
        render(<BusinessKnowledge {...knowledge} sources={[source]} />);
        click('Edit Spring campaign');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.queryByLabelText(/Replace document/)).toBeNull();
        expect(dialog.getByText(/Google Drive · Spring.pdf/)).toBeVisible();
        fireEvent.click(dialog.getByLabelText('Enable for new work'));
        fireEvent.click(dialog.getByLabelText('SEO Auditor'));
        click('Save changes');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/edit', {
            kind: 'document', title: item.title, category: 'brand', roles: ['seo_auditor'], assignments: ['seo-hire'], enabled: true, version: 2, semantic: false,
        }, expect.anything());
    });
});
