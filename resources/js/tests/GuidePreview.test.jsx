import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';
import Article from '@/Pages/Blog/Article';
import Guides from '@/Pages/Blog/Index';

vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    usePage: () => ({ props: {} }),
}));
vi.mock('@/Components/PageTitle', () => ({ default: () => null }));
vi.mock('@/Components/TenantTheme', () => ({ default: () => null }));
vi.mock('@/hooks/useSignupFunnel', () => ({ isFunnelGuest: () => false, useSignupFunnel: vi.fn() }));

const props = {
    tenant: { key: 'sitetospend' },
    article: { title: 'Costs', slug: 'true-cost-of-managing-google-ads-yourself', content: '<p>Example</p>' },
    publicContent: { starterPriceCents: 9900 },
};

describe('Guide visitors', () => {
    it.each([['guide', Article], ['directory', Guides]])('opens the homepage preview throughout the %s', (_, Component) => {
        const { container } = render(<Component {...props} />);
        for (const area of ['header', 'main', 'footer']) {
            const links = within(container.querySelector(area)).getAllByRole('link', { name: 'Preview my ads' });
            expect(links.every(link => link.getAttribute('href') === '/#build-my-ads')).toBe(true);
            if (area === 'main') expect(links.length).toBeGreaterThanOrEqual(2);
        }
        expect(container.querySelector('a[href="/register"]')).toBeNull();
        expect(screen.queryByText(/free sandbox/)).toBeNull();
    });

    it('keeps the other brand’s action and requires a real plan to display costs', () => {
        const { container, rerender } = render(<Article {...props} tenant={{ key: 'realpropertyads' }} />);
        expect(container.querySelector('main a[href="/register"]')).toBeVisible();
        expect(container.querySelector('a[href="/#build-my-ads"]')).toBeNull();
        expect(container.querySelector('#cost-calculator')).toBeNull();
        rerender(<Article {...props} publicContent={{ starterPriceCents: null }} />);
        expect(container.querySelector('#cost-calculator')).toBeNull();
        expect(container.querySelector('a[href="/#build-my-ads"]')).toBeVisible();
    });
});

const fill = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const result = name => within(screen.getByRole('region', { name }));

describe('Management cost calculator', () => {
    it('compares monthly cash and owner time, including the optional agency fee', () => {
        render(<Article {...props} />);
        expect(result('Do it yourself').getByText('US$1,160')).toBeVisible();
        expect(result('Site to Spend').getByText('US$1,099')).toBeVisible();
        expect(result('Site to Spend').getByText('US$1,139')).toBeVisible();
        expect(screen.getByText(/US\$21 less per month/)).toBeVisible();
        expect(screen.getByLabelText('Your hours with an agency')).toBeDisabled();
        fill(/Monthly agency fee/, '130.25');
        fill('Your hours with an agency', '1.5');
        expect(result('Your agency quote').getByText('US$1,130.25')).toBeVisible();
        expect(result('Your agency quote').getByText('US$1,190.25')).toBeVisible();
        fill(/Value of your time/, '33');
        expect(screen.getByText(/the same as doing it yourself/)).toBeVisible();
        fill(/Value of your time/, '0');
        expect(screen.getByText(/US\$99 more per month/)).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: 'Restore example' }));
        expect(screen.queryByRole('region', { name: 'Your agency quote' })).toBeNull();
        expect(result('Site to Spend').getByText('US$1,139')).toBeVisible();
    });

    it('uses the supplied fee, accepts decimal commas and rounds time to the nearest cent', () => {
        render(<Article {...props} publicContent={{ starterPriceCents: 12345 }} />);
        fill('Monthly ad spend', '0,01');
        fill(/Value of your time/, '15.05');
        fill(/Your hours with Site/, '0.50');
        expect(result('Site to Spend').getByText('US$123.46')).toBeVisible();
        expect(result('Site to Spend').getByText('US$7.53')).toBeVisible();
        expect(result('Site to Spend').getByText('US$130.99')).toBeVisible();
    });

    it('withholds stale results for invalid inputs and accepts corrections', () => {
        render(<Article {...props} />);
        for (const value of ['-1', '', '1.111', '2e8', '1,0000', '1000000000000000']) {
            fill('Monthly ad spend', value);
            expect(screen.getByLabelText('Monthly ad spend')).toHaveAttribute('aria-invalid', 'true');
            expect(screen.queryByRole('region', { name: 'Site to Spend' })).toBeNull();
        }
        fill('Monthly ad spend', 'US$1,220.15');
        expect(result('Site to Spend').getByText('US$1,359.15')).toBeVisible();
        fill('Monthly ad spend', '100');
        fill(/Your hours doing/, '745');
        expect(screen.getByText(/Check the highlighted entries/)).toBeVisible();
        fill(/Your hours doing/, '0');
        expect(result('Site to Spend').getByText('US$239')).toBeVisible();
    });
});
