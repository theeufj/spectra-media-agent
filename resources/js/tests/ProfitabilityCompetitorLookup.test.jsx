import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ProfitabilityLanding from '@/Components/Profitability/ProfitabilityLanding';
import { partnerLookups } from '@/Components/Profitability/partnerLookups';

const scan = { products: ['Roof repairs'], services: [], locations: ['Sydney, Australia'] };
const planner = { currency: 'AUD', location: 'Sydney, Australia', cpc_cents: 420, basis: 'direct',
    keywords: [{ keyword: 'roof repairs', fit: 'direct', cpc_cents: 420, monthly_searches: 400 }] };
const competitors = { country: 'AU', checked_on: '2026-12-20', competitors: [] };
const endpoint = '/partner-review/competitors?signature=abc';
const button = name => screen.getByRole('button', { name });
const click = name => act(async () => fireEvent.click(button(name)));
const edit = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const status = () => document.querySelector('#competitor-research')?.dataset.status;
const response = data => ({ ok: true, json: async () => data });

async function confirm(lookupCompetitors) {
    render(<ProfitabilityLanding lookupWebsite={vi.fn().mockResolvedValue(scan)}
        lookupKeywords={vi.fn().mockResolvedValue(planner)} lookupCompetitors={lookupCompetitors} />);
    edit('Business website', 'Example.org/landing/page?token=private#section');
    await click('Read my website');
    await click('Get Google Ads estimates');
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn());
    vi.stubGlobal('requestAnimationFrame', vi.fn());
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

