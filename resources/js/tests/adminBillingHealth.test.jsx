import React from 'react';
import { describe, it, expect, vi } from 'vitest';
import { render, fireEvent } from '@testing-library/react';
import { fetchJson } from '@/utils/http';
import SystemHealth from '@/Pages/Admin/SystemHealth';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href }) => <a href={href}>{children}</a>,
    router: {},
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Pages/Admin/SideNav', () => ({ default: () => null }));
vi.mock('@/Components/ConfirmationModal', () => ({ default: () => null }));
vi.mock('@/utils/http', () => ({ fetchJson: vi.fn() }));

const health = {
    checkedAt: '2026-10-05T12:00:00Z',
    apis: {}, queue: { failed: 0, pending: 0 },
    cache: { status: 'healthy' }, database: { status: 'healthy' }, storage: { status: 'healthy' },
    billing: {
        status: 'warning', runCount: 1, failedCount: 1, oldestSpendDate: '2026-10-04',
        runs: [{ id: 1, customer_uuid: 'one', customer_name: 'Shop One', spend_date: '2026-10-04', status: 'failed' }],
        pauseCount: 1,
        pauses: [{ id: 2, customer_uuid: 'two', customer_name: 'Shop Two', campaign_name: 'Sale', hold_reason: 'setup_only_pause_unverified' }],
    },
};

describe('admin billing health', () => {
    it('links to each affected workspace and clears resolved cases after refresh', async () => {
        const page = render(<SystemHealth health={health} />);
        expect(page.getByText('Oldest spend date 2026-10-04')).toBeInTheDocument();
        expect(page.getByText('Setup pause unverified')).toBeInTheDocument();
        expect(page.getByRole('link', { name: 'Shop One' })).toHaveAttribute('href', route('admin.customers.show', 'one'));
        expect(page.getByRole('link', { name: 'Shop Two' })).toHaveAttribute('href', route('admin.customers.show', 'two'));

        fetchJson.mockResolvedValueOnce({ ...health, billing: { status: 'healthy' } });
        fireEvent.click(page.getByRole('button', { name: 'Refresh' }));
        expect(await page.findByText(/No outstanding billing runs/)).toBeInTheDocument();
        expect(page.queryByText('Shop Two')).toBeNull();
    });

    it('distinguishes an unavailable check from an empty list', () => {
        const page = render(<SystemHealth health={{ ...health, billing: { status: 'error' } }} />);
        expect(page.getByRole('alert')).toHaveTextContent('Billing checks are unavailable.');
        expect(page.queryByText(/No outstanding billing runs/)).toBeNull();
    });
});
