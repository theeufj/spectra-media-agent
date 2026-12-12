import { isFunnelGuest, useSignupFunnel } from '@/hooks/useSignupFunnel';
import PublicMarketingResources from '@/Components/Marketing/PublicMarketingResources';
import PageTitle from '@/Components/PageTitle';
import Header from '@/Components/Header';
import Footer from '@/Components/Footer';
import Hero, { AD_PREVIEW_CTA } from '@/Components/Marketing/Hero';
import { FeatureSteps } from '@/Components/Marketing/FeatureGrid';
import { DocumentCheckIcon, AdjustmentsHorizontalIcon, ChartBarIcon } from '@heroicons/react/24/outline';

const panels = [
    {
        icon: DocumentCheckIcon,
        bullets: ['Check the offer and service area', 'Choose the page visitors should land on'],
        panel: { title: 'Business profile', detail: 'Your website, offer and customers' },
    },
    {
        icon: AdjustmentsHorizontalIcon,
        bullets: ['Approve the campaign before launch', 'Review the monthly management fee and separate media budget'],
        panel: { title: 'Launch approval', detail: 'Your ads, destination, budget and conversion action' },
    },
    {
        icon: ChartBarIcon,
        bullets: ['Review changes and their reasons', 'Follow up on billing, consent or website actions that need your help'],
        panel: { title: 'Campaign report', detail: 'Spend, conversions and campaign activity' },
    },
];

export default function HowItWorks({ tenant, auth, publicContent }) {
    useSignupFunnel(isFunnelGuest(tenant, auth), { landing: true });
    const steps = publicContent.sections.map((step, index) => ({ ...step, ...panels[index] }));
    return (
        <>
            <PageTitle />
            <div className="min-h-screen bg-white">
                <Header auth={auth} guestCta={AD_PREVIEW_CTA} />
                <main>
                    <Hero eyebrow={publicContent.eyebrow} headline={publicContent.headline} sub={publicContent.intro} />
                    <FeatureSteps items={steps} cta={AD_PREVIEW_CTA} note="No credit card required" />
                    <PublicMarketingResources content={{ ...publicContent, sections: [] }} />
                </main>
                <Footer guestCta={AD_PREVIEW_CTA} />
            </div>
        </>
    );
}
