import { formatMoney } from './estimate';

// Curated advertising examples. Select examples by confirmed offer and skip the advertiser’s
// own website. Only these static archive links may enter the export.
const mailAds = [
    {
        name: 'Fyxer AI', host: 'fyxer.com', source: 'https://admanage.ai/ad/1677463', date: 'Apr–May 2026',
        promise: 'An organised inbox by morning, replies in your own voice and notes from meetings. The ad offers a free trial behind “Learn more”.',
        test: 'Lead with the next sale. Show what happens to an unanswered sales email inside the inbox.',
    },
    {
        name: 'Lindy', host: 'lindy.ai', source: 'https://admanage.ai/ad/2107737', date: 'Jul 2026',
        promise: 'A seller starts the day with a tidy CRM and follow-ups already drafted. “Learn more” invites a look at the assistant.',
        test: 'Show the moment a seller decides what to send. Put the actual email beside the proposed reply.',
    },
];

export function ComparisonInputs({ ads, onChange }) {
    return <details className="mb-3 rounded-xl border border-stone-200 bg-white p-4 text-sm">
        <summary className="cursor-pointer font-semibold text-brand-darker">Compare an ad you’ve seen (optional)</summary>
        <p className="my-2 text-stone-600">Paste public ad text to add it to your report. It stays on this device and appears in saved copies.</p>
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
    const gap = profile.inbox && !text.toLowerCase().includes(profile.inbox.toLowerCase())
        ? 'Their wording leaves out ' + profile.inbox + '. Name it in your headline to qualify buyers.'
        : 'Demonstrate “' + focus + '” for a buyer in ' + brief.market + '.';
    return (claim ? 'This copy emphasises ' + claim[1] + '. ' + claim[2] + ' ' : '') + gap;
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

export default function CompetitionReview({ ads, ...details }) {
    const { profile, plan: { brief, task }, keywords } = details;
    const supplied = ads.map(text => text.trim()).filter(Boolean);
    const examples = profile.inbox ? mailAds.filter(item => !brief.website.toLowerCase().includes(item.host)) : [];
    return <>
        <section>
            <h3>Who is competing for attention?</h3>
            {supplied.length ? <>
                <p className="report-note">Ad text you supplied. Check its source and market before acting on it.</p>
                {supplied.map((text, i) => <div className="report-block" key={i}>
                    <strong>“{text}”</strong><p>{compare(text, brief, profile, task)}</p>
                </div>)}
            </> : examples.length ? <>
                <p className="report-note">Selected UK paid social ads from the AdManage archive. These examples show messaging. They can’t verify current Google Search activity, spend or results in {brief.market}.</p>
                {examples.map(item => <div className="report-block" key={item.name}>
                    <div className="report-line"><strong>{item.name}</strong>
                        <a href={item.source} target="_blank" rel="noopener noreferrer">Archived ad · {item.date} ↗</a>
                    </div>
                    <p>{item.promise}</p><p><strong>Test for your business.</strong> {item.test}</p>
                </div>)}
            </> : <>
                <p>We have no verified example ad for this offer. Check the sponsored results for “{keywords.first}” in {brief.market}. Add two ads using the comparison box above the report to analyse their claims.</p>
                <div className="report-block"><strong>Compare the first action a buyer can take</strong>
                    <p>{profile.local ? 'Check whether the ad confirms coverage and gives an appointment time or only asks for a call. Show your service area and the details needed for a quote on the first screen.'
                        : 'Check how much a buyer can see before signing up. Show one example of “' + (task || brief.service) + '” with the steps and price visible before asking for details.'}</p></div>
            </>}
        </section>
        {examples.length > 0 && !supplied.length && profile.quotes && <div className="report-demand">
            <strong>Where you can stand out</strong>
            <p>Both ads promise a better start to the day. Try a specific sales moment in {profile.inbox} instead. Show an enquiry, the resulting draft and the follow-up reminder, then ask viewers to try it themselves.</p>
        </div>}
        <section><h3>How crowded are the search results?</h3><CompetitionTable {...details} /></section>
    </>;
}
