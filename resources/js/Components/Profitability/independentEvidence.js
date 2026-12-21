// This is a separate opinion. Do not forward calculated verdicts, the CSV,
// campaign names, owner identifiers, destination URLs or pasted ad copy.
export function campaignEvidence(review, { start, end, includeNotes }) {
    const { mode, currency, partial, kind, items, context } = review;
    const { model, offer, market, win, timezone, changeDate, expected, goal, tracking, change, approval,
        payback, notes, includeKeywords, values } = context;
    const { spend, clicks, impressions, conversions, leads, sales, profit, fees, cap, limit, sitelinks, visits, sitelinkSpend } = values;
    const shareKeywords = kind === 'keyword' && includeKeywords;
    const shareNotes = !!includeNotes && !!notes;
    const groups = ['keyword', 'landing page', 'search term'].includes(kind) ? items : [];
    return {
        mode, currency, source: kind ?? 'manual', partial: !!partial, start: start || null, end: end || null,
        profile: { model, offer, market, win, timezone, changeDate, expected, goal, tracking, change, approval,
            ...(shareNotes ? { notes: notes.replace(/\s+/g, ' ') } : {}) },
        values: { spend, clicks, impressions, conversions, leads, sales, profit, fees, cap, limit, sitelinks, visits, sitelinkSpend, payback },
        shareNotes, shareKeywords,
        keywords: groups.slice(0, shareKeywords ? 5 : 1).map(item => ({
            ...(shareKeywords ? { label: item.label.slice(0, 120) } : {}),
            spend: item.spend, clicks: item.clicks, impressions: item.impressions ?? null, conversions: item.conversions,
        })),
    };
}

export function planEvidence({ plan, inputs, comparison, policy, keywords }) {
    const { currency, budget_cents, profit_cents, cpc_cents, lead_rate_bps, close_rate_bps } = inputs;
    return {
        mode: 'plan', currency,
        profile: { offer: plan.brief.service, market: plan.brief.market },
        values: { budget_cents, profit_cents, cpc_cents, lead_rate_bps, close_rate_bps },
        priceSource: comparison ? 'comparison' : policy.observed ? 'direct' : 'manual',
        terms: keywords.suggested.slice(0, 3).map(term => term.slice(0, 160)),
    };
}
