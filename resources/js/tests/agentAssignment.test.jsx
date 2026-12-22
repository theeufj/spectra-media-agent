import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import AssignmentForm from '@/Pages/Agents/AssignmentForm';

const post = vi.hoisted(() => vi.fn());
const onClose = vi.fn();
const business = { uuid: 'city', name: 'City Cycles', website: 'https://example.org', timezone: 'Australia/Sydney' };
const roles = {
    seo_auditor: ['audit', 'recheck'],
    tag_manager: ['inspect'],
    conversion_manager: ['reconcile'],
    reporting_analyst: ['report'],
    paid_media_manager: ['review'],
    competitor_analyst: ['compare'],
    ad_creative_producer: ['draft'],
};

vi.mock('@inertiajs/react', () => ({
    useForm: (initial) => {
        const [data, setData] = React.useState(initial);
        return {
            data, setData, errors: {}, processing: false, clearErrors: () => {},
            post: (url, options) => post(url, data, options),
        };
    },
}));

const sources = [
    { uuid: 'sale', kind: 'provider', name: 'Bookings', currency: 'AUD' },
    { uuid: 'web', kind: 'website', name: 'Event store', currency: 'AUD' },
    { uuid: 'old', kind: 'performance', name: 'Old account', currency: 'AUD', revoked_at: '2026-12-21' },
    { uuid: 'uk', kind: 'performance', name: 'UK campaigns', currency: 'GBP' },
    { uuid: 'sem', kind: 'performance', name: 'Search', currency: 'AUD' },
    { uuid: 'social', kind: 'performance', name: 'Social', currency: 'AUD' },
];

function show(key, hire = null) {
    const role = { key, name: key.replaceAll('_', ' '), actions: roles[key], description: 'Review the results' };
    render(<AssignmentForm business={business} role={role} hire={hire} onClose={onClose} sources={sources} />);
}

function change(label, value) {
    fireEvent.change(screen.getByLabelText(label), { target: { value } });
}

function save() {
    fireEvent.click(screen.getByRole('button', { name: /Assign agent|Save changes/ }));
}

beforeEach(() => vi.clearAllMocks());
afterEach(() => cleanup());

