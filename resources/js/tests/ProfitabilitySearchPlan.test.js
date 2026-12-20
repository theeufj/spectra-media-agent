import { describe, expect, it } from 'vitest';
import { calculate } from '@/Components/Profitability/calculate';
import { keywordPlan, offerProfile, spendingPlan } from '@/Components/Profitability/searchPlan';

const inputs = { budget_cents: 100000, cpc_cents: 440, lead_rate_bps: 800, close_rate_bps: 2500, profit_cents: 35000, currency: 'AUD' };
const direct = { keyword: 'roof repairs', fit: 'direct', cpc_cents: 440, monthly_searches: 1000 };
const data = { currency: 'AUD', keywords: [direct], basis: 'direct' };
const brief = { website: 'example.org', service: 'Roof repairs', market: 'Sydney, Australia' };

function policy(changes = {}, plan = { data, selected: 'median' }) {
    const values = { ...inputs, ...changes };
    return spendingPlan(plan, values, calculate(values));
}

describe('Google Search pilot decision', () => {
    it('limits risk to two acquisitions and reserves 20% of gross profit', () => {
        expect(policy()).toMatchObject({ maxClick: 560, maxLead: 7000, maxSale: 28000, clicksForSale: 50,
            cap: 44000, first: 22000, remaining: 22000 });
        expect(policy({ budget_cents: 24501 })).toMatchObject({ cap: 24501, first: 22000, remaining: 2501 });
        expect(policy({ budget_cents: 22000 })).toMatchObject({ first: 22000, remaining: 0 });
    });

    it.each([
        [{ budget_cents: 21999 }], [{ profit_cents: 1 }], [{ currency: 'GBP' }], [{ cpc_cents: 700 }],
        [{ cpc_cents: 561 }], [{ cpc_cents: 9999 }], [{ lead_rate_bps: 1, close_rate_bps: 1 }],
    ])('keeps the test closed when the numbers fail a check %o', changes => {
        expect(policy(changes)).toMatchObject({ cap: 0, first: 0, remaining: 0 });
    });

    it('rejects a manual price, comparisons, unpriced offers and implausible demand', () => {
        expect(policy({}, { data, selected: null }).cap).toBe(0);
        expect(policy({}, {}).cap).toBe(0);
        for (const changes of [{ fit: 'platform' }, { fit: 'category' }, { monthly_searches: 49 }, { cpc_cents: null }]) {
            expect(policy({}, { data: { ...data, keywords: [{ ...direct, ...changes }] }, selected: direct.keyword }).cap).toBe(0);
        }
    });

    it('keeps comparisons and feature names out of recommended searches', () => {
        const plan = { brief: { ...brief, service: 'AI sales agent for Outlook' }, task: 'Track sales follow-ups' };
        const terms = keywordPlan(plan, policy({}, {}), offerProfile(plan));
        expect(terms.suggested).toContain('ai sales agent for outlook');
        expect(terms.suggested.every(term => term.includes('sales') && term.includes('outlook'))).toBe(true);
        expect(terms.negatives).toContain('outlook login');
    });

    it('does not negate a confirmed service or supply invented platform capabilities', () => {
        const plan = { brief: { ...brief, service: 'Training course for jobs' } };
        const profile = offerProfile(plan);
        expect(keywordPlan(plan, policy({}, {}), profile).negatives).not.toContain('jobs');
        expect(keywordPlan(plan, policy({}, {}), profile).negatives).not.toContain('course');
        expect(profile.inbox).toBeNull();
        expect(keywordPlan({ brief }, policy(), offerProfile({ brief })).suggested).toContain('roof repairs sydney');
    });
});