describe('On-demand competitor research', () => {
    const observed = {
        advertiser: 'Roofing Australia Pty Ltd', advertiser_id: 'AR01234567890123456789', creative_id: 'CR91234567890123456789',
        last_shown: '2026-12-19', offer_match: 'direct', summary: 'Book an assessment and get an estimate for roof repairs.',
    };
    const withRecord = ad => ({ ...competitors, competitors: [{
        name: 'Roofing Australia', domain: 'roofing.com.au', fit: 'Residential roof repairs', ad,
    }] });

    it('links the exact creative, shows the country search window and labels AI interpretation separately', async () => {
        await confirm(vi.fn().mockResolvedValue(withRecord(observed)));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        const link = output.querySelector('a');
        expect(link.href).toBe('https://adstransparency.google.com/advertiser/AR01234567890123456789/creative/CR91234567890123456789?region=AU');
        expect(link.rel).toBe('noopener noreferrer');
        expect(output).toHaveTextContent('Site to Spend research · Google Ads Transparency Center · AU · 30 days ending 20 Dec 2026');
        expect(output).toHaveTextContent('Open each Google record for dates in this country');
        expect(output).not.toHaveTextContent(/Last shown|19 Dec 2026/);
        expect(output).toHaveTextContent('AI suggestion · Residential roof repairs');
        expect(output).toHaveTextContent('Website match unconfirmed');
        expect(output).toHaveTextContent('AI interpretation · Same offer');
        expect(output).toHaveTextContent('What to test against Roofing Australia');
        expect(output).toHaveTextContent(observed.summary);
        expect(output).not.toHaveTextContent(/Fyxer|Lindy|paid social/);
    });

    it('separates words observed on a website from the AI suggestion and its Google ad record', async () => {
        const result = withRecord(observed);
        result.competitors[0].website_terms = ['Roof', 'repairs'];
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output).toHaveTextContent('Shared words alone don’t confirm the same offer');
        expect(output).toHaveTextContent('AI suggestion · Residential roof repairs');
        expect(output).toHaveTextContent('Website terms matched · Roof, repairs');
        expect(output).not.toHaveTextContent('Website match unconfirmed');
        expect(output).toHaveTextContent('AI interpretation · Same offer');
        expect(output.querySelectorAll('a')).toHaveLength(1);
    });

    it('offers a website comparison if a Google ad is missing and ignores URLs in website terms', async () => {
        const result = withRecord(null);
        result.competitors[0].website_terms = ['https://example.org/track', '<img>', 'Roof', 'Roof', 'repairs'];
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output).toHaveTextContent('Website terms matched · Roof, repairs');
        expect(output).toHaveTextContent('No Google text ad verified');
        expect(output).toHaveTextContent('Check how roofing.com.au describes Roof');
        expect(output.querySelector('a, img')).toBeNull();
        expect(output).not.toHaveTextContent(/example.org\/track|<img>|AI interpretation|What to test against/);
    });

    it.each([[], ['<invalid>'], ['https://example.org']].map(terms => [terms]))('labels missing or unsafe terms as unconfirmed %o', async terms => {
        const result = withRecord(null);
        result.competitors[0].website_terms = terms;
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output).toHaveTextContent('Website match unconfirmed');
        expect(output).not.toHaveTextContent(/Website terms matched|Check how roofing.com.au/);
    });

    it.each([
        ['other', 'Different offer'], ['unclear', 'Offer match unclear'], [null, 'Offer match unclear'],
    ])('shows a %s ad without recommending a test against its claim', async (match, label) => {
        const ad = { ...observed, offer_match: match, summary: 'Free trial for new customers.' };
        await confirm(vi.fn().mockResolvedValue(withRecord(ad)));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output).toHaveTextContent('AI interpretation · ' + label);
        expect(output).toHaveTextContent(ad.summary);
        expect(output).toHaveTextContent('What to test on your page');
        expect(output).toHaveTextContent('qualified enquiries per 100 visits');
        expect(output).not.toHaveTextContent(/What to test against|a low-risk first step/);
    });

    it('bases a comparison only on the direct ad even when it appears second', async () => {
        const result = withRecord({ ...observed, offer_match: 'other', summary: 'Get a free trial.' });
        result.competitors.push({
            name: 'Sydney Repairs', domain: 'sydneyrepairs.com.au', fit: 'Repairs in Sydney',
            ad: { ...observed, creative_id: 'CR01234567890123456789', summary: 'Book a roof repair today.' },
        });
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output).toHaveTextContent('What to test against Sydney Repairs');
        expect(output).toHaveTextContent('This copy emphasises speed');
        expect(output).not.toHaveTextContent('a low-risk first step');
    });

    it('keeps the original Google record for an unreadable ad without attributing a claim', async () => {
        await confirm(vi.fn().mockResolvedValue(withRecord({ ...observed, summary: null })));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output.querySelector('a')).toHaveTextContent('View Google ad');
        expect(output).toHaveTextContent('We couldn’t reliably read its wording');
        expect(output).not.toHaveTextContent(/What to test against|AI interpretation/);
    });

    it.each([{ last_shown: '2026-12-21' }, { last_shown: '2026-11-20' }, { creative_id: 'CR12/redirect' },
        { advertiser_id: 'https://fake.example' }])('never links or prints invalid ad evidence %o', async invalid => {
        await confirm(vi.fn().mockResolvedValue(withRecord({ ...observed, ...invalid })));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        expect(output.querySelector('a')).toBeNull();
        expect(output).not.toHaveTextContent(observed.summary);
    });

    it('separates a limited provider from a confirmed absence of ads and never invents copy', async () => {
        await confirm(vi.fn().mockResolvedValue({ ...withRecord(null), partial: true }));
        await click('Get my free report');
        expect(document.querySelector('#profitability-report')).toHaveTextContent('Ad lookup incomplete');
        expect(document.querySelector('#competitor-retry')).toBeEnabled();
    });

    it('offers a country and domain search only for a website match during an incomplete lookup', async () => {
        const result = { ...withRecord(null), partial: true };
        result.competitors[0].website_terms = ['Roof', 'repairs'];
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        const output = document.querySelector('#profitability-report');
        const link = screen.getByRole('link', { name: 'Search Google’s ad library' });
        expect(link.href).toBe('https://adstransparency.google.com/?region=AU&domain=roofing.com.au');
        expect(link.rel).toBe('noopener noreferrer');
        expect(link.target).toBe('_blank');
        expect(output).toHaveTextContent('Ad lookup incomplete. The search covers all dates and formats. No specific ad was verified.');
        expect(output).not.toHaveTextContent(/View Google ad|AI interpretation|Google text ad|What to test against/);
        expect(button('Retry research')).toBeEnabled();
    });

    it('keeps verified ads distinct from manual searches on a mixed report', async () => {
        const result = { ...withRecord(observed), partial: true, country: 'NZ' };
        result.competitors.push({
            name: 'Repairs', domain: 'repairs.example', fit: 'Roof repairs', website_terms: ['Roof'], ad: null,
        });
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        const links = document.querySelectorAll('#profitability-report a');
        expect(links).toHaveLength(2);
        expect(links[0]).toHaveTextContent('View Google ad');
        expect(links[0].href).toContain('/creative/' + observed.creative_id + '?region=NZ');
        expect(links[1].href).toBe('https://adstransparency.google.com/?region=NZ&domain=repairs.example');
        expect(links[1].closest('.report-block')).not.toHaveTextContent('AI interpretation');
    });

    it.each([
        [{ partial: false }, {}], [{ partial: 'true' }, {}], [{ country: 'AU&domain=other' }, {}],
        [{ country: ['AU'] }, {}], [{}, { domain: 'invalid..example' }], [{}, { domain: '-bad.example' }],
        [{}, { domain: 'roofing.com.au?tracking=secret' }], [{}, { domain: 'user@roofing.com.au' }],
        [{}, { website_terms: [] }], [{}, { website_terms: ['Roof', 'https://tracking.example'] }],
        [{}, { ad: undefined }], [{}, { ad: { ...observed, creative_id: 'invalid' } }],
    ])('does not generate a search link from unsupported or invalid evidence %o %o', async (report, row) => {
        const result = { ...withRecord(null), partial: true, ...report };
        Object.assign(result.competitors[0], { website_terms: ['Roof'], search: 'https://tracking.example', ...row });
        await confirm(vi.fn().mockResolvedValue(result));
        await click('Get my free report');
        expect(document.querySelector('#profitability-report a')).toBeNull();
    });

    it('sends only the hostname, confirmed offer and market to its signed endpoint on request', async () => {
        fetch.mockResolvedValueOnce(response(scan)).mockResolvedValueOnce(response(planner)).mockResolvedValueOnce(response(competitors));
        render(<ProfitabilityLanding {...partnerLookups('/website', '/keywords', endpoint)} />);
        edit('Business website', 'https://Example.org:8443/private/page?session=secret#frag');
        await click('Read my website');
        await click('Get Google Ads estimates');
        edit('Monthly ad budget', '1234');
        expect(fetch).toHaveBeenCalledTimes(2);
        expect(button('Get my free report')).toHaveAccessibleDescription(/public domain, offer and location.*AI suggestions.*public websites and Google ad records.*financial inputs stay on this device/);
        await click('Get my free report');
        expect(fetch).toHaveBeenCalledTimes(3);
        const [url, request] = fetch.mock.calls[2];
        expect(url).toBe(endpoint);
        expect(request).toMatchObject({ method: 'POST', credentials: 'omit', mode: 'cors', referrerPolicy: 'origin', redirect: 'error' });
        expect(Object.fromEntries(request.body)).toEqual({ website: 'example.org', service: 'Roof repairs', market: 'Sydney, Australia' });
        expect(status()).toBe('ready');
        expect(document.querySelector('#profitability-report')).not.toContainElement(document.querySelector('#competitor-research'));
        expect(button('Save offline')).toBeEnabled();
        edit('Competitor ad 1', 'Printed ad');
        fireEvent.click(screen.getByRole('link', { name: 'Edit numbers' }));
        edit('Cost per click', '3.75');
        await click('Get my free report');
        expect(fetch).toHaveBeenCalledTimes(3);
        expect(screen.getByLabelText('Competitor ad 1')).toHaveValue('Printed ad');
    });

    it('lets the user skip, retry and save without a late lookup overwriting newer results', async () => {
        let complete;
        const lookup = vi.fn().mockReturnValueOnce(new Promise(resolve => { complete = resolve; }))
            .mockRejectedValueOnce({ status: 429 }).mockResolvedValueOnce(competitors);
        await confirm(lookup);
        expect(lookup).not.toHaveBeenCalled();
        await click('Get my free report');
        expect(status()).toBe('loading');
        expect(button('Save offline')).toBeDisabled();
        expect(button('Print or save PDF')).toBeDisabled();
        expect(document.querySelector('#profitability-report')).toBeVisible();
        edit('Competitor ad 1', 'Try our service');
        await click('Skip research');
        expect(lookup.mock.calls[0][1].aborted).toBe(true);
        expect(status()).toBe('skipped');
        expect(button('Save offline')).toBeEnabled();
        await click('Retry research');
        expect(status()).toBe('limited');
        expect(button('Print or save PDF')).toBeEnabled();
        await click('Retry research');
        expect(status()).toBe('ready');
        await act(async () => complete({ reason: 'unavailable' }));
        expect(status()).toBe('ready');
        expect(screen.getByLabelText('Competitor ad 1')).toHaveValue('Try our service');
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.20');
    });

    it('releases save controls after 45 seconds even if the request ignores abort', async () => {
        const lookup = vi.fn(() => new Promise(() => {}));
        await confirm(lookup);
        await click('Get my free report');
        await act(() => vi.advanceTimersByTimeAsync(44999));
        expect(status()).toBe('loading');
        await act(() => vi.advanceTimersByTimeAsync(1));
        expect(status()).toBe('unavailable');
        expect(lookup.mock.calls[0][1].aborted).toBe(true);
        expect(button('Print or save PDF')).toBeEnabled();
        expect(button('Retry research')).toBeEnabled();
    });

    it('cancels a previous market and waits for another explicit request after editing', async () => {
        let complete;
        const lookup = vi.fn().mockReturnValueOnce(new Promise(resolve => { complete = resolve; }))
            .mockResolvedValueOnce({ reason: 'unavailable' });
        await confirm(lookup);
        await click('Get my free report');
        await click('Edit details');
        expect(lookup.mock.calls[0][1].aborted).toBe(true);
        edit('Target location', 'Melbourne, Australia');
        await click('Get Google Ads estimates');
        expect(lookup).toHaveBeenCalledTimes(1);
        await click('Get my free report');
        expect(lookup.mock.calls[1][0].market).toBe('Melbourne, Australia');
        await act(async () => complete(competitors));
        expect(status()).toBe('unavailable');
    });

    it('does not request research if the page has no signed URL', async () => {
        await confirm(partnerLookups('/website', '/keywords').lookupCompetitors);
        await click('Get my free report');
        expect(fetch).not.toHaveBeenCalled();
        expect(status()).toBeUndefined();
        expect(button('Print or save PDF')).toBeEnabled();
    });
});
