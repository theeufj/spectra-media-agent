import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import ContentStudio from '@/Pages/Agents/ContentStudio';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async importOriginal => ({
    ...(await importOriginal()), Head: () => null, Link: ({ children, href }) => <a href={href}>{children}</a>, usePoll: vi.fn(),
}));

const publishing = {
    meta: { ready: true, url: '/meta' }, google: { ready: true, url: '/google' },
    disconnectUrl: '/disconnect', selectUrl: '/select', cancelUrl: '/cancel',
    pending: null,
};
const options = [
    { id: 'one', channel: 'instagram', label: '@local' },
    { id: 'two', channel: 'facebook', label: 'Store' },
    { id: 'three', channel: 'facebook', label: 'Workshop' },
];
const pending = { id: 'grant', options };
const channels = {
    facebook: { assigned: true, label: 'Facebook', agent: 'Ad Creative Producer' },
    instagram: { assigned: true, label: 'Instagram', agent: 'Ad Creative Producer' },
    google_business_profile: { assigned: true, label: 'Google Business Profile', agent: 'SEO Auditor' },
};
const page = (props = {}) => <ContentStudio channels={channels} publishing={publishing} month="2027-01" today="2027-01-01"
    indexUrl="/content" workspaceUrl="/workspace" studioUrl="/studio" business={{uuid:'biz',name:'Shop'}}
    posts={[]} copy={{}} timezone="Australia/Sydney" assets={[]} {...props} />;
const dialog = () => within(screen.getByRole('dialog'));
const button = name => screen.getByRole('button', { name });
const click = name => fireEvent.click(button(name));
const toggle = name => fireEvent.click(dialog().getByRole('checkbox', { name }));
const portfolio = 'Find Pages linked to a Meta business portfolio';
const choose = (name, value) => fireEvent.change(dialog().getByRole('combobox', { name }), { target: { value } });
beforeEach(() => {
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
    vi.spyOn(router, 'post').mockImplementation(() => {});
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('Content Studio publishing access', () => {
    it('requests one Meta sign-in for only the chosen channels', () => {
        render(page());
        click('Connect channels');
        expect(button('Continue with Meta')).toBeDisabled();
        toggle('Instagram');
        toggle('Facebook');
        expect(router.post).not.toHaveBeenCalled();
        click('Continue with Meta');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/meta', { channels: ['facebook', 'instagram'] }, expect.anything());
        act(() => router.post.mock.calls[0][2].onStart());
        expect(button('Continue with Google')).toBeDisabled();
    });

    it('explains the optional portfolio permission before explicitly requesting it for Facebook', () => {
        render(page());
        click('Manage access');
        const option = dialog().getByRole('checkbox', { name: portfolio });
        expect(option).not.toBeChecked();
        expect(option).toHaveAccessibleDescription(/read and change business settings.*only to find eligible Pages/);
        toggle('Facebook');
        toggle(portfolio);
        expect(router.post).not.toHaveBeenCalled();
        click('Continue with Meta');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/meta', {
            channels: ['facebook'], business_portfolio: true,
        }, expect.anything());
    });

    it('omits portfolio access when the owner deselects it', () => {
        render(page());
        click('Manage access');
        toggle('Facebook');
        toggle(portfolio);
        toggle(portfolio);
        click('Continue with Meta');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/meta', { channels: ['facebook'] }, expect.anything());
    });

    it('keeps Facebook off when the owner wants Instagram alone', () => {
        render(page());
        click('Manage access');
        toggle('Instagram');
        click('Continue with Meta');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/meta', { channels: ['instagram'] }, expect.anything());
    });

    it('requests Google Business Profile separately and explains its management permission', () => {
        render(page());
        click('Connect channels');
        toggle('Facebook');
        toggle(portfolio);
        expect(dialog().getByText(/manage your Business Profiles/)).toBeVisible();
        click('Continue with Google');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/google', { channels: ['google_business_profile'] }, expect.anything());
    });

    it('requires explicit destinations and sends only the last choice per selected channel', () => {
        render(page({ publishing: { ...publishing, pending } }));
        expect(button('Connect selected accounts')).toBeDisabled();
        choose('Facebook destination', 'two');
        choose('Instagram destination', 'one');
        choose('Facebook destination', 'three');
        choose('Instagram destination', '');
        expect(router.post).not.toHaveBeenCalled();
        click('Connect selected accounts');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/select', { id: 'grant', choices: ['three'] }, expect.anything());
    });

    it('discards a pending grant without saving any destination when closed', () => {
        render(page({ publishing: { ...publishing, pending } }));
        choose('Facebook destination', 'two');
        click('Close');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/cancel', { id: 'grant' }, expect.anything());
    });

    it('shows setup guidance for unavailable providers and inactive agents', () => {
        render(page({
            channels: { ...channels, google_business_profile: { ...channels.google_business_profile, assigned: false } },
            publishing: { ...publishing, meta: { ready: false } },
        }));
        click('Connect channels');
        expect(dialog().queryByRole('button', {name: /Continue/})).toBeNull();
        expect(dialog().queryByRole('checkbox', { name: portfolio })).toBeNull();
        expect(dialog().getByText(/activate SEO Auditor/)).toBeVisible();
        expect(dialog().getByText(/enable Meta publishing/)).toBeVisible();
    });

    it('allows a paused connection to be removed only after a cancellation warning', () => {
        render(page({ channels: { ...channels, instagram: {
            ...channels.instagram, bound: true, assigned: false, revision: 2, destination: '@local',
        } } }));
        click('Manage channels');
        expect(dialog().queryByRole('checkbox', { name: 'Instagram' })).toBeNull();
        click('Disconnect Instagram');
        expect(dialog().getByText(/queued posts and scheduled posts/)).toBeVisible();
        click('Keep connected');
        expect(router.post).not.toHaveBeenCalled();
        click('Disconnect Instagram');
        click('Confirm disconnect');
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/disconnect', { channel: 'instagram', revision: 2, confirm: true }, expect.anything());
    });

    it('shows the provider error and keeps sign-in available', () => {
        render(page({ publishingError: 'Permission declined.' }));
        expect(screen.getByRole('alert')).toHaveTextContent('Permission declined.');
        click('Connect channels');
        expect(dialog().getByRole('alert')).toHaveTextContent('Permission declined.');
        expect(button('Continue with Google')).toBeEnabled();
    });

    it('offers account setup directly from an unconnected draft', () => {
        render(page({ focus: 'post', posts: [{ uuid: 'post', status: 'draft', input: { message: 'Hello' },
            channel: 'facebook', day: '2027-01-01', revision: 1 }] }));
        fireEvent.click(dialog().getByRole('button', { name: 'Manage access' }));
        expect(dialog().getByRole('button', { name: 'Continue with Meta' })).toBeDisabled();
        expect(router.post).not.toHaveBeenCalled();
    });
});