describe('operator assignment', () => {
    it('submits the business, public page and explicit modes without starting a job', () => {
        show('seo_auditor');
        expect(screen.getByLabelText('Public page URL')).toHaveValue(business.website);
        change('Public page URL', 'https://example.org/service');
        change('Recheck', 'approval');
        fireEvent.click(screen.getByRole('checkbox'));
        save();
        expect(post).toHaveBeenCalledExactlyOnceWith('/__route__/admin.agents.assign/city', {
            role: 'seo_auditor', hire: null, version: null, url: 'https://example.org/service',
            weekly: true, actions: { audit: 'automatic', recheck: 'approval' },
        }, expect.objectContaining({ onSuccess: expect.any(Function) }));
        expect(onClose).not.toHaveBeenCalled();
        post.mock.calls[0][2].onSuccess();
        expect(onClose).toHaveBeenCalledOnce();
    });

    it('keeps the assignment version, drops unrelated settings and disables a blocked schedule', () => {
        show('seo_auditor', {
            uuid: 'existing', version: 3, status: 'paused', weekly: true,
            modes: { audit: 'approval' }, settings: { url: 'https://example.org/bikes', unexpected_key: 'private' },
        });
        expect(screen.getByLabelText('Public page URL')).toHaveValue('https://example.org/bikes');
        expect(screen.getByLabelText('Recheck')).toHaveValue('blocked');
        expect(screen.getByRole('checkbox')).toBeChecked();
        expect(screen.getByText(/cancels pending work/)).toBeInTheDocument();
        change('Audit', 'blocked');
        expect(screen.queryByRole('checkbox')).toBeNull();
        save();
        expect(post.mock.calls[0][1]).toEqual({
            role: 'seo_auditor', hire: 'existing', version: 3, url: 'https://example.org/bikes',
            weekly: false, actions: { audit: 'blocked', recheck: 'blocked' },
        });
    });

    it.each([
        ['tag_manager', 'Expected tag ID (optional)', 'container_id', 'GTM-TAG123'],
        ['competitor_analyst', 'Competitor page URL', 'competitor_url', 'https://rival.org/sales'],
        ['ad_creative_producer', 'Creative brief', 'brief', 'Bicycle servicing\nFor local commuters'],
        ['conversion_manager', 'Conversion events CSV', 'events_csv', 'source,reference\nprovider,A123\nwebsite,A123'],
    ])('collects the agreed input and limits recurrence for %s', (key, label, field, value) => {
        show(key);
        if (key === 'conversion_manager' || key === 'ad_creative_producer') expect(screen.queryByRole('checkbox')).toBeNull();
        else expect(screen.getByRole('checkbox')).not.toBeChecked();
        change(label, value);
        save();
        expect(post.mock.calls[0][1]).toEqual({
            role: key, hire: null, version: null, url: business.website, weekly: false,
            actions: { [roles[key][0]]: 'automatic' }, [field]: value,
        });
    });

    it('reads CSV text locally, disables a stale weekly schedule and submits the text and daily budget only on save', async () => {
        show('paid_media_manager');
        const csv = 'date,spend,clicks,conversions\n2026-12-01,75.50,52,3';
        const file = new File([csv], 'review.csv', { type: 'text/csv' });
        change('Daily budget', '90.75');
        fireEvent.click(screen.getByRole('checkbox'));
        fireEvent.change(screen.getByLabelText('Choose CSV'), { target: { files: [file] } });
        await waitFor(() => expect(screen.getByLabelText('Daily performance CSV (optional)')).toHaveValue(csv));
        expect(screen.queryByRole('checkbox')).toBeNull();
        expect(post).not.toHaveBeenCalled();
        save();
        expect(post.mock.calls[0][1]).toEqual({
            role: 'paid_media_manager', hire: null, version: null, url: business.website, weekly: false,
            actions: { review: 'automatic' }, daily_budget: '90.75', performance_csv: csv,
        });
    });

    it('allows weekly reporting only from current snapshots and never silently replaces an oversized export', async () => {
        show('reporting_analyst');
        const label = 'Daily performance CSV (optional)';
        const file = new File(['a'.repeat(50001)], 'oversized.csv');
        fireEvent.change(screen.getByLabelText('Choose CSV'), { target: { files: [file] } });
        expect(await screen.findByRole('alert')).toHaveTextContent(/50,000 characters/);
        expect(screen.getByRole('button', { name: 'Assign agent' })).toBeDisabled();
        change(label, 'date,spend,clicks,conversions\n2026-12-01,75.50,52,3');
        expect(screen.queryByRole('checkbox')).toBeNull();
        change(label, '');
        expect(screen.getByRole('checkbox')).not.toBeChecked();
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        expect(onClose).toHaveBeenCalledOnce();
        expect(post).not.toHaveBeenCalled();
    });

    it('binds a provider and website to daily checks without forwarding the previous CSV', () => {
        show('conversion_manager');
        change('Conversion events CSV', 'source,reference\nwebsite,A123');
        change('Data input', 'connected');
        expect(screen.queryByLabelText('Conversion events CSV')).toBeNull();
        expect(screen.getByRole('button', { name: 'Assign agent' })).toBeDisabled();
        change('Sales or booking provider', 'sale');
        change('Website events', 'web');
        fireEvent.click(screen.getByRole('checkbox', { name: /Schedule daily checks/ }));
        expect(screen.getByText(/Each day at 08:00 in Australia/)).toBeInTheDocument();
        save();
        expect(post.mock.calls[0][1]).toEqual({
            role: 'conversion_manager', hire: null, version: null, url: business.website, actions: { reconcile: 'automatic' },
            input_mode: 'connected', source_ids: ['sale', 'web'], weekly: true, period: 'daily',
        });
        change('Data input', 'legacy');
        expect(screen.getByLabelText('Conversion events CSV')).toHaveValue('source,reference\nwebsite,A123');
        expect(screen.queryByRole('checkbox')).toBeNull();
    });

    it('only offers active accounts in the selected currency and saves a monthly close', () => {
        show('reporting_analyst');
        change('Data input', 'connected');
        change('Sales or booking provider', 'sale');
        expect(screen.queryByText(/UK campaigns|Old account|Event store/)).toBeNull();
        change('Reporting period', 'monthly');
        fireEvent.click(screen.getByLabelText('Search · AUD'));
        fireEvent.click(screen.getByLabelText('Social · AUD'));
        fireEvent.click(screen.getByRole('checkbox', { name: /Schedule monthly reports/ }));
        save();
        expect(post.mock.calls[0][1]).toEqual({
            role: 'reporting_analyst', hire: null, version: null, url: business.website, actions: { report: 'automatic' },
            input_mode: 'connected', source_ids: ['sale', 'sem', 'social'], weekly: true, period: 'monthly',
        });
    });

    it('requires a new selection after revocation and keeps the saved schedule', () => {
        show('reporting_analyst', {
            uuid: 'existing', version: 3, weekly: true, modes: { report: 'approval' },
            settings: { input_mode: 'connected', period: 'monthly', source_ids: ['old', 'sale'] },
        });
        expect(screen.getByRole('alert')).toHaveTextContent('revoked');
        expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();
        expect(screen.getByRole('checkbox', { name: /Schedule monthly reports/ })).toBeChecked();
        fireEvent.click(screen.getByLabelText('Search · AUD'));
        save();
        expect(post.mock.calls[0][1]).toMatchObject({ source_ids: ['sale', 'sem'], weekly: true, actions: { report: 'approval' } });
    });
});

