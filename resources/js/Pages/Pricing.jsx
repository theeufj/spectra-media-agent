import { isFunnelGuest, useSignupFunnel } from '@/hooks/useSignupFunnel';
import { useEffect } from 'react';
import PageTitle from '@/Components/PageTitle';
import Header from '@/Components/Header';
import Footer from '@/Components/Footer';
import Hero, { AD_PREVIEW_CTA } from '@/Components/Marketing/Hero';
import GoogleManagementPlan, { ManagementBillingDetails } from '@/Components/Marketing/GoogleManagementPlan';
import FaqAccordion from '@/Components/Marketing/FaqAccordion';
import PublicMarketingResources from '@/Components/Marketing/PublicMarketingResources';
import { trackConversion } from '@/utils/conversions';

export default function Pricing({ tenant, auth, publicContent, plans = [], faqs = [], earlyExitFeeUsd, earlyExitMonths }) {
    useSignupFunnel(isFunnelGuest(tenant, auth), { landing: true });
    useEffect(() => { trackConversion('pricing_visit'); }, []);

    return (
        <>
            <PageTitle />
            <div className="min-h-screen bg-white">
                <Header auth={auth} guestCta={AD_PREVIEW_CTA} />
                <main>
                    <Hero eyebrow={publicContent.eyebrow} headline={publicContent.headline} sub={publicContent.intro} />
                    <GoogleManagementPlan plans={plans} onPricingPage signedIn={Boolean(auth?.user)} />
                    <ManagementBillingDetails earlyExitFeeUsd={earlyExitFeeUsd} earlyExitMonths={earlyExitMonths} monthlyPriceCents={plans.find(plan => plan.slug === 'starter')?.price_cents} />
                    {faqs.length > 0 && (
                        <section className="mx-auto max-w-3xl px-4 py-12 sm:px-6">
                            <h2 className="mb-6 text-2xl font-bold text-gray-900">Frequently asked questions</h2>
                            <FaqAccordion items={faqs} />
                        </section>
                    )}
                    <PublicMarketingResources content={publicContent} />
                </main>
                <Footer guestCta={AD_PREVIEW_CTA} />
            </div>
        </>
    );
}
