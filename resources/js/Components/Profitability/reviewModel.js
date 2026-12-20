import { formatMoney, hundredths, symbols } from './estimate';

const number = n => n.toLocaleString('en-US', { maximumFractionDigits: 6 });
const metric = (label, value, source) => ({ label, value, source });
const today = () => new Date().toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

export function planReview({ plan, inputs, result, policy, keywords, comparison, profile }, costSource) {
    const currency = inputs.currency;
    const money = cents => formatMoney(currency, cents, true);
    const { website, service, market } = plan.brief;
    const source = 'Scenario input';
    return {
        mode: 'plan', business: website, period: 'Monthly scenario', currency, date: today(),
        context: {
            offer: service, market, task: plan.task, cta: plan.page?.cta,
            inputs, policy, keywords, comparison, profile,
        },
        scope: service + ' · ' + market + '. Planning only. Confirm the example inputs before using these figures.',
        verdict: policy.cap ? 'Consider a limited test' : 'Hold spending until the assumptions check out',
        reason: (policy.reason || 'Check lead quality and tracking before launching') + '. ' +
            (comparison ? 'The price is for related searches. An exact offer price is unknown.' :
                policy.observed ? 'Keyword prices are historical averages.' : 'The click price has no verified full-offer match.'),
        metrics: [
            metric('Monthly budget', money(inputs.budget_cents), source),
            metric('Cost per click', money(inputs.cpc_cents), costSource),
            metric('Gross profit per sale', money(inputs.profit_cents), source),
            metric('Click to lead / lead to sale', inputs.lead_rate_bps / 100 + '% / ' + inputs.close_rate_bps / 100 + '%', source),
            metric('Break-even per click', money(result.break_even_cpc_cents), 'Model, media only'),
            metric('Cost per sale', money(result.cost_per_sale_cents), 'Model, media only'),
        ],
        findings: [
            'The model needs about ' + number(policy.clicksForSale) + ' clicks per expected sale. Actual sales and fees are unknown.',
            'The suggested pilot limit is ' + money(policy.cap) + '. No spend is authorised.',
        ],
        questions: [
            'For “' + keywords.first + '”, what clicks are forecast at the proposed bid in ' + market + ' during the test window?',
            'Which verified margins and lead outcomes support this budget after fees and refunds?',
            'How will we trace each ad and sitelink to a paying customer, and what result would stop the test?',
        ],
    };
}

export const reviewFields = {
    spend: 'Ad spend', clicks: 'Clicks', impressions: 'Impressions', conversions: 'Google Ads conversions',
    leads: 'Qualified leads', sales: 'New paying customers', profit: 'Gross profit per customer', fees: 'Management or tool fees',
    cap: 'Approved spend for this period', limit: 'Agreed cost per click',
    sitelinks: 'Sitelink clicks', visits: 'Visible visits from ads',
    payback: 'Payback window (days)', sitelinkSpend: 'Total cost of direct sitelink clicks',
};

export const countFields = ['clicks', 'leads', 'sales', 'impressions', 'visits', 'sitelinks', 'payback'];
export const platformFields = ['spend', 'clicks', 'impressions', 'conversions'];

// A blank remains unknown. An explicit zero is meaningful for both fees and outcomes.
function parseInput(key, input) {
    const text = (input || '').trim();
    if (!text) return null;
    if (countFields.includes(key)) return /^\d{1,9}$/.test(text) ? Number(text) : NaN;
    if (key === 'conversions') {
        const normalized = /^\d{1,3}(,\d{3}){1,2}(\.\d+)?$/.test(text) ? text.replaceAll(',', '') : text.replace(',', '.');
        return /^\d{1,9}(\.\d{1,6})?$/.test(normalized) ? Number(normalized) : NaN;
    }
    return /^0([.,]0{1,2})?$/.test(text) ? 0 : hundredths(text, 999999) ?? NaN;
}

export function isBreakdown(file) {
    return file && !['campaign', 'summary'].includes(file.kind);
}

export function reviewInputs(form, file) {
    const errors = {};
    const values = {};
    for (const [key, label] of Object.entries(reviewFields)) {
        const value = file && platformFields.includes(key) ? file[key] : parseInput(key, form[key]);
        if (value === null && ['spend', 'clicks'].includes(key)) errors[key] = 'Enter ' + label.toLowerCase() + ' or import a CSV.';
        if (value !== null && !Number.isFinite(value)) errors[key] = countFields.includes(key)
            ? 'Enter a whole number from 0 to 999,999,999.' : key === 'conversions'
                ? 'Enter a non-negative number with up to six decimal places.' : 'Enter 0 to 999,999.99 with up to two decimal places.';
        values[key] = value;
    }
    if (!Object.hasOwn(symbols, form.currency)) errors.currency = 'Select the currency used for these numbers.';
    if (form.start && form.end && form.start > form.end) errors.end = 'Use an end date on or after the start date.';
    if (Boolean(form.start) !== Boolean(form.end)) errors[form.start ? 'end' : 'start'] = 'Include both dates or leave both blank.';
    if (values.sitelinks !== null && values.sitelinks > values.clicks) errors.sitelinks = 'Sitelink clicks cannot exceed the total clicks for these rows.';
    if (values.sitelinkSpend > 0 && (values.sitelinks === 0 || values.clicks === 0)) errors.sitelinkSpend = 'Check the sitelink cost. You entered zero clicks.';
    if (values.sitelinkSpend !== null && values.spend !== null && values.sitelinkSpend > values.spend) errors.sitelinkSpend = 'Sitelink cost cannot exceed ad spend for these rows.';
    if (values.profit !== null && values.sales !== null && !Number.isSafeInteger(values.sales * values.profit)) {
        errors.profit = 'Check the customer count and profit. The total is too large.';
    }
    return { errors, values };
}

