import { Head, Link, useForm, usePage, usePoll } from '@inertiajs/react';
import { ArrowLeftIcon, ChatBubbleLeftRightIcon, PaintBrushIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { BUTTON, CHECKBOX, Errors, LINK, NOTICE, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';
import { SUBMIT } from '@/Components/Forms';

const CARD = 'grid min-w-0 gap-5 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:grid-cols-[minmax(12rem,2fr)_minmax(0,3fr)] sm:gap-8 sm:p-7';
const HINT = 'text-sm leading-6 text-slate-600';
const verdicts = {
    pending: ['Waiting for feedback', 'bg-slate-100 text-slate-700'],
    recommended: ['Recommended', 'bg-emerald-50 text-emerald-900'],
    changes_requested: ['Changes requested', 'bg-amber-50 text-amber-900'],
};

function Preview({ src }) {
    return <img className="max-h-96 w-full rounded-xl bg-stone-50 object-contain" src={src} alt="Creative draft for review" loading="lazy" />;
}

function Share({ composer, indexUrl }) {
    const form = useForm({ asset: composer.uuid, caption: composer.caption, reviewers: [] });
    const { reviewers, caption } = form.data;
    return <form className={CARD} onSubmit={(event) => { event.preventDefault(); form.post(composer.url); }}>
        <Preview src={composer.preview} />
        <div className="min-w-0 space-y-4">
            <div>
                <h2 className="text-xl font-semibold">Share for review</h2>
                <p className={HINT}>Each person gets this preview and caption in their workspace. Your connected Creative Studio apps can read the caption and feedback. Nothing is published.</p>
            </div>
            <label className="block text-sm font-semibold">Caption (optional)
                <textarea className={TEXTAREA + ' font-normal'} rows={4} maxLength={2200} value={caption} onChange={(e) => form.setData('caption', e.target.value)} />
            </label>
            {composer.copy.length > 0 && <details className="space-y-2">
                <summary className={LINK + ' cursor-pointer'}>Use copy from Ad Creative Producer</summary>
                {composer.copy.map((line, i) => <button key={i} className="block w-full rounded-lg bg-stone-50 p-3 text-left text-sm hover:bg-stone-100"
                    type="button" onClick={() => form.setData('caption', line)}>{line}</button>)}
            </details>}
            <fieldset>
                <legend className="mb-2 text-sm font-semibold">Choose reviewers</legend>
                {composer.reviewers.map(({ uuid, name, email }) => <label key={uuid} className="flex cursor-pointer items-center gap-3 border-t border-stone-100 py-2 text-sm">
                    <input type="checkbox" className={CHECKBOX + ' shrink-0'} checked={reviewers.includes(uuid)}
                        onChange={(e) => form.setData('reviewers', e.target.checked ? [...reviewers, uuid] : reviewers.filter((id) => id !== uuid))} />
                    <span className="min-w-0 break-words font-medium">{name}<span className="block font-normal text-slate-600">{email}</span></span>
                </label>)}
                {!composer.reviewers.length && <p className={HINT}>Ask your SiteToSpend administrator to invite someone as a workspace member. Members can also read workspace reports.</p>}
            </fieldset>
            <Errors errors={form.errors} />
            <div className="flex flex-wrap items-center gap-4">
                <button className={SUBMIT} disabled={!reviewers.length || form.processing}>Share for review</button>
                <Link className={LINK} href={indexUrl}>Cancel</Link>
            </div>
        </div>
    </form>;
}

function Feedback({ review }) {
    const form = useForm({ status: '', comment: '' });
    const required = form.data.status === 'changes_requested';
    return <form className="space-y-3" onSubmit={(event) => { event.preventDefault(); form.post(review.feedbackUrl); }}>
        <fieldset className="flex flex-wrap gap-4 text-sm">
            <legend className="mb-2 font-semibold">Your recommendation</legend>
            {['recommended', 'changes_requested'].map((status) => <label className="flex cursor-pointer items-center gap-2" key={status}>
                <input type="radio" name="status" className="text-brand-dark focus:ring-brand-dark" required checked={form.data.status === status}
                    onChange={() => form.setData('status', status)} />{status === 'recommended' ? 'Recommend' : 'Request changes'}
            </label>)}
        </fieldset>
        <label className="block text-sm font-medium">{required ? 'What should change?' : 'Comments (optional)'}
            <textarea rows={3} className={TEXTAREA} maxLength={1500} required={required} value={form.data.comment} onChange={(e) => form.setData('comment', e.target.value)} />
        </label>
        <p className={HINT}>The business owner can share your feedback on this draft with their connected AI apps. You can send feedback once per review.</p>
        <Errors errors={form.errors} />
        <button className={SUBMIT} disabled={form.processing || !form.data.status}>Send feedback</button>
    </form>;
}

function Revision({ review }) {
    const form = useForm({ prompt: '' });
    const { revision } = review;
    if (review.revisionShared) return <p className={HINT}>A newer version has been shared with this reviewer.</p>;
    if (revision?.url) return <div className="space-y-2">
        <p className={HINT}>Your new version is private. Choose who can review it.</p>
        <Link href={revision.url} className={BUTTON}>Review and share revision</Link>
    </div>;
    if (revision && revision.status !== 'failed') return <p role="status" className={HINT}>Creating a private revision…</p>;
    return <details className="space-y-3">
        <summary className={LINK + ' cursor-pointer'}>{revision ? 'Revision failed · Try again' : 'Create a private revision'}</summary>
        <form className="space-y-3" onSubmit={(event) => { event.preventDefault(); form.post(review.reviseUrl); }}>
            <label className="block text-sm font-medium">How should Ad Creative Producer change the image?
                <textarea className={TEXTAREA} rows={3} required minLength={5} maxLength={2500} value={form.data.prompt}
                    onChange={(e) => form.setData('prompt', e.target.value)} />
            </label>
            <p className={HINT}>Uses one Studio image attempt. {NOTICE} Reviewers only see the new version if you share it.</p>
            <Errors errors={form.errors} />
            <button className={BUTTON} disabled={form.processing}>Generate private revision</button>
        </form>
    </details>;
}

function Review({ review }) {
    const revoke = useForm({});
    const [label, style] = verdicts[review.status];
    return <article className={CARD}>
        <Preview src={review.preview} />
        <div className="min-w-0 space-y-4 break-words">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-semibold">{review.sent ? 'Shared with ' : 'From '}{review.person}</h2>
                <span className={'rounded-full px-3 py-1 text-xs font-semibold ' + style}>{label}</span>
            </div>
            <p className={HINT}>Version {review.version} · <time dateTime={review.sharedAt}>{new Date(review.sharedAt).toLocaleString()}</time></p>
            {review.caption && <p className="whitespace-pre-wrap">{review.caption}</p>}
            {review.comment && <blockquote className="whitespace-pre-wrap rounded-xl bg-stone-50 p-4 text-sm leading-6"><strong className="block">{review.sent ? 'Reviewer feedback' : 'Your feedback'}</strong>{review.comment}</blockquote>}
            {!review.sent && review.status === 'pending' && <Feedback review={review} />}
            {review.sent && review.status === 'changes_requested' && <Revision review={review} />}
            {review.sent && <div className="border-t border-stone-200 pt-3">
                <Errors errors={revoke.errors} />
                <button className={LINK} disabled={revoke.processing} onClick={() => {
                    if (window.confirm('Stop sharing this version with this reviewer? Their feedback will leave both inboxes. Connected AI apps may retain information they already received.')) revoke.delete(review.revokeUrl);
                }}>Stop sharing this version</button>
            </div>}
        </div>
    </article>;
}

function RevisionUpdates() {
    usePoll(4000, { only: ['reviews'] });
    return null;
}

export default function CreativeReviews({ business, workspaceUrl, studioUrl, indexUrl, composer, reviews }) {
    const { flash = {} } = usePage().props;
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Creative Review · ' + business.name} />
        <div className="mx-auto max-w-5xl space-y-6">
            <header className="flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    <Link href={workspaceUrl} className={LINK + ' inline-flex max-w-full items-center gap-2'}>
                        <ArrowLeftIcon className="h-4 w-4 shrink-0" /><span className="truncate">{business.name}</span>
                    </Link>
                    <h1 className="my-2 text-3xl font-semibold tracking-tight sm:text-4xl">Creative Review</h1>
                    <p className={HINT}>Feedback applies to one version. Recommendations never approve spending or publishing.</p>
                </div>
                {studioUrl && <Link href={studioUrl} className={BUTTON}><PaintBrushIcon className="h-4 w-4" />Creative Studio</Link>}
            </header>
            {flash.success && <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">{flash.success}</p>}
            {composer ? <Share key={composer.uuid} composer={composer} indexUrl={indexUrl} /> : <>
                {reviews.some((r) => ['queued', 'running'].includes(r.revision?.status)) && <RevisionUpdates />}
                {reviews.map((review) => <Review key={review.uuid} review={review} />)}
                {!reviews.length && <div className="rounded-2xl border border-dashed border-stone-300 bg-white p-10 text-center">
                    <ChatBubbleLeftRightIcon className="mx-auto mb-3 h-7 w-7" />
                    <h2 className="font-semibold">No shared drafts yet</h2>
                    <p className={HINT}>{studioUrl ? 'Select a finished image in Creative Studio and choose Share for review.' : 'Drafts shared with you will appear here.'}</p>
                </div>}
            </>}
        </div>
    </AgentLayout>;
}
