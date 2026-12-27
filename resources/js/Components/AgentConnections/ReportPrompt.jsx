import { useState, useRef } from 'react';
import { ClipboardDocumentIcon } from '@heroicons/react/24/outline';
import { LINK, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';

const questions = {
    'Conversion Manager': 'Why might conversions be flat? Which funnel step lost the most users, how did it change, and what should I test first? Treat any Clarity friction as a hypothesis.',
    'SEO Auditor': 'Which search or page issue should I fix first? What would show that the fix improved qualified visits?',
    'Tag Manager': 'Could missing or duplicate events explain what we see? Which step should I verify first, and how?',
    'Reporting Analyst': 'What changed in traffic and outcomes? Keep attributed conversions, analytics events and confirmed deals separate.',
    'Paid Media Manager': 'Which account needs attention? Compare clicks, cost and attributed outcomes by provider without adding them together. What should I check before changing spend?',
    'Competitor Analyst': 'Which difference in the offer or call to action is worth testing on our site? Avoid assumptions about competitor results.',
    'Ad Creative Producer': 'Which draft would you test first against the landing page? Explain the evidence and propose one measurable experiment.',
};

const studio = 'Creative Studio';
const preview = 'Use SiteToSpend to call open_creative_studio. Show my private image previews and any feedback. Do not generate, share or publish anything.';
const manager = 'Marketing Manager';
const investigation = 'Use SiteToSpend to call ask_marketing_manager once with the question “What should we work on first?” '
    + 'If work is still running, use get_marketing_investigation with the returned investigation_uuid as directed. '
    + 'Give me the top recommendations, cite the supporting reports and flag gaps or approvals needed. '
    + 'Include the owner review link if there are tasks I can assign. I will select and approve them in SiteToSpend.';

export default function ReportPrompt({ agents, canInvestigate, canCreate }) {
    const available = Object.keys(questions).filter((name) => agents.includes(name));
    if (canCreate && agents.includes('Ad Creative Producer')) available.unshift(studio);
    if (canInvestigate && available.length) available.unshift(manager);
    const [selected, setSelected] = useState('');
    const [feedback, setFeedback] = useState('');
    const field = useRef(null);
    if (!available.length) return null;
    const agent = available.includes(selected) ? selected : available[0];
    const investigating = agent === manager;
    const browsing = agent === studio;
    const prompt = browsing ? preview : investigating ? investigation : 'Use SiteToSpend to read the latest completed ' + agent
        + ' report and the preceding one if available. ' + questions[agent]
        + ' Cite the dates and figures, flag missing or outdated data, and distinguish observations from possible causes.';
    async function copy() {
        try {
            await navigator.clipboard.writeText(prompt);
            setFeedback('Prompt copied.');
        } catch {
            field.current?.focus();
            field.current?.select();
            setFeedback('Copy the selected prompt manually.');
        }
    }
    return <details className="mt-3 rounded-lg bg-stone-50 p-3">
        <summary className="cursor-pointer font-medium text-brand-darker">Questions to ask your AI</summary>
        <p className="my-2 text-sm leading-5 text-slate-600">{browsing
            ? 'Open your private library in a compatible app. This prompt only requests a preview.'
            : investigating
            ? 'Paste this into your connected app and replace the question with your own. Sending it can start work and use credits.'
            : 'Send this in your connected app. It reads saved reports. Refresh a source in the workspace to request new data.'}</p>
        {available.length > 1 && <select aria-label="Agent to ask about" value={agent} className="mb-2 w-full rounded-lg border-stone-300 text-sm"
            onChange={(event) => { setSelected(event.target.value); setFeedback(''); }}>
            {available.map((name) => <option key={name}>{name}</option>)}
        </select>}
        <textarea ref={field} aria-label={browsing ? 'Creative Studio question' : investigating ? 'Investigation question' : 'Report question'} readOnly rows={7} className={TEXTAREA}
            value={prompt} onFocus={(event) => event.target.select()} />
        <div className="mt-2 flex flex-wrap items-center gap-2">
            <button type="button" className={LINK + ' inline-flex items-center gap-2'} onClick={copy}>
                <ClipboardDocumentIcon className="h-4 w-4" />Copy question
            </button>
            <span aria-live="polite">{feedback}</span>
        </div>
    </details>;
}
