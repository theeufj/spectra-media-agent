// Do the products in integer cents and basis points. The intermediate values
// can exceed Number.MAX_SAFE_INTEGER even when every input is in range.
function round(num, den) {
    return Number((num < 0n ? -1n : 1n) * (((num < 0n ? -num : num) + den / 2n) / den));
}

export function calculate(input) {
    const budget = BigInt(input.budget_cents);
    const click = BigInt(input.cpc_cents);
    const gross = BigInt(input.profit_cents);
    const lead = BigInt(input.lead_rate_bps);
    const sale = BigInt(input.close_rate_bps);
    const value = gross * lead * sale;
    const scale = 10000n * 10000n;
    const scenarios = [80n, 100n, 120n].map(weight => {
        const price = BigInt(Math.max(1, round(click * weight, 100n)));
        const spend = price * scale;
        return {
            cpc_cents: Number(price),
            clicks: round(budget * 100n, price) / 100,
            leads: round(budget * lead, price * 100n) / 100,
            sales: round(budget * lead * sale * 100n, spend) / 100,
            net_profit_cents: round((value - spend) * budget, spend),
        };
    });

    return {
        ...scenarios[1],
        break_even_cpc_cents: Number(value / scale),
        break_even_cpl_cents: Number(gross * sale / 10000n),
        cost_per_lead_cents: round(click * 10000n, lead),
        cost_per_sale_cents: round(click * scale, lead * sale),
        scenarios,
    };
}

// Change one assumption at a time. Round the minimum UP so that a rounded
// threshold never promises break-even while the model still shows a loss.
export function breakEvenRequirements(inputs, clickCents = inputs.cpc_cents) {
    const gross = BigInt(inputs.profit_cents);
    const lead = BigInt(inputs.lead_rate_bps);
    const sale = BigInt(inputs.close_rate_bps);
    const cost = BigInt(clickCents) * 10000n * 10000n;
    const minimum = denominator => Number((cost + denominator - 1n) / denominator);
    return {
        profit_cents: minimum(lead * sale),
        lead_rate_bps: minimum(gross * sale),
        close_rate_bps: minimum(gross * lead),
    };
}
