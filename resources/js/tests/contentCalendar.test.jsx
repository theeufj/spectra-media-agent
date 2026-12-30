import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import ContentStudio from '@/Pages/Agents/ContentStudio';

vi.mock('@/Layouts/AgentLayout', () => ({default: ({children}) => <main>{children}</main>}));
vi.mock('@inertiajs/react', async importOriginal => ({
    ...(await importOriginal()), Head: () => null, Link: ({children, href}) => <a href={href}>{children}</a>, usePoll: vi.fn(),
}));

const channels = {
    instagram: {label:'Instagram', connected:true, agent:'Ad Creative Producer'},
    facebook: {label:'Facebook', connected:true, agent:'Ad Creative Producer'},
    google_business_profile: {label:'Google Business Profile', connected:false, agent:'SEO Auditor'},
};
const post = {uuid:'current',channel:'facebook',input:{message:'New opening hours'},status:'review',
    day:'2026-12-03',schedule:'2026-12-03T10:00',decideUrl:'/decision', revision:1, previewUrl:'/preview',
    execution:{uuid:'exec',preview:{Caption:'New opening hours',Destination:'Main store',Time:'03 Dec 2026 10:00 AEDT'},expires_at:'2026-12-02T07:05:00Z'}};
const page = (props={}) => <ContentStudio indexUrl="/content" workspaceUrl="/workspace" business={{uuid:'1',name:'Store'}}
    channels={channels} posts={[post]} assets={[]} copy={{}} month="2026-12" today="2026-12-01" timezone="Australia/Sydney" {...props} />;
const button = name => screen.getByRole('button',{name});
beforeEach(() => {
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
    vi.spyOn(router,'post').mockImplementation(() => {});
    vi.spyOn(router,'get').mockImplementation(() => {});
});
afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('Publishing calendar', () => {
    it('starts one editable caption without setting a publication time or saving it', () => {
        render(page({socialDrafts: [{channel:'facebook', message:'Which bicycle repairs do you need?', day:'2026-12-04'}]}));
        fireEvent.click(screen.getByText(/Caption ideas from Social Media Manager/));
        fireEvent.click(button('Start Facebook draft'));
        expect(screen.getByRole('textbox', {name:'Caption'})).toHaveValue('Which bicycle repairs do you need?');
        expect(screen.getByLabelText('Plan a publication time')).not.toBeChecked();
        expect(button('Save draft')).toBeEnabled();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('prepares only selected dates from a report and never submits captions or approval', () => {
        render(page({socialDrafts: [
            {work:'source', channel:'facebook', message:'Which bicycle repairs do you need?', day:'2026-12-04'},
            {work:'source', channel:'instagram', message:'A bicycle repair checklist', day:'2026-12-05'},
            {work:'source', channel:'google_business_profile', message:'Ask us', day:null},
        ], prepareWeekUrl: '/prepare-week', showSocialDrafts: true}));
        fireEvent.click(screen.getByLabelText('Include Facebook'));
        fireEvent.change(screen.getByLabelText(/Planned time/), {target:{value:'12:15'}});
        expect(screen.queryByLabelText('Include Google Business Profile')).toBeNull();
        fireEvent.click(button('Save selected drafts'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/prepare-week',{
            work:'source', channels:['instagram'], time:'12:15',
        },expect.anything());
    });

    it('shows a real zero and requires owner action before refreshing Meta results', () => {
        render(page({focus:'current', posts:[{...post, status:'succeeded', performanceUrl:'/engagement', canReadPerformance:true,
            engagement:{count:0, metric:'reactions', checked:'2026-12-05T01:00:00Z'}}]}));
        expect(screen.getByText(/0 reactions/)).toBeVisible();
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Refresh shared count'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/engagement', {decision:'share'}, expect.anything());
    });

    it('navigates across year boundaries, filters channels and offers a list view', () => {
        render(page());
        fireEvent.click(button('Next month'));
        expect(router.get).toHaveBeenCalledWith('/content',{month:'2027-01'},expect.anything());
        fireEvent.click(button('List view'));
        expect(screen.getByText(post.input.message)).toBeVisible();
        fireEvent.click(button('Instagram Connected'));
        expect(screen.queryByText(post.input.message)).toBeNull();
        fireEvent.click(button('All channels'));
        expect(screen.getByText(post.input.message)).toBeVisible();
    });
    it('requires a fresh confirmation of the exact review including time and destination', () => {
        render(page());
        fireEvent.click(button(/Facebook 10:00, Needs approval/));
        expect(screen.getByText('Main store')).toBeVisible();
        expect(screen.getByText('03 Dec 2026 10:00 AEDT')).toBeVisible();
        expect(button('Approve and schedule')).toBeDisabled();
        fireEvent.click(screen.getByRole('checkbox'));
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Approve and schedule'));
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/decision',{
            execution_uuid:'exec',decision:'approve',confirm:true,
        },expect.anything());
    });
    it('loads the verified Instagram export before allowing approval and blocks a failed image', () => {
        const photo = {...post, channel:'instagram', input:{...post.input,asset_uuid:'photo'}, reviewImageUrl:'/review/export'};
        render(page({focus:'current', posts:[photo], assets:[{uuid:'photo',title:'Studio portrait',imageUrl:'/original'}]}));
        const image = screen.getByRole('img',{name:'Studio portrait'});
        expect(image).toHaveAttribute('src','/review/export');
        fireEvent.click(screen.getByRole('checkbox'));
        expect(button('Approve and schedule')).toBeDisabled();
        fireEvent.load(image);
        expect(button('Approve and schedule')).toBeEnabled();
        fireEvent.error(image);
        expect(button('Approve and schedule')).toBeDisabled();
        expect(router.post).not.toHaveBeenCalled();
    });
    it('does not offer publication when a reviewed image is unavailable', () => {
        render(page({focus:'current', posts:[{...post,input:{...post.input,asset_uuid:'withdrawn'}}]}));
        fireEvent.click(screen.getByRole('checkbox'));
        expect(button('Approve and schedule')).toBeDisabled();
        fireEvent.click(button('Cancel review'));
        expect(router.post).toHaveBeenCalledWith('/decision',{
            execution_uuid:'exec',decision:'cancel',confirm:false,
        },expect.anything());
    });
    it('keeps a disconnected draft editable without offering a live action', () => {
        render(page({focus:'current', posts:[{...post,channel:'google_business_profile',execution:null,status:'draft'}]}));
        expect(button('Preview for approval')).toBeDisabled();
        fireEvent.click(button('Edit draft'));
        expect(screen.getByRole('textbox',{name:'Caption'})).toHaveValue('New opening hours');
        expect(router.post).not.toHaveBeenCalled();
    });
    it('allows a queued schedule to be cancelled without repeating the approval', () => {
        render(page({focus:'current', posts:[{...post,status:'scheduled'}]}));
        expect(screen.queryByRole('checkbox')).toBeNull();
        fireEvent.click(button('Cancel publication'));
        expect(router.post).toHaveBeenCalledWith('/decision',{
            execution_uuid:'exec',decision:'cancel',confirm:false,
        },expect.anything());
    });
});
