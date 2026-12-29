import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import BusinessFeeds, { ReadHealth } from '@/Pages/Agents/BusinessFeeds';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({ router: { post } }));

const business = { uuid: 'business' };
const assignments = [
    { uuid: 'ads', name: 'Paid Media Manager', shared: false, paused: false },
    { uuid: 'crm', name: 'CRM & Lifecycle Manager', shared: false, paused: true },
];
const sources = [
    { uuid: 'costs', name: 'Campaigns', kind: 'performance', currency: 'AUD', meta: true, available: true, state: 'ready', latest: '2026-12-21' },
    { uuid: 'orders', name: 'Orders', kind: 'provider', currency: 'AUD', available: true, state: 'partial', days: 1 },
];

function show(overrides = {}) {
    render(<BusinessFeeds business={business} access={{
        sources, agents: assignments, selection: [], health: null, version: 'new', ...overrides,
    }} />);
}

describe('Owner approval for business feeds', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (action, params) => [action, params].flat().join('/'));
        post.mockReset();
    });
    afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

    it('shows the Clarity cooldown without directing the owner to reconnect or retry immediately', () => {
        const retry = '2026-12-29T04:30:00Z';
        render(<ReadHealth health={{ state: 'deferred', coverage: { retry_at: retry } }} operator />);
        expect(screen.getByText(/Clarity export limit reached/)).toBeTruthy();
        expect(screen.getByText(/No need to reconnect/).querySelector('time').dateTime).toBe(retry);
        expect(screen.queryByText(/try again|review Connect your data/i)).toBeNull();
    });

    it('requires an explicit selection and posts only the checked feeds and assignments', () => {
        show();
        expect(screen.getByText(/Missing days.*1 of 7 days supplied/)).toBeTruthy();
        expect(screen.getByText(/Latest day 2026-12-21/)).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Save feeds privately' }).disabled).toBe(true);
        fireEvent.click(screen.getByLabelText(/Campaigns/));
        fireEvent.click(screen.getByLabelText(/Paid Media Manager/));
        expect(screen.getByLabelText(/CRM & Lifecycle Manager/).checked).toBe(false);
        expect(screen.getByText(/Connected AI apps/)).toBeTruthy();
        fireEvent.click(screen.getByText('Save and share feeds'));
        expect(post).toHaveBeenCalledWith('agents.feeds.save/business',
            { version: 'new', consent: true, feeds: ['costs'], agents: ['ads'] }, expect.anything());
    });

    it('lets a business save a feed before any agents are assigned', () => {
        show({ agents: [] });
        fireEvent.click(screen.getByLabelText(/Orders/));
        fireEvent.click(screen.getByText('Save feeds privately'));
        expect(post).toHaveBeenCalledWith('agents.feeds.save/business',
            { version: 'new', consent: true, feeds: ['orders'], agents: [] }, expect.anything());
    });

    it('allows an owner to withdraw access after a source disappears without granting other feeds', () => {
        show({ version: 'before', selection: ['retired'], agents: [{ ...assignments[1], shared: true }] });
        expect(screen.queryByText('Refresh reports')).toBeNull();
        expect(screen.getByText('Save and share feeds').disabled).toBe(true);
        fireEvent.click(screen.getByText('Clear selection and access'));
        expect(post).toHaveBeenCalledWith('agents.feeds.save/business',
            { version: 'before', consent: true, feeds: [], agents: [] }, expect.anything());
    });

    it('shows an import warning and only offers refresh for the saved selection', () => {
        show({ version: 'v1', selection: ['orders'], agents: [{ ...assignments[0], shared: true }],
            health: { state: 'partial', lastRead: '2026-12-10T02:00:00Z' } });
        expect(screen.getByText(/Some data missing.*Last successful read/)).toBeTruthy();
        fireEvent.click(screen.getByLabelText(/Campaigns/));
        expect(screen.queryByText('Refresh reports')).toBeNull();
        fireEvent.click(screen.getByLabelText(/Campaigns/));
        fireEvent.click(screen.getByText('Refresh reports'));
        expect(post).toHaveBeenCalledWith('agents.tools.refresh/business/business_feeds', {}, expect.anything());
    });

    it('shows a failed read separately from an expired read', () => {
        render(<><ReadHealth health={{ state: 'error' }} /><ReadHealth health={{ state: 'stale' }} /></>);
        expect(screen.getByText(/Read failed/)).toBeTruthy();
        expect(screen.getByText('Read overdue')).toBeTruthy();
    });
});
