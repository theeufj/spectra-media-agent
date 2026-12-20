import { searchAds } from './searchAds';

export function SearchTerms({ plan, keywords, policy, money }) {
    return <section>
        <h3>Which keywords should you test?</h3>
        <p>{policy.cap ? 'Start with the first search below.' : 'Check demand before bidding.'} Use exact match first. Review close variants for buyer intent.
            {' '}{policy.maxClick > 0 ? <>Aim for {money(policy.maxClick)} per relevant click or less, leaving a 20% cushion.</> : 'No paid click clears the target at these rates.'}</p>
        <div className="report-terms">{keywords.suggested.map(term =>
            <span key={term}>[{term}]</span>)}</div>
        <p className="report-note">These are research suggestions. {plan.data?.keywords.length ? "Only the table above shows measured searches." : "Search volumes and prices are unverified."}
            {' '}{plan.data?.keywords.some(row => row.fit !== 'direct') && 'Keep platform-only and category-only comparisons out of the campaign.'}</p>
        {keywords.negatives.length > 0 && <>
            <p><strong>Negative phrases to review</strong> · Add only when they signal the wrong buyer.</p>
            <div className="report-terms report-exclude">{keywords.negatives.map(term =>
                <span key={term}>“{term}”</span>)}</div>
        </>}
    </section>;
}

export function SearchAdSets({ plan, policy, keywords }) {
    const sets = searchAds(plan);
    return <>
        <p>{policy.cap ? 'Start with ad 1.' : 'Keep these as drafts until search passes the spending checks.'} Each ad has three headlines and two descriptions that can appear in different combinations.</p>
        <p><strong>Final URL</strong> · {sets[0].url || 'Confirm a valid public page before use.'}</p>
        {sets.map((ad, i) => <section key={ad.angle} className="report-ad">
            <h3>{i + 1} · {ad.angle}</h3>
            <div className="report-assets">
                {ad.headlines.map(headline => <strong key={headline}>{headline}</strong>)}
            </div>
            {ad.descriptions.map(description => <p key={description}>{description}</p>)}
        </section>)}
        <div className="report-demand">
            <strong>How to choose a winner</strong>
            <p>Keep “{keywords.first}”, location and destination the same. Test one message at a time. Compare cost per qualified lead, then check which leads actually paid. If you only have clicks, you don’t have a winner.</p>
        </div>
        <footer>Verify claims and destination before publishing. These are draft responsive search ads. No campaign has been created.</footer>
    </>;
}

function rewrite({ brief, task }, { inbox, quotes, demo, local, review }) {
    if (inbox) return {
        headline: 'Your AI sales agent for ' + inbox,
        body: quotes ? 'Draft the reply, prepare the quote and track the follow-up in your inbox.' + (review ? ' You review and send.' : '')
            : 'See how an AI sales agent fits into the email conversations you already have in ' + inbox + '.',
        cta: demo ? 'Try the ' + inbox + ' demo' : 'See how it works in ' + inbox,
        proof: quotes ? 'Show a sample customer enquiry beside the draft reply, the quote and the next reminder. Use fictional details so a visitor can try the workflow safely.'
            : 'Show a sample sales email and the assistant’s response together. Make clear which action the seller takes next.',
    };
    if (local) return {
        headline: brief.service + ' in ' + brief.market,
        body: 'Tell us what needs attention, your suburb and your preferred time. Ask what the job could cost before you book.',
        cta: 'Check availability',
        proof: 'Place one completed job near the enquiry button. Include the area, work performed and time taken, with customer permission.',
    };
    return {
        headline: task ? task + ' with ' + brief.service : 'Explore ' + brief.service,
        body: 'See what’s included, how it works and what it costs to get started in ' + brief.market + '.',
        cta: demo ? 'Try the demo' : 'See options and pricing',
        proof: 'Show one real use of “' + (task || brief.service) + '”. Include the deliverable, price and next step beside the button.',
    };
}

