import { useState } from 'react';
import { XMarkIcon } from '@heroicons/react/24/outline';

const action = 'min-h-11 rounded-lg border border-stone-300 bg-white px-3 py-2 text-sm font-semibold text-slate-900 hover:border-brand-dark hover:text-brand-darker focus-visible:outline-brand-dark';

export default function PortalConsent({ choice, onChoose }) {
    const [open, setOpen] = useState(choice === null);

    function choose(value) {
        onChoose(value);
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
        }} className="sticky bottom-0 z-30 mx-auto max-h-[50dvh] max-w-5xl overflow-y-auto p-3 sm:p-5">
            <div className="relative rounded-2xl border border-stone-200 bg-white p-5 text-slate-950 shadow-lg lg:flex lg:items-center lg:gap-6 lg:pr-14">
                <div>
                    <h2 className="pr-8 font-semibold">
                        {choice === null ? 'Allow analytics cookies?' : `Analytics cookies are ${choice ? 'on' : 'off'}`}
                    </h2>
                    <p className="mt-1 text-sm leading-6 text-slate-600">
                        We use optional Google Analytics cookies to count public page views and see how often people
                        finish setup and use key features. Change your choice anytime in Analytics settings.{' '}
                        <a href="/privacy-policy#site-analytics" className="font-medium text-brand-darker underline underline-offset-2">Privacy policy</a>
                    </p>
                </div>
                <div className="mt-4 grid grid-cols-2 gap-2 lg:mt-0 lg:shrink-0">
                    <button type="button" className={action} onClick={() => choose(false)}>Decline analytics</button>
                    <button type="button" className={action} onClick={() => choose(true)}>Allow analytics</button>
                </div>
                <button type="button" aria-label="Close analytics settings" onClick={() => setOpen(false)}
                    className="absolute right-1 top-1 rounded-lg p-3 text-slate-600 hover:bg-stone-100">
                    <XMarkIcon className="h-5 w-5" aria-hidden="true" />
                </button>
            </div>
        </section>
    );
}
