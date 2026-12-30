import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import Index from '@/Pages/Learn/Index';
import Show from '@/Pages/Learn/Show';

const { get, props } = vi.hoisted(() => ({ get: vi.fn(), props: { auth: {} } }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ as: Element = 'a', children, ...attributes }) => <Element {...attributes}>{children}</Element>,
    router: { get },
    usePage: () => ({ props }),
}));

afterEach(() => {
    cleanup();
    get.mockClear();
    props.auth = {};
});

const common = {
    homeUrl: '/', signInUrl: '/login', hubUrl: '/learn',
    sections: [
        { key: 'faqs', label: 'FAQs', url: '/learn/faqs', count: 24 },
        { key: 'how-to', label: 'How-to guides', url: '/learn/how-to', count: 10 },
        { key: 'glossary', label: 'Glossary', url: '/learn/glossary', count: 5 },
        { key: 'use-cases', label: 'Business use cases', url: '/learn/use-cases', count: 7 },
    ],
    topics: [
        { key: 'analytics', label: 'Analytics', count: 5 },
        { key: 'agents', label: 'AI agents', count: 18 },
    ],
};
const card = {
    section: 'faqs', topic: 'agents', title: 'How do agents work?', summary: 'You can review agent reports in your workspace.',
    minutes: 1, url: '/learn/faqs/agents', slug: 'agents', updated: null,
};
const guide = {
    section: 'how-to', topic: 'analytics', title: 'Check your funnel', summary: 'See how many visitors complete a booking.',
    minutes: 3, url: '/learn/how-to/funnel', slug: 'funnel', updated: '2026-11-30',
    sections: [['Get access', 'Connect a property.'], ['Choose the events', 'Compare the steps.'], ['Review results', 'Check this week’s reports.']],
};
const index = {
    ...common, section: null, topic: null, query: '', items: [card, guide],
    pagination: { page: 1, last: 3, total: 46, prev: null, next: '/learn?page=2' },
};

describe('Public knowledge hub', () => {
    it('provides real section, article and paging links without requiring a login', () => {
        render(<Index {...index} />);
        const navigation = within(screen.getByRole('navigation', { name: 'Knowledge hub sections' }));
        for (const section of common.sections) {
            expect(navigation.getByRole('link', { name: new RegExp(section.label) })).toHaveAttribute('href', section.url);
        }
        expect(navigation.getByRole('link', { name: 'All' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: card.title })).toHaveAttribute('href', card.url);
        expect(screen.getByText(card.summary)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Next' })).toHaveAttribute('href', index.pagination.next);
        expect(screen.queryByRole('link', { name: 'Previous' })).toBeNull();
    });

    it('preserves the selected topic, trims the query and resets pagination on submit', () => {
        render(<Index {...index} section="faqs" topic="agents" query="old"
            pagination={{ page: 2, last: 2, total: 15, prev: '/learn/faqs?topic=agents&q=old', next: null }} />);
        const input = screen.getByRole('searchbox', { name: 'Search FAQs' });
        expect(input).toHaveValue('old');
        expect(input).toHaveAttribute('maxlength', '100');
        fireEvent.change(input, { target: { value: '  clicks & views  ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Search' }));
        expect(get).toHaveBeenLastCalledWith('/learn/faqs', { topic: 'agents', q: 'clicks & views' });
        fireEvent.change(input, { target: { value: '  ' } });
        fireEvent.submit(screen.getByRole('search'));
        expect(get).toHaveBeenLastCalledWith('/learn/faqs', { topic: 'agents' });
        expect(screen.getByRole('link', { name: 'Previous' })).toHaveAttribute('href', '/learn/faqs?topic=agents&q=old');
    });

    it('escapes search text, retains submitted filters across sections and can clear either filter', () => {
        const query = 'spend & <script> + CPC';
        render(<Index {...index} section="faqs" query={query} topic="agents" />);
        expect(screen.getByRole('link', { name: 'Glossary' })).toHaveAttribute('href', '/learn/glossary?q=spend+%26+%3Cscript%3E+%2B+CPC&topic=agents');
        expect(document.querySelector('script')).toBeNull();
        const filter = screen.getByRole('combobox', { name: 'Filter by topic' });
        fireEvent.change(filter, { target: { value: 'analytics' } });
        expect(get).toHaveBeenLastCalledWith('/learn/faqs', { q: query, topic: 'analytics' });
        fireEvent.change(filter, { target: { value: '' } });
        expect(get).toHaveBeenLastCalledWith('/learn/faqs', { q: query });
        expect(screen.getByRole('link', { name: 'Clear filters' })).toHaveAttribute('href', '/learn/faqs');
    });

    it('keeps a selected topic visible when a new section has no articles for it', () => {
        render(<Index {...index} section="faqs" topic="analytics" topics={[{ key: 'analytics', label: 'Analytics', count: 0 }]}
            items={[]} pagination={{ total: 0, page: 1, last: 1, prev: null, next: null }} />);
        const filter = screen.getByRole('combobox', { name: 'Filter by topic' });
        expect(filter).toHaveValue('analytics');
        expect(screen.getByRole('option', { name: 'Analytics (0)' })).toBeDisabled();
        fireEvent.change(filter, { target: { value: '' } });
        expect(get).toHaveBeenCalledWith('/learn/faqs', {});
    });

    it('offers a route back to every article when a search has no matches', () => {
        render(<Index {...index} query="unlikely" items={[]} pagination={{ total: 0, page: 1, last: 1, prev: null, next: null }} />);
        expect(screen.getByRole('heading', { name: 'No matching articles' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Browse all articles' })).toHaveAttribute('href', '/learn');
        expect(screen.queryByRole('navigation', { name: 'Article pages' })).toBeNull();
    });

    it('numbers steps and exposes linked headings, related reading and invitation-only sign-in', () => {
        render(<Show {...common} article={guide} related={[card]} />);
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent(guide.title);
        expect(screen.getByRole('link', { name: '2. Choose the events' })).toHaveAttribute('href', '#section-2');
        expect(document.getElementById('section-2')).toHaveTextContent('Choose the events');
        expect(screen.getByText('Updated 30 Nov 2026')).toHaveAttribute('datetime', guide.updated);
        expect(screen.getByRole('link', { name: 'More on Analytics' })).toHaveAttribute('href', '/learn?topic=analytics');
        expect(screen.getByRole('link', { name: card.title })).toHaveAttribute('href', card.url);
        expect(screen.getByRole('link', { name: 'Sign in to SiteToSpend' })).toHaveAttribute('href', '/login');
    });

    it('presents agent-written text as plain text and omits unavailable metadata', () => {
        props.auth = { user: { customers: [] } };
        render(<Show {...common} signInUrl="/dashboard" article={{ ...card, sections: [['Read your report', '<img src=x>']] }} related={[]} />);
        expect(screen.getByText('<img src=x>')).toBeInTheDocument();
        expect(document.querySelector('img')).toBeNull();
        expect(screen.queryByText('Related reading')).toBeNull();
        expect(screen.queryByText(/Updated/)).toBeNull();
        expect(screen.queryByRole('navigation', { name: 'On this page' })).toBeNull();
        expect(screen.getByRole('link', { name: 'Open workspace' })).toHaveAttribute('href', '/dashboard');
    });
});