export function PageReview({ plan, profile }) {
    const { page, task, brief } = plan;
    const copy = rewrite(plan, profile);
    const mismatch = profile.inbox && page?.headline && !page.headline.toLowerCase().includes(profile.inbox.toLowerCase());
    return <>
        <p className="report-note">{brief.website} · Public page text where available</p>
        <section>
            <h3>What buyers see today</h3>
            {page?.headline ? <p><strong>Headline</strong> · “{page.headline}”</p> : <p>We couldn’t verify the current headline. Compare this proposal with the first screen on a phone.</p>}
            {page?.description && <p>“{page.description}”</p>}
            {page?.cta && <p><strong>Action</strong> · “{page.cta}”</p>}
            <p>{mismatch
                ? 'The headline leaves out ' + profile.inbox + '. ' + (profile.quotes ? 'Someone looking for a sales agent could mistake this for a standalone quote builder. ' : '') + 'Name the inbox and the sales task together.'
                : 'Make it possible to identify “' + brief.service + '” and take the next step without scrolling. Check whether the headline answers the question in ad 1.'}</p>
        </section>
        <section>
            <h3>Test this first screen</h3>
            <div className="report-copy">
                <strong>{copy.headline}</strong>
                <p>{copy.body}</p>
                <span>{copy.cta} →</span>
            </div>
            <p className="report-note">Suggested copy. Make sure the destination delivers on each promise.</p>
        </section>
        <section>
            <h3>Three changes to test on mobile</h3>
            <ol>
                <li><strong>Make the result visible.</strong> {copy.proof}</li>
                <li><strong>Remove a hesitation.</strong> {profile.demo
                    ? 'Keep sign-in and account access requirements beside the demo button. Show what happens when the demo ends.'
                    : 'State what a buyer needs to provide, how long the next step takes and when any payment is due.'}</li>
                <li><strong>Check the full journey.</strong> {task && <>Give five prospects the task “{task}”. </>}
                    Count who {profile.demo ? 'starts the demo, finishes it, signs up and pays' : 'taps the button, completes the enquiry and pays'}. Watch where the first person stops.</li>
            </ol>
            {profile.quotes && <div className="report-demand">
                <strong>Try this sample enquiry in the demo</strong>
                <p>“Could you send a price for two of the standard units? We need to decide by Friday.” Let the visitor check the draft against a sample price list, then find the follow-up reminder.</p>
            </div>}
        </section>
    </>;
}

export function MonthPlan({ plan, policy, profile, inputs, money, keywords }) {
    const { brief } = plan;
    const { cap, first, remaining, maxClick, maxLead, maxSale, clicksForSale } = policy;
    const steps = [
        ['Days 1–7', 'Verify the economics', 0, 'Replace the example rates with your last month of qualified enquiries and wins. Check gross profit after delivery costs. Trace one test visit through to a recorded sale.'],
        ['Days 8–14', 'Test the page', 0, profile.inbox
            ? 'Invite five ' + profile.inbox + ' users in ' + brief.market + ' who handle sales to try the page. Ask them to show how they would follow up on a sales email. Write down where they hesitate.'
            : 'Walk five potential buyers in ' + brief.market + ' through the new page. Ask what they expect for their money. Fix the first point of confusion and test again.'],
        ['Days 15–21', cap ? 'Run a limited pilot' : 'Check demand without paying', first, cap
            ? 'If the numbers still hold, start with [' + keywords.first + '] in ' + brief.market + ' and ad 1. Check search terms daily and exclude unrelated enquiries.'
            : 'Check “' + keywords.first + '” in ' + brief.market + '. Ask buyers what they searched for. Use those words on a dedicated page and compare qualified enquiries from organic search and referrals.'],
        ['Days 22–30', remaining ? 'Release the balance only after a sale' : 'Make the next decision', remaining, remaining
            ? 'Only continue after a paid sale within the limits below. Keep the same search and try ad 2. Leave the balance unspent if results are unclear.'
            : 'Count qualified leads and paid sales by source. If buyers engage but don’t pay, check the offer and price. Recalculate with verified inputs before considering another budget.'],
    ];
    return <>
        <p><strong>Google Search limit for this plan · {money(cap)}</strong> of {money(inputs.budget_cents)} available.
            {' '}{cap ? 'Risk at most the cost of two expected sales, in two stages.' : 'Hold spending. Use this month to validate the offer.'}</p>
        {steps.map(([days, name, amount, detail]) => <div key={days} className="report-block">
            <div className="report-line"><strong>{days} · {name}</strong><strong>{money(amount)}</strong></div>
            <p>{detail}</p>
        </div>)}
        <section>
            <h3>{cap ? 'When to stop' : 'What would change the decision?'}</h3>
            <p>{cap ? 'Pause at each spending limit.' : 'Revisit paid search only with a full-offer price and enough demand.'} At these rates it takes about {clicksForSale.toLocaleString('en-US')} clicks per sale. Only a fraction of searches become clicks.</p>
            <dl className="report-metrics">
                <div><dt>Target per click</dt><dd>{money(maxClick)}</dd></div>
                <div><dt>Per qualified lead</dt><dd>{money(maxLead)}</dd></div>
                <div><dt>Per paid sale</dt><dd>{money(maxSale)}</dd></div>
            </dl>
            <p className="report-note">Suggested ceilings reserve 20% of gross profit for uncertainty. These are planning rules. No limits have been set in an ad account.</p>
        </section>
        <div className="report-verdict">
            <strong>Stop rules for any paid test</strong>
            <p>{!maxClick ? 'Stay at zero until gross profit and conversion rates can support a paid click.' :
                <>Pause if tracking breaks, average click cost exceeds the target, or {money(maxLead)} produces no qualified lead. At {money(first || maxSale)} stop and wait for the sales cycle to finish. Resume only if actual lead and sale costs meet both targets.</>}</p>
        </div>
    </>;
}
