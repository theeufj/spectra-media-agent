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

function mobileTask({ inbox, quotes, demo, local }, { service }) {
    if (inbox && quotes && demo) return 'use the demo to find the follow-up reminder for a sample quote';
    if (inbox) return 'find out how the sales assistant fits into their ' + inbox + ' workflow and take the first step';
    if (local) return 'check coverage and show how to request a price for “' + service + '”';
    return demo ? 'try the demo and find the next step' : 'find “' + service + '” and show how they would buy or enquire';
}

function referralPartners({ inbox, local }) {
    if (inbox) return inbox === 'Outlook' ? 'Microsoft 365 consultants' : 'Google Workspace consultants';
    return local ? 'local trades who serve the same area' : 'businesses serving the same buyers';
}

export function MonthPlan({ plan, policy, profile, inputs, money, keywords }) {
    const { brief } = plan;
    const { cap, first, remaining, maxClick, maxLead, maxSale, clicksForSale, minMonthlySearches } = policy;
    const audience = profile.inbox ? profile.inbox + ' users who handle sales' : 'potential buyers';
    const steps = [
        {
            days: 'Days 1–7', name: 'Check your numbers', effort: '1 hour',
            detail: 'Record last month’s visits, qualified leads, paid sales and gross profit per sale. Mark any gaps as estimates. Trace one test visit through to a recorded sale and check the source is correct.',
        },
        {
            days: 'Days 8–14', name: 'Test the page on a phone', effort: '2 hours',
            detail: 'Ask 5 ' + audience + ' in ' + brief.market + ' to ' + mobileTask(profile, brief) + '. If fewer than 4 finish unaided, fix the first stumbling block and retest.',
        },
        cap ? {
            days: 'Days 15–21', name: 'Test one search', spend: first,
            detail: 'After the mobile and tracking checks, forecast clicks for these seven days at your bid. Treat fewer than ' + clicksForSale + ' forecast clicks as exploratory. Use ad 1 with [' + keywords.first + '] in ' + brief.market + '. Review search terms daily. Pause at the limit and check for a paid sale.',
        } : {
            days: 'Days 15–21', name: 'Test two ways to find buyers', effort: '3 hours',
            detail: 'Publish one page answering a buyer’s question about “' + keywords.first + '”. Give 3 ' + referralPartners(profile) + ' a referral link to it. Track enquiries from referrals and organic search separately.',
        },
        remaining ? {
            days: 'Days 22–30', name: 'Decide whether to continue', spend: remaining,
            detail: 'Only release this amount after a paid sale with click, lead and sale costs within the limits below. Try ad 2 on the same search. Leave the balance unspent if results are pending.',
        } : cap ? {
            days: 'Days 22–30', name: 'Review the pilot', effort: '1 hour',
            detail: 'Keep ads paused. Match every lead to its search and sale outcome. Wait for the full sales cycle, then compare the costs below with what you paid before setting a new budget.',
        } : {
            days: 'Days 22–30', name: 'Choose where to focus', effort: '90 minutes',
            detail: 'Count qualified leads and paid sales by source. Follow up on every lead. Keep any source that brings at least 2 qualified leads. If neither does, ask 3 prospects what stopped them.',
        },
    ];
    return <>
        <p><strong>Google Search limit for this plan · {money(cap)}</strong> of {money(inputs.budget_cents)} available.
            {' '}{cap ? 'Spend only after each check passes.' : 'Hold spending. Test demand through referrals and organic search.'}</p>
        <p className="report-note">Set aside the suggested time for each task. Use the targets to decide when to move on.</p>
        {steps.map(({ days, name, spend, effort, detail }) => <div key={days} className="report-block">
            <div className="report-line">
                <strong>{days} · {name}</strong>
                {spend ? <strong data-spend-cents={spend}>Up to {money(spend)}</strong> : <strong>{effort}</strong>}
            </div>
            <p>{detail}</p>
        </div>)}
        <section>
            <h3>{cap ? 'Spending limits' : 'When to reconsider Google Search'}</h3>
            <p>At these rates it takes about {clicksForSale.toLocaleString('en-US')} {clicksForSale === 1 ? 'click' : 'clicks'} per sale.
                {' '}{cap ? 'Pause when you reach each stage limit.' : maxClick
                    ? <>Look for at least {minMonthlySearches.toLocaleString('en-US')} monthly searches matching your full offer within the click limit below. Only a fraction will become clicks. Recalculate with verified prices and enough budget for one expected sale.</>
                    : 'Recheck your margins and conversion rates. Even a one-cent click would exceed the target.'}</p>
            {maxClick > 0 && <>
                <dl className="report-metrics">
                    <div><dt>Target per click</dt><dd>{money(maxClick)}</dd></div>
                    <div><dt>Per qualified lead</dt><dd>{money(maxLead)}</dd></div>
                    <div><dt>Per paid sale</dt><dd>{money(maxSale)}</dd></div>
                </dl>
                <p className="report-note">These suggested limits reserve 20% of gross profit for uncertainty. No limits have been set in an ad account.</p>
            </>}
        </section>
        <div className="report-verdict">
            <strong>Stop rules for any paid test</strong>
            <p>{!maxClick ? 'Keep ads paused until the business can afford a paid click.' :
                <>Pause if tracking breaks, average click cost exceeds the target, or {money(maxLead)} produces no qualified lead. Wait for the sales cycle to finish. Resume only if actual lead and sale costs meet both targets.</>}</p>
        </div>
    </>;
}
