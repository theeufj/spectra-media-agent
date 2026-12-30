import { useId, useState } from 'react';
import { XMarkIcon } from '@heroicons/react/24/outline';

const action = 'min-h-11 rounded-lg border border-stone-300 bg-white px-3 py-2 text-sm font-semibold text-slate-900 hover:border-brand-dark hover:text-brand-darker focus-visible:outline-brand-dark';

function Option({ name, checked, onChange, children }) {
    const id = useId();
    return (
        <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 hover:border-brand-dark">
            <input type="checkbox" checked={checked} onChange={event => onChange(event.target.checked)}
                aria-labelledby={id} aria-describedby={id + '-details'}
                className="mt-0.5 h-5 w-5 shrink-0 rounded border-stone-400 text-brand-dark focus:ring-brand-dark" />
            <span className="text-sm leading-5">
                <span id={id} className="block font-semibold">{name}</span>
                <span id={id + '-details'} className="mt-1 block text-slate-600">{children}</span>
            </span>
        </label>
    );
}

function VisitorChoices({ googleAvailable, choice, clarityChoice, save }) {
    const [google, setGoogle] = useState(choice === true);
    const [clarity, setClarity] = useState(clarityChoice === true);

    return (
        <>
            <h2 className="pr-8 font-semibold">Choose optional analytics cookies</h2>
            <div className={`mt-3 grid gap-2 ${googleAvailable ? 'sm:grid-cols-2' : ''}`}>
                {googleAvailable && <Option name="Google Analytics" checked={google} onChange={setGoogle}>
                    Count public page views, search engine visits to articles, setup completions and use of key features.
                </Option>}
                <Option name="Microsoft Clarity" checked={clarity} onChange={setClarity}>
                    Record clicks and scrolling for heatmaps and session replays on public pages while you’re signed out.
                </Option>
            </div>
            <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-slate-600">Change your choices in Analytics settings.{' '}
                    <a href="/privacy-policy#site-analytics" className="font-medium text-brand-darker underline underline-offset-2">Privacy policy</a>
                </p>
                <div className="grid grow grid-cols-2 gap-2 sm:grow-0">
                    <button type="button" className={action} onClick={() => save(false, false)}>
                        {googleAvailable ? 'Decline both' : 'Decline Clarity'}
                    </button>
                    <button type="button" className={action} onClick={() => save(google, clarity)}>Save choices</button>
                </div>
            </div>
        </>
    );
}

function GoogleChoice({ choice, choose }) {
    return (
        <div className="lg:flex lg:items-center lg:gap-6 lg:pr-10">
            <div>
                <h2 className="pr-8 font-semibold">
                    {choice === null ? 'Allow analytics cookies?' : `Analytics cookies are ${choice ? 'on' : 'off'}`}
                </h2>
                <p className="mt-1 text-sm leading-6 text-slate-600">
                    We use optional Google Analytics cookies to count public page views, search engine visits to articles,
                    setup completions and use of key features. Change your choice anytime in Analytics settings.{' '}
                    <a href="/privacy-policy#site-analytics" className="font-medium text-brand-darker underline underline-offset-2">Privacy policy</a>
                </p>
            </div>
            <div className="mt-4 grid grid-cols-2 gap-2 lg:mt-0 lg:shrink-0">
                <button type="button" className={action} onClick={() => choose(false)}>Decline analytics</button>
                <button type="button" className={action} onClick={() => choose(true)}>Allow analytics</button>
            </div>
        </div>
    );
}

export default function PortalConsent({ choice, onChoose, clarityChoice = null, onChooseClarity, googleAvailable = true }) {
    const [open, setOpen] = useState((googleAvailable && choice === null) || (!!onChooseClarity && clarityChoice === null));

    function choose(value, clarity) {
        if (googleAvailable && choice !== value) onChoose(value);
        if (onChooseClarity && clarityChoice !== clarity) onChooseClarity(clarity);
        setOpen(false);
    }

    if (!open) {
        return (
            <div className="bg-[#faf9f6]">
                <div className="mx-auto max-w-6xl px-5 pb-3 sm:px-10">
                    <button type="button" onClick={() => setOpen(true)}
                        className="min-h-11 text-sm text-slate-600 underline underline-offset-4 hover:text-brand-darker">
                        Analytics settings
                    </button>
                </div>
            </div>
        );
    }

    return (
        <section aria-label="Analytics settings" onKeyDown={(event) => {
            if (event.key === 'Escape') setOpen(false);
        }} className="sticky bottom-0 z-30 mx-auto max-h-[65dvh] max-w-5xl overflow-y-auto p-3 sm:p-5">
            <div className="relative rounded-2xl border border-stone-200 bg-white p-4 text-slate-950 shadow-lg sm:p-5">
                {onChooseClarity ? (
                    <VisitorChoices key={`${choice}-${clarityChoice}`} googleAvailable={googleAvailable}
                        choice={choice} clarityChoice={clarityChoice} save={choose} />
                ) : <GoogleChoice choice={choice} choose={choose} />}
                <button type="button" aria-label="Close analytics settings" onClick={() => setOpen(false)}
                    className="absolute right-1 top-1 rounded-lg p-3 text-slate-600 hover:bg-stone-100">
                    <XMarkIcon className="h-5 w-5" aria-hidden="true" />
                </button>
            </div>
        </section>
    );
}
