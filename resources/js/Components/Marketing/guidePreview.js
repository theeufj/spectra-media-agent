import { AD_PREVIEW_CTA } from '@/Components/Marketing/Hero';

const preview = {
    primaryCta: { ...AD_PREVIEW_CTA, label: 'Preview my ads' },
    title: 'What would your Google ad look like?',
    body: 'Enter your website for a free draft. Create an account only if you want to save it.',
    note: 'Free with your website. No signup or credit card.',
};

export function guidePreview(tenant) {
    return tenant?.key === 'sitetospend' ? preview : null;
}
