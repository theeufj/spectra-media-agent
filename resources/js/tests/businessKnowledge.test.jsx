import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router, usePoll } from '@inertiajs/react';
import Workspace from '@/Pages/Agents/Workspace';
import BusinessKnowledge from '@/Pages/Agents/BusinessKnowledge';
import CreativeStudio from '@/Pages/Agents/CreativeStudio';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(), Head: () => null, usePage: () => ({ props: {} }), usePoll: vi.fn(),
}));

const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org' };
const creative = { role: 'ad_creative_producer', name: 'Ad Creative Producer', status: 'pending' };
const seo = { role: 'seo_auditor', name: 'SEO Auditor', status: 'active' };
const knowledge = {
    business, workspaceUrl: '/workspace', studioUrl: '/studio', agents: [seo, creative],
    urls: { store: '/save', preview: '/preview' }, preview: null, sources: [],
    categories: [
        { key: 'brand', label: 'Brand', roles: [creative.role, 'competitor_analyst'] },
        { key: 'products', label: 'Products', roles: [seo.role, creative.role] },
        { key: 'pricing', label: 'Pricing', roles: [creative.role] },
    ],
};
const source = {
    uuid: 'source', title: 'Style guide', version: 3, kind: 'note', body: 'Use Australian spelling.',
    category: 'products', roles: [seo.role], enabled: true, status: 'ready', updateUrl: '/edit', deleteUrl: '/remove',
};
const button = (name) => screen.getByRole('button', { name });
const click = (name) => fireEvent.click(button(name));
const type = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

beforeEach(() => {
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'delete').mockImplementation(() => {});
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.clearAllMocks();
    vi.unstubAllGlobals();
});

