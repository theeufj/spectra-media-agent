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
const serviceSection = { key: 'service-faqs', label: 'Service FAQs', url: '/learn/service-faqs', count: 1 };
const service = {
    ...card, section: serviceSection.key, url: '/learn/service-faqs/marketing-in-house', slug: 'marketing-in-house',
    title: 'Bringing marketing in-house', summary: 'Plan what your team can take on first.', questionCount: 3,
    sections: [
        ['Where should we start?', 'Choose a weekly report.'],
        ['Who owns the accounts?', 'Confirm that your team can sign in.'],
        ['How do we measure time saved?', 'Include internal review hours.'],
    ],
};
const index = {
    ...common, section: null, topic: null, query: '', items: [card, guide],
    pagination: {
        page: 1, last: 14, total: 163, prev: null, next: '/learn?page=2',
        pages: Array.from({ length: 14 }, (_, i) => ({ number: i + 1, url: i ? `/learn?page=${i + 1}` : '/learn' })),
    },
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

    it('links every results page directly from the hub, including the last page', () => {
        render(<Index {...index} />);
        const nav = screen.getByRole('navigation', { name: 'Article pages' });
        const pages = within(nav);
        expect(pages.getAllByRole('listitem')).toHaveLength(14);
        expect(nav.querySelector('[aria-current="page"]')).toHaveTextContent('Page 1 of 14');
        expect(pages.queryByRole('link', { name: 'Page 1' })).toBeNull();
        for (let number = 2; number <= 14; number++) {
            expect(pages.getByRole('link', { name: `Page ${number}` })).toHaveAttribute('href', `/learn?page=${number}`);
        }
        expect(pages.getByRole('link', { name: 'Next' })).toHaveAttribute('rel', 'next');
    });

    it('uses filtered links and the clean first-page URL when navigating back', () => {
        const first = '/learn/faqs?q=ads%20%26%20AI&topic=agents';
        const second = `${first}&page=2`;
        render(<Index {...index} section="faqs" query="ads & AI" topic="agents"
            pagination={{ page: 3, last: 3, total: 26, prev: second, next: null,
                pages: [{ number: 1, url: first }, { number: 2, url: second }, { number: 3, url: `${first}&page=3` }] }} />);
        const nav = screen.getByRole('navigation', { name: 'Article pages' });
        const pages = within(nav);
        expect(pages.getByRole('link', { name: 'Page 1' })).toHaveAttribute('href', first);
        expect(pages.getByRole('link', { name: 'Page 2' })).toHaveAttribute('href', second);
        expect(pages.getByRole('link', { name: 'Previous' })).toHaveAttribute('rel', 'prev');
        expect(pages.queryByRole('link', { name: 'Next' })).toBeNull();
        expect(nav.querySelector('[aria-current="page"]')).toHaveTextContent('Page 3 of 3');
    });

    it.each([null, 'faqs'])('links directly to the published service categories from %s', section => {
        render(<Index {...index} section={section} sections={[...common.sections, serviceSection]}
            serviceFaqs={[service]} />);
        expect(screen.getByRole('link', { name: /Service FAQs/ })).toHaveAttribute('href', serviceSection.url);
        const browse = screen.getByText('Browse FAQs by service');
        fireEvent.click(browse);
        const group = within(browse.closest('details'));
        expect(group.getByRole('link', { name: 'Bringing marketing in-house 3 questions' })).toHaveAttribute('href', service.url);
        expect(screen.getByRole('link', { name: card.title })).toHaveAttribute('href', card.url);
    });

    it('uses service category counts and searches the section without duplicating browse links', () => {
        render(<Index {...index} section={serviceSection.key} sections={[...common.sections, serviceSection]}
            items={[service]} pagination={{ page: 1, last: 1, total: 1 }} />);
        expect(screen.getByRole('heading', { name: '1 service category · 3 questions' })).toBeInTheDocument();
        expect(screen.queryByRole('navigation', { name: 'Article pages' })).toBeNull();
        expect(screen.queryByText('Browse FAQs by service')).toBeNull();
        expect(screen.getByRole('link', { name: service.title })).toHaveAttribute('href', service.url);
        expect(screen.getByText('3 questions')).toBeInTheDocument();
        fireEvent.change(screen.getByRole('searchbox', { name: 'Search Service FAQs' }), { target: { value: 'owners' } });
        fireEvent.submit(screen.getByRole('search'));
        expect(get).toHaveBeenCalledWith(serviceSection.url, { q: 'owners' });
    });

    it('links to neighbouring articles and the service category separately from the reading cards', () => {
        const view = render(<Show {...common} article={guide} explore={[card, service]} related={[]} />);
        const links = within(screen.getByRole('navigation', { name: 'More on this subject' }));
        expect(links.getByRole('link', { name: card.title })).toHaveAttribute('href', card.url);
        expect(links.getByRole('link', { name: service.title })).toHaveAttribute('href', service.url);
        view.rerender(<Show {...common} article={guide} explore={[]} related={[card]} />);
        expect(screen.queryByRole('navigation', { name: 'More on this subject' })).toBeNull();
        expect(screen.getByRole('link', { name: card.title })).toHaveAttribute('href', card.url);
    });

    it('links each service question to its visible answer on mobile and desktop', () => {
        render(<Show {...common} sections={[...common.sections, serviceSection]}
            topics={[...common.topics, { key: 'in-house', label: 'In-house marketing', count: 1 }]}
            article={{ ...service, topic: 'in-house' }} related={[guide]} />);
        const mobile = screen.getByText('Jump to a question');
        fireEvent.click(mobile);
        const desktop = screen.getByRole('navigation', { name: 'On this page' });
        service.sections.forEach(([question, answer], index) => {
            const id = `section-${index + 1}`;
            for (const contents of [mobile.closest('details'), desktop]) {
                expect(within(contents).getByRole('link', { name: question })).toHaveAttribute('href', `#${id}`);
            }
            expect(screen.getByRole('heading', { name: question })).toHaveAttribute('id', id);
            expect(screen.getByText(answer)).toBeVisible();
        });
        expect(screen.getByRole('link', { name: 'Service FAQs' })).toHaveAttribute('href', serviceSection.url);
        expect(screen.getByRole('link', { name: 'Browse all service FAQs' })).toHaveAttribute('href', serviceSection.url);
        expect(screen.getByRole('link', { name: guide.title })).toHaveAttribute('href', guide.url);
        expect(screen.getByRole('link', { name: 'Sign in to SiteToSpend' })).toHaveAttribute('href', '/login');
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