function decision({ spend, clicks, sales, profit, fees, cap }, contribution, money, approval, tracking) {
    if (cap !== null && spend > cap) return ['Check the budget before more spend',
        'Reported spend is ' + money(spend - cap) + ' over the amount entered for this period. Check the dates and approved scope before drawing conclusions.'];
    if (approval === 'Outside approval') return ['Review the change before more spend',
        'You flagged a change outside the agreed scope. Compare the change history with the written approval.'];
    if (clicks === 0) return ['Check delivery first', 'No clicks were recorded. Check dates, eligibility, targeting and bid limits before expanding the budget.'];
    if (tracking === 'Gaps found') return ['Check tracking before increasing spend', 'You flagged a tracking gap. Reconcile destinations and sales before relying on the measured results.'];
    if (sales === null) return ['Verify sales before increasing spend', 'Paying customers are unknown. Match this period’s clicks to sales records before judging the result.'];
    if (sales === 0) return ['Wait for evidence of a sale', 'You recorded zero new customers. Acquisition cost is undefined. Check open leads and sales delays before deciding to spend more.'];
    if (profit === null) return ['Check the customer margin', 'Compare acquisition cost with gross profit over a payback period the business can afford.'];
    if (contribution < 0) return ['Review the shortfall before spending more',
        'Reported gross profit falls ' + money(-contribution) + ' short of ' + (fees === null ? 'media spend alone.' : 'ad spend and the fees entered.')];
    if (fees === null) return ['Include fees before deciding', 'The reported sales cover media spend. Management or software fees are unknown. Enter zero only if there were none.'];
    if (contribution === 0) return ['At break-even before overheads', 'The sales you entered cover ads and fees with no margin for additional costs.'];
    return ['Check repeatability before scaling', 'Reported gross profit exceeds media and fees by ' + money(contribution) +
        '. Confirm the customers came from these ads and allow for returns and overheads.'];
}

