import { formatMoney } from './estimate';

export function ComparisonInputs({ ads, onChange }) {
    return <details className="mb-3 rounded-xl border border-stone-200 bg-white p-4 text-sm">
        <summary className="cursor-pointer font-semibold text-brand-darker">Compare an ad you’ve seen (optional)</summary>
        <p className="my-2 text-stone-600">Paste ad text you have permission to use. It stays on this device and appears in saved copies.</p>
        {ads.map((text, i) => <label className="mt-2 block" key={i}>Competitor ad {i + 1}
            <textarea className="mt-1 block w-full rounded-lg border-stone-300 text-base" rows={2} maxLength={180}
                value={text} onChange={event => onChange(ads.map((value, index) => i === index ? event.target.value : value))} />
        </label>)}
    </details>;
}

function compare(text, brief, profile, task) {
    const claim = [
        [/\b(free|trial|no card)\b/i, 'a low-risk first step', 'Show what buyers can see before they commit.'],
        [/[$£€%]|\b(save|discount|price)\b/i, 'price', 'Show what the price includes and list any extras up front.'],
        [/\b(minutes?|hours?|today|fast|instant|quick|same.day)\b/i, 'speed', 'Use one timed example of the whole process, including any wait.'],
        [/\b(guarantee|reviews?|star|rated|trusted)\b/i, 'trust', 'Put a verifiable customer example beside your call to action.'],
    ].find(([pattern]) => pattern.test(text));
    const focus = task || brief.service;
    const action = claim ? 'This copy emphasises ' + claim[1] + '. ' + claim[2]
        : profile.inbox ? 'Test a headline naming ' + profile.inbox + ' against one describing a sales task.'
            : 'Test a page showing a real example of “' + focus + '” beside the price against the current page.';
    return action + ' Compare qualified enquiries per 100 visits.';
}

function CompetitionTable({ plan: { data }, policy, inputs, money }) {
    const rows = (data?.keywords ?? []).map(row => {
        const index = row.competition_index;
        const [low, high] = Array.isArray(row.top_bid_cents) ? row.top_bid_cents : [];
        const measured = Number.isInteger(index) && index >= 0 && index <= 100;
        const range = Number.isSafeInteger(low) && Number.isSafeInteger(high) && low > 0 && high >= low;
        return { ...row, index: measured ? index : null, range: range ? [low, high] : null };
    }).filter(row => row.index !== null || row.range);
    if (!rows.length) return <p>Google supplied no competition scores or complete bid ranges for these searches. An average click price alone can’t tell you how many advertisers compete.</p>;
    const price = cents => formatMoney(data.currency, cents, true);
    const near = rows.filter(row => row.range && row.fit === data.basis).sort((a, b) => a.range[0] - b.range[0])[0];
    return <>
        <table aria-label="Google Ads competition">
            <thead><tr><th>Search · {data.currency}</th><th>Competition / 100</th><th>Top-of-page bids</th></tr></thead>
            <tbody>{rows.map(row => <tr key={row.keyword}><td>{row.keyword}</td>
                <td>{row.index ?? '—'}</td><td>{row.range ? row.range.map(price).join(' – ') : '—'}</td></tr>)}</tbody>
        </table>
        <p className="report-note">Google Ads historical data for {data.location}. A higher score means more ad slots were filled. Bids span the 20th to 80th percentiles. Actual clicks can cost a different amount. A dash means unavailable.</p>
        {near && inputs.currency === data.currency && <p>For “{near.keyword}” the lower bid is {price(near.range[0])}.
            {' '}{near.range[0] > policy.maxClick
                ? 'That already exceeds your ' + money(policy.maxClick) + ' target. Don’t chase a top position.'
                : 'That is within your ' + money(policy.maxClick) + ' target. Check actual click cost and buyer fit before spending.'}</p>}
    </>;
}

const day = value => typeof value === 'string' && /^\d{4}-\d\d-\d\d$/.test(value) ? Date.parse(value) : NaN;
const dateLabel = value => new Date(day(value)).toLocaleDateString('en-GB', {
    timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric',
});
const text = value => typeof value === 'string' && value.trim().length && value.length <= 190;

// Construct creative links from validated public record IDs only. A model or a
// website can never supply an href, including in the offline HTML or PDF.
function creativeLink(ad, country, checked) {
    const age = day(checked) - day(ad?.last_shown);
    if (!/^[A-Z]{2}$/.test(country) || !/^AR\d{20}$/.test(ad?.advertiser_id)
        || !/^CR\d{20}$/.test(ad?.creative_id) || !text(ad?.advertiser) || !(age >= 0 && age < 30 * 86400000)) return null;
    return 'https://adstransparency.google.com/advertiser/' + ad.advertiser_id + '/creative/' + ad.creative_id + '?region=' + country;
}