describe('Business Knowledge', () => {
    it('links from initial tool access and reports only when available', () => {
        const workspace = { business, tools: [], hires: [{ ...creative, uuid: 'hire', items: [] }], enabled: true, canApprove: true };
        const { rerender } = render(<Workspace {...workspace} knowledgeUrl="/knowledge" />);
        const link = () => screen.queryByRole('link', { name: 'Business Knowledge' });
        expect(link()).toHaveAttribute('href', '/knowledge');
        click('View agent work');
        expect(link()).toHaveAttribute('href', '/knowledge');
        rerender(<Workspace {...workspace} />);
        expect(link()).toBeNull();
    });

    it('suggests assigned roles only and keeps manual choices on category changes', async () => {
        render(<BusinessKnowledge {...knowledge} />);
        expect(screen.getByRole('link', { name: 'Open Creative Studio' })).toHaveAttribute('href', '/studio');
        click('Add note');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByLabelText(creative.name)).toBeChecked();
        expect(dialog.getByLabelText(seo.name)).not.toBeChecked();
        expect(dialog.getByText(/may send this note to AI providers/)).toBeInTheDocument();
        expect(dialog.queryByRole('option', { name: 'Pricing' })).toBeNull();
        fireEvent.click(dialog.getByLabelText(creative.name));
        expect(button('Save source')).toBeDisabled();
        fireEvent.click(dialog.getByLabelText(seo.name));
        type('Category', 'products');
        type('Source title', 'Bicycles');
        type('Note', 'Hand-built in Melbourne.');
        click('Save source');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/save', {
            kind: 'note', title: 'Bicycles', category: 'products', roles: [seo.role], enabled: true, body: 'Hand-built in Melbourne.',
        }, expect.anything());
    });

    it('removes creative access when an owner switches to internal measurement data', async () => {
        const categories = [...knowledge.categories, { key: 'measurement', label: 'Measurement', roles: ['tag_manager'] }];
        render(<BusinessKnowledge {...knowledge} categories={categories} />);
        click('Add note');
        const dialog = within(await screen.findByRole('dialog'));
        fireEvent.click(dialog.getByLabelText(seo.name));
        type('Category', 'measurement');
        expect(dialog.getByLabelText(creative.name)).not.toBeChecked();
        expect(dialog.getByLabelText(creative.name)).toBeDisabled();
        expect(dialog.getByLabelText(seo.name)).toBeChecked();
    });

    it('keeps semantic search opt-in, enforces the file limit and submits the selected document', async () => {
        render(<BusinessKnowledge {...knowledge} />);
        click('Upload document');
        await screen.findByRole('dialog');
        type('Source title', 'Summer guide');
        const semantic = screen.getByLabelText('Search by meaning');
        expect(semantic).not.toBeChecked();
        const input = screen.getByLabelText('Document');
        fireEvent.change(input, { target: { files: [{ size: 6 * 1024 * 1024 }] } });
        expect(button('Save source')).toBeDisabled();
        const file = new File(['Guide'], 'guide.txt', { type: 'text/plain' });
        fireEvent.change(input, { target: { files: [file] } });
        fireEvent.click(semantic);
        fireEvent.submit(button('Save source').form);
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/save', {
            kind: 'document', title: 'Summer guide', category: 'brand', roles: [creative.role], enabled: true, file, semantic: true,
        }, expect.anything());
    });

    it('submits a current rate with amount as entered and no document fields', async () => {
        render(<BusinessKnowledge {...knowledge} />);
        click('Add rate');
        await screen.findByRole('dialog');
        type('Source title', 'Summer price');
        type('Offer name', 'City bike');
        type('Amount', '125.50');
        type('Currency', 'nzd');
        type('Valid from', '2026-12-01');
        type('Valid until', '2027-01-31');
        click('Save source');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/save', {
            kind: 'rate', title: 'Summer price', category: 'pricing', roles: [creative.role], enabled: true,
            rate: { offer: 'City bike', amount: '125.50', currency: 'NZD', terms: '', valid_from: '2026-12-01', valid_until: '2027-01-31' },
        }, expect.anything());
    });

    it('edits without expanding sharing and displays version conflicts', async () => {
        render(<BusinessKnowledge {...knowledge} sources={[source]} />);
        router.post.mockImplementationOnce((url, data, options) => options.onError({ version: 'Refresh to edit the latest version.' }));
        click('Edit Style guide');
        await screen.findByRole('dialog');
        fireEvent.click(screen.getByLabelText('Enable for new work'));
        click('Save changes');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/edit', expect.objectContaining({
            enabled: false, version: 3, roles: [seo.role], body: source.body,
        }), expect.anything());
        expect(await screen.findByRole('alert')).toHaveTextContent('Refresh to edit the latest version.');
    });

    it('confirms deletion against the selected version', async () => {
        render(<BusinessKnowledge {...knowledge} sources={[source]} />);
        click('Delete Style guide');
        await screen.findByRole('dialog');
        expect(router.delete).not.toHaveBeenCalled();
        click('Delete source');
        expect(router.delete).toHaveBeenCalledExactlyOnceWith('/remove', expect.objectContaining({ data: { version: 3 } }));
    });

    it('clears stale previews and blocks an outdated edit after a source refresh', async () => {
        const result = { ...source, method: 'direct', excerpt: 'Previous version only' };
        const preview = { role: seo.role, query: 'Check', results: [result] };
        const { rerender } = render(<BusinessKnowledge {...knowledge} sources={[source]} preview={preview} />);
        expect(screen.getByText(result.excerpt)).toBeInTheDocument();
        click('Edit Style guide');
        await screen.findByRole('dialog');
        rerender(<BusinessKnowledge {...knowledge} sources={[{ ...source, version: 4 }]} preview={preview} />);
        expect(screen.queryByText(result.excerpt)).toBeNull();
        expect(screen.getByText('Source changed')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Save changes' })).toBeNull();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('polls processing documents and hides preview results when the selected agent changes', () => {
        const doc = { ...source, kind: 'document', body: null, filename: 'guide.pdf', semantic: true, status: 'processing' };
        const { rerender } = render(<BusinessKnowledge {...knowledge} sources={[doc]} />);
        expect(usePoll).toHaveBeenCalledWith(4000, { only: ['sources'] });
        const task = { role: seo.role, query: 'City bike\nWrite a description.' };
        type('Agent', task.role);
        type('Sample task', task.query);
        click('Preview context');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/preview', task, expect.anything());
        const results = [{ ...doc, method: 'semantic', position: 7, excerpt: 'Lightweight aluminium frame' }];
        rerender(<BusinessKnowledge {...knowledge} sources={[{ ...doc, status: 'ready' }]} preview={{ ...task, results, warning: 'Pricing withheld' }} />);
        expect(screen.getByText('Pricing withheld')).toBeInTheDocument();
        expect(screen.getByText(/Meaning match · Section 7/)).toBeInTheDocument();
        expect(screen.getByText('Lightweight aluminium frame')).toBeInTheDocument();
        type('Agent', creative.role);
        expect(screen.queryByText('Lightweight aluminium frame')).toBeNull();
    });

    it('shows separate source citations for the selected image and ad copy with price warnings', async () => {
        const asset = { uuid: 'a', status: 'ready', kind: 'generate', title: 'City bike', imageUrl: '/img', thumbnailUrl: '/img',
            sources: [{ title: 'Catalogue', version: 2, method: 'text', position: 5 }] };
        const copy = { status: 'completed', directions: [], headlines: [], metrics: [], descriptions: [], recommendations: [],
            warning: 'Check your offer price.', sources: [{ title: 'Price list', version: 4, method: 'exact' }] };
        render(<CreativeStudio business={business} workspaceUrl="/workspace" knowledgeUrl="/knowledge" assets={[asset]} copy={copy}
            brand={{ name: business.name }} quota={{ remaining: 5, limit: 10 }} formats={{}} urls={{}} />);
        expect(screen.getByRole('link', { name: 'Business Knowledge' })).toHaveAttribute('href', '/knowledge');
        fireEvent.click(screen.getByText('Image sources (1)'));
        expect(screen.getByText(/v2 · Text match · Section 5/)).toBeVisible();
        click('Ad copy');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByText(copy.warning)).toBeInTheDocument();
        fireEvent.click(dialog.getByText('Ad copy sources (1)'));
        expect(dialog.getByText(/v4 · Exact rate/)).toBeVisible();
        expect(dialog.queryByText('Catalogue')).toBeNull();
    });
});
