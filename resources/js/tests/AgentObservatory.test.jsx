import React from 'react';
import { expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import AgentObservatory, { summary } from '@/Pages/Admin/AgentObservatory';

vi.mock('@inertiajs/react', () => ({ Link: ({ href, children }) => <a href={href}>{children}</a>, router: { get: vi.fn(), reload: vi.fn() } }));
vi.mock('@/Pages/Admin/AdminShell', () => ({ default: ({ children }) => children }));

it('keeps a measured zero separate from a missing measurement', () => {
    const trial = status => summary({ event: 'trial_outcome', status, evidence: { performance: { impressions: 1, clicks: 0 } } });
    expect(trial('measured')).toContain('0 clicks');
    expect(trial('unavailable')).toContain('not been measured');
});

it('shows evidence, origin and explicit unconfirmed impact, with read-only filters', () => {
    vi.stubGlobal('route', name => '/' + name);
    const focus = { run_id: 'abc', job: 'CheckGoogleSearchDelivery', status: 'completed', attempt: 1, origin: 'schedule', campaign_id: 123, started_at: '2026-12-18 13:00:00' };
    const metrics = { runs:1, without_steps:0, statuses:{}, writes:{verified:1,recorded:1,scheduled_verified:1,unverified:0,rejected:0}, incidents:{active_in_window:0,resolved:0,overdue:0}, trials:{measured:0}, open:[], ai:{calls:0,scoped:0,linked:0}, by_agent:[] };
    const timeline = [{ id:1, status:'verified', event:'platform_write', evidence:{action:'keyword_expansion', platform:'google', resource_id:'123456'} }];
    render(<AgentObservatory filters={{days:1, view:'all'}} period={{until:'2026-12-18T13:02:00Z'}} jobs={[focus.job]} metrics={metrics} runs={[focus]} focus={focus} timeline={timeline} related={[]} />);
    expect(screen.getByText(/Scheduled · Attempt 1/)).toBeInTheDocument();
    expect(screen.getByText(/Business impact is unconfirmed/)).toBeInTheDocument();
    fireEvent.click(screen.getByText('View evidence'));
    expect(screen.getByText('123456')).toBeVisible();
    fireEvent.click(screen.getByRole('button',{name:'Platform changes'}));
    expect(router.get).toHaveBeenCalledWith('/admin.agent-observatory',{ days:1,view:'writes' },expect.any(Object));
    vi.unstubAllGlobals();
});

it('shows staged choices, a separate draft and the measured Google rating without suggesting publication', () => {
    vi.stubGlobal('route', name => '/' + name);
    const focus = { run_id:'def', job:'ReviewCampaignFindings', status:'attention', attempt:1, origin:'schedule', campaign_id:15, started_at:'2026-12-18 13:00:00' };
    const metrics = { runs:1, statuses:{}, writes:{verified:0,recorded:0,scheduled_verified:0}, incidents:{active_in_window:0,resolved:0,overdue:0}, trials:{measured:0}, open:[], ai:{calls:0,scoped:0,linked:0}, by_agent:[] };
    const timeline = [
        { id:1, event:'strategy_generation', status:'historical', campaign_id:1, evidence:{until:'2026-12-10',observed:{campaign_id:15}} },
        { id:2, event:'search_copy_suggestions', status:'staged', evidence:{source:'reviewed_draft'}, suggestions:{headlines:['Preview an ad']} },
        { id:3, event:'strength_follow_up', status:'observed', evidence:{reason:'original_copy_unchanged',before:'POOR',observed:'POOR',review_run:'review'} },
    ];
    render(<AgentObservatory filters={{days:1, view:'all'}} period={{until:'2026-12-18T13:02:00Z'}} jobs={[focus.job]} metrics={metrics} runs={[focus]} focus={focus} timeline={timeline} related={[]} />);
    expect(screen.getByText(/Campaign #15 is serving/)).toBeVisible();
    expect(screen.getByText('Preview an ad')).toBeVisible();
    expect(screen.getByText(/existing ad remains unchanged/)).toBeVisible();
    expect(screen.getByText(/This check found POOR/)).toBeVisible();
    fireEvent.click(screen.getByText('Open original review'));
    expect(router.get).toHaveBeenCalledWith('/admin.agent-observatory',expect.objectContaining({run:'review'}),expect.any(Object));
    vi.unstubAllGlobals();
});
