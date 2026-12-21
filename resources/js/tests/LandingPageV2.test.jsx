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
        { keyword: 'ai sales agent for outlook', monthly_searches: 1000, cpc_cents: 300 },
        { keyword: 'outlook ai sales assistant', monthly_searches: 90, cpc_cents: 600 },
        { keyword: 'outlook sales ai agent', monthly_searches: 10, cpc_cents: null },
    ] };
    const comparisons = {
        currency: 'AUD', location: 'Australia', basis: 'platform', cpc_cents: 2245,
        keywords: [
            { keyword: 'ai sales assistant', fit: 'category', monthly_searches: 30, cpc_cents: 3903 },
            { keyword: 'outlook ai assistant', fit: 'platform', monthly_searches: 40, cpc_cents: 2836 },
            { keyword: 'ai sales agent for outlook', fit: 'direct', monthly_searches: 10, cpc_cents: null },
            { keyword: 'ai email assistant for outlook', fit: 'platform', monthly_searches: 10, cpc_cents: 1653 },
        ],
    };
    const button = name => screen.getByRole('button', { name });
    const report = () => document.querySelector('#profitability-report');
    const showReport = () => {
        fireEvent.click(button('Get my free report'));
        expect(report()).toBeVisible();
        expect(document.querySelector('#agency-download')).toBeVisible();
        expect(document.querySelector('#agent-download')).toBeVisible();
        return report();
    };
    const confirmOffer = async () => act(async () => fireEvent.click(button('Get Google Ads estimates')));
    const openPreview = async (lookupKeywords, market = 'Australia', page, requestReview) => {
        const lookupWebsite = vi.fn().mockResolvedValue({
            business: 'FollowForth', products: ['AI sales agent for Outlook'], services: ['Track sales follow-ups'], locations: [], page,
        });
        render(<ProfitabilityLanding lookupKeywords={lookupKeywords} lookupWebsite={lookupWebsite} requestReview={requestReview} onShowSample={vi.fn()} />);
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

    it('adds the independent opinion as the last page of a planning report only after consent', async () => {
        const review = vi.fn().mockResolvedValue({
            reviewedAt: '2026-06-22T05:00:00Z', decision: 'verify', summary: 'A related search is a weak price signal.',
            findings: [
                { title: 'Related demand', observation: 'A full-offer price is missing.', evidence: 'Comparison only', action: 'Request a bid forecast.' },
                { title: 'Margin', observation: 'Check the working figure.', evidence: 'Scenario margin', action: 'Verify first-sale costs.' },
            ], question: 'Do buyers need this integration?',
        });
        await openPreview(vi.fn().mockResolvedValue(comparisons), 'Australia', undefined, review);
        const article = showReport();
        expect(article.children).toHaveLength(6);
        expect(review).not.toHaveBeenCalled();
        await act(async () => fireEvent.click(document.getElementById('run-independent-review')));
        expect(review).toHaveBeenCalledTimes(1);
        const summary = review.mock.calls[0][0];
        expect(summary).toMatchObject({
            mode: 'plan', currency: 'AUD', profile: { offer: 'AI sales agent for Outlook', market: 'Australia' },
            values: { cpc_cents: 2245, budget_cents: 100000 }, priceSource: 'comparison',
        });
        expect(JSON.stringify(summary)).not.toMatch(/followforth|private|token|verdict|competitors|signature/i);
        expect(article.children).toHaveLength(7);
        expect(article.lastElementChild).toHaveTextContent('7 of 7');
        expect(article.lastElementChild).toHaveTextContent('Do buyers need this integration?');
        expect(article.lastElementChild.querySelector('button, input, script')).toBeNull();
        fireEvent.click(screen.getByText('Edit numbers'));
        expect(showReport().children).toHaveLength(6);
        expect(review).toHaveBeenCalledTimes(1);
    });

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
        edit('Service or product', 'Sales email assistant');
        edit('Target location', 'Australia');
        await confirmOffer();
        expect(lookupKeywords).toHaveBeenCalledWith({
            website: 'second.example', service: 'Sales email assistant', market: 'Australia',
        }, expect.any(window.AbortSignal));
    });

    it('shows no price if the reported median disagrees with the actual keyword prices', async () => {
        await openPreview(vi.fn().mockResolvedValue({ ...keywordData, cpc_cents: 10000 }));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(screen.getByText(/estimates are unavailable/)).toBeVisible();
    });

    it('separates platform comparisons from category prices and makes broader choices explicit', async () => {
        await openPreview(vi.fn().mockResolvedValue(comparisons));
        const keywords = within(screen.getByRole('region', { name: 'Searches in Australia' }));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('22.45');
        expect(keywords.getByText('No price for the full offer.')).toBeVisible();
        expect(keywords.getByText('Comparison median · Same platform')).toBeVisible();
        expect(keywords.getByText(/only 2 priced searches/)).toBeVisible();
        expect(keywords.getByText('Full offer')).toBeVisible();
        expect(keywords.getAllByText('Same platform')).toHaveLength(2);
        expect(keywords.getByText('Same category')).toBeVisible();
        fireEvent.click(button('Use $39.03 for ai sales assistant'));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('39.03');
        expect(keywords.getByText(/price for “ai sales assistant”.*comparison only/i)).toBeVisible();
        fireEvent.click(button('Reset'));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('22.45');
        expect(button('Use $22.45 for the median')).toHaveAttribute('aria-pressed', 'true');
    });

    it('explains the actual comparison group, addressable searches and break-even levers in the report', async () => {
        const data = { ...comparisons, cpc_cents: 2186, keywords: comparisons.keywords.map(row =>
            row.cpc_cents === 1653 ? { ...row, cpc_cents: 1535 } : row) };
        await openPreview(vi.fn().mockResolvedValue(data));
        expect(results().getByText(/related searches for the same platform/)).toBeVisible();
        const output = showReport();
        for (const text of ['No price for the full offer', 'Comparison only', '$21.86', '46 clicks', '50 searches',
            'Track sales follow-ups', '−$679.78', '$1,093.00', '24.99%', '78.08%', '$767.50', '$8.35 above', 'Hold spending']) {
            expect(output).toHaveTextContent(text);
        }
        expect(within(output).getAllByText(/Used in estimate/)).toHaveLength(2);
        fireEvent.click(button('Use $39.03 for ai sales assistant'));
        expect(output).toHaveTextContent('30 searches');
        expect(output).not.toHaveTextContent('50 searches');
        expect(within(output).getAllByText(/Used in estimate/)).toHaveLength(1);
        edit('Cost per click', '5');
        expect(output).not.toHaveTextContent('Used in estimate');
        expect(output).not.toHaveTextContent('Could you spend');
        expect(output).toHaveTextContent('Manually entered click cost');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('does not recommend spending based only on a profitable related-search comparison', async () => {
        await openPreview(vi.fn().mockResolvedValue(comparisons));
        edit('Gross profit per sale', '3000');
        const output = showReport();
        expect(output).toHaveTextContent('Verify the click price before spending');
        expect(output).toHaveTextContent('Hold spending');
        edit('Gross profit per sale', '1');
        expect(output).toHaveTextContent('Over 100% (impossible)');
    });

    it('uses direct pricing ahead of related searches, independent of row order', async () => {
        const keywords = comparisons.keywords.map(row => row.fit === 'direct' ? { ...row, cpc_cents: 440 } : row);
        await openPreview(vi.fn().mockResolvedValue({ ...comparisons, keywords, basis: 'direct', cpc_cents: 440 }));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.40');
        expect(screen.getByText('Median click cost · Full offer')).toBeVisible();
        expect(screen.queryByText('No price for the full offer.')).toBeNull();
        fireEvent.click(button('Use $28.36 for outlook ai assistant'));
        expect(screen.getByText(/price for “outlook ai assistant”.*comparison only/i)).toBeVisible();
        fireEvent.click(button('Use $4.40 for the median'));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.40');
    });

    it('identifies a category-only comparison when there is no platform price', async () => {
        const keywords = comparisons.keywords.filter(row => row.fit !== 'platform');
        await openPreview(vi.fn().mockResolvedValue({ ...comparisons, keywords, basis: 'category', cpc_cents: 3903 }));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('39.03');
        expect(screen.getByText('Comparison median · Same category')).toBeVisible();
        expect(screen.getByText('No price for the full offer.')).toBeVisible();
    });

    it.each([
        ['a median mixing groups', { cpc_cents: 2836 }],
        ['a lower priority group', { basis: 'category', cpc_cents: 3903 }],
        ['missing basis', { basis: undefined }],
        ['unlabelled rows in a tagged response', { keywords: keywordData.keywords, basis: 'direct', cpc_cents: 450 }],
    ])('rejects %s instead of suggesting a misleading click cost', async (_, changes) => {
        await openPreview(vi.fn().mockResolvedValue({ ...comparisons, ...changes }));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(screen.queryByText('ai sales assistant')).toBeNull();
        expect(screen.getByText(/estimates are unavailable/)).toBeVisible();
    });

    it('shows six actionable sections and keeps ad comparison text local', async () => {
        const data = { ...comparisons, keywords: comparisons.keywords.map(row => ({
            ...row, competition_index: 0, top_bid_cents: [315, 1150],
        })) };
        const lookup = vi.fn().mockResolvedValue(data);
        await openPreview(lookup, 'Australia', {
            headline: 'Less time quoting. More time winning work.', cta: 'Try live demo',
            description: 'Prepare a quote using your prices. You review and send.',
            tasks: ['Prepare Outlook replies, quotes and proposals', 'Track sales follow-ups'],
        });
        const output = showReport();
        expect(output.querySelectorAll('.report-sheet')).toHaveLength(6);
        expect(output.querySelectorAll('.report-ad')).toHaveLength(3);
        expect(output.querySelectorAll('.report-ad .report-assets strong')).toHaveLength(9);
        expect(output.querySelectorAll('.report-ad p')).toHaveLength(6);
        for (const text of ['[ai sales agent for outlook]', '“outlook login”', '“Try live demo”',
            'No verified Google ad examples', '$3.15 – $11.50', 'Your AI sales agent for Outlook',
            'Less time quoting', 'Review Before You Send', 'Days 22–30', '$5.60', 'Google Search limit for this plan · $0.00']) {
            expect(output).toHaveTextContent(text);
        }
        expect(output.querySelector('.report-terms')).not.toHaveTextContent('quot');
        fireEvent.change(screen.getByLabelText('Jump to a section'), { target: { value: '5' } });
        expect(output.lastElementChild).toHaveFocus();
        edit('Competitor ad 1', 'Try for free <script>unsafe</script>');
        expect(output).toHaveTextContent('a low-risk first step');
        expect(output).not.toHaveTextContent('Fyxer AI');
        expect(output.querySelector('script, textarea, form, input, button')).toBeNull();
        expect(lookup).toHaveBeenCalledTimes(1);
        expect(fetch).not.toHaveBeenCalled();
    });

    it('keeps verified page text through retry and clears the old product workflow on edit', async () => {
        const lookup = vi.fn().mockRejectedValueOnce({ status: 429 }).mockResolvedValue(keywordData);
        await openPreview(lookup, 'Australia', {
            headline: 'A headline', cta: 'Try live demo', description: 'A specific sales claim',
            tasks: ['Track sales follow-ups'],
        });
        await act(async () => fireEvent.click(button('Try Google Ads again')));
        const output = showReport();
        expect(output).toHaveTextContent('A specific sales claim');
        expect(output).toHaveTextContent('Google Search limit for this plan · $450.00');
        edit('Cost per click', '4.40');
        expect(output).toHaveTextContent('Google Search limit for this plan · $0.00');
        fireEvent.click(button('Edit details'));
        edit('Service or product', 'Pool maintenance');
        lookup.mockResolvedValue({ reason: 'unavailable' });
        await confirmOffer();
        edit('Cost per click', '4');
        const revised = showReport();
        expect(revised).toHaveTextContent('Pool maintenance in Australia');
        expect(revised).not.toHaveTextContent(/A specific sales claim|Track sales follow-ups|Lindy|Fyxer/);
    });

    it('prints a personalized report with the selected numbers without ordering or sending anything', async () => {
        const printReport = vi.fn();
        vi.stubGlobal('print', printReport);
        const lookup = vi.fn().mockResolvedValue(keywordData);
        await openPreview(lookup);
        expect(lookup).toHaveBeenCalledWith({ website: 'followforth.com', service: 'AI sales agent for Outlook', market: 'Australia' }, expect.any(window.AbortSignal));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('4.50');
        expect(screen.getByText('1,000')).toBeVisible();
        expect(screen.getByText(/start as examples/)).toBeVisible();
        fireEvent.click(button('Use $3.00 for ai sales agent for outlook'));
        expect(screen.getByLabelText('Cost per click')).toHaveValue('3.00');
        edit('Monthly ad budget', '2850');
        edit('Cost per click', '4.40');
        expect(screen.getByText(/your own click cost/)).toBeVisible();
        fireEvent.click(button('Use $4.50 for the median'));
        await advanceEstimate();
        const output = showReport();
        for (const value of ['followforth.com', 'AI sales agent for Outlook', 'Australia', 'AUD', '$2,850', '$4.50', '$1,583.33', 'ai sales agent for outlook']) {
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
        const keyword = 'ai sales agent <b>test</b>';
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
            expect(doc.querySelector('iframe, script, b, input, form, textarea, button')).toBeNull();
            expect(doc.links).toHaveLength(0);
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
        expect(screen.queryByText('ai sales agent for outlook')).toBeNull();
    });

    it('never labels a price in a different currency or changes a previously entered budget', async () => {
        const lookup = vi.fn().mockResolvedValue({ ...keywordData, currency: 'USD' });
        await openPreview(lookup);
        expect(screen.getByLabelText('Ad budget currency')).toHaveValue('USD');
        edit('Monthly ad budget', '1320');
        edit('Ad budget currency', 'NZD');
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        expect(button('Use $3.00 for ai sales agent for outlook')).toBeDisabled();
        fireEvent.click(button('Edit details'));
        expect(screen.queryByText('ai sales agent for outlook')).toBeNull();
        edit('Target location', 'New Zealand');
        await confirmOffer();
        expect(screen.getByLabelText('Monthly ad budget')).toHaveValue('1320');
        expect(screen.getByLabelText('Ad budget currency')).toHaveValue('NZD');
        expect(screen.getByLabelText('Cost per click')).toHaveValue('');
        edit('Ad budget currency', 'USD');
        fireEvent.click(button('Use $3.00 for ai sales agent for outlook'));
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
        expect(screen.queryByText('ai sales agent for outlook')).toBeNull();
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
        fireEvent.click(button('Track sales follow-ups'));
        fireEvent.click(button('Australia'));
        await confirmOffer();
        expect(lookup).toHaveBeenLastCalledWith({
            website: 'followforth.com', service: 'Track sales follow-ups', market: 'Australia',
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
        fireEvent.click(button(/sample of the numbers/i));
        expect(onShowSample).toHaveBeenCalledOnce();
        expect(lookupWebsite).not.toHaveBeenCalled();
        expect(lookupKeywords).not.toHaveBeenCalled();
        expect(fetch).not.toHaveBeenCalled();
        expect(document.querySelector('input[type=password], a[href*="stripe"], form[action*="checkout"]')).toBeNull();
    });
});
