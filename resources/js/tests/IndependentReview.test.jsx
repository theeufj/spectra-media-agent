import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, renderHook, screen, waitFor, within } from '@testing-library/react';
import AccountReview from '@/Components/Profitability/AccountReview';
import { ReviewPanel, ReviewSheet, useIndependentReview } from '@/Components/Profitability/IndependentReview';
import { partnerLookups } from '@/Components/Profitability/partnerLookups';

const campaign = {
    mode: 'agent', currency: 'AUD', source: 'keyword', start: '2026-10-01', end: '2026-10-31',
    values: { spend: 35050, clicks: 50, fees: 0, profit: null },
    profile: { offer: 'Emergency leak repairs', win: 'A paid repair', notes: 'Two estimates are still open.' },
    keywords: [{ label: 'burst pipe', spend: 8000, clicks: 12, impressions: 140, conversions: 2 }],
    shareKeywords: true, shareNotes: true,
};
const result = {
    decision: 'verify', summary: 'Check the two open estimates before committing more budget.',
    findings: [
        { title: 'Paid work is unclear', observation: 'An estimate may never turn into a job.',
            evidence: 'Owner notes · Two estimates are still open.', action: 'Check the invoices for payment.' },
        { title: 'Searches need a closer look', observation: 'A keyword alone cannot show the customer’s intent.',
            evidence: 'Keyword · burst pipe · AUD 80.00', action: 'Compare the search terms with booked repairs.' },
    ],
    question: 'Which invoices can you match to ad clicks?', reviewedAt: '2026-11-24T23:59:00.000000Z',
};

function Report({ request, payload = campaign }) {
    const state = useIndependentReview(request, payload);
    return <>
        <ReviewPanel state={state} />
        <article>
            <ReviewSheet result={state.result} header={<header>Page 3 of 3</header>} business="Local repairs" />
        </article>
    </>;
}

const button = name => screen.getByRole('button', { name });
const run = () => fireEvent.click(button('Run independent review'));
const sheet = () => document.getElementById('independent-findings');

afterEach(() => vi.useRealTimers());

