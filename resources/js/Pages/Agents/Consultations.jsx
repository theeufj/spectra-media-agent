import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeftIcon, EnvelopeIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';

const date = value => new Date(value).toLocaleString('en-AU', { dateStyle: 'medium', timeStyle: 'short' });
const link = 'font-semibold text-brand-darker hover:underline';

function Enquiry({ enquiry }) {
    const { post, processing } = useForm({});

    return <article className="space-y-5 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm [overflow-wrap:anywhere] sm:p-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 className="text-xl font-semibold">{enquiry.business}</h2>
                <p className="mt-1 text-sm text-slate-600">{enquiry.name}</p>
                <a href={`mailto:${encodeURIComponent(enquiry.email).replace('%40', '@')}`} className={`mt-2 inline-flex items-center gap-2 text-sm ${link}`}>
                    <EnvelopeIcon aria-hidden="true" className="h-4 w-4 shrink-0" /> {enquiry.email}
                </a>
            </div>
            <p className="text-sm text-slate-600">Received {date(enquiry.created_at)}</p>
        </div>
        <dl className="space-y-3 text-sm">
            <div>
                <dt className="font-semibold">Service</dt>
                <dd className="text-slate-700">{enquiry.service || 'General enquiry'}</dd>
            </div>
            {enquiry.preferred_time && <div>
                <dt className="font-semibold">Preferred time</dt>
                <dd className="text-slate-700">{enquiry.preferred_time}</dd>
            </div>}
            <div>
                <dt className="font-semibold">Message</dt>
                <dd className="whitespace-pre-wrap leading-6 text-slate-700">{enquiry.message}</dd>
            </div>
        </dl>
        {enquiry.contacted_at
            ? <p className="text-sm font-medium text-emerald-800">Marked as contacted {date(enquiry.contacted_at)}</p>
            : <button type="button" disabled={processing}
                className="min-h-11 rounded-lg border border-stone-300 px-4 text-sm font-semibold hover:bg-stone-50 disabled:opacity-50"
                onClick={() => post(route('admin.agents.consultations.contacted', enquiry.id), { preserveScroll: true })}>
                {processing ? 'Saving…' : 'Mark as contacted'}
            </button>}
    </article>;
}

export default function Consultations({ requests, status, previous, next, flash }) {
    return <AgentLayout>
        <Head title="Consultation requests" />
        <div className="mx-auto w-full max-w-3xl space-y-6">
            <Link className={`inline-flex items-center gap-2 text-sm ${link}`} href={route('admin.agents.index')}>
                <ArrowLeftIcon aria-hidden="true" className="h-4 w-4" /> Businesses
            </Link>
            <div>
                <h1 className="text-3xl font-semibold tracking-tight sm:text-4xl">Consultation requests</h1>
                <p className="mt-2 text-slate-600">Reply by email to agree on a time, then mark the request as contacted. This only updates the inbox.</p>
            </div>
            <nav aria-label="Request status" className="flex gap-4 border-b border-stone-200">
                {['pending', 'contacted'].map(key => <Link key={key}
                    href={route('admin.agents.consultations.index', { status: key })}
                    aria-current={status === key ? 'page' : undefined}
                    className={`border-b-2 py-3 text-sm font-semibold ${status === key ? 'border-brand-dark text-brand-darker' : 'border-transparent text-slate-600 hover:text-slate-950'}`}>
                    {key === 'pending' ? 'Needs a reply' : 'Contacted'}
                </Link>)}
            </nav>
            {flash?.success && <p role="status" className="text-sm text-emerald-800">{flash.success}</p>}
            {requests.map(item => <Enquiry key={item.id} enquiry={item} />)}
            {requests.length === 0 && <p className="text-slate-600">
                {status === 'pending' ? 'No requests need a reply.' : 'No requests marked as contacted yet.'}
            </p>}
            {(previous || next) && <nav aria-label="More requests" className="flex items-center justify-between gap-4 text-sm">
                {previous && <Link className={link} href={previous}>Previous</Link>}
                {next && <Link className={`ml-auto ${link}`} href={next}>Next</Link>}
            </nav>}
        </div>
    </AgentLayout>;
}
