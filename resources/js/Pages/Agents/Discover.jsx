import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRightIcon, LockClosedIcon } from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';

export default function Discover() {
    const user = usePage().props.auth?.user;
    const hasAccess = user?.isAdmin || user?.customers?.length > 0;
    return (
        <AgentLayout>
            <Head title="Agent workspace" />
            <section className="mx-auto max-w-2xl text-center">
                <span className="inline-flex items-center gap-2 rounded-full border border-stone-200 bg-white px-4 py-2 text-sm font-medium text-brand-darker">
                    <LockClosedIcon className="h-4 w-4" /> Invitation only
                </span>
                <h1 className="mt-6 text-5xl font-semibold leading-tight tracking-tight sm:text-6xl">Your agent workspace</h1>
                <p className="mx-auto mt-5 max-w-lg text-lg leading-8 text-slate-600">
                    {hasAccess ? 'Review findings, check progress and respond to requests.' :
                        'Your Site to Spend contact will set up your agents and email you a private invitation. Open that link to get started.'}
                </p>
                {(!user || hasAccess) && <Link href={route(user?.isAdmin ? 'admin.agents.index' : user ? 'dashboard' : 'login')}
                    className="mt-8 inline-flex items-center gap-4 rounded-xl bg-brand-dark px-6 py-4 font-semibold text-white hover:bg-brand-darker">
                    {user ? 'Open workspace' : 'Sign in'} <ArrowRightIcon className="h-5 w-5" />
                </Link>}
            </section>
        </AgentLayout>
    );
}
