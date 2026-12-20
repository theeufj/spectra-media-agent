import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import { MonthPlan } from '@/Components/Profitability/ReportActions';
import { calculate } from '@/Components/Profitability/calculate';
import { formatMoney } from '@/Components/Profitability/estimate';
import { keywordPlan, offerProfile, spendingPlan } from '@/Components/Profitability/searchPlan';

function month({ service = 'Roof repairs', market = 'Sydney, Australia', page, fit = 'direct', changes } = {}) {
    const inputs = { budget_cents: 100000, cpc_cents: 440, lead_rate_bps: 800, close_rate_bps: 2500,
        profit_cents: 35000, currency: 'AUD', ...changes };
    const row = { keyword: fit === 'direct' ? service : 'outlook ai assistant',
        fit, cpc_cents: inputs.cpc_cents, monthly_searches: 1000 };
    const plan = { brief: { service, market }, page, selected: 'median', data: { currency: inputs.currency, basis: fit, keywords: [row] } };
    const policy = spendingPlan(plan, inputs, calculate(inputs));
    const profile = offerProfile(plan);
    const keywords = keywordPlan(plan, policy, profile);
    const money = cents => formatMoney(inputs.currency, cents, true);
    const { container } = render(<MonthPlan {...{ plan, policy, profile, keywords, inputs, money }} />);
    const steps = [...container.querySelectorAll('.report-block')];
    const labels = steps.map(step => step.querySelector('.report-line strong:last-child').textContent);
    return { container, steps, labels };
}

describe('30-day Google Search plan', () => {
    it('turns a held budget into timed referral and organic tests with measurable outcomes', () => {
        const { container, steps, labels } = month({
            service: 'AI sales agent for Outlook', market: 'Australia', fit: 'platform',
            page: { cta: 'Try live demo', tasks: ['Prepare Outlook replies, quotes and proposals', 'Track sales follow-ups'] },
            changes: { cpc_cents: 2186 },
        });
        expect(container.textContent.match(/\$0\.00/g)).toHaveLength(1);
        expect(labels).toEqual(['1 hour', '2 hours', '3 hours', '90 minutes']);
        expect(steps[0]).toHaveTextContent('Trace one test visit');
        expect(steps[1]).toHaveTextContent('5 Outlook users');
        expect(steps[1]).toHaveTextContent('follow-up reminder');
        expect(steps[1]).toHaveTextContent('fewer than 4 finish unaided');
        expect(steps[2]).toHaveTextContent('3 Microsoft 365 consultants');
        expect(steps[2]).toHaveTextContent('referrals and organic search separately');
        expect(steps[3]).toHaveTextContent('at least 2 qualified leads');
        expect(steps[3]).toHaveTextContent('ask 3 prospects');
        expect(container).toHaveTextContent('100 monthly searches');
        expect(container).toHaveTextContent('$5.60');
        expect(container).not.toHaveTextContent('Use ad 1');
    });

    it.each([
        ['Roof repairs', 'check coverage', 'local trades'],
        ['AI sales agent for Gmail', 'Gmail workflow', 'Google Workspace consultants'],
        ['Bookkeeping', 'find “Bookkeeping”', 'businesses serving the same buyers'],
    ])('chooses a fitting mobile task and partners for %s', (service, task, partner) => {
        const { steps } = month({ service, changes: { profit_cents: 5000 } });
        expect(steps[1]).toHaveTextContent(task);
        expect(steps[2]).toHaveTextContent(partner);
        expect(steps[2]).not.toHaveTextContent('Microsoft 365');
    });

    it('shows the actual two pilot limits, even when only part of stage two is affordable', () => {
        const { container, steps, labels } = month({ changes: { budget_cents: 24501, currency: 'GBP' } });
        expect(labels).toEqual(['1 hour', '2 hours', 'Up to £220.00', 'Up to £25.01']);
        expect(container).toHaveTextContent('Google Search limit for this plan · £245.01');
        expect(steps[2]).toHaveTextContent('Use ad 1 with [roof repairs]');
        expect(steps[3]).toHaveTextContent('Only release this amount after a paid sale');
        expect(container).not.toHaveTextContent('£0.00');
    });

    it('assigns a review when no second budget is available', () => {
        const { steps, labels } = month({ changes: { budget_cents: 22000 } });
        expect(labels).toEqual(['1 hour', '2 hours', 'Up to $220.00', '1 hour']);
        expect(steps[3]).toHaveTextContent('Keep ads paused');
        expect(steps[3]).not.toHaveTextContent('Try ad 2');
    });

    it('omits meaningless zero-cost targets when even the smallest bid is unaffordable', () => {
        const { container } = month({ changes: { profit_cents: 1 } });
        expect(container.textContent.match(/\$0\.00/g)).toHaveLength(1);
        expect(container).toHaveTextContent('Even a one-cent click would exceed the target');
        expect(container).not.toHaveTextContent('Target per click');
    });
});
