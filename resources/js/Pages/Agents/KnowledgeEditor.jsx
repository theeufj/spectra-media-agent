import { useEffect, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AgentLayout from '@/Layouts/AgentLayout';
import { FIELD, Field, SUBMIT } from '@/Components/Forms';
import FormErrorSummary from '@/Components/FormErrorSummary';
import KnowledgeSearchMonitor from './KnowledgeSearchMonitor';

const panel = 'min-w-0 space-y-5 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-6';
const secondary = 'inline-flex min-h-11 items-center justify-center rounded-lg border border-stone-300 bg-white px-4 py-2 text-sm font-semibold hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-50';
const area = 'mt-1.5 block w-full rounded-lg border-gray-300 text-sm font-normal leading-6 focus:border-brand-dark focus:ring-brand-dark';
const statusText = { draft: 'Draft', queued: 'Queued', failed: 'Generation failed', live: 'Published', empty: 'Needs a draft' };

function useUnsavedWarning(dirty) {
    useEffect(() => {
        if (!dirty) return;
        const warn = event => {
            event.preventDefault();
            event.returnValue = '';
        };
        const remove = router.on('before', event => {
            if (event.detail.visit.method === 'get' && !window.confirm('Leave this article and lose your unsaved changes?')) event.preventDefault();
        });
        window.addEventListener('beforeunload', warn);
        return () => {
            remove();
            window.removeEventListener('beforeunload', warn);
        };
    }, [dirty]);
}

function Library({ entries, sections, topics, selected }) {
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState('');
    const matches = entries.filter(entry => {
        const words = [entry.title, entry.slug, sections[entry.section], topics[entry.topic]].join(' ').toLowerCase();
        return words.includes(search.trim().toLowerCase()) && (!filter || (filter === 'due' ? entry.due : entry.status === filter));
    });

    return <nav aria-label="Articles" className="min-w-0 rounded-2xl border border-stone-200 bg-white shadow-sm lg:sticky lg:top-4">
        <div className="space-y-3 p-4">
            <div className="flex items-center justify-between gap-3">
                <h2 className="text-lg font-semibold">Articles · {matches.length}</h2>
                {selected && <Link href={route('admin.learn.index')} className="font-semibold text-brand-darker hover:underline">New article</Link>}
            </div>
            <input type="search" aria-label="Search articles" placeholder="Search titles or topics" className={FIELD}
                value={search} onChange={event => setSearch(event.target.value)} />
            <select aria-label="Filter by status" className={FIELD} value={filter} onChange={event => setFilter(event.target.value)}>
                <option value="">All statuses</option>
                <option value="due">Review due</option>
                {Object.entries(statusText).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </select>
        </div>
        <div className="max-h-72 divide-y divide-stone-200 overflow-y-auto border-t border-stone-200 lg:max-h-[55vh]">
            {matches.map(entry => <Link key={entry.id} href={route('admin.learn.edit', entry.id)} preserveState
                aria-current={selected?.id === entry.id ? 'page' : undefined}
                className="block px-4 py-3 hover:bg-stone-50 aria-[current=page]:bg-orange-50">
                <span className="block font-semibold">{entry.title || entry.slug}</span>
                <span className="text-xs text-slate-600">{sections[entry.section]} · {statusText[entry.status]}</span>
                {entry.due && <span className="text-xs font-semibold text-amber-800"> · Review due</span>}
            </Link>)}
            {!matches.length && <p className="p-4 text-slate-600">No matching articles.</p>}
        </div>
    </nav>;
}

function Brief({ form, optional = false }) {
    return <div>
        <label htmlFor="brief" className="font-semibold">Brief for Content Marketing Manager</label>
        <p className="mt-1 text-slate-600" id="brief-help">Use verified public facts only. Leave out customer data, private reports and credentials.</p>
        <textarea id="brief" aria-describedby="brief-help" rows={4} required={!optional} minLength={20} maxLength={3000} className={area}
            placeholder="Who needs this answer? What can they do today? Include the limits they should know about."
            value={form.data.brief} onChange={event => form.setData('brief', event.target.value)} />
        <p className="mt-1 text-xs text-slate-600">{optional && 'Leave blank to use the published article. '}20–3,000 characters · {form.data.brief.length} entered</p>
    </div>;
}

function NewArticle({ sections, topics }) {
    const form = useForm({ section: Object.keys(sections)[0], topic: Object.keys(topics)[0], slug: '', brief: '' });
    useUnsavedWarning(form.isDirty);
    return <form className={panel} onSubmit={event => {
        event.preventDefault();
        form.post(route('admin.learn.store'));
    }}>
        <h2 className="text-xl font-semibold">New article</h2>
        <p className="text-slate-600">Choose a permanent address and give the agent a brief. The first draft stays private until an administrator reviews and publishes it.</p>
        <FormErrorSummary errors={form.errors} />
        <fieldset disabled={form.processing} className="min-w-0 space-y-5">
            <div className="grid gap-3 sm:grid-cols-2">
                {[['section', 'Section', sections], ['topic', 'Topic', topics]].map(([key, label, choices]) =>
                    <label key={key} className="font-medium">{label}
                        <select id={key} className={FIELD + ' mt-1.5'} value={form.data[key]} onChange={event => form.setData(key, event.target.value)}>
                            {Object.entries(choices).map(([value, name]) => <option key={value} value={value}>{name}</option>)}
                        </select>
                    </label>)}
            </div>
            <Field id="slug" label="Article address" required pattern="[a-z0-9]+(-[a-z0-9]+)*" maxLength={110}
                title="Use lowercase letters, numbers and single hyphens." placeholder="check-funnel-results"
                hint={'/learn/' + form.data.section + '/' + (form.data.slug || 'check-funnel-results')}
                value={form.data.slug} onChange={event => form.setData('slug', event.target.value)} />
            {form.data.section === 'service-faqs' && <p className="text-slate-600">
                Include the service scope, eligibility and approval requirements. The agent will draft six to eight buyer questions and answers.
            </p>}
            <Brief form={form} />
            <div className="w-fit"><button className={SUBMIT}>Generate first draft</button></div>
        </fieldset>
    </form>;
}

function CopyFields({ copy, set, minimum, service }) {
    const change = (index, column, value) => {
        const rows = [...copy.sections];
        rows[index] = [...rows[index]];
        rows[index][column] = value;
        set({ ...copy, sections: rows });
    };
    return <>
        <Field id="draft.title" label="Title" maxLength={105} required value={copy.title}
            onChange={event => set({ ...copy, title: event.target.value })} />
        <label className="block font-medium">Summary
            <textarea className={area} id="draft.summary" rows={3} required minLength={50} maxLength={230}
                value={copy.summary} onChange={event => set({ ...copy, summary: event.target.value })} />
            <span className="text-xs font-normal text-slate-600">50–230 characters · {copy.summary.length} entered</span>
        </label>
        {copy.sections.map(([heading, body], index) => <div key={index} className="space-y-3 border-t border-stone-200 pt-4">
            <div className="flex justify-between gap-3">
                <h3 className="font-semibold">{service ? 'FAQ' : minimum === 3 ? 'Step' : 'Section'} {index + 1}</h3>
                {copy.sections.length > minimum && <button type="button" className="text-red-800 underline"
                    aria-label={(service ? 'Remove question ' : 'Remove section ') + (index + 1)}
                    onClick={() => set({ ...copy, sections: copy.sections.filter((_, i) => i !== index) })}>Remove</button>}
            </div>
            <Field id={'draft.sections.' + index + '.0'} label={(service ? 'Question ' : 'Heading ') + (index + 1)}
                required maxLength={service ? 105 : 85} pattern={service ? '.+[?]' : undefined}
                title={service ? 'End the question with a question mark.' : undefined} value={heading}
                onChange={event => change(index, 0, event.target.value)} />
            <label className="block font-medium">{service ? 'Answer' : 'Paragraph'} {index + 1}
                <textarea id={'draft.sections.' + index + '.1'} rows={4} required minLength={20} maxLength={520} className={area}
                    value={body} onChange={event => change(index, 1, event.target.value)} />
            </label>
        </div>)}
        {copy.sections.length < 8 && <button className={secondary} type="button"
            onClick={() => set({ ...copy, sections: [...copy.sections, ['', '']] })}>{service ? 'Add question' : 'Add section'}</button>}
    </>;
}

function SeoCheck({ seo }) {
    if (!seo) return null;
    const count = seo.issues.length;
    return <details className="rounded-lg bg-stone-50 p-4">
        <summary className="cursor-pointer font-semibold">SEO Auditor · {seo.score}/100 · {count} {count === 1 ? 'check' : 'checks'} to review</summary>
        <p className="mt-2 text-slate-600">These checks cover the saved page text and markup. Check indexing and rankings separately. Short answers can score lower, so keep them concise when they answer the question.</p>
        {seo.issues.map(({ title, detail, recommendation }, index) => <div key={index} className="mt-3 border-t border-stone-200 pt-3">
            <h3 className="font-semibold">{title}</h3>
            <p className="text-slate-600">{detail}</p>
            <p className="mt-1">{recommendation}</p>
        </div>)}
    </details>;
}

function ReadCopy({ section, copy: { title, summary, sections } }) {
    return (
        <article className="space-y-5 border-y border-stone-200 py-5">
            <h3 className="text-2xl font-semibold">{title}</h3>
            <p className="text-base">{summary}</p>
            {sections.map(([heading, body], index) => <section key={index}>
                <h4 className="mb-1 text-lg font-semibold">{section === 'how-to' && (index + 1) + '. '}{heading}</h4>
                <p className="whitespace-pre-line leading-7">{body}</p>
            </section>)}
        </article>
    );
}

function PublishedVersion({ entry }) {
    if (!entry.published) return null;
    return <details>
        <summary className="cursor-pointer font-semibold text-brand-darker">Published version</summary>
        <ReadCopy section={entry.section} copy={entry.published} />
    </details>;
}

function Preview({ entry, publish, back, busy }) {
    return <div className={panel}>
        <h2 className="text-lg font-semibold">Review the saved draft</h2>
        <p>Confirm the facts, permissions and product limits. Approval makes this exact version public at {entry.url}.</p>
        {entry.section === 'service-faqs' && <p>Check each answer against the current service offering and official provider guidance. Confirm regional availability and any work that needs a separate quote.</p>}
        {!entry.live && <p>Publishing turns on automatic refresh. The agent can prepare private drafts when a review is due. You can turn this off under Maintenance. Every revision still needs approval.</p>}
        <SeoCheck seo={entry.seo} />
        <PublishedVersion entry={entry} />
        <ReadCopy section={entry.section} copy={entry.draft} />
        <div className="flex flex-wrap gap-3">
            <button className={secondary} disabled={busy} onClick={back}>Back to editing</button>
            <div><button disabled={busy} className={SUBMIT} onClick={publish}>Approve and publish</button></div>
        </div>
    </div>;
}

function ArticleEditor({ entry, sections, topics, errors }) {
    const service = entry.section === 'service-faqs';
    const minimum = service ? 6 : entry.section === 'how-to' ? 3 : 1;
    const original = entry.draft ?? entry.published ?? {
        title: '', summary: '', sections: Array.from({ length: minimum }, () => ['', '']),
    };
    const form = useForm({ brief: entry.brief ?? '', draft: original });
    const [preview, setPreview] = useState(false);
    useUnsavedWarning(form.isDirty);

    const { brief, draft } = form.data;
    const queued = entry.status === 'queued';
    const locked = form.processing || form.isDirty;
    const validBrief = (entry.published && !brief.trim()) || brief.trim().length >= 20;
    const canGenerate = !entry.draft && validBrief && JSON.stringify(original) === JSON.stringify(draft);

    function act(action) {
        if (form.processing || (form.isDirty && action !== 'save' && action !== 'generate')) return;
        if (action === 'generate' && !canGenerate) return;
        if (action === 'discard' && !window.confirm(entry.live
            ? 'Delete this draft and leave the public version unchanged? The next review will be due in 90 days.'
            : 'Delete this saved draft?')) return;
        if (action === 'withdraw' && !window.confirm('Remove this article from the public site and keep a private draft?')) return;
        form.transform(() => ({
            version: entry.version, action,
            ...(['save', 'generate'].includes(action) && { brief }),
            ...(action === 'save' && { draft }),
        }));
        form.post(route('admin.learn.update', entry.id));
    }

    return <div className="min-w-0 space-y-4">
        <FormErrorSummary errors={form.hasErrors ? form.errors : errors} />
        {!!entry.roles_changed && <p className="rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-950">
            An agent description has changed since the last review. Check the affected claims before approving this article.
        </p>}
        {Object.keys(entry.references || {}).length > 0 && <details className="rounded-xl border border-stone-200 bg-white px-5 py-4" open={entry.roles_changed}>
            <summary className="cursor-pointer font-semibold">Current agent descriptions</summary>
            {Object.entries(entry.references).map(([role, description]) => <p className="mt-3" key={role}><strong>{role}</strong> · {description}</p>)}
        </details>}
        {preview ? <Preview entry={entry} busy={locked} publish={() => act('publish')} back={() => setPreview(false)} />
            : <>
                <section className={panel}>
                    <div>
                        <p className="font-medium text-brand-darker">{sections[entry.section]} · {topics[entry.topic]}</p>
                        <h2 className="mt-1 text-2xl font-semibold tracking-tight">{entry.title || entry.slug}</h2>
                        <p className="mt-1 text-slate-600">{entry.live
                            ? <a href={entry.url} target="_blank" rel="noreferrer" className="underline">View public article</a>
                            : 'Private · ' + entry.url}
                            {entry.generated_at && ' · Generated ' + entry.generated_at}</p>
                    </div>
                    {queued ? <>
                        <p role="status">Draft requested. Refresh to check if it is ready. The public site stays unchanged.
                            {entry.auto_refresh && ' Cancelling also turns off automatic refresh.'}</p>
                        <div className="flex flex-wrap gap-3">
                            <button className={secondary} disabled={form.processing} onClick={() => router.reload({ only: ['entries', 'selected'] })}>Refresh status</button>
                            <button className={secondary} disabled={form.processing} onClick={() => act('cancel')}>Cancel generation</button>
                        </div>
                    </> : <>
                        {entry.status === 'failed' && <p role="alert" className="rounded-lg bg-amber-50 p-3 text-amber-900">
                            The agent could not generate a draft. Check the brief and retry or write the article below.
                        </p>}
                        {entry.draft && <>
                            <PublishedVersion entry={entry} />
                            <p>The saved draft is private. Check the facts and preview it before publishing.</p>
                            <div className="flex flex-wrap gap-3">
                                <div><button className={SUBMIT} disabled={locked} onClick={() => setPreview(true)}>Review for publication</button></div>
                                <button className={secondary} disabled={locked} onClick={() => act('discard')}>Discard draft</button>
                            </div>
                        </>}
                        {!form.isDirty && <SeoCheck seo={entry.seo} />}
                    </>}
                </section>

                {!queued && <form className={panel} onSubmit={event => { event.preventDefault(); act('save'); }}>
                    <fieldset disabled={form.processing} className="min-w-0 space-y-5">
                        <Brief form={form} optional={!!entry.published} />
                        {!entry.draft && <button type="button" disabled={!canGenerate} className={secondary}
                            onClick={() => act('generate')}>Generate draft</button>}
                        <div className="border-t border-stone-200 pt-4">
                            <h3 className="text-lg font-semibold">{entry.draft ? 'Edit private draft' : 'Write a draft'}</h3>
                            <p className="mt-1 text-slate-600">Keep each field to one paragraph without links or HTML. {service
                                ? 'Include 6–8 different questions. End each with a question mark and write 20–520 characters per answer.'
                                : `Include ${minimum}–8 ${minimum === 3 ? 'steps' : 'sections'} with 20–520 characters per paragraph.`}</p>
                        </div>
                        <CopyFields copy={draft} set={copy => form.setData('draft', copy)} minimum={minimum} service={service} />
                        <div className="flex flex-wrap items-center gap-3 border-t border-stone-200 pt-4">
                            <div><button className={SUBMIT} disabled={form.processing || (!form.isDirty && !!entry.draft)}>Save private draft</button></div>
                            {form.isDirty && <button type="button" className={secondary} onClick={() => form.resetAndClearErrors()}>Undo unsaved edits</button>}
                        </div>
                        {form.isDirty && <p role="status" className="text-amber-900">
                            {canGenerate ? 'Generate a draft with this brief or save your own draft.' : 'Save or undo your article edits before taking other actions.'}
                        </p>}
                    </fieldset>
                </form>}

                {entry.live && !queued && <section className={panel}>
                    <div>
                        <h3 className="text-lg font-semibold">Maintenance</h3>
                        {entry.review_due_at && <p className="mt-1">Review due {entry.review_due_at}</p>}
                        <p className="mt-1 text-slate-600">Automatic refresh can request a private draft when the 90-day review is due. An administrator still approves publication.</p>
                        {service && <p className="mt-1 text-slate-600">The agent keeps the published questions in order and revises the answers. Edit questions manually to change them.</p>}
                    </div>
                    <div className="flex flex-wrap gap-3">
                        <button className={secondary} disabled={locked} onClick={() => act('toggle')}>
                            {entry.auto_refresh ? 'Turn off automatic refresh' : 'Turn on automatic refresh'}
                        </button>
                        {!entry.draft && <>
                            <button className={secondary} disabled={locked} onClick={() => act('reviewed')}>Mark reviewed for 90 days</button>
                            <button className={secondary + ' text-red-800'} disabled={locked} onClick={() => act('withdraw')}>Withdraw article</button>
                        </>}
                    </div>
                </section>}
            </>}
    </div>;
}

export default function KnowledgeEditor({ entries, selected, sections, topics, monitor }) {
    const { flash, errors } = usePage().props;
    const error = flash?.error || (flash?.type === 'error' && flash.message);
    const message = flash?.success || flash?.message;

    return <AgentLayout>
        <Head title="Knowledge hub editor" />
        <div className="mb-7 flex flex-wrap items-center justify-between gap-3">
            <h1 className="text-3xl font-semibold tracking-tight">Knowledge hub editor</h1>
            <Link href={route('learn.index')} className={secondary}>Browse public hub</Link>
        </div>
        {error ? <p role="alert" className="mb-4 text-red-800">{typeof error === 'string' ? error : 'We could not complete this request. Refresh and check the saved version.'}</p>
            : typeof message === 'string' && <p role="status" className="mb-4 text-emerald-800">{message}</p>}
        {monitor && <KnowledgeSearchMonitor monitor={monitor} />}
        <div className="grid items-start gap-6 text-sm leading-6 [overflow-wrap:anywhere] lg:grid-cols-[18rem_minmax(0,1fr)]">
            <Library entries={entries} selected={selected} sections={sections} topics={topics} />
            {selected
                ? <ArticleEditor key={[selected.id, selected.version, selected.status].join('-')} entry={selected} sections={sections} topics={topics} errors={errors} />
                : <NewArticle sections={sections} topics={topics} />}
        </div>
    </AgentLayout>;
}
