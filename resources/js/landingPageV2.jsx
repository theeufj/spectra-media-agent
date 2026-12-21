import '../css/landingPageV2.css';
import { useRef } from 'react';
import { createRoot } from 'react-dom/client';
import ProfitabilityLanding from './Components/Profitability/ProfitabilityLanding';
import { partnerLookups } from './Components/Profitability/partnerLookups';
import sample from './Components/Profitability/sample.html?raw';

// Dedicated entry for the unlisted preview. No marketing pixels, session
// bootstrap, payment integration or calls to the campaign builder.
const root = document.getElementById('calculator-preview');
const lookups = partnerLookups(root.dataset.website, root.dataset.keywords, root.dataset.competitors, root.dataset.review);

function LandingPageV2() {
    const dialog = useRef(null);
    return <>
        <ProfitabilityLanding {...lookups} onShowSample={() => dialog.current.showModal()} />
        <dialog ref={dialog} aria-label="Sample report" className="m-auto w-[94vw] max-w-[905px] overflow-hidden rounded-2xl p-0 backdrop:bg-stone-900/60">
            <div className="flex items-center justify-between gap-2 px-4 py-2 text-sm">
                <strong>Fictional example</strong>
                <button type="button" className="min-h-11 rounded-lg bg-stone-900 px-4 font-semibold text-white" onClick={() => dialog.current.close()}>Close</button>
            </div>
            <iframe sandbox="" title="Full sample report" className="h-[78dvh] w-full border-none" srcDoc={sample} />
        </dialog>
    </>;
}

createRoot(root).render(<LandingPageV2 />);
