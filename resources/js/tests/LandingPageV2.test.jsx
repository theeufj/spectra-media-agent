import { partnerLookups } from '@/Components/Profitability/partnerLookups';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import ProfitabilityLanding from '@/Components/Profitability/ProfitabilityLanding';

const results = () => within(screen.getByRole('region', { name: 'Estimated monthly results' }));
const edit = (field, value) => fireEvent.change(screen.getByLabelText(field), { target: { value } });

async function advanceEstimate() {
    await act(() => vi.advanceTimersByTimeAsync(300));
}

describe('Public website-first Google Ads calculator', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', vi.fn());
        vi.stubGlobal('requestAnimationFrame', vi.fn());
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    const keywordData = { currency: 'AUD', location: 'Australia', cpc_cents: 450, keywords: [
        { keyword: 'quote app', monthly_searches: 1000, cpc_cents: 300 },
        { keyword: 'proposal app', monthly_searches: 90, cpc_cents: 600 },
        { keyword: 'follow up email', monthly_searches: 10, cpc_cents: null },
    ] };
    const button = name => screen.getByRole('button', { name });
    const report = () => document.querySelector('#profitability-report');
    const showReport = () => {
        fireEvent.click(button('Get my free report'));
        expect(report()).toBeVisible();
        return report();
    };
    const confirmOffer = async () => act(async () => fireEvent.click(button('Get Google Ads estimates')));
    const openPreview = async (lookupKeywords, market = 'Australia') => {
        const lookupWebsite = vi.fn().mockResolvedValue({
            business: 'FollowForth', products: ['Sales agent for Outlook'], services: ['Write quotes'], locations: [],
        });
        render(<ProfitabilityLanding lookupKeywords={lookupKeywords} lookupWebsite={lookupWebsite} onShowSample={vi.fn()} />);
        expect(screen.queryByLabelText('Cost per click')).toBeNull();
        edit('Business website', 'followforth.com?token=omit#private');
        await act(async () => fireEvent.click(button('Read my website')));
        expect(lookupWebsite).toHaveBeenCalledWith('followforth.com', expect.any(window.AbortSignal));
        expect(screen.getByLabelText('Target location')).toHaveValue('');
        if (market === 'Australia') fireEvent.click(button('Australia'));
        else edit('Target location', market);
        expect(lookupKeywords).not.toHaveBeenCalled();
        await confirmOffer();
    };

    it('omits query strings, calculator inputs, cookies and the page path from both requests', async () => {
        const { lookupWebsite, lookupKeywords } = partnerLookups('https://sitetospend.com/partner-review/website', 'https://sitetospend.com/partner-review/keywords');
        const website = 'example.com/shop?x=secret#private';
        const signal = new AbortController().signal;
        fetch.mockResolvedValue({ ok: true, json: async () => ({}) });
        await lookupWebsite(website, signal);
        await lookupKeywords({ website, service: 'Shoes', market: 'Melbourne', budget_cents: 150000, email: 'ignored' }, signal);
        expect(fetch).toHaveBeenCalledTimes(2);
        for (const [index, [url, config]] of fetch.mock.calls.entries()) {
            expect(url).toBe('https://sitetospend.com/partner-review/' + (index ? 'keywords' : 'website'));
            expect(config).toMatchObject({ method: 'POST', signal, credentials: 'omit', referrerPolicy: 'origin', redirect: 'error' });
            expect(Object.fromEntries(config.body)).toEqual(index
                ? { website: 'example.com/shop', service: 'Shoes', market: 'Melbourne' } : { website: 'example.com/shop' });
        }
    });

    it('discards a previous offer after a website change and allows manual recovery when the new website is unreadable', async () => {
        const lookupWebsite = vi.fn()
            .mockResolvedValueOnce({ products: ['Water tank'], services: [], locations: ['Sydney'] })
            .mockRejectedValueOnce({ status: 422 });
        const lookupKeywords = vi.fn().mockResolvedValue(keywordData);
        render(<ProfitabilityLanding lookupKeywords={lookupKeywords} lookupWebsite={lookupWebsite} onShowSample={vi.fn()} />);
        edit('Business website', 'first.example');
        await act(async () => fireEvent.click(button('Read my website')));
        expect(screen.getByLabelText('Service or product')).toHaveValue('Water tank');
        expect(screen.getByLabelText('Target location')).toHaveValue('Sydney');
        edit('Business website', 'second.example');
        expect(screen.queryByText('Water tank')).toBeNull();
        await act(async () => fireEvent.click(button('Read my website')));
        expect(screen.getByLabelText('Service or product')).toHaveValue('');
        expect(screen.getByLabelText('Target location')).toHaveValue('');
        edit('Service or product', 'Quote app');
        edit('Target location', 'Australia');
        await confirmOffer();
        expect(lookupKeywords).toHaveBeenCalledWith({
            website: 'second.example', service: 'Quote app', market: 'Australia',
        }, expect.any(window.AbortSignal));
    });

    it('shows no price if the reported median disagrees with the actual keyword prices', async () => {
        await openPreview(vi.fn().mockResolvedValue({ ...keywordData, cpc_cents: 10000 }));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(screen.getByText(/estimates are unavailable/)).toBeVisible();
    });

    it('prints a personalized report with the selected numbers without ordering or sending anything', async () => {
        const printReport = vi.fn();
        vi.stubGlobal('print', printReport);
        const lookup = vi.fn().mockResolvedValue(keywordData);
        await openPreview(lookup);
        expect(lookup).toHaveBeenCalledWith({ website: 'followforth.com', service: 'Sales agent for Outlook', market: 'Australia' }, expect.any(window.AbortSignal));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.50');
        expect(screen.getByText('1,000')).toBeVisible();
        expect(screen.getByText(/start as examples/)).toBeVisible();
        fireEvent.click(button('Use $3.00 for quote app'));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('3.00');
        edit('Monthly ad budget', '2850');
        edit('Cost per click', '4.40');
        expect(screen.getByText(/your own click cost/)).toBeVisible();
        fireEvent.click(button('Use $4.50 for the median'));
        await advanceEstimate();
        const output = showReport();
        for (const value of ['followforth.com', 'Sales agent for Outlook', 'Australia', 'AUD', '$2,850', '$4.50', '$1,583.33', 'quote app']) {
            expect(output).toHaveTextContent(value);
        }
        expect(output).not.toHaveTextContent(/token=omit|#private|Harbour Plumbing/);
        expect(output).toHaveTextContent(/automated/i);
        expect(document.querySelector('#report-checkout, a[href*="stripe"], form[action*="checkout"]')).toBeNull();
        expect(printReport).not.toHaveBeenCalled();
        fireEvent.click(button(/print or save PDF/i));
        expect(printReport).toHaveBeenCalledOnce();
        expect(lookup).toHaveBeenCalledTimes(1);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('exports a self-contained report with text-only keyword data and no private URL or form', async () => {
        const keyword = 'quotes <b>test</b>';
        const lookup = vi.fn().mockResolvedValue({ ...keywordData, keywords: [
            { keyword, monthly_searches: 100, cpc_cents: 450 },
        ] });
        await openPreview(lookup);
        fireEvent.click(button('Use $4.50 for ' + keyword));
        expect(showReport()).toHaveTextContent('Google Ads average for “' + keyword + '”');
        const create = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:offline');
        const revoke = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
        const save = vi.spyOn(window.HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
        try {
            fireEvent.click(button('Save offline'));
            expect(save).toHaveBeenCalledOnce();
            const file = create.mock.calls[0][0];
            const html = await file.text();
            const doc = new window.DOMParser().parseFromString(html, 'text/html');
            expect(doc.querySelector('article').textContent).toContain(keyword);
            expect(doc.querySelector('iframe, script, b, input, a, form, button')).toBeNull();
            expect(html).not.toMatch(/token=omit|#private|signature=|Harbour Plumbing/);
            await act(async () => vi.advanceTimersByTimeAsync(30000));
            expect(revoke).toHaveBeenCalledWith('blob:offline');
            expect(fetch).not.toHaveBeenCalled();
        } finally {
            create.mockRestore();
            revoke.mockRestore();
            save.mockRestore();
        }
    });

    it('updates a manual report during a planner outage and removes it when inputs become invalid', async () => {
        const lookup = vi.fn().mockRejectedValue({ status: 429 });
        await openPreview(lookup);
        expect(report()).toBeNull();
        edit('Cost per click', '10');
        expect(showReport()).toHaveTextContent('−$300');
        edit('Cost per click', '5');
        expect(report()).toHaveTextContent('$400');
        expect(report()).not.toHaveTextContent('−$300');
        edit('Clicks to leads', '0');
        expect(report()).toBeNull();
        expect(screen.queryByRole('button', { name: /print or save PDF/i })).toBeNull();
        expect(lookup).toHaveBeenCalledTimes(1);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('keeps historical keyword prices in their original currency and clears the report when editing the offer', async () => {
        await openPreview(vi.fn().mockResolvedValue(keywordData));
        showReport();
        edit('Ad budget currency', 'GBP');
        expect(report()).toBeNull();
        edit('Cost per click', '10');
        const output = showReport();
        expect(output).toHaveTextContent('GBP');
        expect(output).toHaveTextContent('−£300');
        expect(output).toHaveTextContent('AUD');
        expect(output).toHaveTextContent('$3.00');
        expect(output).not.toHaveTextContent('£3.00');
        fireEvent.click(button('Edit details'));
        expect(report()).toBeNull();
        expect(screen.queryByText('quote app')).toBeNull();
    });

    it('never labels a price in a different currency or changes a previously entered budget', async () => {
        const lookup = vi.fn().mockResolvedValue({ ...keywordData, currency: 'USD' });
        await openPreview(lookup);
        expect(screen.getByLabelText('Ad budget currency')).toHaveValue('USD');
        edit('Monthly ad budget', '1320');
        edit('Ad budget currency', 'NZD');
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(button('Use $3.00 for quote app')).toBeDisabled();
        fireEvent.click(button('Edit details'));
        expect(screen.queryByText('quote app')).toBeNull();
        edit('Target location', 'New Zealand');
        await confirmOffer();
        expect(screen.getByLabelText('Monthly ad budget')).toHaveValue('1320');
        expect(screen.getByLabelText('Ad budget currency')).toHaveValue('NZD');
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        edit('Ad budget currency', 'USD');
        fireEvent.click(button('Use $3.00 for quote app'));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('3.00');
    });

    it('discards slow requests, supports a revised market and keeps unknown prices empty', async () => {
        const pending = Promise.withResolvers();
        const lookup = vi.fn().mockReturnValueOnce(pending.promise).mockResolvedValueOnce({
            currency: 'CAD', location: 'Canada', keywords: [keywordData.keywords[2]], cpc_cents: null,
        });
        await openPreview(lookup);
        expect(screen.queryByLabelText('Cost per click')).toBeNull();
        fireEvent.click(button('Edit details'));
        expect(lookup.mock.calls[0][1].aborted).toBe(true);
        edit('Target location', 'Canada');
        await confirmOffer();
        await act(async () => pending.resolve(keywordData));
        expect(screen.getByText('Searches in Canada')).toBeVisible();
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(screen.queryByText('quote app')).toBeNull();
        edit('Cost per click', '7.50');
        await advanceEstimate();
        expect(results().getByText('Monthly profit after ads')).toBeVisible();
    });

    it('keeps the calculator usable during a planner outage and can retry without re-entering details', async () => {
        const lookup = vi.fn().mockRejectedValueOnce({ status: 429 }).mockResolvedValueOnce(keywordData);
        await openPreview(lookup);
        expect(screen.getByText(/wait a minute before checking/)).toBeVisible();
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        await act(async () => fireEvent.click(button('Try Google Ads again')));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.50');
        expect(lookup).toHaveBeenCalledTimes(2);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('keeps an ambiguous market unpriced until the visitor edits and confirms it', async () => {
        const lookup = vi.fn().mockResolvedValueOnce({ reason: 'location' }).mockResolvedValueOnce(keywordData);
        await openPreview(lookup, 'Springfield');
        expect(screen.getByText(/match that location/i)).toBeVisible();
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(lookup).toHaveBeenCalledTimes(1);
        fireEvent.click(button('Edit details'));
        fireEvent.click(button('Write quotes'));
        fireEvent.click(button('Australia'));
        await confirmOffer();
        expect(lookup).toHaveBeenLastCalledWith({
            website: 'followforth.com', service: 'Write quotes', market: 'Australia',
        }, expect.any(window.AbortSignal));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.50');
    });

    it('uses local financial assumptions for break-even, losses and correction without further lookups', async () => {
        const lookup = vi.fn().mockResolvedValue(keywordData);
        await openPreview(lookup);
        edit('Cost per click', '7');
        await advanceEstimate();
        expect(results().getByText(/At break-even/)).toBeVisible();
        edit('Cost per click', '10');
        await advanceEstimate();
        expect(results().getByText('−$300')).toBeVisible();
        edit('Clicks to leads', '0');
        expect(screen.getByLabelText('Clicks to leads')).toHaveAttribute('aria-invalid', 'true');
        expect(results().queryByText('−$300')).toBeNull();
        edit('Clicks to leads', '8');
        await advanceEstimate();
        expect(results().getByText('−$300')).toBeVisible();
        expect(lookup).toHaveBeenCalledTimes(1);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('lets anyone see the sample before submitting a website, with no sign-in or checkout', () => {
        const lookupWebsite = vi.fn();
        const lookupKeywords = vi.fn();
        const onShowSample = vi.fn();
        render(<ProfitabilityLanding {...{ lookupWebsite, lookupKeywords, onShowSample }} />);
        expect(document.querySelector('input')).toBe(screen.getByLabelText('Business website'));
        fireEvent.click(button(/full sample report/i));
        expect(onShowSample).toHaveBeenCalledOnce();
        expect(lookupWebsite).not.toHaveBeenCalled();
        expect(lookupKeywords).not.toHaveBeenCalled();
        expect(fetch).not.toHaveBeenCalled();
        expect(document.querySelector('input[type=password], a[href*="stripe"], form[action*="checkout"]')).toBeNull();
    });
});
