import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import KnowledgeEditor from '@/Pages/Agents/KnowledgeEditor';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async original => ({
    ...await original(), Head: () => null, usePage: () => ({ props: {} }),
}));

afterEach(cleanup);

const guide = {
    id: 1, title: 'The guide', url: 'https://sitetospend.com/learn/how-to/start',
    indexing: 'indexed', reason: 'Submitted and indexed', crawled: '2026-12-29T23:00:00Z',
    impressions: 300, clicks: 0, position: 3, sessions: 1,
    previous: { indexing: 'excluded', impressions: 0, clicks: 3, position: null, sessions: null },
};
const faq = {
    id: 2, title: 'What is search?', url: 'https://sitetospend.com/learn/faqs/search',
    indexing: 'excluded', reason: 'Discovered', crawled: null,
    impressions: 100, clicks: 9, position: 1, sessions: 0, previous: null,
};
const missing = {
    id: 3, title: 'Definition', url: 'https://sitetospend.com/learn/glossary/term',
    indexing: 'unknown', reason: null, crawled: null,
    impressions: null, clicks: null, position: null, sessions: null, previous: null,
};
const report = {
    checked_at: '2026-12-30T10:01:00Z', start: '2026-12-21', end: '2026-12-27', total: 3,
    status: 'complete', search_ok: true, organic_ok: true, rows: [missing, guide, faq],
};
const editor = monitor => <KnowledgeEditor selected={null} monitor={monitor}
    entries={[]} sections={{ faqs: 'FAQs' }} topics={{ seo: 'SEO' }} />;
const expand = () => fireEvent.click(screen.getByRole('button', { name: 'View article results' }));
const change = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const articles = () => within(screen.getByRole('table')).getAllByRole('link').map(el => el.textContent);

describe('Knowledge Hub search monitor', () => {
    it('leaves the editor unchanged without a monitor and summarises published pages before expansion', () => {
        const { rerender } = render(editor(null));
        expect(screen.queryByText(/Search performance/)).toBeNull();
        rerender(editor(report));
        expect(screen.getByText(/21 Dec 2026 – 27 Dec 2026/)).toBeVisible();
        expect(screen.getByText('Indexed by Google').nextElementSibling).toHaveTextContent('1 of 3');
        expect(screen.getByText(/1 confirmed outside Google’s index · 1 unconfirmed/)).toBeVisible();
        expect(screen.getByText('Impressions').nextElementSibling).toHaveTextContent('400');
        expect(screen.getByText('Avg. position').nextElementSibling).toHaveTextContent('2.5');
        expect(screen.getByText('Organic sessions').nextElementSibling).toHaveTextContent('1');
        expect(screen.queryByRole('table')).toBeNull();
        expand();
        expect(screen.getByRole('link', { name: guide.title })).toHaveAttribute('href', guide.url);
        const row = screen.getByRole('link', { name: guide.title }).closest('tr');
        expect(row).toHaveTextContent('Was Not indexed');
        expect(row).toHaveTextContent('Crawled 29 Dec 2026');
        expect(within(row).getAllByRole('cell')[2]).toHaveTextContent('0Was 3');
        expect(within(row).getAllByRole('cell')[1]).toHaveTextContent('300Was 0');
        expect(within(row).getAllByRole('cell')[3]).not.toHaveTextContent('Was');
        expect(screen.getByRole('link', { name: missing.title }).closest('tr')).toHaveTextContent('Unknown');
        fireEvent.click(screen.getByRole('button', { name: 'Hide article results' }));
        expect(screen.queryByRole('table')).toBeNull();
    });

    it('sorts lower positions first, keeps missing values last and combines URL and indexing filters', () => {
        render(editor(report));
        expand();
        expect(articles()).toEqual([guide.title, faq.title, missing.title]);
        change(/^Sort results/, 'position');
        expect(articles()).toEqual([faq.title, guide.title, missing.title]);
        change(/^Sort results/, 'sessions');
        expect(articles()).toEqual([guide.title, faq.title, missing.title]);
        change(/^Google indexing/, 'indexed');
        expect(articles()).toEqual([guide.title]);
        change('Find a published article', '  /FAQS ');
        expect(screen.getByText('No published articles match these filters.')).toBeVisible();
        change(/^Google indexing/, '');
        expect(articles()).toEqual([faq.title]);
    });

    it('separates missing totals, failed inspections and unconfirmed results from measured zero', () => {
        const { rerender } = render(editor({ ...report, status: 'partial', search_ok: false, organic_ok: false, total: 1,
            rows: [{ ...missing, indexing: 'error' }] }));
        expect(screen.getByText(/Search Console performance data is unavailable/)).toHaveTextContent('GA4 traffic data is unavailable.');
        expect(screen.getByText('Indexed by Google').nextElementSibling).toHaveTextContent('— of 1');
        expect(screen.getByText('Organic sessions').nextElementSibling).toHaveTextContent('—');
        expand();
        expect(screen.getByRole('table')).toHaveTextContent('Inspection failed');
        rerender(editor({ ...report, status: 'collecting', total: 1, rows: [{ ...faq, indexing: 'pending' }] }));
        expect(screen.getByText(/Checks are in progress/)).toBeVisible();
        expect(screen.getByRole('table')).toHaveTextContent('Pending');
        expect(screen.getAllByText('Organic sessions')[0].nextElementSibling).toHaveTextContent('0');
        rerender(editor({ ...report, status: 'blocked', rows: [], search_ok: false, organic_ok: false }));
        expect(screen.getByText(/Monitoring is blocked/)).toBeVisible();
        expect(screen.queryByRole('button', { name: /article results/ })).toBeNull();
    });
});
