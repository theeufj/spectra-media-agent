import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import Workspace from '@/Pages/Agents/Workspace';
import CreativeStudio from '@/Pages/Agents/CreativeStudio';
import CreativeReviews from '@/Pages/Agents/CreativeReviews';

const { post, poll, binary } = vi.hoisted(() => ({ post: vi.fn(), poll: vi.fn(), binary: vi.fn() }));
vi.mock('axios', () => ({ default: { post: binary } }));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: {} }),
    router: { post },
    usePoll: poll,
    useForm: (initial) => {
        const [data, update] = React.useState(initial);
        return {
            data, errors: {}, processing: false, clearErrors: () => {},
            setData: (key, value) => update(typeof key === 'string' ? { ...data, [key]: value } : key),
            post: (url, options) => post(url, data, options),
        };
    },
}));

const business = { uuid: 'one', name: 'City Cycles', website: 'https://example.org' };
const copy = { status: 'pending', brief: '', headlines: [], descriptions: [], directions: [], recommendations: [], metrics: [] };
const studio = {
    business, workspaceUrl: '/workspace', modelLabel: 'Image model', copy,
    urls: { generate: '/generate', upload: '/upload', brand: '/brand', importBrand: '/import', brief: '/brief' },
    brand: { name: business.name, colour: '#003355', voice: 'Friendly', logoUrl: '/logo' },
    quota: { remaining: 77, limit: 100, used: 23 },
    formats: { square: { label: 'Square', width: 1080, height: 1080 }, story: { label: 'Story', width: 1080, height: 1920 } },
    assets: [],
};
const image = {
    uuid: 'a', status: 'ready', kind: 'generate', parentUuid: null, format: 'story', title: 'City bikes', prompt: 'Show a city bike',
    imageUrl: '/image', thumbnailUrl: '/thumb', reviewUrl: '/review', downloadUrl: '/download',
    createdAt: '2026-12-22T08:00:00Z', approved: false, favourite: false,
};
const button = (name) => screen.getByRole('button', { name });
const click = (name) => fireEvent.click(button(name));
const type = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

