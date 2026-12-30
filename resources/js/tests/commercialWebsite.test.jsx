import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import Discover from '@/Pages/Agents/Discover';
import Service from '@/Pages/Commercial/Service';
import Agents from '@/Pages/Commercial/Agents';

const { props } = vi.hoisted(() => ({ props: { auth: {} } }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ as: Element = 'a', ...attributes }) => <Element {...attributes} />,
    usePage: () => ({ props }),
}));

const services = [
    { slug: 'paid-advertising', name: 'Paid advertising', url: '/services/paid-advertising', summary: 'Check spend against sales.' },
    { slug: 'ai', name: 'AI integration', url: '/services/ai', summary: 'Connect your assistant.' },
];
const agents = [
    { key: 'marketing_manager', name: 'Marketing Manager', description: 'Delegate the work.' },
    { key: 'reporting_analyst', name: 'Reporting Analyst', description: 'Compare weekly sales.' },
];
const home = <Discover commercial heading="AI agents for your marketing team." intro="Connect your existing tools." services={services} />;

beforeEach(() => {
    vi.stubGlobal('route', (name, query) => '/' + name + (query?.service ? '?service=' + query.service : ''));
});
afterEach(() => {
    cleanup();
    props.auth = {};
    vi.unstubAllGlobals();
});

it('offers public services and a client login, closes navigation on Escape and keeps self-registration unavailable', () => {
    render(home);
    expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('AI agents for your marketing team.');
    const header = within(screen.getByRole('banner'));
    expect(header.getByRole('link', { name: 'Client sign in' })).toHaveAttribute('href', '/login');
    expect(document.querySelector('a[href*="register"]')).toBeNull();
    const menu = header.getByRole('button', { name: 'Services' });
    fireEvent.click(menu);
    const paid = header.getByRole('link', { name: 'Paid advertising' });
    expect(paid).toHaveAttribute('href', services[0].url);
    paid.focus();
    fireEvent.keyDown(paid, { key: 'Escape' });
    expect(menu).toHaveFocus();
    expect(menu).toHaveAttribute('aria-expanded', 'false');
    fireEvent.click(header.getByRole('button', { name: 'Navigation menu' }));
    const mobile = within(screen.getByRole('navigation', { name: 'Mobile navigation' }));
    expect(mobile.getByRole('link', { name: 'Book a consultation' })).toHaveAttribute('href', '/commercial.consultation');
    expect(mobile.getByRole('link', { name: 'Meet our agents' })).toHaveAttribute('href', '/commercial.agents');
    fireEvent.click(screen.getByText('Skip to content'));
    expect(screen.getByRole('main')).toHaveFocus();
    expect(window.location.hash).toBe('');
});

it('keeps the existing workspace as the landing page for invited clients', () => {
    props.auth.user = { customers: [{ uuid: 'example', name: 'Example Bikes' }] };
    render(home);
    expect(screen.getByRole('link', { name: 'Open workspace' })).toBeInTheDocument();
    expect(screen.queryByText('Book a consultation')).toBeNull();
});

it('preselects the service from every booking link and displays approved FAQ text safely', () => {
    const service = {
        ...services[0], agents, related: [services[1]], example: 'What sold?', inputs: 'Bring reports.',
        deliverables: ['Budget review'], steps: [['Review', 'Check your figures']],
        faqs: [['How?', 'Plain text <img src=x>']], faqUrl: '/learn/service-faqs/paid-advertising',
    };
    render(<Service services={services} service={service} heading={service.name} intro={service.summary} />);
    for (const link of screen.getAllByRole('link', { name: 'Book a consultation' })) {
        expect(link).toHaveAttribute('href', '/commercial.consultation?service=paid-advertising');
    }
    fireEvent.click(screen.getByText('How?'));
    expect(screen.getByText('Plain text <img src=x>')).toBeVisible();
    expect(document.querySelector('img')).toBeNull();
    expect(screen.getByRole('link', { name: /Read all/ })).toHaveAttribute('href', service.faqUrl);
    expect(screen.getByRole('heading', { name: agents[1].name })).toBeVisible();
});

it('shows the manager and the supplied public roles without any hire controls', () => {
    render(<Agents services={services} agents={agents} heading="Meet our agents" />);
    const main = within(screen.getByRole('main'));
    agents.forEach(agent => expect(main.getByText(agent.description)).toBeVisible());
    expect(main.queryByRole('button')).toBeNull();
    expect(main.queryByRole('form')).toBeNull();
});
