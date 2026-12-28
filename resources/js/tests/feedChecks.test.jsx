import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import DataSources from '@/Pages/Agents/DataSources';
import BusinessFeeds from '@/Pages/Agents/BusinessFeeds';
import { fetchJson } from '@/utils/http';

vi.mock('@inertiajs/react', () => ({ router: { post: vi.fn() }, useForm: data => ({ data, errors: {} }) }));
vi.mock('@/utils/http', () => ({ fetchJson: vi.fn() }));

function show(selection = ['provider']) {
    render(<BusinessFeeds business={{ uuid: 'business' }} access={{
        lastClosedDay: '2026-12-22', timezone: 'Australia/Sydney', version: 'version', selection, agents: [],
        sources: ['provider', 'website'].map(kind => ({
            uuid: kind, kind, name: kind === 'provider' ? 'Shop' : 'Site', available: true, currency: 'AUD', state: 'ready',
        })),
    }} />);
}

describe('Private first-week feed checks', () => {
    beforeEach(() => {
        vi.stubGlobal('route', (name, id) => name + '/' + id);
        fetchJson.mockReset();
    });
    afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

    it('offers an operator a same-currency endpoint only for active, server-fed sources', () => {
        const source = { name: 'Event log', uuid: 'events', kind: 'website', currency: 'AUD' };
        render(<DataSources business={{ uuid: 'business' }} sources={[
            { ...source, name: 'Bookings', kind: 'provider', uuid: 'bookings' }, source,
            { ...source, name: 'Old events', uuid: 'old', revoked_at: '2026-12-01' },
            { ...source, name: 'Native', uuid: 'native', native: true },
            { ...source, name: 'US events', uuid: 'usd', currency: 'USD' },
        ]} />);
        fireEvent.click(screen.getByText('Send CRM or booking data with website events'));
        fireEvent.change(screen.getByLabelText(/Booking or CRM feed/), { target: { value: 'bookings' } });
        const websites = screen.getByLabelText(/Website feed/);
        expect(Array.from(websites.options).map(option => option.value)).toEqual(['', 'events']);
        fireEvent.change(websites, { target: { value: 'events' } });
        expect(screen.getByText(/booking-days/).textContent).toContain('/api/agent-sources/bookings/booking-days/events');
        expect(screen.getByText(/booking-days/).textContent).toContain('Bearer <provider-token>.<website-token>');
    });

    it('checks independently supplied CRM and website lists without a write token', async () => {
        show([]);
        fireEvent.click(screen.getByText('Test a daily feed sample'));
        fireEvent.change(screen.getByLabelText(/Sample format/), { target: { value: 'booking_day' } });
        const sample = screen.getByLabelText('Daily JSON').value;
        expect(JSON.parse(sample).provider).toHaveLength(2);
        expect(JSON.parse(sample).website).toHaveLength(1);
        fetchJson.mockResolvedValueOnce({ day: '2026-12-22', currency: 'AUD', revision: 1, provider: 2, website: 1 });
        fireEvent.click(screen.getByText('Check sample'));
        expect(fetchJson).toHaveBeenCalledWith('agents.feeds.sample/business', {
            method: 'POST', json: { kind: 'booking_day', sample },
        });
        expect(await screen.findByText(/2 provider rows · 1 website event/)).toBeTruthy();
    });

    it('checks a sample before sharing and clears the result after an edit', async () => {
        show([]);
        expect(screen.queryByText(/Compare seven days/)).toBeNull();
        fireEvent.click(screen.getByText('Test a daily feed sample'));
        fireEvent.change(screen.getByLabelText(/Sample format/), { target: { value: 'website' } });
        const input = screen.getByLabelText('Daily JSON');
        expect(JSON.parse(input.value).rows[0].kind).toBe('enquiry');
        fetchJson.mockResolvedValueOnce({ day: '2026-12-22', revision: 1, count: 1 });
        fireEvent.click(screen.getByText('Check sample'));
        expect(fetchJson).toHaveBeenCalledWith('agents.feeds.sample/business', {
            method: 'POST', json: { kind: 'website', sample: input.value },
        });
        expect(await screen.findByText(/Nothing was imported/)).toBeTruthy();
        fireEvent.change(input, { target: { value: '{}' } });
        expect(screen.queryByText(/Nothing was imported/)).toBeNull();
        fetchJson.mockRejectedValueOnce({ body: { errors: { snapshot: ['Check your snapshot.'] } } });
        fireEvent.click(screen.getByText('Check sample'));
        expect((await screen.findByRole('alert')).textContent).toBe('Check your snapshot.');
    });

    it('compares the saved selection privately and hides the result after changing the selection', async () => {
        show();
        fireEvent.click(screen.getByText(/Compare seven days/));
        fetchJson.mockResolvedValueOnce({
            checked: '2026-12-23T12:00:00Z', metrics: [{ label: 'Confirmed orders', value: '1' }], missing: {},
            comparison: { status: 'difference', observed: 'AUD 75.00', control: 'AUD 75.01', difference: 'AUD -0.01' },
        });
        fireEvent.change(screen.getByLabelText('Source total (AUD)'), { target: { value: '75.01' } });
        fireEvent.click(screen.getByText('Compare totals'));
        expect(fetchJson).toHaveBeenCalledWith('agents.feeds.compare/business', {
            method: 'POST', json: { version: 'version', end: '2026-12-22', currency: 'AUD', measure: 'net_cents', control: '75.01' },
        });
        expect(await screen.findByText(/Feed minus source AUD -0.01/)).toBeTruthy();
        fireEvent.click(screen.getByLabelText(/Site/));
        expect(screen.queryByText(/Compare seven days/)).toBeNull();
    });

    it('treats a zero control as meaningful and missing days as unknown', async () => {
        show(['website']);
        fireEvent.click(screen.getByText(/Compare seven days/));
        expect(screen.queryByText('Net sales')).toBeNull();
        expect(screen.getByText(/These are lead counts/)).toBeTruthy();
        fetchJson.mockResolvedValueOnce({
            checked: '2026-12-23T12:00:00Z', metrics: [], missing: { website: 1 },
            comparison: { status: 'unknown', observed: null, control: '0', difference: null },
        });
        fireEvent.change(screen.getByLabelText('Source total'), { target: { value: '0' } });
        fireEvent.click(screen.getByText('Compare totals'));
        expect(await screen.findByText(/Cannot compare yet/)).toBeTruthy();
        expect(screen.getByText(/Website events \(1\)/)).toBeTruthy();
        expect(screen.getByText(/Source total 0 · Feed total unknown/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText(/Measure/), { target: { value: 'bookings' } });
        expect(screen.queryByText(/Cannot compare yet/)).toBeNull();
        expect(screen.getByLabelText('Source total').value).toBe('');
    });
});