beforeEach(() => {
    vi.resetAllMocks();
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('Creative Studio', () => {
    it('inserts an article image brief only on request and waits for a separate generation action', () => {
        const article = { prompt:'Show a bicycle wheel in morning light.' };
        render(<CreativeStudio {...studio} article={article} />);
        expect(screen.getByLabelText('Image prompt')).toHaveValue('');
        click('Use image brief');
        expect(screen.getByLabelText('Image prompt')).toHaveValue(article.prompt);
        expect(button('Generate image')).toBeEnabled();
        expect(post).not.toHaveBeenCalled();
    });

    it('offers the invited owner studio access from setup and reports without requiring a brief', () => {
        const hire = { uuid: 'hire', name: 'Ad Creative Producer', role: 'ad_creative_producer', status: 'pending', items: [] };
        const workspace = { business, tools: [], hires: [hire], enabled: true, canApprove: true };
        const { rerender } = render(<Workspace {...workspace} studioUrl="/studio" />);
        const link = () => screen.queryByRole('link', { name: 'Open Creative Studio' });
        expect(link()).toHaveAttribute('href', '/studio');
        expect(screen.queryByText('Share a creative brief to start.')).toBeNull();
        click('View agent work');
        expect(link()).toHaveAttribute('href', '/studio');
        rerender(<Workspace {...workspace} />);
        expect(link()).toBeNull();
        rerender(<Workspace {...workspace} studioUrl="/studio" operator />);
        expect(link()).toBeNull();
    });

    it('creates multiple versions with the chosen placement and optional logo, independently of ad copy', () => {
        render(<CreativeStudio {...studio} />);
        expect(poll).not.toHaveBeenCalled();
        expect(button('Generate image')).toBeDisabled();
        expect(screen.getByText('77 of 100 attempts left this month')).toBeInTheDocument();
        type('Image prompt', 'A city bike in warm light');
        type('Image name (optional)', 'Summer ride');
        fireEvent.change(screen.getByRole('combobox', { name: 'Format' }), { target: { value: 'story' } });
        click('3');
        fireEvent.click(screen.getByLabelText('Include brand logo'));
        click('Generate 3 versions');
        expect(post).toHaveBeenCalledExactlyOnceWith('/generate', {
            prompt: 'A city bike in warm light', title: 'Summer ride', parent_uuid: null, format: 'story', use_logo: true, count: 3,
        }, expect.objectContaining({ preserveScroll: true }));
    });

    it('polls for queued images, guards the concurrency limit and accounts for monthly attempts', () => {
        const queued = { ...image, status: 'queued', imageUrl: null };
        const { rerender } = render(<CreativeStudio {...studio} assets={[queued]} />);
        expect(poll).toHaveBeenCalledWith(4000, { only: ['assets', 'quota', 'copy'] });
        type('Image prompt', 'New test image');
        click('3');
        expect(button('Generate 3 versions')).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Export' })).toBeNull();
        rerender(<CreativeStudio {...studio} assets={[image]} quota={{ remaining: 1, limit: 100 }} />);
        expect(button('Generate 3 versions')).toBeDisabled();
        click('1');
        expect(button('Generate image')).toBeEnabled();
        expect(screen.getByLabelText('Image prompt')).toHaveValue('New test image');
    });

    it('retains the selected source, follows edits back to their original and recovers failed prompts', () => {
        const edit = { ...image, uuid: 'b', parentUuid: 'a', kind: 'edit', title: 'At dusk' };
        const failed = { ...image, uuid: 'c', title: 'Failed draft', status: 'failed', error: 'Try a simpler request.' };
        render(<CreativeStudio {...studio} assets={[edit, failed, image]} />);
        click('Version history');
        expect(screen.queryByText('Failed draft')).toBeNull();
        click(/City bikes/);
        click('Edit image');
        type('Edit instructions', 'Swap the sky for a sunset');
        click('Generate edit');
        expect(post).toHaveBeenCalledWith('/generate', expect.objectContaining({
            parent_uuid: 'a', format: 'story', prompt: 'Swap the sky for a sunset', use_logo: false,
        }), expect.anything());
        click('All');
        click(/Failed draft/);
        expect(screen.getByRole('alert')).toHaveTextContent('Try a simpler request.');
        click('Review prompt');
        expect(screen.getByLabelText('Image prompt')).toHaveValue(image.prompt);
    });

    it('reviews a single image without submitting publication or any unrelated changes', () => {
        const { rerender } = render(<CreativeStudio {...studio} assets={[image]} />);
        click('Favourite');
        expect(post).toHaveBeenCalledExactlyOnceWith('/review', { favourite: true }, expect.anything());
        rerender(<CreativeStudio {...studio} assets={[]} />);
        rerender(<CreativeStudio {...studio} assets={[{ ...image, favourite: true }]} />);
        click('Approve');
        expect(post).toHaveBeenLastCalledWith('/review', { approved: true }, expect.anything());
        click('Approved');
        expect(screen.getByText('No images match this filter yet.')).toBeInTheDocument();
    });

    it('saves a reference in the library and prepares an edit without submitting generation', async () => {
        const reference = { ...image, uuid: 'upload', kind: 'upload' };
        post.mockImplementationOnce((url, payload, options) => options.onSuccess({ props: { assets: [reference] } }));
        const { rerender } = render(<CreativeStudio {...studio} />);
        click('Upload a reference');
        const file = new File(['x'], 'photo.jpg', { type: 'image/jpeg' });
        fireEvent.change(await screen.findByLabelText(/Reference image/), { target: { files: [file] } });
        expect(button('Upload and use')).toBeEnabled();
        fireEvent.submit(button('Upload and use').form);
        expect(post).toHaveBeenCalledExactlyOnceWith('/upload', { image: file, title: '' }, expect.anything());
        rerender(<CreativeStudio {...studio} assets={[reference]} />);
        expect(screen.getByLabelText('Edit instructions')).toHaveValue('');
        click('Remove reference');
        expect(screen.getByLabelText('Image prompt')).toBeInTheDocument();
    });

    it('requires explicit review and saving of suggested brand details', async () => {
        const { rerender } = render(<CreativeStudio {...studio} />);
        click('Brand kit');
        await screen.findByRole('dialog');
        click('Suggest from website');
        expect(post).toHaveBeenCalledExactlyOnceWith('/import', {}, expect.anything());
        const suggestions = { name: 'Bikes', colour: '#11aa33', voice: 'Modern' };
        rerender(<CreativeStudio {...studio} suggestions={suggestions} />);
        expect(screen.getByLabelText('Brand name')).toHaveValue(business.name);
        click('Apply suggestions to form');
        expect(screen.getByLabelText('Brand name')).toHaveValue('Bikes');
        expect(post).toHaveBeenCalledTimes(1);
        click('Save brand kit');
        expect(post).toHaveBeenLastCalledWith('/brand', { ...suggestions, logo: null, remove_logo: false }, expect.anything());
    });

    it('reuses existing producer concepts and displays performance separately from the image prompt', async () => {
        const report = { ...copy, status: 'completed', directions: ['Show a cycle lane'], metrics: [{ label: 'Ad conversions', value: 87 }] };
        render(<CreativeStudio {...studio} copy={report} />);
        click('Ad copy');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByText('87')).toBeInTheDocument();
        click('Use as image prompt');
        expect(screen.getByLabelText('Image prompt')).toHaveValue('Show a cycle lane');
        expect(post).not.toHaveBeenCalled();
    });

    it('shares a brief only on request and polls while copy is drafting', async () => {
        const { rerender } = render(<CreativeStudio {...studio} />);
        click('Ad copy');
        await screen.findByRole('dialog');
        type('Creative brief', 'Spring sale\nA local offer');
        click('Share brief and draft copy');
        expect(post).toHaveBeenCalledExactlyOnceWith('/brief', { brief: 'Spring sale\nA local offer' }, expect.anything());
        rerender(<CreativeStudio {...studio} copy={{ ...copy, status: 'running' }} />);
        expect(poll).toHaveBeenCalled();
        expect(button('Drafting ad copy…')).toBeDisabled();
        rerender(<CreativeStudio {...studio} copy={{ ...copy, status: 'completed', descriptions: ['Check your bike.'] }} />);
        expect(screen.getByText('Check your bike.')).toBeInTheDocument();
        expect(screen.queryByText(/drafting/i)).toBeNull();
        expect(button('Share brief and draft copy')).toBeEnabled();
    });

    it('keeps original downloads clean and sends overlay text only in a binary POST', async () => {
        render(<CreativeStudio {...studio} assets={[image]} copy={{ ...copy, headlines: ['Buy now'] }} />);
        click('Export');
        const dialog = within(await screen.findByRole('dialog'));
        expect(dialog.getByRole('link', { name: 'Download JPG' })).toHaveAttribute('href', '/download?format=story&overlay=0');
        expect(dialog.getByRole('link', { name: 'Download pack' })).toHaveAttribute('href', '/download?format=pack&overlay=0');
        fireEvent.click(dialog.getByLabelText('Add headline and call to action'));
        expect(dialog.getByRole('link', { name: 'Download original' })).toHaveAttribute('href', '/download?format=original&overlay=0');
        expect(dialog.getByLabelText('Headline')).toHaveValue('Buy now');
        type('Call to action', '');
        expect(button('Download pack')).toBeDisabled();
        type('Call to action', 'Learn more');
        binary.mockRejectedValueOnce({ response: { status: 422, data: { text: async () => '{"errors":{"headline":["Please shorten the headline."]}}' } } });
        click('Download pack');
        expect(binary).toHaveBeenCalledExactlyOnceWith('/download', {
            format: 'pack', overlay: 1, headline: 'Buy now', cta: 'Learn more',
        }, expect.objectContaining({ responseType: 'blob' }));
        expect(await dialog.findByRole('alert')).toHaveTextContent('Please shorten the headline.');
    });
});

describe('Creative Review', () => {
    const workspace = { business, workspaceUrl: '/workspace', indexUrl: '/reviews', reviews: [] };
    const review = { uuid: 'r', version: 1, status: 'pending', person: 'Taylor', sharedAt: image.createdAt, preview: '/preview', caption: 'Our first ride' };

    it('lets members find their reviews without a Studio library link', () => {
        render(<Workspace business={business} hires={[]} enabled canApprove={false} creativeReviewsUrl="/reviews" />);
        expect(screen.getByRole('link', { name: 'Creative Review' })).toHaveAttribute('href', '/reviews');
        expect(screen.queryByText('Open Creative Studio')).toBeNull();
    });

    it('shares one finished draft only after a reviewer is picked and the owner confirms', () => {
        const { rerender } = render(<CreativeStudio {...studio} assets={[image]} urls={{ ...studio.urls, reviews: '/reviews' }} />);
        expect(screen.getByRole('link', { name: 'Share for review' })).toHaveAttribute('href', '/reviews?asset=a');
        const composer = { uuid: 'a', caption: 'Our first ride', copy: ['Go further'], preview: '/thumb', url: '/share',
            reviewers: [{ uuid: 't', name: 'Taylor', email: 't@example.com' }, { uuid: 'r', name: 'Rowan', email: 'r@example.com' }] };
        rerender(<CreativeReviews {...workspace} composer={composer} />);
        expect(screen.getByLabelText('Caption (optional)')).toHaveValue('Our first ride');
        expect(button('Share for review')).toBeDisabled();
        fireEvent.click(screen.getByLabelText(/Taylor/));
        fireEvent.click(screen.getByText('Use copy from Ad Creative Producer'));
        click('Go further');
        expect(post).not.toHaveBeenCalled();
        click('Share for review');
        expect(post).toHaveBeenCalledExactlyOnceWith('/share', { asset: 'a', caption: 'Go further', reviewers: ['t'] }, undefined);
    });

    it('explains the AI disclosure and sends only feedback for the selected draft', () => {
        render(<CreativeReviews {...workspace} reviews={[{ ...review, feedbackUrl: '/feedback' }]} />);
        expect(screen.getByText(/connected AI apps/)).toBeInTheDocument();
        expect(screen.queryByText('Creative Studio')).toBeNull();
        expect(screen.queryByText('Stop sharing this version')).toBeNull();
        expect(button('Send feedback')).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Request changes'));
        expect(screen.getByLabelText('What should change?')).toBeRequired();
        type('What should change?', 'Move the bike left');
        click('Send feedback');
        expect(post).toHaveBeenCalledExactlyOnceWith('/feedback', { status: 'changes_requested', comment: 'Move the bike left' }, undefined);
    });

    it('keeps revision instructions separate from feedback and requires a new share', () => {
        const sent = { ...review, sent: true, status: 'changes_requested', comment: 'Add trees', reviseUrl: '/revision', revokeUrl: '/stop' };
        const { rerender } = render(<CreativeReviews {...workspace} reviews={[sent]} />);
        fireEvent.click(screen.getByText('Create a private revision'));
        const prompt = screen.getByLabelText(/How should Ad Creative Producer/);
        expect(prompt).toHaveValue('');
        fireEvent.change(prompt, { target: { value: 'Add pine trees' } });
        click('Generate private revision');
        expect(post).toHaveBeenCalledExactlyOnceWith('/revision', { prompt: 'Add pine trees' }, undefined);
        rerender(<CreativeReviews {...workspace} reviews={[{ ...sent, revision: { status: 'queued' } }]} />);
        expect(poll).toHaveBeenCalledWith(4000, { only: ['reviews'] });
        rerender(<CreativeReviews {...workspace} reviews={[{ ...sent, revision: { status: 'ready', url: '/reviews?asset=b' } }]} />);
        expect(screen.getByRole('link', { name: 'Review and share revision' })).toHaveAttribute('href', '/reviews?asset=b');
        rerender(<CreativeReviews {...workspace} reviews={[{ ...sent, revisionShared: true }]} />);
        expect(screen.getByText(/A newer version has been shared/)).toBeVisible();
        expect(screen.queryByText('Create a private revision')).toBeNull();
        expect(post).toHaveBeenCalledTimes(1);
    });
});