function websiteTerms(value) {
    if (!Array.isArray(value)) return [];
    const words = value.filter(term => typeof term === 'string' && /^\p{L}{2,36}$/u.test(term));
    return [...new Set(words)].slice(0, 3);
}

function GoogleExamples({ research, profile, brief, task }) {
    const { country, checked_on: checked, competitors, partial } = research?.data ?? {};
    const validCountry = typeof country === 'string' && /^[A-Z]{2}$/.test(country);
    const host = /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/;
    const rows = (Array.isArray(competitors) ? competitors : [])
        .filter(row => text(row?.name) && text(row.domain) && text(row.fit) && host.test(row.domain))
        .slice(0, 2).map(row => {
            const terms = websiteTerms(row.website_terms);
            // A country/domain search is a manual fallback, never a creative record.
            const search = partial === true && row.ad === null && validCountry
                && terms.length > 0 && terms.length === row.website_terms.length
                ? 'https://adstransparency.google.com/?region=' + country + '&domain=' + row.domain : null;
            return { ...row, url: creativeLink(row.ad, country, checked), terms, search };
        });
    if (!rows.length || !Number.isFinite(day(checked)) || !validCountry) {
        const states = {
            loading: 'Checking potential competitors and recent Google ads…',
            location: 'Add a country to the target location to research Google ads.',
            skipped: 'The automatic check was skipped.',
        };
        return <p>{states[research?.status] ?? 'No verified Google ad examples are available for this report.'} You can compare public ad text in the box above the report.</p>;
    }
    const direct = rows.find(row => row.url && row.ad.offer_match === 'direct' && text(row.ad.summary));
    const website = rows.find(row => !row.url && row.terms.length);
    return <>
        <p className="report-note">Site to Spend research · Google Ads Transparency Center · {country} · 30 days ending {dateLabel(checked)}.
            {' '}Open each Google record for dates in this country. Current status, keywords and results are unknown.
            {' '}Shared words alone don’t confirm the same offer.</p>
        {rows.map(({ name, fit, domain, ad, url, terms, search }) => <div key={domain} className="report-block">
            <div className="report-line">
                <strong>{name} · {domain}</strong>
                {url && <a href={url} target="_blank" rel="noopener noreferrer">View Google ad ↗</a>}
                {search && <a href={search} target="_blank" rel="noopener noreferrer">Search Google’s ad library</a>}
            </div>
            <p><strong>AI suggestion</strong> · {fit}</p>
            <p className="report-note">{terms.length ? 'Website terms matched · ' + terms.join(', ')
                : 'Website match unconfirmed'}</p>
            {url ? <>
                <p className="report-note">Google text ad · {ad.advertiser}</p>
                {text(ad.summary) ? <p><strong>AI interpretation · {ad.offer_match === 'direct' ? 'Same offer'
                    : ad.offer_match === 'other' ? 'Different offer' : 'Offer match unclear'}</strong> · {ad.summary}</p>
                    : <p>Open Google’s record to inspect the ad. We couldn’t reliably read its wording.</p>}
            </> : <p className="report-note">{search ? 'Ad lookup incomplete. The search covers all dates and formats. No specific ad was verified.'
                : partial ? 'Ad lookup incomplete. Try again later.' : 'No Google text ad verified in this country during this period.'}</p>}
        </div>)}
        <div className="report-demand">
            <strong>{direct ? 'What to test against ' + direct.name : 'What to test on your page'}</strong>
            {website && <p>Check how {website.domain} describes {website.terms[0]}. Compare the intended buyer, price and next step with your page.</p>}
            <p>{profile.quotes
                ? 'Test a short ' + profile.inbox + ' demo showing a customer enquiry, a draft quote and its follow-up reminder. Compare completed demos per 100 visits with the current page.'
                : direct ? compare(direct.ad.summary, brief, profile, task)
                    : 'Show a real example of “' + (task || brief.service) + '” beside the price and next step. Compare qualified enquiries per 100 visits with the current page.'}</p>
        </div>
    </>;
}

export default function CompetitionReview({ ads, research, ...details }) {
    const { profile, plan: { brief, task } } = details;
    const supplied = ads.map(value => value.trim()).filter(Boolean);
    return <>
        <section>
            <h3>Who is competing for attention?</h3>
            {supplied.length ? <>
                <p className="report-note">Your pasted examples replace the automatic comparison. Clear the text above to restore it.</p>
                {supplied.map((value, i) => <div className="report-block" key={i}>
                    <strong>“{value}”</strong><p>{compare(value, brief, profile, task)}</p>
                </div>)}
            </> : <GoogleExamples {...{ research, profile, brief, task }} />}
        </section>
        <section><h3>How crowded are the search results?</h3><CompetitionTable {...details} /></section>
    </>;
}
