import { breakEvenRequirements } from './calculate';
import { formatMoney } from './estimate';

const count = value => value.toLocaleString('en-US', { maximumFractionDigits: 6 });
const share = (part, total) => {
    if (part === total) return '100%';
    const pct = 100 * part / total;
    if (pct >= 99.95) return 'over 99.9%';
    if (part && pct < 0.05) return 'under 0.1%';
    return pct.toFixed(1) + '%';
};
const check = (title, question) => ({ title, question });

// Only fixed prompts and calculated figures appear in the instructions.
// Owner text, keyword labels and website content belong in the evidence block.
const models = {
    subscription: {
        label: 'Subscription',
        title: 'Which signups became paying subscribers?',
        question: 'Trace visits through signup or trial to the first successful payment. Exclude renewals and check cancellations, refunds and service costs before counting margin.',
    },
    service: {
        label: 'Service business',
        title: 'Which enquiries became paid work?',
        question: 'Match calls and forms in the service area to quotes, completed jobs and paid invoices. Remove duplicate enquiries, cancellations and work outside the target area. Deduct direct labour and materials.',
    },
    store: {
        label: 'Online store',
        title: 'Which orders earned a margin?',
        question: 'Match purchases to unique paid orders from new customers. Exclude repeat purchases and abandoned checkouts. Deduct discounts, product cost, shipping, returns and payment fees once.',
    },
    other: {
        label: 'Other',
        title: 'What counts as a new customer?',
        question: 'Use the owner’s definition of success. Trace the advertised offer in the target market to a first payment. Separate intermediate actions from verified customers.',
    },
};

function businessCheck(context) {
    const { model, payback, goal } = context;
    const { title, question } = Object.hasOwn(models, model) ? models[model] : models.other;
    const window = payback == null ? 'Confirm the payback window.' : payback === 0
        ? 'Use only margin available at the first payment.'
        : 'Count only gross profit earned within ' + count(payback) + ' days of acquisition. Flag customers who have had less time.';
    const conversion = goal && goal !== 'Paid sale' ? ' Check whether bidding rewards a step before payment.' : '';
    return check(title, question + conversion + ' ' + window);
}

function economics({ values: { spend, sales, profit, fees, clicks } }, money) {
    const cost = spend + (fees ?? 0);
    const basis = fees == null ? 'media alone, before unknown fees' : 'media and reported fees';
    if (!cost) return check('Check missing costs', 'Verify the zero cost and billing dates before using performance ratios.');
    if (profit == null) {
        const customers = sales || 1;
        const threshold = money(Math.ceil(cost / customers));
        return check('What margin would cover this spend?',
            (sales ? 'For ' + count(sales) + (sales === 1 ? ' reported paying customer, the' : ' reported paying customers, the average') : 'If just one new customer paid, their') +
            ' gross profit would need to reach ' + threshold + ' to cover ' + basis + '. Confirm actual margin and payment dates.');
    }
    if (profit === 0) return check('Check the zero margin', 'No number of sales at zero gross profit can cover ' + money(cost) + ' in costs. Verify the margin before setting a bid.');
    const required = Math.ceil(cost / profit);
    const rate = clicks ? ' That means at least ' + count(Math.ceil(required * 10000 / clicks) / 100) +
        ' paying customers per 100 clicks at this volume.' : '';
    const gap = sales == null ? 'How many can be verified?' : sales < required
        ? 'The reported count falls short by ' + count(required - sales) + '. Check open opportunities before calling the result final.'
        : 'Verify attribution and repeatability before increasing spend.';
    return check('How many customers would cover the cost?',
        'At ' + money(profit) + ' gross profit each, ' + money(cost) + ' for ' + basis + ' requires ' + count(required) +
        (required === 1 ? ' paying customer.' : ' paying customers.') + rate + ' ' + gap);
}

