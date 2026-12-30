import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import Consultations from '@/Pages/Agents/Consultations';

const post = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    useForm: () => ({ post, processing: false }),
}));
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));

const example = {
    id: 7, name: 'Jamie', email: 'jamie+ads@example.org', business: 'Example Bikes', service: 'Paid advertising',
    preferred_time: 'Friday morning, Sydney', message: '<b>Check our tracking</b>', created_at: '2026-12-30T23:30:00Z',
};

afterEach(() => {
    cleanup();
    post.mockClear();
});

describe('Consultation inbox', () => {
    it('shows plain text, keeps reply separate and only marks the selected request on demand', () => {
        render(<Consultations status="pending" requests={[example]} />);
        expect(screen.getByText(example.message)).toBeInTheDocument();
        expect(screen.getByText(example.preferred_time)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: example.email })).toHaveAttribute('href', 'mailto:jamie%2Bads@example.org');
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('button', { name: 'Mark as contacted' }));
        expect(post).toHaveBeenCalledWith('/__route__/admin.agents.consultations.contacted/7', { preserveScroll: true });
    });

    it('labels general enquiries and keeps contacted entries read-only', () => {
        render(<Consultations status="contacted" requests={[{ ...example, service: null, contacted_at: example.created_at }]} next="/next" />);
        expect(screen.getByText('General enquiry')).toBeInTheDocument();
        expect(screen.getByText(/Marked as contacted/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Mark as contacted' })).toBeNull();
        expect(screen.getByRole('link', { name: 'Next' })).toHaveAttribute('href', '/next');
    });
});
