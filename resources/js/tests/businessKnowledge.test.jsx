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
function reportWorkspace(context) {
    const report = {
        title: 'SEO audit', summary: 'HTML checks only.', knowledge: context,
        metrics: [{ label: 'Page score', value: '82/100' }],
        findings: [{ title: 'Missing heading', detail: 'No H1 found.', severity: 'warning' }],
    };
    const item = { uuid: 'audit', action: 'audit', status: 'completed', report };
    return { business, enabled: true, canApprove: true, hires: [{ ...seo, uuid: 'hire', items: [item] }] };
}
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
    it('separates private guidance and its citations from measured findings, including after an access change', () => {
        const entry = {
            title: 'Service naming', detail: 'Your catalogue covers city bikes.', recommendation: 'Check the heading against the catalogue.',
            sources: [
                { title: 'Brand voice', version: 1, method: 'direct' },
                { title: 'Bike catalogue', version: 2, method: 'semantic', position: 4, excerpt: 'Private passage' },
            ],
        };
        const props = reportWorkspace({ guidance: [entry], warning: 'Some notes did not fit.' });
        const { rerender } = render(<Workspace {...props} />);
        const section = () => screen.queryByRole('region', { name: 'Business Knowledge' });
        const guidance = within(section());
        expect(guidance.getByRole('status')).toHaveTextContent('Some notes did not fit.');
        expect(guidance.getByRole('heading', { name: entry.title })).toBeVisible();
        expect(guidance.getByText(entry.detail)).toBeVisible();
        expect(guidance.getByText(entry.recommendation)).toBeVisible();
        const sources = guidance.getByRole('list', { name: 'Sources' });
        expect(sources).toHaveTextContent('Brand voice · v1 · Note');
        expect(sources).toHaveTextContent('Bike catalogue · v2 · Meaning match · Section 4');
        expect(screen.queryByText('Private passage')).toBeNull();
        expect(screen.getByText('82/100')).toBeVisible();
        expect(guidance.queryByText('Missing heading')).toBeNull();
        rerender(<Workspace {...props} canApprove={false} />);
        expect(section()).toBeNull();
        expect(screen.getByText('Missing heading')).toBeVisible();
        rerender(<Workspace {...props} operator />);
        expect(section()).toBeNull();
    });

    it('shows a knowledge warning without recommendations and omits the section on older reports', () => {
        const warning = 'Documents were searched by keyword.';
        const { rerender } = render(<Workspace {...reportWorkspace({ guidance: [], warning })} />);
        expect(screen.getByRole('status')).toHaveTextContent(warning);
        expect(screen.queryByRole('list', { name: 'Sources' })).toBeNull();
        rerender(<Workspace {...reportWorkspace()} />);
        expect(screen.queryByRole('region', { name: 'Business Knowledge' })).toBeNull();
        expect(screen.getByText('82/100')).toBeVisible();
    });

    it('explains how assigned agents use report sources even without Creative Studio', async () => {
        render(<BusinessKnowledge {...knowledge} agents={[seo]} studioUrl={null} />);
        expect(screen.getByText(/tailor recommendations in new reports/)).toBeVisible();
        expect(screen.queryByRole('link', { name: 'Open Creative Studio' })).toBeNull();
        click('Add note');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByLabelText(seo.name)).toBeChecked();
        expect(dialog.getByText(/Measured results and tool settings stay unchanged/)).toBeVisible();
        expect(dialog.queryByText(/may send this note to AI providers/)).toBeNull();
    });

    it.each([
        ['note', 'Add note'],
        ['document', 'Upload document'],
        ['rate', 'Add rate'],
    ])('saves a private %s when no agents are available', async (kind, action) => {
        render(<BusinessKnowledge {...knowledge} agents={[]} studioUrl={null} />);
        expect(screen.getByText(/agents may be paused or unassigned/)).toBeVisible();
        expect(screen.queryByText('Preview agent context')).toBeNull();
        click(action);
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByLabelText('Enable for new work')).toBeDisabled();
        expect(dialog.getByLabelText('Enable for new work')).not.toBeChecked();
        expect(dialog.getByText(/Saving keeps it private/)).toBeVisible();
        type('Source title', 'Private source');
        const expected = { kind, title: 'Private source', enabled: false, roles: [] };
        if (kind === 'note') {
            type('Note', 'Local delivery only.');
            expected.body = 'Local delivery only.';
        } else if (kind === 'document') {
            expect(dialog.getByLabelText('Search by meaning')).not.toBeChecked();
            const file = new File(['# Bikes'], 'guide.md', { type: 'text/markdown' });
            fireEvent.change(dialog.getByLabelText('Document'), { target: { files: [file] } });
            expected.file = file;
            expected.semantic = false;
        } else {
            type('Offer name', 'City bike');
            type('Amount', '75');
            type('Valid from', '2026-12-01');
            type('Valid until', '2027-01-31');
            expected.rate = expect.objectContaining({ offer: 'City bike', amount: '75' });
        }
        fireEvent.submit(button('Save private draft').form);
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/save', expect.objectContaining(expected), expect.anything());
    });

    it('explains how to upload exported snapshots without promising a live connection', () => {
        render(<BusinessKnowledge {...knowledge} agents={[]} studioUrl={null} />);
        fireEvent.click(screen.getByText(/Using Notion, Google Drive or OneDrive/));
        expect(screen.getByText(/Export a Notion page as Markdown or PDF/)).toHaveTextContent(/selectable text or a spreadsheet as CSV/);
        expect(screen.getByText(/Changes don’t sync automatically/)).toHaveTextContent(/up to 5 MB/);
    });

    it('requires a deliberate agent selection and enabling before sharing a saved draft', async () => {
        const draft = { ...source, enabled: false, roles: [] };
        render(<BusinessKnowledge {...knowledge} sources={[draft]} />);
        expect(screen.getByText('Private draft')).toBeVisible();
        click('Edit Style guide');
        const dialog = within(await screen.findByRole('dialog'));
        type('Category', 'brand');
        expect(dialog.getByLabelText('Enable for new work')).not.toBeChecked();
        fireEvent.click(dialog.getByLabelText('Enable for new work'));
        expect(dialog.getByLabelText(creative.name)).not.toBeChecked();
        expect(dialog.getByLabelText(seo.name)).not.toBeChecked();
        expect(button('Save changes')).toBeDisabled();
        fireEvent.submit(button('Save changes').form);
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(dialog.getByLabelText(seo.name));
        click('Save changes');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/edit', expect.objectContaining({
            enabled: true, roles: [seo.role], version: source.version,
        }), expect.anything());
    });

    it('distinguishes an enabled source with a paused assignment from a private draft', async () => {
        render(<BusinessKnowledge {...knowledge} agents={[]} studioUrl={null} sources={[source]} />);
        expect(screen.queryByText('Private draft')).toBeNull();
        expect(screen.getByText(/A paused agent could regain access/)).toBeVisible();
        click('Edit Style guide');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByLabelText('Enable for new work')).toBeDisabled();
        click('Save private draft');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/edit', expect.objectContaining({
            enabled: false, roles: [], version: source.version,
        }), expect.anything());
    });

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

    it('shows exact numeric formats only for Goals and targets notes', async () => {
        const categories = [...knowledge.categories, { key: 'targets', label: 'Goals and targets', roles: ['reporting_analyst'] }];
        render(<BusinessKnowledge {...knowledge} categories={categories} />);
        click('Add note');
        const dialog = within(await screen.findByRole('dialog'));
        const help = 'Target formats by agent';
        expect(dialog.queryByText(help)).toBeNull();
        type('Category', 'targets');
        expect(dialog.getByText(/only targets, one per line/)).toBeVisible();
        fireEvent.click(dialog.getByText(help));
        expect(dialog.getByText(/report includes the matching metric/)).toBeVisible();
        for (const line of [
            'Weekly conversions target: 20', 'Maximum weekly budget used: 90%',
            'Maximum missing website events: 0', 'Maximum duplicate rows: 0',
            'Weekly GA4 key events target: 15', 'Weekly HubSpot won deals target: 5',
        ]) expect(dialog.getByText(line)).toBeVisible();
        expect(dialog.getByLabelText('Note')).toHaveValue('');
        type('Category', 'brand');
        expect(dialog.queryByText(help)).toBeNull();
    });

    it('keeps semantic search opt-in, enforces the file limit and submits the selected document', async () => {
        render(<BusinessKnowledge {...knowledge} />);
        click('Upload document');
        await screen.findByRole('dialog');
        type('Source title', 'Summer guide');
        const semantic = screen.getByLabelText('Search by meaning');
        expect(semantic).not.toBeChecked();
        expect(screen.getByText(/Report searches use preset terms/)).toBeInTheDocument();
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

    it('distinguishes previewing assigned rates from checking prices in Creative Studio', async () => {
        render(<BusinessKnowledge {...knowledge} sources={[{ ...source, kind: 'rate', category: 'pricing', body: null }]} />);
        type('Agent', seo.role);
        expect(screen.getByText(/Rates appear in previews only/)).toBeVisible();
        click('Add rate');
        const dialog = within(await screen.findByRole('dialog'));
        fireEvent.click(dialog.getByLabelText(seo.name));
        expect(dialog.getByText(/Only the Ad Creative Producer checks them during a run/)).toBeVisible();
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
