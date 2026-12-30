import { Link, router, usePage } from '@inertiajs/react';
import TenantTheme from '@/Components/TenantTheme';
import { useTenant } from '@/hooks/useTenant';

export default function AgentLayout({ children, account = false, businessUuid }) {
    const { auth } = usePage().props;
    const user = auth?.user;
    const memberships = user?.customers ?? [];
    const business = memberships.find(({ uuid }) => uuid === businessUuid);
    const tenant = useTenant();

    return (
        <div className="flex min-h-screen flex-col bg-[#faf9f6] text-slate-950">
            <TenantTheme />
            <header className="border-b border-stone-200">
                <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-5 py-5 sm:px-10">
                    <Link href={route('landing')} className="flex items-center gap-2 text-2xl font-bold tracking-tight">
                        <svg aria-hidden="true" viewBox="0 0 32 32" className="h-8 w-8 text-brand-primary" fill="none" stroke="currentColor" strokeWidth="4">
                            <path d="M2 16h28M16 2v28M6 6l20 20M6 26 26 6" />
                        </svg>
                        {tenant.logo_text}
                    </Link>
                    {!account && <nav aria-label="Workspace navigation" className="flex flex-wrap items-center gap-4 text-sm font-semibold">
                        {user ? <>
                            {user.isAdmin && <Link href={route('admin.agents.index')}>Businesses</Link>}
                            {memberships.length === 1 && <Link href={route('agents.workspace', memberships[0].uuid)}>My agents</Link>}
                            {memberships.length > 1 && <select
                                aria-label="Switch business"
                                className="max-w-[12rem] truncate rounded-lg border-stone-300 text-sm"
                                value={business?.uuid ?? ''}
                                onChange={(event) => router.post(route('customers.switch', event.target.value))}
                            >
                                <option value="" disabled>My businesses</option>
                                {memberships.map(({ uuid, name }) => <option key={uuid} value={uuid}>{name}</option>)}
                            </select>}
                            <Link as="button" method="post" href={route('logout')} className="text-slate-600 hover:underline">Sign out</Link>
                        </> : <Link href={route('login')} className="hover:underline">Sign in</Link>}
                    </nav>}
                </div>
            </header>
            <main className="mx-auto flex w-full max-w-6xl flex-1 flex-col justify-center px-5 py-12 sm:px-10 sm:py-20">
                {children}
            </main>
            <footer className="mx-auto flex w-full max-w-6xl flex-wrap gap-5 px-5 py-6 text-sm text-slate-600 sm:px-10">
                <Link href={route('learn.index')} className="hover:underline">Knowledge hub</Link>
                <Link href={route('privacy')} className="hover:underline">Privacy</Link>
                <Link href={route('terms')} className="hover:underline">Terms</Link>
            </footer>
        </div>
    );
}