describe('Independent AI review', () => {
    it('sends only a consented, anonymous agency summary through the signed endpoint and appends page three', async ({ onTestFinished }) => {
        const endpoint = '/partner-review/independent?signature=fixture';
        const { requestReview } = partnerLookups(null, null, null, endpoint);
        const field = key => document.getElementById('review-' + key);
        let complete;
        const response = new Promise(resolve => { complete = resolve; });
        vi.stubGlobal('fetch', vi.fn(() => response));
        document.cookie = 'XSRF-TOKEN=private-token; path=/';
        onTestFinished(() => {
            vi.unstubAllGlobals();
            document.cookie = 'XSRF-TOKEN=; path=/; max-age=0';
        });
        render(<AccountReview mode="agency" requestReview={requestReview} />);
        const csv = new File(['Keyword,Cost (AUD),Clicks,Campaign,Click ID\nprivate keyword,12.43,3,private campaign,private id\nother keyword,2.30,2,other campaign,other id'], 'private.csv');
        fireEvent.change(field('csv'), { target: { files: [csv] } });
        await waitFor(() => expect(field('spend')).toHaveValue('14.73'));
        fireEvent.change(field('business'), { target: { value: 'Private business' } });
        fireEvent.click(field('details').querySelector('summary'));
        fireEvent.change(field('notes'), { target: { value: 'Private owner notes' } });
        expect(field('includeNotes')).not.toBeChecked();
        expect(field('includeKeywords')).not.toBeChecked();
        fireEvent.click(field('submit'));
        const report = document.getElementById('profitability-report');
        expect(report).toHaveTextContent('private keyword');
        expect(report).toHaveTextContent('2 of 2');
        expect(fetch).not.toHaveBeenCalled();
        run();
        expect(button('Save offline')).toBeDisabled();
        expect(button('Print or save PDF')).toBeDisabled();
        expect(fetch).toHaveBeenCalledTimes(1);
        const [url, init] = fetch.mock.calls[0];
        expect(url).toBe(endpoint);
        expect(init).toMatchObject({ method: 'POST', credentials: 'omit', mode: 'same-origin', redirect: 'error', referrerPolicy: 'origin' });
        expect(JSON.stringify(init.headers)).not.toMatch(/csrf|xsrf|cookie|private-token/i);
        const { consent, evidence } = JSON.parse(init.body);
        expect(consent).toBe(true);
        expect(evidence).toMatchObject({
            mode: 'agency', source: 'keyword', currency: 'AUD', partial: true,
            shareNotes: false, shareKeywords: false, values: { spend: 1473, clicks: 5 },
        });
        expect(evidence.keywords).toEqual([{ spend: 1243, clicks: 3, impressions: null, conversions: null }]);
        expect(evidence.profile).not.toHaveProperty('notes');
        expect(init.body).not.toMatch(/private|other keyword|other campaign|other id|Click ID|verdict|findings|\.csv/i);
        await act(async () => complete({ ok: true, text: async () => JSON.stringify(result) }));
        expect(report).toContainElement(sheet());
        expect(report).toHaveTextContent('1 of 3');
        expect(sheet()).toHaveTextContent('3 of 3');
        expect(sheet()).toHaveTextContent(result.question);
        expect(button('Save offline')).toBeEnabled();
        expect(button('Print or save PDF')).toBeEnabled();
    });

    it('previews the summary locally, sends it only on click and adds dated, printable findings', async () => {
        const request = vi.fn().mockResolvedValue(result);
        render(<Report request={request} />);
        expect(button('Run independent review')).toHaveAccessibleDescription(/figures, business details, selected keywords and notes you chose to include.*AI providers.*No raw file, ad account access or edits/);
        expect(sheet()).toBeNull();
        expect(screen.queryByText(campaign.profile.notes)).toBeNull();
        fireEvent.click(button('Preview shared details'));
        expect(button('Hide shared details')).toHaveAttribute('aria-expanded', 'true');
        const details = document.getElementById('independent-details');
        for (const value of ['AUD', '$350.50', '$0.00', campaign.profile.notes, campaign.profile.win, 'burst pipe · $80.00']) {
            expect(details).toHaveTextContent(value);
        }
        expect(details).not.toHaveTextContent('Gross profit');
        expect(request).not.toHaveBeenCalled();
        await act(async () => run());
        expect(request).toHaveBeenCalledExactlyOnceWith(campaign, expect.objectContaining({ aborted: false }));
        expect(screen.queryByRole('button', { name: 'Run independent review' })).toBeNull();
        expect(screen.getByRole('link', { name: 'View findings' })).toHaveAttribute('href', '#independent-findings');
        expect(screen.getByRole('status')).toHaveTextContent('Verify the evidence first · 2 findings added');
        expect(sheet()).toHaveClass('report-sheet');
        expect(within(sheet()).getAllByRole('listitem')).toHaveLength(2);
        for (const text of ['Page 3 of 3', 'Local repairs', '24 Nov 2026 UTC', result.summary, result.question,
            ...result.findings.flatMap(item => Object.values(item))]) {
            expect(sheet()).toHaveTextContent(text);
        }
    });

    it('shows plan assumptions with units and keeps unnamed campaign rows anonymous', () => {
        const request = vi.fn();
        const plan = {
            mode: 'plan', currency: 'GBP', profile: { offer: 'Repair', market: 'London' }, priceSource: 'manual',
            values: { budget_cents: 55000, lead_rate_bps: 625 }, terms: ['leak repair', 'burst pipe repair'],
        };
        const view = render(<Report request={request} payload={plan} />);
        fireEvent.click(button('Preview shared details'));
        const details = document.getElementById('independent-details');
        for (const value of ['GBP', '£550.00', '6.25%', 'London', 'leak repair · burst pipe repair']) {
            expect(details).toHaveTextContent(value);
        }
        view.rerender(<Report request={request} payload={{
            ...campaign, mode: 'agency', profile: {}, keywords: [{ clicks: 2, spend: 2400 }], shareNotes: false, shareKeywords: false,
        }} />);
        expect(details).toHaveTextContent('Top keyword (unnamed)');
        expect(details).toHaveTextContent('$24.00 · 2 clicks');
        expect(details).not.toHaveTextContent('burst pipe');
        expect(button('Run independent review')).not.toHaveAccessibleDescription(/selected keywords|notes/);
        expect(request).not.toHaveBeenCalled();
    });

    it('renders untrusted strings as text in an offline sheet without links, scripts or controls', () => {
        const markup = '<a href="https://invalid.test">Read this</a><script>alert(1)</script>';
        render(<ReviewSheet result={{ ...result, summary: markup }} business="<img src=x>" />);
        expect(sheet()).toHaveTextContent(markup);
        expect(sheet()).toHaveTextContent('<img src=x>');
        expect(sheet().querySelector('a, script, [src], button, input, form')).toBeNull();
    });

    it('does not offer a request without a configured endpoint', () => {
        render(<Report />);
        expect(document.getElementById('independent-review')).toBeNull();
    });

    it('prevents double submissions, preserves equivalent inputs and never renders stale evidence after an edit', async () => {
        const request = vi.fn().mockResolvedValue(result);
        const rendered = vi.fn();
        const hook = renderHook(payload => {
            const state = useIndependentReview(request, payload);
            rendered(state.result);
            return state;
        }, { initialProps: campaign });
        await act(async () => {
            await Promise.all([hook.result.current.run(), hook.result.current.run()]);
        });
        hook.rerender(structuredClone(campaign));
        expect(hook.result.current.result).toEqual(result);
        rendered.mockClear();
        hook.rerender({ ...campaign, values: { ...campaign.values, fees: 100 } });
        expect(rendered.mock.calls.every(([value]) => value === null)).toBe(true);
        hook.rerender(campaign);
        expect(hook.result.current.result).toBeNull();
        expect(request).toHaveBeenCalledTimes(1);
    });

    it('aborts on changed evidence or unmount and ignores a late answer', async () => {
        let finish;
        const request = vi.fn(() => new Promise(resolve => { finish = resolve; }));
        const view = render(<Report request={request} />);
        run();
        const signal = request.mock.calls[0][1];
        expect(button('Reviewing…')).toBeDisabled();
        view.rerender(<Report request={request} payload={structuredClone(campaign)} />);
        expect(signal.aborted).toBe(false);
        view.rerender(<Report request={request} payload={{ ...campaign, currency: 'USD' }} />);
        expect(signal.aborted).toBe(true);
        await act(async () => finish(result));
        expect(sheet()).toBeNull();
        expect(request).toHaveBeenCalledTimes(1);
        run();
        view.unmount();
        expect(request.mock.calls[1][1].aborted).toBe(true);
    });

    it('allows an explicit retry after timeout even if the old transport ignores abort', async () => {
        vi.useFakeTimers();
        let finish;
        const request = vi.fn().mockReturnValueOnce(new Promise(resolve => { finish = resolve; }))
            .mockResolvedValueOnce({ ...result, decision: 'hold' });
        render(<Report request={request} />);
        run();
        await act(() => vi.advanceTimersByTimeAsync(55000));
        expect(request.mock.calls[0][1].aborted).toBe(true);
        expect(screen.getByRole('alert')).toHaveTextContent('too long');
        expect(request).toHaveBeenCalledTimes(1);
        await act(async () => fireEvent.click(button('Retry review')));
        await act(async () => finish(result));
        expect(sheet()).toHaveTextContent('Hold additional spend');
    });

    it.each([[403, 'expired', false], [422, 'contact details', false], [429, 'limit', true], [503, 'unavailable', true]])(
        'handles status %i without echoing server details', async (status, text, retry) => {
            const request = vi.fn().mockRejectedValue({ status, message: 'private provider error' });
            render(<Report request={request} />);
            await act(async () => run());
            expect(screen.getByRole('alert')).toHaveTextContent(text);
            expect(document.body).not.toHaveTextContent('private provider error');
            expect(!!screen.queryByRole('button', { name: 'Retry review' })).toBe(retry);
            expect(sheet()).toBeNull();
        });

    it.each([
        null, { reason: 'unavailable' }, { ...result, decision: 'constructor' }, { ...result, reviewedAt: 'unknown' },
        { ...result, reviewedAt: '1' },
        { ...result, findings: [] }, { ...result, findings: [...result.findings, { ...result.findings[0], evidence: {} }] },
    ])('keeps malformed answer %# out of the report', async answer => {
        render(<Report request={vi.fn().mockResolvedValue(answer)} />);
        await act(async () => run());
        expect(sheet()).toBeNull();
        expect(button('Retry review')).toBeEnabled();
    });
});
