import { useRef, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { ArrowRightIcon, ArrowUpRightIcon, Bars3Icon, ChevronDownIcon, XMarkIcon } from '@heroicons/react/24/outline';
import AgentWordmark from '@/Components/AgentWordmark';
import PageTitle from '@/Components/PageTitle';
import TenantTheme from '@/Components/TenantTheme';
import '@fontsource-variable/figtree';

export function Container({ children, className = '' }) {
    return <div className={'mx-auto w-full max-w-[1304px] px-5 sm:px-9 lg:px-14 ' + className}>{children}</div>;
}

export function Kicker({ children }) {
    return (
        <p className="flex items-center gap-2.5 text-xs font-bold uppercase tracking-[0.15em] text-stone-700">
            <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full bg-brand-primary" />
            {children}
        </p>
    );
}

export function BookLink({ slug, compact = false }) {
    return (
        <Link href={route('commercial.consultation', slug ? { service: slug } : {})}
            className={'inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-full font-bold transition-colors ' +
                (compact ? 'gap-2 bg-[#191c24] px-5 py-3 text-[15px] text-white hover:bg-stone-700' :
                    'gap-3 bg-[#ff632b] px-6 py-4 text-base text-[#15151a] hover:bg-[#ff814e]')}>
            Book a consultation <ArrowUpRightIcon aria-hidden="true" className="h-[18px] w-[18px]" strokeWidth={2.2} />
        </Link>
    );
}

export function TextLink({ href, children }) {
    return <Link href={href} className="group inline-flex items-center gap-2 py-2 font-bold hover:text-brand-darker">
        {children}<ArrowRightIcon aria-hidden="true" strokeWidth={2} className="h-5 w-5 transition-transform group-hover:translate-x-1" />
    </Link>;
}

function Navigation({ services, slug, user }) {
    const [menu, setMenu] = useState(null);
    const toggle = useRef(null);
    const mobileToggle = useRef(null);
    const links = (
        <>
            <Link className="py-3 hover:text-brand-darker" href={route('commercial.agents')}>Meet our agents</Link>
            <Link className="py-3 hover:text-brand-darker" href={route('learn.index')}>Knowledge Hub</Link>
        </>
    );
    const signIn = (
        <Link className="py-3 hover:text-brand-darker" href={route(user ? 'dashboard' : 'login')}>
            {user ? 'Client workspace' : 'Client sign in'}
        </Link>
    );

    return (
        <header className="relative z-20 border-b border-stone-200" onKeyDown={event => {
            if (event.key !== 'Escape' || !menu) return;
            (menu === 'mobile' ? mobileToggle : toggle).current?.focus();
            setMenu(null);
        }} onBlur={event => { if (!event.currentTarget.contains(event.relatedTarget)) setMenu(null); }}>
            <Container className="flex min-h-[76px] items-center justify-between gap-4 font-semibold lg:min-h-[86px]">
                <AgentWordmark />
                <nav aria-label="Main navigation" className="hidden items-center gap-7 text-[15px] lg:flex xl:gap-10">
                    <div className="relative" onBlur={event => { if (!event.currentTarget.contains(event.relatedTarget)) setMenu(null); }}>
                        <button type="button" ref={toggle} aria-expanded={menu === 'services'} aria-controls="service-menu"
                            className="flex items-center gap-1.5 py-3 hover:text-brand-darker"
                            onClick={() => setMenu(menu === 'services' ? null : 'services')}>
                            Services <ChevronDownIcon aria-hidden="true" className="h-4 w-4" strokeWidth={2} />
                        </button>
                        <div id="service-menu" hidden={menu !== 'services'} className="absolute -left-5 top-full w-72 rounded-2xl border border-stone-200 bg-white p-2 shadow-lg">
                            {services.map(service => (
                                <Link key={service.slug} href={service.url} className="block rounded-xl px-4 py-2.5 hover:bg-orange-50">{service.name}</Link>
                            ))}
                            <div className="mx-4 mt-2 border-t border-stone-200 py-1 text-brand-darker">
                                <TextLink href={route('commercial.services')}>All services</TextLink>
                            </div>
                        </div>
                    </div>
                    {links}
                </nav>
                <div className="hidden items-center gap-6 text-[15px] lg:flex">{signIn}<BookLink slug={slug} compact /></div>
                <button type="button" className="rounded-lg p-2 lg:hidden" aria-label="Navigation menu" aria-expanded={menu === 'mobile'}
                    aria-controls="mobile-menu" ref={mobileToggle} onClick={() => setMenu(menu === 'mobile' ? null : 'mobile')}>
                    {menu === 'mobile' ? <XMarkIcon className="h-7 w-7" /> : <Bars3Icon className="h-7 w-7" />}
                </button>
            </Container>
            {menu === 'mobile' && <nav id="mobile-menu" aria-label="Mobile navigation" className="absolute inset-x-0 top-full border-y border-stone-200 bg-white shadow-md lg:hidden">
                <Container className="flex flex-col items-start py-5 font-semibold">
                    <Link className="py-3" href={route('commercial.services')}>Services</Link>
                    {links}{signIn}
                    <div className="mt-3"><BookLink slug={slug} compact /></div>
                </Container>
            </nav>}
        </header>
    );
}

export default function Layout({ children, services, slug }) {
    const { auth } = usePage().props;
    return (
        <div style={{ fontFamily: "'Figtree Variable', sans-serif" }}
            className="flex min-h-screen flex-col bg-[#faf9f6] text-[#191c24] [&_a:focus-visible]:outline-offset-4 [&_button:focus-visible]:outline-offset-4">
            <TenantTheme />
            <PageTitle />
            <a href="#main" onClick={event => {
                event.preventDefault();
                document.getElementById('main').focus();
            }} className="sr-only focus:not-sr-only focus:p-3">Skip to content</a>
            <Navigation services={services} slug={slug} user={auth?.user} />
            <main id="main" tabIndex={-1} className="flex-1 outline-none">{children}</main>
            <footer className="border-t border-stone-200 bg-white">
                <Container className="grid gap-10 py-12 text-sm [&_nav_a:hover]:underline md:grid-cols-[1.15fr_1.35fr_auto]">
                    <div>
                        <AgentWordmark />
                        <p className="mt-4 max-w-60 leading-6 text-stone-600">Client workspaces are available by invitation only.</p>
                        <Link className="mt-2 inline-block font-bold underline underline-offset-4" href={route(auth?.user ? 'dashboard' : 'login')}>
                            {auth?.user ? 'Client workspace' : 'Client sign in'}
                        </Link>
                    </div>
                    <nav aria-label="Services">
                        <Link className="font-bold" href={route('commercial.services')}>Services</Link>
                        <ul className="mt-3 grid gap-x-4 gap-y-2.5 text-stone-600 sm:grid-cols-2 md:grid-cols-1 lg:grid-cols-2">
                            {services.map(service => <li key={service.slug}><Link href={service.url}>{service.name}</Link></li>)}
                        </ul>
                    </nav>
                    <nav className="flex flex-col items-start gap-2.5" aria-label="More links">
                        <Link className="font-bold" href={route('commercial.consultation', slug ? { service: slug } : {})}>Book a consultation</Link>
                        <Link href={route('commercial.agents')}>Meet our agents</Link>
                        <Link href={route('learn.index')}>Knowledge Hub</Link>
                        <Link href={route('privacy')}>Privacy policy</Link>
                        <Link href={route('terms')}>Terms of service</Link>
                    </nav>
                </Container>
            </footer>
        </div>
    );
}
