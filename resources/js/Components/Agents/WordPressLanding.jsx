import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { BUTTON, Errors, LINK } from '@/Components/CreativeStudio/StudioControls';
import { fetchJson } from '@/utils/http';

const LABEL = 'block space-y-2 font-semibold text-slate-800';
const FIELD = 'block w-full rounded-lg border-stone-300 text-base font-normal focus:border-brand-dark focus:ring-brand-dark';

export function WordPressFields({ input, field, setInput, pageDraft, enabled }) {
    const landing = enabled && input.experiment_goal !== undefined;
    return <>
        {enabled && <label className={LABEL}>Page change
            <select className={FIELD} value={landing ? 'landing' : 'metadata'}
                onChange={event => setInput(event.target.value === 'landing' ? { experiment_goal: '' } : {})}>
                <option value="metadata">Edit title or excerpt</option>
                <option value="landing">Add a landing page section and track conversions</option>
            </select>
        </label>}
        {landing ? <>
            <p className="text-sm text-slate-600">Adds one paragraph and a link at the bottom of this page. Use plain text. Preview the exact change before approval.</p>
            {pageDraft?.landing_copy && <div className="space-y-2 rounded-xl bg-stone-50 p-4">
                <p>{pageDraft.landing_copy}</p>
                <button className={LINK} type="button" onClick={() => setInput({ ...input, landing_copy: pageDraft.landing_copy })}>
                    Use Content Marketing Manager’s paragraph
                </button>
            </div>}
            <label className={LABEL}>New paragraph
                <textarea rows={4} className={FIELD} required maxLength={1000} {...field('landing_copy')} />
            </label>
            <label className={LABEL}>Link text
                <input className={FIELD} required maxLength={80} placeholder="Book a consultation" {...field('cta_label')} />
            </label>
            <label className={LABEL}>Link path on this website
                <input className={FIELD} required maxLength={240} placeholder="/contact" {...field('cta_path')} />
            </label>
            <label className={LABEL}>Experiment goal (private)
                <input className={FIELD} required maxLength={240} placeholder="More visitors complete our enquiry form" {...field('experiment_goal')} />
            </label>
            <p className="text-sm text-slate-600">Run Conversion Manager with a verified GA4 funnel before publishing and again after seven full days. The comparison covers the entire website.</p>
        </> : <>
            <label className={LABEL}>New page title
                <input className={FIELD} required={!input.excerpt} maxLength={160} {...field('title')} />
            </label>
            <label className={LABEL}>New excerpt
                <textarea rows={3} className={FIELD} required={!input.title} maxLength={500} {...field('excerpt')} />
            </label>
        </>}
    </>;
}

export function WordPressExperiment({ item, previewUrl }) {
    const [state, setState] = useState({});
    const restore = useForm({ channel: 'wordpress', input: { restore_uuid: item.uuid } });
    async function check() {
        setState({ loading: true });
        try {
            const result = await fetchJson(item.experimentUrl, { cache: 'no-store' });
            if (!result?.message) throw new Error();
            setState({ result });
        } catch {
            setState({ error: 'Could not check this change. Verify the WordPress connection and agent assignment.' });
        }
    }
    function preview() {
        restore.post(previewUrl, {
            onSuccess: ({ props }) => {
                const review = props.history?.find(row => row.status === 'review' && row.preview?.['Restore change'] === item.uuid);
                if (review) requestAnimationFrame(() => document.getElementById('review-' + review.uuid)?.focus());
            },
        });
    }
    return <section className="space-y-3 rounded-xl bg-stone-50 p-4">
        <h4 className="font-semibold">Conversion experiment</h4>
        <p className="break-words">{item.preview['Experiment goal']}</p>
        <div className="flex flex-wrap items-center gap-4">
            <button className={LINK} type="button" onClick={check} disabled={state.loading}>
                {state.loading ? 'Checking reports…' : 'Check conversion results'}
            </button>
            {previewUrl && state.result?.status !== 'superseded' && <button type="button" className={BUTTON} disabled={restore.processing} onClick={preview}>
                Preview removal of this section
            </button>}
        </div>
        <Errors errors={restore.errors} />
        {state.error && <p role="alert">{state.error}</p>}
        {state.result && <div className="space-y-2 text-sm" role="status">
            {state.result.funnel && <p className="font-semibold">GA4 · {state.result.funnel}</p>}
            {['before', 'after'].map(key => {
                const row = state.result[key];
                return row && <p key={key}>{key === 'before' ? 'Before' : 'After'} · {row.start} to {row.end} · {row.completed} of {row.entrants} completed ({row.rate}%)</p>;
            })}
            <p>{state.result.message}</p>
            <p className="text-slate-600">Site-wide trends can reflect changes in traffic, tracking and other campaigns. They cannot isolate the effect of this section.</p>
        </div>}
    </section>;
}
