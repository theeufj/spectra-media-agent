import React from 'react';
import { expect, it, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';
import AgentHealth from '@/Pages/Admin/AgentHealth';

vi.mock('@inertiajs/react', () => ({ Head: () => null, Link: ({ children, href }) => <a href={href}>{children}</a> }));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => children }));
vi.mock('@/Pages/Admin/SideNav', () => ({ default: () => null }));

it('separates warnings and waits from healthy jobs and links the affected campaign', () => {
    const issue = { job: 'CheckGoogleSearchDelivery', health: 'attention', last_status: 'partial', campaign_id: 15, scope: 'Campaign 15', run_id: 'abc', unresolved_streak: 3, escalate: true };
    const jobs = [issue, { job: 'IdleCheck', health: 'idle', last_status: 'no_op' }, { job: 'ReadyCheck', legacy: true, health: 'healthy', last_status: 'completed' },
        { job: 'VerifyCheck', health: 'waiting', last_status: 'attention' }];
    render(<AgentHealth jobs={jobs} issues={[issue]} scan_late={true} auth={{}} />);
    expect(screen.getByRole('status')).toHaveTextContent('Watchdog check overdue');
    expect(screen.getByText('Due for escalation')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Inspect traces' })).toHaveAttribute('href', '/admin/agent-observatory?job=CheckGoogleSearchDelivery&days=30&campaign_id=15&run=abc');
    const rows = within(screen.getByRole('table', { name: 'Job results' }));
    expect(rows.getByText('Partial')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Healthy 1' }));
    expect(rows.getAllByRole('row')).toHaveLength(2);
    expect(rows.getByText('ReadyCheck')).toHaveAttribute('href', '/admin/agent-observatory?job=ReadyCheck&days=30&view=legacy');
    fireEvent.click(screen.getByRole('button', { name: 'Show all jobs' }));
    expect(rows.getAllByRole('row')).toHaveLength(5);
});
