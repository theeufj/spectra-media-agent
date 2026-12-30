import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRightIcon, LockClosedIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import Home from '@/Components/Commercial/Home';

const tools = [
    ['Google Analytics', 'Review traffic and key events for one GA4 property.'],
    ['Google Search Console', 'Track clicks, impressions and search position for one site.'],
    ['Google Tag Manager', 'Check published tags and triggers in one container.'],
];

function GoogleConnections() {
    return (
        <section className="mx-auto w-full max-w-2xl rounded-2xl border border-stone-200 bg-white p-6 sm:p-8">
            <h2 className="text-xl font-semibold tracking-tight">Optional Google connections</h2>
            <p className="mt-2 leading-7 text-slate-600">
                Signing in with Google only confirms your identity. You can choose one resource per tool and share it
                with just the agents listed for that tool. Access is read-only and you can remove it at any time.
            </p>
            <dl className="mt-4 divide-y divide-stone-200">
                {tools.map(([name, purpose]) => <div key={name} className="grid gap-1 py-3 text-sm leading-6 last:pb-0 sm:grid-cols-[11rem_1fr] sm:gap-4">
                    <dt className="font-semibold">{name}</dt>
                    <dd className="text-slate-600">{purpose}</dd>
                </div>)}
            </dl>
        </section>
    );
}

export default function Discover({ commercial, ...props } = {}) {
    const user = usePage().props.auth?.user;
    if (commercial && !user) return <Home {...props}><GoogleConnections /></Home>;
    const business = user?.customers?.find(({ uuid }) => uuid === user.active_customer?.uuid) ?? user?.customers?.[0];
    const hasAccess = user?.isAdmin || !!business;
    return (
        <AgentLayout account={!user}>
            <Head title="Agent workspace" />
            <section className="mx-auto max-w-2xl text-center">
                <span className="inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-4 py-2 text-sm font-medium text-brand-darker">
                    <LockClosedIcon className="h-4 w-4" /> Invitation only
                </span>
                <h1 className="mt-6 text-5xl font-semibold leading-tight tracking-tight sm:text-6xl">Your agent workspace</h1>
                {!user && <p className="mx-auto mt-5 max-w-xl text-lg leading-8 text-slate-600">
                    SiteToSpend’s AI agents help businesses find SEO issues, check conversion tracking and review ad spend.
                    Read reports in your workspace or connect an AI app through MCP. Access is read-only by default. You can also allow the Marketing Manager to investigate questions.
                </p>}
                <p className={user ? 'mx-auto mt-5 max-w-lg text-lg leading-8 text-slate-600' : 'mt-4 text-sm text-slate-600'}>
                    {hasAccess ? 'Review findings, check progress and respond to requests.' :
                        'Open the invitation in your email to get started.'}
                </p>
                {(!user || hasAccess) && <div className="mt-8 flex flex-wrap items-center justify-center gap-6">
                    <Link href={user?.isAdmin ? route('admin.agents.index') : business ? route('agents.workspace', business.uuid) : route('login')}
                        className="inline-flex items-center gap-4 rounded-xl bg-brand-dark px-6 py-4 font-semibold text-white hover:bg-brand-darker">
                        {user?.isAdmin ? 'Manage businesses' : user ? 'Open workspace' : 'Sign in'} <ArrowRightIcon className="h-5 w-5" />
                    </Link>
                    <Link href={route('learn.index')} className="font-semibold text-brand-darker underline underline-offset-4">Explore the knowledge hub</Link>
                    {!user && <Link href={route('privacy')} className="font-semibold text-brand-darker underline underline-offset-4">Privacy policy</Link>}
                </div>}
            </section>
            {!user && <div className="mt-12"><GoogleConnections /></div>}
        </AgentLayout>
    );
}
