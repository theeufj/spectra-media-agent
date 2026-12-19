import { isFunnelGuest } from '@/hooks/useSignupFunnel';
import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { AdjustmentsHorizontalIcon, ChartBarIcon, MagnifyingGlassIcon } from '@heroicons/react/24/outline';
import PageTitle from '@/Components/PageTitle';
import Header from '@/Components/Header';
import Footer from '@/Components/Footer';
import WebsiteAdPreview, { previewCta } from '@/Components/Marketing/WebsiteAdPreview';
import { CTA_PRIMARY, CTA_SIZE_COMPACT } from '@/Components/Marketing/Hero';
import { PlanPrice } from '@/Components/Marketing/PricingTable';
import SampleCampaignReport from '@/Components/Marketing/SampleCampaignReport';
import FaqAccordion from '@/Components/Marketing/FaqAccordion';

const serviceIcons = [MagnifyingGlassIcon, AdjustmentsHorizontalIcon, ChartBarIcon];

function ManagementOverview({ sections, starter, showSignup }) {
    return (
        <section className="border-y border-gray-200 bg-gray-50">
            <div className="mx-auto grid max-w-6xl gap-8 px-4 py-12 sm:px-6 lg:grid-cols-[2fr_3fr] lg:gap-16 lg:px-8 lg:py-20">
                <div>
                    <h2 className="text-3xl font-bold tracking-tight text-gray-900 sm:text-4xl">What we manage</h2>
                    {starter && (
                        <>
                            <h3 className="mt-6 font-semibold text-gray-700">{starter.name}</h3>
                            <p className="mt-1 text-gray-900"><PlanPrice plan={starter} /></p>
                            <p className="mt-3 max-w-sm text-gray-600">One business. You choose your daily Google Ads budget and pay for ad spend separately.</p>
                            <Link href="/pricing" className="mt-5 inline-block py-2 font-semibold text-brand-darker underline underline-offset-4">
                                See pricing and billing details
                            </Link>
                        </>
                    )}
                    {showSignup && (
                        <p className="mt-3 text-sm text-gray-600">
                            Prefer to skip the preview?{' '}
                            <Link href="/register" className="inline-block py-2 font-medium text-brand-darker underline underline-offset-2">
                                Create a free account
                            </Link>
                        </p>
                    )}
                </div>
                <div className="space-y-7">
                    {sections.map(({ title, body }, index) => {
                        const Icon = serviceIcons[index];
                        return (
                            <div key={title} className="flex gap-4">
                                {Icon && <Icon aria-hidden="true" className="mt-0.5 h-6 w-6 shrink-0 text-brand-dark" />}
                                <div>
                                    <h3 className="text-xl font-bold text-gray-900">{title}</h3>
                                    <p className="mt-1 leading-relaxed text-gray-600">{body}</p>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
        </section>
    );
}

export default function Landing({ tenant, auth, publicContent, plans = [], faqs = [] }) {
    const [hasDraft, setHasDraft] = useState(false);
    const cta = hasDraft ? { ...previewCta, label: 'View my draft' } : previewCta;

    return (
        <>
            <PageTitle />
            <div className="min-h-screen bg-white">
                <Header auth={auth} guestCta={cta} />
                <main>
                    <WebsiteAdPreview content={publicContent} measureFunnel={isFunnelGuest(tenant, auth)} onDraftChange={setHasDraft} />
                    <SampleCampaignReport />
                    <ManagementOverview showSignup={!auth?.user && !hasDraft} sections={publicContent.sections} starter={plans.find(plan => plan.slug === 'starter')} />
                    <div className="mx-auto max-w-3xl px-4 py-12 sm:px-6 sm:py-16">
                        {faqs.length > 0 && (
                            <section>
                                <h2 className="mb-6 text-3xl font-bold tracking-tight text-gray-900">Questions before you start</h2>
                                <FaqAccordion items={faqs} />
                            </section>
                        )}
                        <nav aria-label="Product and campaign guides" className="mt-6 flex flex-wrap gap-x-5 gap-y-2 text-sm">
                            {publicContent.links.map(link => <Link key={link.href} href={link.href} className="py-1 font-semibold text-brand-darker hover:underline">{link.label}</Link>)}
                        </nav>
                    </div>
                    <div className="bg-brand-tint-10 px-4 py-10">
                        <div className="mx-auto flex max-w-5xl flex-col items-center justify-between gap-5 text-center sm:flex-row sm:text-left">
                            <h2 className="text-2xl font-bold tracking-tight text-gray-900 sm:text-3xl">{hasDraft ? 'Your Google ad draft is ready' : 'What would your Google ad look like?'}</h2>
                            <a href={cta.href} className={`${CTA_PRIMARY} ${CTA_SIZE_COMPACT} shrink-0`}>{cta.label}</a>
                        </div>
                    </div>
                </main>
                <Footer guestCta={cta} />
            </div>
        </>
    );
}