describe('monitored pages', () => {
    it('saves an explicit SEO scope with independent browser and indexing controls', () => {
        show('seo_auditor');
        change(/Inspection scope/, 'monitor');
        change('Additional approved paths', '/services/*\n/contact');
        change(/Page limit/, '5');
        change(/Frequency if scheduled/, 'daily');
        fireEvent.click(screen.getByLabelText(/Inspect rendered HTML/));
        fireEvent.click(screen.getByLabelText(/Schedule daily/));
        save();
        expect(post.mock.calls[0][1]).toMatchObject({
            monitor: true, paths: '/services/*\n/contact', page_limit: '5', monitor_frequency: 'daily',
            rendered: true, search_console: false, weekly: true,
        });
        expect(post.mock.calls[0][1]).not.toHaveProperty('managed_gtm');
    });

    it('keeps monitored inputs when editing tags and sends no publish rule', () => {
        show('tag_manager', {
            uuid: 'existing', version: 2, status: 'active', weekly: true, modes: { inspect: 'automatic' },
            settings: { url: business.website, monitor: true, paths: '/shop', event_name: 'purchase',
                destination: 'G-TEST', value_cents: 0, container_id: 'GTM-TEST' },
        });
        expect(screen.getByLabelText('Expected value in cents')).toHaveValue(0);
        change('Required fields', 'currency, transaction_id');
        fireEvent.click(screen.getByLabelText(/Review the managed GTM/));
        change(/Inspection scope/, 'single');
        expect(screen.queryByLabelText('Event name')).toBeNull();
        change(/Inspection scope/, 'monitor');
        save();
        expect(post.mock.calls[0][1]).toMatchObject({
            monitor: true, paths: '/shop', event_name: 'purchase', managed_gtm: true, container_id: 'GTM-TEST',
            destination: 'G-TEST', required_fields: 'currency, transaction_id', value_cents: 0,
        });
        expect(post.mock.calls[0][1].actions).toEqual({ inspect: 'automatic' });
    });

    it('drops monitor-only parameters on switching to a source check', () => {
        show('tag_manager');
        change(/Inspection scope/, 'monitor');
        change('Event name', 'purchase');
        change(/Inspection scope/, 'single');
        save();
        expect(post.mock.calls[0][1]).not.toHaveProperty('monitor');
        expect(post.mock.calls[0][1]).not.toHaveProperty('event_name');
    });
});