function campaignChecks(review, money) {
    const { context, partial, kind, items } = review;
    const { values, approval, tracking, change, changeDate, expected } = context;
    const { spend, cap, clicks, limit, sitelinkSpend, visits, sitelinks, conversions, sales } = values;
    const checks = [];
    if (partial) checks.push(check('How much of the campaign is missing?',
        'Match the rows to complete spend and click totals for the same dates. Until then, withhold budget and customer economics conclusions.'));
    if (!partial && cap != null && spend > cap) checks.push(check('Was the excess authorised?',
        'Reported media spend exceeds the period limit by ' + money(spend - cap) + '. Check dates, scope and written approval before judging the change.'));
    if (approval === 'Outside approval') checks.push(check('Who authorised this change?',
        'The owner disputes approval. Match the dated instruction to the actual platform edit and its cost. Separate proposals from applied changes.'));
    if (!clicks) checks.push(check('Why were there no clicks?', values.impressions
        ? 'Compare impressions with the actual searches, ad and offer. There is no observed click price or post-click evidence.'
        : 'Check eligibility, market, demand, bids and dates. Ask for the delivery record before recommending a larger budget.'));
    if (tracking === 'Gaps found' || sitelinkSpend != null || sitelinks || (visits != null && visits !== clicks)) {
        const cost = sitelinkSpend != null && spend
            ? 'Direct sitelink clicks account for ' + money(sitelinkSpend) + ' of ' + money(spend) + ' (' + share(sitelinkSpend, spend) + ') in this scope. '
            : '';
        checks.push(check('Where can we verify an arrival?', cost +
            'Separate main ads and sitelinks by destination, tags, arrivals and first paid outcomes. A difference between clicks and visits does not prove a loss.'));
    }
    checks.push(businessCheck(context));
    const top = items?.[0];
    if (spend && top?.spend && ['keyword', 'search term', 'landing page'].includes(kind)) {
        const reach = top.impressions != null && values.impressions
            ? ' It received ' + count(top.impressions) + ' of ' + count(values.impressions) + ' impressions.' : '';
        const ask = kind === 'keyword' ? 'Check actual search terms against the offer and market. A keyword alone cannot establish buyer intent.'
            : kind === 'search term' ? 'Check intent and quantify undisclosed searches before suggesting exclusions.'
                : 'Compare the ad promise with this page and check where visitors stopped.';
        checks.push(check('What drove the most spend?', 'The leading ' + kind + ' used ' + money(top.spend) + ' (' +
            share(top.spend, spend) + ' of uploaded spend) for ' + count(top.clicks) + ' of ' + count(clicks) + ' clicks.' + reach + ' ' + ask));
    }
    if (!partial) checks.push(economics(context, money));
    if (clicks && limit != null) {
        const average = Math.round(spend / clicks);
        checks.push(check('Did the click price meet the brief?',
            'The average was ' + money(average) + ' against ' + money(limit) + ' agreed per click. Check individual bids and the change log. Neither figure establishes an affordable acquisition cost.'));
    }
    if (conversions != null && sales != null && conversions !== sales) checks.push(check('Why do the counts differ?',
        'Reconcile ' + count(conversions) + ' platform conversions with ' + count(sales) + ' reported customers. Check attribution windows, duplicate events and unpaid actions.'));
    if ((change && change !== 'No changes') || changeDate || expected) checks.push(check('Did the change achieve its goal?',
        (approval === 'Owner requested' ? 'Separate the owner’s request from independent agent decisions. ' : '') +
        'Match the change date and expected result to platform history. Compare equivalent periods before and after, allowing for sales delays. Distinguish better delivery from better customer outcomes.'));
    return checks;
}

function planningChecks({ context }, money) {
    const { inputs, policy, comparison, profile } = context;
    const minimum = breakEvenRequirements(inputs);
    const checks = [
        check('Does the click price match the offer?', (comparison
            ? 'This comparison covers related searches only. Obtain a separate forecast for the complete offer.'
            : policy.observed ? 'The click price reflects historical demand. Check current forecast clicks at the proposed bid.'
                : 'There is no verified price for this offer. Obtain local demand and cost evidence before recommending a test.') +
            ' Compare the forecast with ' + count(policy.clicksForSale) + ' clicks per expected sale. Search volume alone cannot establish delivery.'),
        check('Would one sale cover the cost?', 'At ' + money(inputs.cpc_cents) + ' per click and the assumed conversion rates, one sale needs at least ' +
            money(minimum.profit_cents) + ' in gross profit to cover media alone. Verify the assumed ' + money(inputs.profit_cents) + ' against actual sales and fees.'),
        check('What could invalidate this plan?', (profile?.local
            ? 'Check whether local calls and quotes become completed, paid jobs inside the service area.'
            : profile?.inbox ? 'Separate searches for the specified inbox and sales task from general email tools or support. Trace demonstrations to first payments.'
                : 'Test the advertised offer and call to action against buyer searches. Verify conversion assumptions with paid outcomes.') +
            (policy.cap ? ' Review the first checkpoint at ' + money(policy.first) + ' before considering the remaining budget.' : ' State what would justify lifting the hold.')),
    ];
    return checks;
}

export function reviewChecks(review) {
    if (!review.context) return [];
    const money = cents => formatMoney(review.currency, cents, true);
    return review.mode === 'plan' ? planningChecks(review, money) : campaignChecks(review, money);
}

export function reviewEvidence({ context, mode, kind, items, currency }, field) {
    if (!context) return {};
    const { offer, market, model } = context;
    const business = { offer: field(offer), market: field(market) };
    if (mode === 'plan') {
        const { keywords, policy, task, cta } = context;
        return { planToChallenge: {
            ...business, customerTask: field(task), pageAction: field(cta),
            proposedSearches: keywords.suggested.map(term => field(term)),
            proposedExclusions: keywords.negatives.map(term => field(term)),
            targetClickCost: formatMoney(currency, policy.maxClick, true),
            firstCheckpoint: policy.cap ? formatMoney(currency, policy.first, true) : 'Hold spending',
        } };
    }
    const { values, win, payback, timezone, changeDate, expected, notes, includeKeywords } = context;
    const ownerContext = {
        ...business, businessModel: Object.hasOwn(models, model) ? models[model].label : 'Unknown',
        definitionOfSuccess: field(win), paybackDays: payback ?? 'Unknown', timeZone: field(timezone),
        changeDate: field(changeDate), expectedResult: field(expected), aggregateNotes: field(notes),
        directSitelinkSpend: values.sitelinkSpend == null ? 'Unknown' : formatMoney(currency, values.sitelinkSpend, true),
    };
    // Sharing keyword names needs explicit consent. Never include query or landing page labels.
    if (kind !== 'keyword' || !includeKeywords) return { ownerContext };
    const topKeywordsFromCsv = items.slice(0, 5).map(({ label, clicks, spend, conversions, impressions }) => ({
        keyword: field(label, 120), impressions: impressions ?? 'Unknown', clicks, spend: formatMoney(currency, spend, true), conversions: conversions ?? 'Unknown',
    }));
    return { ownerContext, topKeywordsFromCsv };
}
