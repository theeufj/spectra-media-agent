import { Link } from '@inertiajs/react';
import { ChevronRightIcon } from '@heroicons/react/24/outline';

const monthName = month => new Date(month + '-01T12:00:00Z').toLocaleDateString('en-AU', { month: 'short', year: 'numeric', timeZone: 'UTC' });
const style = 'inline-flex min-h-10 max-w-full items-center gap-1.5 rounded-lg border border-amber-200 bg-white px-3 py-2 text-left font-semibold text-slate-900 hover:border-brand-dark hover:text-brand-darker';

export default function OwnerReviews({ counts, hires, investigations, contentUrl, executionUrl, onRequest }) {
    const rows = [];
    if (counts.live && executionUrl) rows.push({ label: 'Live actions', count: counts.live, href: executionUrl });
    const addPosts = (group, label) => {
        if (!contentUrl) return;
        for (const [month, count] of Object.entries(group)) {
            rows.push({ label: label + ' · ' + monthName(month), count, href: contentUrl + '?month=' + month });
        }
    };
    addPosts(counts.posts, 'Post approvals');
    for (const hire of hires) {
        const pending = hire.items.filter(item => item.status === 'awaiting_approval' && (!item.deadline || Date.parse(item.deadline) > Date.now()));
        if (hire.status !== 'active' || !pending.length) continue;
        const first = pending.find(item => item.action === 'inspect') || pending[0];
        rows.push({ label: hire.name, count: pending.length, open: () => onRequest(hire.uuid, first.uuid) });
    }
    for (const brief of investigations) {
        if (!brief.owner_review_url) continue;
        const count = brief.priorities?.filter(item => item.follow_up?.status === 'awaiting_approval').length;
        if (count) rows.push({ label: 'Follow-ups · ' + brief.label, count, href: brief.owner_review_url });
    }
    addPosts(counts.drafts, 'Private drafts');
    if (!rows.length) return null;

    const controls = rows.map(({ label, count, href, open }) => {
        const text = <>
            <span className="rounded-md bg-amber-100 px-1.5 text-amber-950">{count}</span>{' '}
            <span className="min-w-0 break-words">{label}</span>
            <ChevronRightIcon aria-hidden="true" className="h-3.5 w-3.5 shrink-0" />
        </>;
        return href ? <Link className={style} key={href + label} href={href}>{text}</Link>
            : <button className={style} key={label} type="button" onClick={open}>{text}</button>;
    });
    return <section aria-label="For your review" className="mb-6 flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm">
        <h2 className="mx-1 font-semibold text-amber-950">For your review</h2>
        {controls.slice(0, 3)}
        {controls.length > 3 && <details className="group open:w-full">
            <summary className="cursor-pointer px-2 py-2 font-semibold text-brand-darker">
                <span className="group-open:hidden">{controls.length - 3} more</span><span className="hidden group-open:inline">Show less</span>
            </summary>
            <div className="mt-1 flex flex-wrap gap-2">{controls.slice(3)}</div>
        </details>}
    </section>;
}
