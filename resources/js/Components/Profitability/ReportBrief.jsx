import { useEffect, useRef, useState } from 'react';
import { CheckCircleIcon, CheckIcon } from '@heroicons/react/24/outline';

const inputStyle = 'mt-1 block min-h-11 w-full rounded-lg border-stone-300 text-base font-normal focus:border-brand-dark focus:ring-brand-dark';
const actionStyle = 'mt-4 min-h-12 w-full rounded-xl bg-brand-dark px-3 py-3 text-base font-bold text-white hover:bg-brand-darker disabled:bg-stone-600';
const commonCountries = ['Australia', 'United States', 'United Kingdom', 'New Zealand'];

function publicAddress(value) {
    try {
        const address = new URL(/^[a-z][\w+.-]*:/i.test(value) ? value : 'https://' + value);
        return ['https:', 'http:'].includes(address.protocol) && !address.username && !address.password
            && address.hostname.includes('.') && !/[\s\\]/.test(value);
    } catch {
        return false;
    }
}

function Suggestions({ label, choices, selected, select }) {
    if (!choices?.length) return null;
    return (
        <div role="group" aria-label={label} className="mt-4">
            <p className="mb-1.5 text-sm font-medium text-stone-600">{label}</p>
            <div className="flex flex-wrap gap-2">
                {choices.map(value => {
                    const active = selected === value;
                    return (
                        <button type="button" key={value} aria-pressed={active} onClick={() => select(value)}
                            className={'flex min-h-11 min-w-0 items-center gap-2 rounded-xl border px-3 py-2 text-left text-sm font-semibold [overflow-wrap:anywhere] ' +
                                (active ? 'border-brand-dark bg-[#fff4ed] text-brand-darker' : 'border-stone-300 hover:border-brand-dark')}>
                            {active && <CheckIcon aria-hidden className="h-4 w-4 shrink-0" strokeWidth={2.5} />}
                            {value}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}

function suggestionDraft(website, findings) {
    const { products, services } = findings;
    const hasOffers = products.length || services.length;
    const locations = findings.locations;
    return {
        website, findings,
        service: products.length === 1 ? products[0] : !products.length && services.length === 1 ? services[0] : '',
        market: locations.length === 1 ? locations[0] : '',
        message: !hasOffers && !locations.length
            ? 'We couldn’t identify an offer or location. Enter what you want to advertise and where.'
            : 'Choose a suggestion or edit the details below.',
    };
}

export function BriefSummary({ website, service, market, compact = false }) {
    return (
        <dl className={'mt-3 text-sm [overflow-wrap:anywhere] ' + (compact ? 'grid gap-2 sm:grid-cols-3' : 'space-y-2.5')}>
            {Object.entries({ 'Business website': website, 'Service or product': service, 'Target location': market }).map(([label, value]) =>
                <div key={label}><dt className="font-medium text-stone-600">{label}</dt><dd className="font-semibold">{value}</dd></div>
            )}
        </dl>
    );
}

export default function ReportBrief({ website, setWebsite, lookupWebsite, onConfirm, busy, onEdit }) {
    const address = website.trim().split(/[?#]/)[0];
    const [details, setDetails] = useState(null);
    const [reading, setReading] = useState(false);
    const [manualEntry, setManualEntry] = useState(false);
    const [error, setError] = useState('');
    const pending = useRef(null);
    const siteInput = useRef(null);
    const summary = useRef(null);
    // Never reuse findings after a website edit.
    const draft = details?.website === address ? details : null;
    const { service = '', market = '', findings, confirmed, message } = draft || {};
    const needsLookup = lookupWebsite && !manualEntry && !draft;
    const suggestCountries = !findings?.locations?.length;

    useEffect(() => {
        setReading(false);
        setError('');
        return () => {
            pending.current?.abort();
            pending.current = null;
        };
    }, [address]);

    useEffect(() => {
        if (!confirmed) return;
        summary.current?.focus({ preventScroll: true });
        summary.current?.scrollIntoView?.({ block: 'start' });
    }, [confirmed]);

    function manual() {
        pending.current?.abort();
        pending.current = null;
        setReading(false);
        setManualEntry(true);
    }

    async function discover() {
        if (pending.current) return;
        const controller = new AbortController();
        pending.current = controller;
        setReading(true);
        const timer = setTimeout(() => controller.abort(), 20000);
        try {
            const data = await lookupWebsite(address, controller.signal);
            if (pending.current === controller) setDetails(suggestionDraft(address, data));
        } catch (error) {
            if (pending.current !== controller) return;
            const message = error.status === 429
                ? 'Too many lookups. Enter the details yourself or retry in a minute.'
                : error.status === 403 ? 'Reload the page to refresh your website lookup.'
                : 'We couldn’t read this website. Check the address or enter the details yourself.';
            setDetails({ website: address, message });
        } finally {
            clearTimeout(timer);
            if (pending.current === controller) {
                pending.current = null;
                setReading(false);
            }
        }
    }

    function change(fields) {
        setError('');
        setDetails({ website: address, ...draft, ...fields });
    }

    function submit(event) {
        event.preventDefault();
        if (busy || reading) return;
        if (!publicAddress(address)) {
            setError('Enter a business website, such as yourbusiness.com.');
            siteInput.current?.focus();
            return;
        }
        setError('');
        if (needsLookup) return discover();
        if (service.trim().length < 2 || market.trim().length < 2) {
            setError('Enter an offer and a target location before confirming.');
            return;
        }
        const brief = { website: address, market: market.trim(), service: service.trim() };
        if (confirmed) return;
        change({ ...brief, confirmed: true });
        // A feature can illustrate a demo in the report. It must never
        // become its own keyword seed, or carry over to an edited offer.
        const matches = findings?.products?.length === 1 && findings.products[0] === brief.service;
        const tasks = matches ? (findings.page?.tasks ?? findings.services ?? [])
            .filter(text => /^(track|draft|prepare|schedule|manage|automate|create|send|generate) /i.test(text))
            .sort((a, b) => a.length - b.length) : [];
        const page = findings && {
            business: findings.business, headline: findings.page?.headline, cta: findings.page?.cta, tasks,
            description: matches ? findings.page?.description : null,
        };
        onConfirm(brief, tasks[0], page);
    }

    return (
        <form aria-label="Report details" onSubmit={submit} className="mt-4">
            {confirmed ? <>
                <div ref={summary} tabIndex={-1} className="scroll-mt-4 rounded-xl bg-[#edf6ef] p-4 outline-none">
                    <h4 className="flex items-center gap-2 font-bold text-[#1a4d35]">
                        <CheckCircleIcon className="h-5 w-5 shrink-0" aria-hidden /> Details confirmed
                    </h4>
                    <BriefSummary website={address} service={service} market={market} compact />
                    <button type="button" onClick={() => { change({ confirmed: false }); onEdit(); }}
                        className="mt-3 py-2 text-sm font-semibold text-brand-darker underline underline-offset-2">Edit details</button>
                </div>
            </> : <>
                <label htmlFor="report-website" className="block text-sm font-semibold">Business website</label>
                <input id="report-website" ref={siteInput} required maxLength={255} inputMode="url" autoCapitalize="off"
                    autoCorrect="off" autoComplete="url" spellCheck={false} placeholder="yourbusiness.com" className={inputStyle}
                    value={website} onChange={e => setWebsite(e.target.value)} />
                {needsLookup ? <>
                    <p className="mt-2 text-sm leading-5 text-stone-600">We’ll look for products, services, locations and the wording on your public page. You can edit the suggestions. Competitor research starts only if you request the report.</p>
                    <button id="report-discover" type="submit" className={actionStyle} disabled={reading}>
                        {reading ? 'Reading website…' : 'Read my website'}
                    </button>
                    <button type="button" onClick={manual} className="mt-1 min-h-11 w-full text-sm font-semibold text-brand-darker underline underline-offset-2">
                        Enter details manually
                    </button>
                </> : <>
                    {manualEntry && <button type="button" onClick={() => { setManualEntry(false); setDetails(null); }}
                        className="min-h-11 text-sm font-semibold text-brand-darker underline">Use website suggestions</button>}
                    {message && <div role="status" className="mt-4 rounded-xl bg-stone-50 p-3 text-sm text-stone-700 [overflow-wrap:anywhere]">
                        {findings?.business && <p className="mb-1 text-base font-bold text-stone-900">{findings.business}</p>}
                        {message}
                        {!findings && <button onClick={() => setDetails(null)} type="button" className="ml-1 font-semibold text-brand-darker underline">Try again</button>}
                    </div>}
                    <Suggestions label="Products" choices={findings?.products} selected={service} select={service => change({ service })} />
                    <Suggestions label="Services" choices={findings?.services} selected={service} select={service => change({ service })} />
                    <label htmlFor="report-service" className="mt-4 block text-sm font-semibold">Service or product</label>
                    <input id="report-service" className={inputStyle} required minLength={2} maxLength={150}
                        placeholder="What do you want to advertise?" value={service} onChange={e => change({ service: e.target.value })} />
                    <Suggestions label={suggestCountries ? 'Common countries' : 'Locations'}
                        choices={suggestCountries ? commonCountries : findings?.locations} selected={market} select={market => change({ market })} />
                    <label htmlFor="report-market" className="mt-4 block text-sm font-semibold">Target location</label>
                    {findings && !findings.locations.length && <p id="report-location-hint" className="my-1 text-sm text-stone-600">
                        We couldn’t find a location. Where do you want to reach customers?
                    </p>}
                    <input id="report-market" className={inputStyle} required minLength={2} maxLength={150}
                        aria-describedby={findings && !findings.locations.length ? 'report-location-hint' : undefined}
                        placeholder="City or country" value={market} onChange={e => change({ market: e.target.value })} />
                    <p className="mt-3 text-sm leading-5 text-stone-600">
                        We’ll check your offer and location with Google Keyword Planner. If you request the report, we’ll use your public domain, offer and location to suggest competitors and check their websites and Google ad records. Your numbers stay on this device unless you run the separate AI review.
                    </p>
                    <button id="report-confirm" type="submit" className={actionStyle} disabled={busy}>
                        Get Google Ads estimates
                    </button>
                </>}
            </>}
            {error && <p role="alert" className="mt-2 text-sm font-medium text-red-800">{error}</p>}
        </form>
    );
}
