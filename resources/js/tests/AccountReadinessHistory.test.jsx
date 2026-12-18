import React from 'react';
import { expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import ReadinessTab from '@/Pages/Admin/Usage/ReadinessTab';

vi.mock('@inertiajs/react', () => ({ Link: ({ children, href }) => <a href={href}>{children}</a> }));

it('links expired failed drafts to their traces while keeping current failures outstanding', () => {
    vi.stubGlobal('route', (name, params) => name === 'admin.customers.show'
        ? '/admin/customers/' + params : '/admin/agent-observatory?' + new URLSearchParams(params));
    const account = {
        id: 5, uuid: 'account-uuid', name: 'Example', severity: 'stalled',
        blockers: [{ key: 'strategy_failed', severity: 'stalled', label: 'Strategy generation failed', detail: '1 campaign(s)' }],
        strategy_failures: [
            { campaign_id: 3, observed: null },
            { campaign_id: 7, until: '2026-08-26', observed: { campaign_id: 11 } },
        ],
    };
    const summary = { total: 1, serving: 1, blocked: 0, stalled: 1, never_launched: 0 };
    render(<ReadinessTab readiness={{ accounts: [account], summary, blocker_counts: [{ ...account.blockers[0], accounts: 1 }] }} />);
    expect(screen.getByRole('link', { name: 'Example' })).toHaveAttribute('href', '/admin/customers/account-uuid');
    expect(screen.getByRole('link', { name: 'Draft #7 history' })).toHaveAttribute('href', '/admin/agent-observatory?campaign_id=7&days=7');
    expect(screen.getByText(/expired on 2026-08-26 and campaign #11 is serving/)).toBeVisible();
    expect(screen.getByText(/1 campaign\(s\)/)).toBeVisible();
    expect(screen.queryByRole('link', { name: 'Draft #3 history' })).toBeNull();
    vi.unstubAllGlobals();
});
