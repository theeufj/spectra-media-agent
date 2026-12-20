import React from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import SignupFunnel from '@/Pages/Admin/SignupFunnel';

afterEach(() => { cleanup(); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

const sources = { google: 'Google campaign', organic_google: 'Google organic', chatgpt: 'ChatGPT', unattributed: 'Unattributed' };

it('keeps an empty cohort distinct from historical zero visits and requests the filtered report', () => {
    const visit = vi.spyOn(router, 'get').mockImplementation(() => {});
    vi.stubGlobal('route', () => '/admin/conversions');
    render(<SignupFunnel report={{
        filters: { funnel_from: '2026-11-20', funnel_to: '2026-11-22' },
        campaigns: ['spectra_9'],
        source_labels: sources,
        as_of: '2026-11-22T03:00:00+00:00',
        first_observed_at: null,
        journeys: 0,
        excluded: { bot: { journeys: 29, landing_visible: 29 }, internal_test: { journeys: 4, landing_visible: 3 } },
    }} />);
    expect(screen.getByText(/Automated 29 · Internal tests 3/)).toBeInTheDocument();
    expect(screen.getByText('https://sitetospend.com/?sts_test=1')).toBeInTheDocument();
    expect(screen.getByRole('status').textContent).toMatch(/No observed journeys match/);
    expect(screen.queryByRole('table', { name: 'Results by entry device' })).toBeNull();
    expect(screen.queryByRole('region', { name: 'Homepage delivery' })).toBeNull();
    expect(screen.getByText(/Earlier visits cannot be reconstructed/)).toBeTruthy();
    expect(screen.getByText(/paid ad attribution are unverified for this cohort/)).toBeTruthy();
    fireEvent.click(screen.getByText(/Filter sessions/));
    expect(screen.getByRole('option', { name: 'Google organic' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'ChatGPT' })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Entry source'), { target: { value: 'google' } });
    fireEvent.change(screen.getByLabelText('Campaign'), { target: { value: 'spectra_9' } });
    fireEvent.change(screen.getByLabelText('Entry destination'), { target: { value: 'google_ads_service' } });
    fireEvent.click(screen.getByRole('button', { name: 'Apply filters' }));
    expect(visit).toHaveBeenCalledWith('/admin/conversions', {
        funnel_from: '2026-11-20', funnel_to: '2026-11-22', funnel_source: 'google', funnel_campaign: 'spectra_9', funnel_entry_surface: 'google_ads_service',
    }, expect.objectContaining({ only: ['signup_funnel', 'errors'] }));
});

it('shows the ordered preview path, registrations outside it and a filtered direct-entry link', () => {
    vi.stubGlobal('route', (name, filters) => '/admin/conversions?' + new URLSearchParams(filters).toString());
    const stageNames = ['landing_view', 'landing_visible', 'signup_cta_clicked', 'preview_started', 'preview_submitted', 'preview_succeeded', 'save_clicked', 'signup_viewed', 'signup_started', 'signup_submitted', 'signup_completed', 'signup_saved_draft', 'email_verified', 'paid_subscription'];
    const steps = Object.fromEntries(stageNames.map(key => [key, { reached: 0, both: 0, missing: 0, baseline_count: 0, dropoff_percent: null }]));
    steps.signup_completed.reached = 2;
    steps.paid_subscription.both = 1;
    render(<SignupFunnel report={{
        filters: { funnel_from: '2026-11-20', funnel_to: '2026-11-22', funnel_source: 'google' },
        campaigns: [],
        as_of: '2026-11-25T03:00:00+00:00',
        first_observed_at: '2026-11-20T05:00:00+00:00',
        journeys: 4, failures: [], steps,
        homepage_delivery: { served: 3, visible: 2, ready: 1 },
        source_labels: sources,
        by_source: { google: { journeys: 4, landing_visible: 4, preview_succeeded: 2, save_clicked: 1, signup_completed: 1, paid_subscription: 0 } },
        by_guide: { 'what-is-smart-bidding': { title: 'Smart Bidding', journeys: 1, landing_visible: 1, preview_succeeded: 1, save_clicked: 0, signup_completed: 0, paid_subscription: 0 } },
        by_device: {
            phone: { journeys: 3, preview_submitted: 2, preview_succeeded: 2, paired_preview_succeeded: 1, signup_saved_draft: 1, signup_completed: 1 },
            unknown: { journeys: 1, preview_submitted: 0, preview_succeeded: 0, paired_preview_succeeded: 0, signup_saved_draft: 0, signup_completed: 1 },
        },
        preview_path: {
            landing_visible: { reached: 4, previous: null, missing: null, dropoff_percent: null },
            preview_succeeded: { reached: 2, previous: 4, missing: 2, dropoff_percent: 50 },
            save_clicked: { reached: 1, previous: 2, missing: 1, dropoff_percent: 50 },
            signup_completed: { reached: 1, previous: 1, missing: 0, dropoff_percent: 0 },
            paid_subscription: { reached: 0, previous: 1, missing: 1, dropoff_percent: 100 },
        },
        direct_entry: { journeys: 1, registrations: 1, paid: 1 },
        other_paths: { registrations: 1, paid: 1 },
    }} />);
    const delivery = within(screen.getByRole('region', { name: 'Homepage delivery' }));
    expect(delivery.getAllByRole('definition').map(cell => cell.textContent)).toEqual(['3', '2', '1']);
    expect(delivery.getByText(/partway through 20 Dec 2026/)).toHaveTextContent(/missing signal does not prove/);
    const table = within(screen.getByRole('table', { name: 'Ad preview conversion funnel' }));
    const sourceTable = within(screen.getByRole('table', { name: 'Entry source' }));
    expect(sourceTable.getByRole('row', { name: 'Google campaign 4 4 2 1 1 0' })).toBeVisible();
    const guideTable = within(screen.getByRole('table', { name: 'First guide' }));
    expect(guideTable.getByRole('row', { name: 'Smart Bidding 1 1 1 0 0 0' })).toBeVisible();
    expect(screen.getByText(/had the largest drop by session count/)).toHaveTextContent('Ad preview displayed');
    expect(table.getByRole('row', { name: /Save ad draft clicked/ })).toHaveTextContent('1 (50%)');
    expect(table.getByRole('row', { name: /First paid subscription/ })).toHaveTextContent('1 (100%)');
    const devices = within(screen.getByRole('table', { name: 'Results by entry device' }));
    expect(devices.getByRole('columnheader', { name: 'Phone (3)' })).toBeVisible();
    expect(devices.getByRole('columnheader', { name: 'Unknown (1)' })).toBeVisible();
    const deviceCells = label => within(devices.getByRole('row', { name: label })).getAllByRole('cell').map(cell => cell.textContent);
    expect(deviceCells(/Preview requested/)).toEqual(['2 (66.7%)', '0 (0%)']);
    expect(deviceCells(/Preview shown/)).toEqual(['2 (66.7%)', '0 (0%)']);
    expect(deviceCells(/Draft saved/)).toEqual(['1 (33.3%)', '0 (0%)']);
    expect(deviceCells(/Signed up/)).toEqual(['1 (33.3%)', '1 (100%)']);
    expect(deviceCells(/Requests completed/)).toEqual(['50%', '—']);
    expect(screen.getByText(/Outside the observed preview-and-save sequence/, { selector: 'p' })).toHaveTextContent('1 completed registration and 1 first payment');
    expect(screen.getByRole('link', { name: 'View direct-entry cohort' })).toHaveAttribute('href', expect.stringContaining('funnel_entry_surface=register'));
    fireEvent.click(screen.getByText(/Filter sessions/));
    expect(screen.getByRole('option', { name: 'Pricing' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'Blog and guides' })).toBeInTheDocument();
});
