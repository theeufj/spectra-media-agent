import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import PostComposer from '@/Components/ContentStudio/PostComposer';

const channels = {
    facebook: { label: 'Facebook', connected: true },
    instagram: { label: 'Instagram', connected: false },
    google_business_profile: { label: 'Google Business Profile', connected: true },
};
const assets = [
    { uuid: 'store', title: 'Storefront', thumbnailUrl: '/thumb/store' },
    { uuid: 'bike', title: 'City bike', thumbnailUrl: '/thumb/bike' },
];
const draft = {
    channel: 'google_business_profile', url: '/posts/one', revision: 4, schedule: '2027-01-21T14:00',
    input: { message: 'Visit our store', cta_url: 'https://example.org/store', asset_uuid: 'store' },
};
const composer = (props = {}) => <PostComposer channels={channels} assets={assets} indexUrl="/posts"
    copy={{ headlines: ['New bikes'], descriptions: ['Open daily'] }} studioUrl="/studio"
    timezone="Australia/Sydney" close={vi.fn()} saved={vi.fn()} {...props} />;
const button = name => screen.getByRole('button', { name });
const click = name => fireEvent.click(button(name));
const toggle = name => fireEvent.click(screen.getByRole('checkbox', { name }));
const change = (name, value) => fireEvent.change(screen.getByLabelText(name), { target: { value } });
const link = /Google Learn more link/;
const date = /Publish on · Australia\/Sydney/;

