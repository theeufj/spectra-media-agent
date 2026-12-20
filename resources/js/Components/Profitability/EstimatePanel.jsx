import { ArrowDownIcon, ArrowPathIcon, ArrowRightIcon, CheckCircleIcon, ExclamationCircleIcon } from '@heroicons/react/24/outline';
import { fields, formatMoney, symbols } from './estimate';

const number = value => value.toLocaleString('en-US', { maximumFractionDigits: 2 });
const control = 'rounded-xl border-stone-300 bg-white font-semibold focus:border-brand-dark focus:ring-brand-dark';

function EstimateFields({ state, values, update, reset }) {
    return (
        <section aria-labelledby="assumptions" className="px-5 pb-6 pt-6 sm:p-9">
            <div className="flex items-center justify-between gap-2">
                <h2 id="assumptions" className="text-2xl font-bold tracking-tight">Your numbers</h2>
                <select aria-label="Ad budget currency" className={control + ' py-2 pl-3 pr-9 text-sm'} value={values.currency}
                    onChange={e => update('currency', e.target.value)}>
                    {Object.keys(symbols).map(code => <option value={code} key={code}>{code}</option>)}
                </select>
            </div>
            <div className="mb-5 mt-2 flex flex-wrap items-center justify-between gap-1 text-sm text-stone-600">
                <span>Figures in {values.currency}. No currency conversion.</span>
                <button onClick={reset} className="flex items-center gap-1 font-semibold text-brand-darker hover:underline"><ArrowPathIcon className="h-4 w-4" /> Reset</button>
            </div>
            <p className="mb-5 rounded-xl bg-stone-50 p-3 text-sm leading-5 text-stone-700">
                Your budget, profit per sale and conversion rates start as examples. Replace them with your figures to see if ads could pay off.
            </p>
            <div className="grid grid-cols-2 gap-x-3 gap-y-4 sm:gap-x-5 sm:gap-y-5">
                {fields.map(({ key, label, max, percent }) => {
                    const invalid = state.inputs[key] === null;
                    return (
                        <div key={key} className={key === 'profit_cents' ? 'col-span-2' : ''}>
                            <label className="block text-sm font-semibold leading-tight max-[367px]:min-h-[35px] sm:text-[15px]" htmlFor={key}>{label}</label>
                            <div className="relative mt-2">
                                <span aria-hidden="true" className={'pointer-events-none absolute inset-y-0 flex items-center font-medium text-stone-500 ' + (percent ? 'right-4' : 'left-4')}>
                                    {percent ? '%' : symbols[values.currency]}
                                </span>
                                <input id={key} type="text" inputMode="decimal" maxLength={12} autoComplete="off"
                                    value={values[key]} aria-invalid={invalid}
                                    aria-describedby={invalid ? key + '-error' : key === 'profit_cents' ? 'profit-hint' : undefined}
                                    onFocus={e => e.target.select()} onChange={e => update(key, e.target.value)}
                                    className={control + ' h-12 w-full text-lg tabular-nums aria-invalid:border-red-600 ' + (percent ? 'pl-4 pr-9' : 'pl-9 pr-3')} />
                            </div>
                            {invalid && <p id={key + '-error'} className="mt-1 text-sm text-red-800">{key === 'cpc_cents' && !values[key] ? 'Enter your cost per click to calculate profit.' : <>Enter 0.01 to {number(max)}{percent ? '%' : ''}.</>}</p>}
                        </div>
                    );
                })}
            </div>
            <p id="profit-hint" className="mt-2 text-sm leading-5 text-stone-600">Use the sale price minus the direct cost of doing the work, before advertising.</p>
            <a href="#results" className="mt-4 flex items-center justify-center gap-2 rounded-xl bg-stone-900 py-3 font-semibold text-white lg:hidden">See my estimate <ArrowDownIcon className="h-4 w-4" /></a>
        </section>
    );
}