// All monetary inputs and outputs are integer minor units. Compare totals before rounding ratios.
export function accountReview(mode, form, file, { payback, ...values }) {
    const { spend, clicks, impressions, conversions, leads, sales, profit, fees, cap, limit } = values;
    const { currency, change, approval, goal, tracking } = form;
    const money = n => n === null ? 'Unknown' : formatMoney(currency, n, true);
    const count = n => n === null ? 'Unknown' : number(n);
    const per = (total, n) => n === 0 ? 'Undefined' : n === null || total === null ? 'Unknown' : money(Math.round(total / n));
    const cost = fees === null ? null : spend + fees;
    const gross = profit !== null && sales !== null ? profit * sales : null;
    const contribution = gross === null ? null : gross - (cost ?? spend);
    const partial = isBreakdown(file) && !form.reconciled;
    const [verdict, reason] = partial
        ? ['Check the campaign totals', 'These rows may omit spend. Match them to the campaign totals for the same dates before judging the budget or cost per customer.']
        : decision(values, contribution, money, approval, tracking);
    const period = form.start ? form.start + ' to ' + form.end : 'Dates unspecified';
    const scope = (file ? 'Google Ads ' + file.kind + ' CSV · ' + number(file.rows) + (file.rows === 1 ? ' row' : ' rows') : 'Manually entered results') +
        ' · ' + (mode === 'agency' ? 'Agency review' : 'AI agent review') +
        (isBreakdown(file) ? (partial ? ' · Partial coverage' : ' · Totals matched by owner') : '');
    const source = file ? 'CSV' : 'Owner';
    const metrics = [
        metric(partial ? 'Spend in file' : 'Ad spend', money(spend), source),
        metric('Clicks', count(clicks), source),
        metric('Average cost per click', per(spend, clicks), 'Calculated'),
        metric('Google Ads conversions', count(conversions), source),
        metric('Qualified leads', count(leads), 'Owner'),
        metric('Paying customers', count(sales), 'Owner'),
        metric('Fees', money(fees), 'Owner'),
        metric('Gross profit per customer', money(profit), 'Owner'),
        metric('Cost per customer with fees', partial ? 'Unverified' : per(cost, sales), 'Calculated'),
        metric('Approved media budget', money(cap), 'Owner'),
    ];
    const missing = [
        sales === null && 'Match leads to the sales register. Count new customers who paid, excluding duplicates and refunds.',
        profit === null && 'Confirm gross profit after direct costs over a payback period you can afford.',
        fees === null && 'Check the invoice for the same dates. Include management and tool fees, or enter zero if there were none.',
    ].filter(Boolean);
    const mismatch = conversions !== null && sales !== null && conversions !== sales;
    const { sitelinks, visits } = values;
    const traffic = sitelinks !== null || visits !== null
        ? count(clicks) + (clicks === 1 ? ' ad click' : ' ad clicks') +
            (sitelinks === null ? '' : ' · ' + count(sitelinks) + (sitelinks === 1 ? ' sitelink click' : ' sitelink clicks')) +
            (visits === null ? '' : ' · ' + count(visits) + (visits === 1 ? ' visible visit' : ' visible visits')) +
            '. A visit can include more than one click.'
        : '';
    const findings = [
        traffic || (tracking === 'Gaps found' ? 'You reported a tracking gap. Reconcile main ad and sitelink clicks with measured arrivals before attributing losses.' :
            mismatch ? 'Google reports ' + count(conversions) + ' conversions and you report ' + count(sales) + ' customers. Check conversion definitions, duplicates and attribution delays.' :
                'Google conversions may include intermediate actions. Verify the conversion goal and match outcomes to paid customers.'),
    ];
    if (approval || change) findings.push('Latest change reported by owner · ' + (change || 'Unspecified') + ' · ' + (approval || 'Approval unknown') + '. Verify against the change history.');
    const top = file?.items[0];
    if (top && spend && file.kind !== 'campaign' && file.kind !== 'summary') {
        findings.push('The highest-spend ' + file.kind + ' accounts for ' + (top.spend === spend ? '100' : (100 * top.spend / spend).toFixed(1)) + '% of the uploaded spend. Check its buyer intent and paid outcomes.');
    }
    if (!partial && limit !== null && clicks) {
        findings.push('The average click cost is ' + (spend > clicks * limit ? 'above' : 'within') + ' your ' + money(limit) +
            ' benchmark. An average cannot verify individual bids.');
    }
    if (findings.length < 3 && missing.length) findings.push(missing[0]);
    const questions = [
        mode === 'agent' ? 'What did the agent propose, what did it actually apply, and where is the platform record confirming each change?' :
            'Which changes did the agency make, who approved them, and what improved after each one?',
        goal ? 'How does the stated goal of “' + goal + '” relate to a paid customer, and how is duplication prevented?' :
            'Which conversion actions drive bidding, and can you match them to verified customer payments?',
        tracking === 'Gaps found' ? 'Which destinations lost attribution? Show clicks, tagged arrivals and sales separately for each sitelink and the main ad.' :
            'Which search terms and landing pages earned qualified leads, and what spend or outcome would stop the next test?',
    ];
    const unitCosts = partial ? [] : [
        ['Cost per qualified lead', per(spend, leads), per(cost, leads)],
        ['Cost per paying customer', per(spend, sales), per(cost, sales)],
        ['Gross profit less spend', gross === null ? 'Unknown' : money(gross - spend), gross === null || cost === null ? 'Unknown' : money(gross - cost)],
    ];
    const evidence = [
        ['Primary conversion goal', goal || 'Unknown'],
        ['Destination tracking', tracking || 'Unchecked'],
        ['Click benchmark', money(limit)],
        ['Reported change', change || 'Unknown'],
        ['Approval for this change', approval || 'Unknown'],
    ];
    const next = [
        ['Days 1–7', mode === 'agent' ? 'Compare the agent’s action log with the platform change history. Check budgets, targeting and unapproved edits.' :
            'Request a dated change history, invoice and export for the same campaigns. Confirm the approved budget and who made each change.'],
        ['Days 8–14', 'Trace one visit through each active destination to the primary conversion. Check the main ad and sitelinks separately.'],
        ['Days 15–21', 'Separate brand and non-brand searches. Match qualified leads to payments, allowing time for open leads to close.'],
        ['Days 22–30', 'Review cost per paying customer including fees. Approve one measured test only if the evidence supports it. Agree a spend limit and a stop rule first.'],
    ];
    const detail = key => form[key]?.trim() ?? '';
    const context = {
        model: detail('model'), offer: detail('offer'), market: detail('market'), win: detail('win'),
        timezone: detail('timezone'), changeDate: detail('changeDate'), expected: detail('expected'), payback, notes: detail('notes'),
        includeKeywords: file?.kind === 'keyword' && form.includeKeywords === true,
        goal: detail('goal'), tracking: detail('tracking'), change: detail('change'), approval: detail('approval'), values,
    };
    return {
        mode, business: form.business.trim() || 'Google Ads', date: today(), period, currency, scope, verdict, reason,
        metrics: metrics.filter(m => m.value !== 'Unknown' || ['Paying customers', 'Google Ads conversions'].includes(m.label)),
        unitCosts: unitCosts.filter(([, media, all]) => media !== 'Unknown' || all !== 'Unknown'),
        evidence, questions, next, findings, missing, partial, context,
        clickRate: impressions ? (100 * clicks / impressions).toLocaleString('en-US', { maximumFractionDigits: 2 }) + '%' : null,
        impressions: count(impressions), items: file?.items ?? [], kind: file?.kind,
    };
}
