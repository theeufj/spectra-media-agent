import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import WeeklyReview from '@/Pages/Agents/WeeklyReview';

const post = vi.hoisted(() => vi.fn());
vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: {} }),
    useForm: initial => {
        const [data, update] = React.useState(initial);
        return { data, errors: {}, setData: (key, value) => update({ ...data, [key]: value }), post: url => post(url, data) };
    },
}));

const week = { week: '2027-01-25', label: '25 – 31 Jan 2027', reason: 'Awaiting review', staff: 21, reports: 2, issues: 1 };
const values = { baseline: 2400, delivery: 240, review: 180, rework: 15, upkeep: 24, setup: 30, due: 3, accepted: 3, quality: 1, safe: 1 };
const props = {
    workspaceUrl: '/workspace', reviewUrl: '/weekly', business: { name: 'City Cycles', uuid: 'one', timezone: 'Australia/Sydney' },
    agents: [{ uuid: 'a', name: 'SEO Auditor', reports: 2, issues: 1, staff: 21 }],
    weeks: [week], current: '2027-02-01', next: '2027-02-01', pilot: { weeks: 3, result: null },
};

describe('Weekly review', () => {
    beforeEach(() => post.mockClear());
    afterEach(cleanup);

    it('counts logged time once and submits the visible review revision and activity', () => {
        render(<WeeklyReview {...props} entry={{ revision: 2, values: { ...values, staff: 13, reports: 1 } }} />);
        expect(screen.getByRole('link', { name: 'This week' }).getAttribute('href')).toBe('/weekly?week=2027-02-01');
        expect(screen.getByRole('link', { name: 'SEO Auditor' }).getAttribute('href')).toBe('/workspace#hire-a');
        expect(screen.getByText('3 of 4 weeks ready')).toBeTruthy();
        expect(screen.getByText(/We add 21 min/)).toBeTruthy();
        fireEvent.change(screen.getByLabelText(/Remaining human work/), { target: { value: '180' } });
        fireEvent.click(screen.getAllByLabelText('No')[1]);
        fireEvent.click(screen.getByText('Save weekly review'));
        expect(post).toHaveBeenCalledWith('/weekly', {
            ...values, safe: 0, delivery: '180', revision: 2, staff: 21, issues: 1, reports: 2, week: week.week, timezone: 'Australia/Sydney',
        });
    });

    it('keeps open weeks provisional', () => {
        render(<WeeklyReview {...props} weeks={[{ ...week, reason: 'Week in progress' }]} next={null} />);
        expect(screen.getByText('Save draft')).toBeTruthy();
        expect(screen.getByText(/return after Sunday/)).toBeTruthy();
        expect(screen.getByText('Awaiting evidence')).toBeTruthy();
    });

    it('shows reviewed workload and actual hours for administrators without a save control', () => {
        render(<WeeklyReview {...props} operator pilot={{ weeks: 4, result: { baseline: 300, human: 60, saved: 240, percent: 80, met: true } }} />);
        expect(screen.getByText('80%')).toBeTruthy();
        expect(screen.getByText('1 h saved per week on average.')).toBeTruthy();
        expect(screen.getByText(/requires saving 32 hours/)).toBeTruthy();
        expect(screen.queryByRole('spinbutton')).toBeNull();
        expect(screen.queryByText('Save weekly review')).toBeNull();
    });
});
