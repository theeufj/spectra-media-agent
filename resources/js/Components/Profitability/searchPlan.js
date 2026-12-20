// The click price can be a comparison or a number entered by the visitor.
// Only allow a paid pilot when the selected price has direct market evidence.
export function spendingPlan({ data, selected }, inputs, result) {
    const maxClick = Math.floor(result.break_even_cpc_cents * 4 / 5);
    const maxLead = Math.floor(result.break_even_cpl_cents * 4 / 5);
    const maxSale = Math.floor(inputs.profit_cents * 4 / 5);
    const direct = (data?.keywords ?? []).filter(row => row.fit === 'direct' && row.cpc_cents > 0);
    const evidence = direct.filter(row => data.currency === inputs.currency
        && (selected === 'median' ? data.basis === 'direct' : row.keyword === selected));
    const affordable = evidence.filter(row => row.cpc_cents <= maxClick);
    const volume = affordable.reduce((sum, row) => sum + row.monthly_searches, 0);
    const clicksForSale = Math.ceil(100000000 / (inputs.lead_rate_bps * inputs.close_rate_bps));
    const minMonthlySearches = clicksForSale * 2;
    const checkpoint = result.cost_per_sale_cents;

    let reason;
    if (result.net_profit_cents < 0) reason = 'The assumed click price exceeds break-even';
    else if (result.net_profit_cents === 0) reason = 'No margin for higher costs';
    else if (!evidence.length) reason = 'Verify the click price before spending';
    else if (inputs.cpc_cents > maxClick || !affordable.length) reason = 'Leave more room for unexpected costs';
    else if (inputs.budget_cents < checkpoint) reason = 'The budget is below the cost of one expected sale';
    else if (volume < minMonthlySearches) reason = 'Too few relevant searches to count on a sale';

    // Keep the initial risk to one expected acquisition. The second tranche
    // can only be released after observing a profitable paid customer.
    const cap = reason ? 0 : Math.min(inputs.budget_cents, checkpoint * 2);
    const first = Math.min(cap, checkpoint);
    return {
        maxClick, maxLead, maxSale, clicksForSale, minMonthlySearches, reason, cap, first, remaining: cap - first,
        observed: evidence.length > 0, affordable, direct, volume,
    };
}

export function offerProfile({ brief: { service }, page, task }) {
    const mail = service.match(/\b(Outlook|Gmail)\b/i)?.[0];
    const inbox = mail && /\bai\b/i.test(service) && /\bsales\b/i.test(service) && /\b(agent|assistant|copilot)\b/i.test(service)
        ? (/outlook/i.test(mail) ? 'Outlook' : 'Gmail') : null;
    const evidence = [task, ...(page?.tasks || []), page?.description].join('. ')
        .split(/[.?!]/).filter(line => !/\b(no|not|never|cannot|can’t|can't)\b/i.test(line)).join('. ');
    const quotes = inbox && /\bquotes?\b/i.test(evidence) && /track (sales )?follow[- ]ups/i.test(evidence);
    const demo = /\bdemo\b/i.test(page?.cta);
    const local = /\b(plumb\w*|electrician\w*|repairs?|installations?|maintenance|cleaning|landscaping|roofing|painting|renovations?)\b/i.test(service)
        && !/\b(app|software|platform|tools?|supplies|kits?|products?)\b/i.test(service);
    return { inbox, quotes, demo, local, review: quotes && /review and send/i.test(evidence) };
}

function keyword(value) {
    return value.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
}

export function keywordPlan({ brief }, policy, { inbox, local }) {
    const service = keyword(brief.service);
    const options = inbox
        ? ['ai sales agent for ' + inbox, 'ai sales assistant for ' + inbox, inbox + ' sales follow up assistant']
        : [service, local && service + ' ' + brief.market.split(',')[0]];
    const shortlist = (policy.cap ? policy.affordable : policy.direct).slice().sort((a, b) => a.cpc_cents - b.cpc_cents);
    const suggested = [...new Set([...shortlist.map(row => row.keyword),
        ...options.filter(Boolean)].map(keyword).filter(Boolean))].slice(0, 3);
    const irrelevant = inbox
        ? [inbox + ' login', inbox + ' support', 'password reset', 'quote template', 'sales jobs']
        : local ? ['diy', 'how to', 'jobs', 'training course', 'salary']
            : ['jobs', 'salary', 'login', 'tutorial', 'course'];
    // Don't exclude an essential term for a training, recruiting or similar business.
    const negatives = irrelevant.map(keyword).filter(term =>
        ![service, ...suggested].some(positive => (' ' + positive + ' ').includes(' ' + term + ' ')));
    return { suggested, negatives, first: suggested[0] || brief.service };
}