function Result({ state, comparison }) {
    const { result, inputs, valid } = state;
    const money = (value, precision) => formatMoney(inputs.currency, value, precision);
    if (!result) return (
        <div className="flex min-h-[470px] flex-col items-center justify-center gap-4 px-4 text-center text-stone-200" role="status">
            {valid ? 'Updating estimate…' : 'Check the highlighted numbers to see an estimate.'}
        </div>
    );
    const positive = result.net_profit_cents > 0;
    const negative = result.net_profit_cents < 0;
    const colour = negative ? 'text-[#ffaf95]' : positive ? 'text-[#a9edc5]' : 'text-white';
    const StatusIcon = negative ? ExclamationCircleIcon : CheckCircleIcon;
    const gross = inputs.budget_cents + result.net_profit_cents;
    const total = Math.max(gross, inputs.budget_cents);
    const profit = money(result.net_profit_cents);
    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-stone-300">
                <h2 className="text-base font-medium text-white">Monthly profit after ads</h2>
                <span>Scenario · {inputs.currency}</span>
            </div>
            {comparison && <p className="mt-3 text-sm text-amber-100">Uses related searches for the same {comparison === 'platform' ? 'platform' : 'category'}. The actual cost for your offer is unknown.</p>}
            <p className={'mt-2 break-words font-semibold leading-none tracking-[-0.055em] tabular-nums ' + colour +
                (profit.length < 9 ? ' text-6xl sm:text-7xl' : ' text-4xl sm:text-5xl')}>
                {profit}
            </p>
            <p className={'mt-3 flex items-start gap-2 text-sm font-medium ' + colour}>
                <StatusIcon className="h-5 w-5 shrink-0" />
                {positive ? 'Above break-even' : negative ? 'Below break-even' : 'At break-even'}
                <span aria-hidden="true">·</span>
                <span className="text-stone-200">Up to {money(result.break_even_cpc_cents, true)} per click</span>
            </p>
            <div className="mt-6 space-y-3.5">
                {[['Gross profit from sales', gross, 'bg-[#a9edc5]'], ['Ad spend', inputs.budget_cents, 'bg-[#ff8653]']].map(([label, amount, colourClass]) => (
                    <div key={label}>
                        <div className="mb-1.5 flex justify-between gap-3 text-sm text-stone-200"><span>{label}</span><span className="font-semibold tabular-nums text-white">{money(amount)}</span></div>
                        <div aria-hidden="true" className="h-2 rounded-full bg-white/10">
                            <div className={'h-2 rounded-full ' + colourClass} style={{ width: (amount / total) * 100 + '%' }} />
                        </div>
                    </div>
                ))}
            </div>
            <dl className="mt-6 grid grid-cols-3 border-y border-white/15 py-4 text-center">
                {[['Clicks', result.clicks], ['Leads', result.leads], ['Sales', result.sales]].map(([label, value]) => (
                    <div className="relative min-w-0 px-1 first:pl-0 last:pr-0" key={label}>
                        <dt className="text-sm text-stone-300">{label}</dt>
                        <dd className="mt-1 break-words text-xl font-semibold tabular-nums sm:text-2xl">{number(value)}</dd>
                        {label !== 'Sales' && <ArrowRightIcon className="absolute -right-2 top-1/3 h-4 w-4 text-stone-400" />}
                    </div>
                ))}
            </dl>
            <dl className="mt-4 grid grid-cols-2 gap-x-4">
                {[['Cost per lead', result.cost_per_lead_cents], ['Cost per sale', result.cost_per_sale_cents]].map(([label, value]) => (
                    <div key={label}>
                        <dt className="text-sm text-stone-300">{label}</dt>
                        <dd className="mt-0.5 break-words text-xl font-semibold tabular-nums">{money(value, true)}</dd>
                    </div>
                ))}
            </dl>
            <p className="mt-4 text-xs leading-5 text-stone-300">Assumes the full budget is spent at these rates. Excludes overheads, report and management fees. Actual results will vary.</p>
        </>
    );
}

export default function EstimatePanel(props) {
    const { state } = props;
    const { result, inputs } = state;
    const money = cents => formatMoney(inputs.currency, cents, true);
    return (
        <>
            <div className="grid overflow-hidden rounded-[24px] border border-stone-200 bg-white shadow-[0_12px_45px_-20px_rgba(49,33,11,0.2)] lg:grid-cols-2">
                <EstimateFields {...props} />
                <section id="results" aria-label="Estimated monthly results" aria-live="polite" className="scroll-mt-4 bg-[#1c2523] p-6 text-white sm:p-9">
                    <Result state={state} comparison={props.comparison} />
                </section>
            </div>
            <details className="mt-4 rounded-2xl border border-stone-200 bg-white px-5 text-sm sm:px-7">
                <summary className="cursor-pointer py-4 font-semibold sm:text-base">What if clicks cost more or less?</summary>
                {result ? <>
                    <p className="mb-3 leading-6 text-stone-600">Here’s how a 20% change in click cost affects your month if conversion rates stay the same. Your break-even cost per lead is {money(result.break_even_cpl_cents)}.</p>
                    <table className="mb-5 w-full text-right tabular-nums">
                        <thead className="text-stone-600"><tr><th className="text-left">Per click</th><th>Sales</th><th>Profit after ads</th></tr></thead>
                        <tbody>{result.scenarios.map((row, index) => (
                            <tr key={index} className={'border-t border-stone-200 ' + (index === 1 ? 'font-bold text-brand-darker' : '')}>
                                <td className="py-2 text-left">{money(row.cpc_cents)} {index === 1 && <span className="hidden sm:inline">(current)</span>}</td>
                                <td>{number(row.sales)}</td><td>{money(row.net_profit_cents)}</td>
                            </tr>
                        ))}</tbody>
                    </table>
                    <p className="mb-5 text-sm leading-6 text-stone-600">Break-even click cost equals gross profit per sale × the share of clicks that become leads × the share of leads that buy. Fractional sales are averages. We use unrounded estimates to calculate profit.</p>
                </> : <p className="pb-5">A valid estimate is needed to compare scenarios.</p>}
            </details>
        </>
    );
}