beforeEach(() => {
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'put').mockImplementation(() => {});
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('Content Studio draft composer', () => {
    it('saves tailored drafts with the selected photo and local date, sharing the link only with Google', () => {
        render(composer({ day: '2027-01-18' }));
        expect(button('Save draft')).toBeDisabled();
        click('Facebook');
        click('Instagram');
        expect(screen.queryByLabelText(link)).toBeNull();
        click('Google Business Profile');
        change('Insert Creative Studio copy', 'New bikes');
        change('Insert Creative Studio copy', 'Open daily');
        toggle('Tailor each caption');
        expect(screen.getByLabelText('Google Business Profile caption')).toHaveValue('New bikes\nOpen daily');
        change('Facebook caption', '  Visit the showroom  ');
        change('Instagram caption', 'A new ride 🚲');
        change(link, 'https://example.org/bikes');
        click('Storefront');
        click('City bike');
        expect(button('Storefront')).toHaveAttribute('aria-pressed', 'false');
        expect(button('City bike')).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByLabelText(date)).toHaveValue('2027-01-18T09:00');
        change(date, '2027-01-18T11:45');
        expect(router.post).not.toHaveBeenCalled();
        click('Save 3 drafts');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/posts', {
            posts: [
                { channel: 'facebook', message: 'Visit the showroom', asset_uuid: 'bike' },
                { channel: 'instagram', message: 'A new ride 🚲', asset_uuid: 'bike' },
                { channel: 'google_business_profile', message: 'New bikes\nOpen daily', asset_uuid: 'bike', cta_url: 'https://example.org/bikes' },
            ],
            schedule: '2027-01-18T11:45',
        }, expect.anything());
        act(() => { router.post.mock.calls[0][2].onStart(); });
        expect(button('Save 3 drafts')).toBeDisabled();
        expect(button('Cancel')).toBeDisabled();
        expect(button('City bike')).toBeDisabled();
    });

    it('drops removed channels, hidden caption variants, photo and schedule when saving shared copy', () => {
        render(composer({ defaults: 'facebook', day: '2027-01-19' }));
        click('Instagram');
        click('Google Business Profile');
        change(link, 'https://example.org/old');
        change('Caption', 'Original');
        toggle('Tailor each caption');
        change('Instagram caption', 'Old version');
        toggle('Tailor each caption');
        change('Caption', 'Shared version');
        click('Google Business Profile');
        click('City bike');
        click('City bike');
        toggle('Plan a publication time');
        expect(screen.queryByLabelText(link)).toBeNull();
        expect(screen.queryByLabelText(date)).toBeNull();
        expect(screen.queryByLabelText('Instagram caption')).toBeNull();
        click('Save 2 drafts');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/posts', {
            schedule: null,
            posts: [
                { channel: 'facebook', message: 'Shared version' },
                { channel: 'instagram', message: 'Shared version' },
            ],
        }, expect.anything());
    });

    it('keeps the tailored caption when the selection returns to one channel', () => {
        render(composer({ defaults: 'facebook' }));
        click('Google Business Profile');
        change('Caption', 'Original');
        toggle('Tailor each caption');
        change('Facebook caption', 'For Facebook');
        change('Google Business Profile caption', 'For Google');
        click('Google Business Profile');
        expect(screen.getByLabelText('Facebook caption')).toHaveValue('For Facebook');
        expect(screen.queryByLabelText('Google Business Profile caption')).toBeNull();
        click('Save draft');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/posts', {
            posts: [{ channel: 'facebook', message: 'For Facebook' }], schedule: null,
        }, expect.anything());
    });

    it('excludes a channel removed while the composer is open, including its optional link', () => {
        const { rerender } = render(composer({ defaults: 'google_business_profile' }));
        change('Caption', 'Updated hours');
        change(link, 'https://example.org/hours');
        rerender(composer({ channels: { facebook: channels.facebook } }));
        expect(screen.queryByLabelText(link)).toBeNull();
        expect(button('Save draft')).toBeDisabled();
        click('Save draft');
        expect(router.post).not.toHaveBeenCalled();
        click('Facebook');
        click('Save draft');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/posts', {
            posts: [{ channel: 'facebook', message: 'Updated hours' }], schedule: null,
        }, expect.anything());
    });

    it('edits a single revision without retaining the previous channel link, image or schedule', () => {
        render(composer({ post: draft }));
        expect(screen.getByLabelText(link)).toHaveValue(draft.input.cta_url);
        expect(screen.getByLabelText(date)).toHaveValue(draft.schedule);
        expect(button('Storefront')).toHaveAttribute('aria-pressed', 'true');
        click('Remove image');
        click('Facebook');
        expect(button('Google Business Profile')).toHaveAttribute('aria-pressed', 'false');
        expect(screen.queryByLabelText(link)).toBeNull();
        toggle('Plan a publication time');
        change('Caption', 'Open until 6pm');
        click('Save draft');
        expect(router.put).toHaveBeenCalledExactlyOnceWith('/posts/one', {
            posts: [{ channel: 'facebook', message: 'Open until 6pm' }],
            revision: 4, schedule: null,
        }, expect.anything());
        expect(router.post).not.toHaveBeenCalled();
    });

    it('duplicates a post as a new draft without the existing revision or publication date', () => {
        render(composer({ post: draft, duplicate: true }));
        expect(screen.queryByLabelText(date)).toBeNull();
        click('City bike');
        change(link, '');
        click('Save draft');
        expect(router.put).not.toHaveBeenCalled();
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/posts', {
            posts: [{ channel: 'google_business_profile', message: draft.input.message, asset_uuid: 'bike' }],
            schedule: null,
        }, expect.anything());
    });

    it('refreshes approved photos without submitting the caption or closing the composer', () => {
        vi.spyOn(router, 'reload').mockImplementation(() => {});
        render(composer({ defaults: 'instagram', assets: [] }));
        change('Caption', 'Save my work');
        click('Refresh images');
        expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['assets'] }));
        expect(screen.getByLabelText('Caption')).toHaveValue('Save my work');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('allows disconnected Instagram to save a caption without an image, never submitting for approval', () => {
        render(composer({ defaults: 'instagram', assets: [] }));
        expect(screen.getByText(/save drafts for disconnected channels/)).toBeVisible();
        expect(screen.getByText(/Instagram needs a photo/)).toBeVisible();
        expect(screen.getByRole('link', { name: /Open Creative Studio/ })).toHaveAttribute('href', '/studio');
        expect(screen.queryByRole('button', { name: /approve|publish|review/i })).toBeNull();
        change('Caption', 'Next week’s hours');
        click('Save draft');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/posts', {
            posts: [{ channel: 'instagram', message: 'Next week’s hours' }], schedule: null,
        }, expect.anything());
        expect(router.put).not.toHaveBeenCalled();
    });
});
