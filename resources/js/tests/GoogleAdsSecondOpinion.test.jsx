import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import ProfitabilityLanding from '@/Components/Profitability/ProfitabilityLanding';
import { parseReviewCsv } from '@/Components/Profitability/reviewCsv';
import { reviewInputs, accountReview } from '@/Components/Profitability/reviewModel';
import { agencyBrief, agentReview } from '@/Components/Profitability/ReviewDownloads';

const initial = { business: 'Example', currency: 'AUD', spend: '120', clicks: '50', conversions: '9', sales: '2', profit: '85', fees: '60' };
const id = key => document.getElementById(key);
const edit = (key, value) => fireEvent.change(id('review-' + key), { target: { value } });
const click = name => fireEvent.click(id(name));
function assess(changes = {}, file = null) {
    const form = { ...initial, ...changes };
    const { values, errors } = reviewInputs(form, file);
    expect(errors).toEqual({});
    return accountReview('agency', form, file, values);
}

describe('Google Ads second opinion', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn());
        window.history.replaceState({}, '', '/landingpage-v2');
    });
    afterEach(() => {
        expect(fetch).not.toHaveBeenCalled();
        window.history.replaceState({}, '', '/landingpage-v2');
        vi.unstubAllGlobals();
    });

    it('reconciles media and fees to customers without treating platform conversions as sales', () => {
        const review = assess({ leads: '6' });
        expect(review.verdict).toContain('shortfall');
        expect(review.unitCosts).toEqual([
            ['Cost per qualified lead', '$20.00', '$30.00'],
            ['Cost per paying customer', '$60.00', '$90.00'],
            ['Gross profit less spend', '$50.00', '−$10.00'],
        ]);
        expect(review.findings[0]).toContain('9 conversions');
        expect(assess({ fees: '0' }).reason).toContain('$50.00');
        expect(assess({ fees: '' }).verdict).toContain('Include fees');
        expect(assess({ cap: '100' }).reason).toContain('$20.00 over');
        expect(assess({ approval: 'Outside approval' }).verdict).toContain('Review the change');
    });

    it('distinguishes unverified outcomes, fractional attribution, no delivery and no customers', () => {
        expect(assess({ sales: '' }).unitCosts).toEqual([]);
        expect(assess({ sales: '0' }).unitCosts[0][1]).toBe('Undefined');
        expect(assess({ clicks: '0' }).verdict).toContain('delivery');
        expect(assess({ conversions: '1,000' }).metrics[3].value).toBe('1,000');
        expect(assess({ conversions: '0.000001' }).metrics[3].value).toBe('0.000001');
        expect(assess({ tracking: 'Gaps found' }).verdict).toContain('tracking');
    });

    it('limits breakdowns to the uploaded scope until the owner matches them to campaign totals', () => {
        const file = parseReviewCsv('Search term,Cost,Clicks\nrepair,20,10\nTotal: Other search terms,80,20');
        const limited = assess({ fees: '0' }, file);
        expect(limited.unitCosts).toEqual([]);
        expect(limited.verdict).toContain('campaign totals');
        expect(agencyBrief(limited)).toContain('Partial coverage');
        expect(agentReview(limited)).toContain('Unverified');
        const verified = assess({ reconciled: true, approval: 'Within approval', limit: '3', tracking: 'Checked', visits: '7' }, file);
        expect(verified.unitCosts[0][1]).toBe('$10.00');
        for (const artifact of [agencyBrief(verified), agentReview(verified)]) {
            expect(artifact).toContain('Within approval');
            expect(artifact).toContain('7 visible visits');
            expect(artifact).toContain('$3.00');
        }
    });

    it('starts on the website, validates manual evidence, and generates both files in the agency path', () => {
        render(<ProfitabilityLanding lookupWebsite={vi.fn()} />);
        expect(id('report-website')).toBeVisible();
        click('choose-agency');
        expect(id('report-website')).toBeNull();
        click('review-submit');
        expect(id('review-spend')).toHaveFocus();
        edit('spend', '80');
        edit('clicks', '10');
        edit('sitelinks', '11');
        click('review-submit');
        expect(id('review-sitelinks')).toHaveFocus();
        edit('sitelinks', '2');
        edit('sales', '0');
        click('review-submit');
        expect(id('profitability-report')).toHaveTextContent('zero new customers');
        expect(id('agency-download')).toBeVisible();
        expect(id('agent-download')).toBeVisible();
        fireEvent.click(screen.getByText('Edit review'));
        expect(id('review-spend')).toHaveValue('80');
        edit('sales', '');
        click('review-submit');
        expect(id('profitability-report')).toHaveTextContent('Paying customers are unknown');
        click('choose-agent');
        expect(id('profitability-report')).toBeNull();
        expect(id('review-spend')).toHaveValue('');
    });

    it('supports direct AI review links, rejects overlapping asset rows, imports local CSV and clears old figures', async () => {
        window.history.replaceState({}, '', '/landingpage-v2?review=agent');
        render(<ProfitabilityLanding />);
        const load = text => fireEvent.change(id('review-csv'), { target: { files: [new File([text], 'campaign.csv')] } });
        load('Asset,Cost,Clicks\nPricing,5,1');
        expect(await screen.findByRole('alert')).toHaveTextContent('count the same click');
        edit('sales', '5');
        load('Day,Campaign,Cost,Clicks,Conversions,Currency code\n2026-01-05,Test,16.60,4,0,USD');
        await waitFor(() => expect(id('review-spend')).toHaveValue('16.60'));
        expect(id('review-start')).toHaveValue('2026-01-05');
        expect(id('review-currency')).toHaveValue('USD');
        expect(id('review-sales')).toHaveValue('');
        click('review-submit');
        expect(id('profitability-report')).toHaveTextContent('AI agent review');
        expect(id('profitability-report')).toHaveTextContent('$4.15');
        expect(id('profitability-report')).toHaveTextContent('Paying customers are unknown');
        expect(id('profitability-report')).toHaveTextContent('platform record');
    });
});
