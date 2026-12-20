import { useSignupFunnel } from '@/hooks/useSignupFunnel';
import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import DemoResultsPanel, { hasUsableAd } from '@/Components/DemoResultsPanel';
import { ArrowRightIcon, CheckIcon, GlobeAltIcon } from '@heroicons/react/24/outline';
import SampleSearchAd from '@/Components/Marketing/SampleSearchAd';
import { brandTint, CTA_PRIMARY, CTA_SIZE_COMPACT } from '@/Components/Marketing/Hero';
import { trackConversion } from '@/utils/conversions';
import { fetchJson, HttpError } from '@/utils/http';

export const previewCta = { href: '#build-my-ads', label: 'Free ad preview' };

function previewFailureReason(error) {
    if (error.name === 'AbortError') return 'timeout';
    if (error instanceof TypeError) return 'network';
    if (error.status === 422 && error.body?.success !== false) return 'validation';
    if (error.status === 429) return 'rate_limited';
    return 'unavailable';
}

function websiteAddress(value) {
    if (!value || /[\r\n\t\\]/.test(value)) return null;

    try {
        const hasScheme = /^(?:https?:|[a-z][a-z\d+.-]*:\/\/)/i.test(value);
        const address = new URL(hasScheme ? value : 'https://' + value);
        const { hostname, username, password, protocol } = address;
        const hasPublicAddressFormat = hostname.replace(/\.$/, '').includes('.') || hostname.startsWith('[');
        const isWebAddress = protocol === 'https:' || protocol === 'http:';
        return isWebAddress && hasPublicAddressFormat && !username && !password ? address.href : null;
    } catch {
        return null;
    }
}

export default function WebsiteAdPreview({ content = {}, measureFunnel = false, onDraftChange }) {
    const [previousWebsite, setPreviousWebsite] = useState('');
    const [loading, setLoading] = useState(false);
    const [result, setResult] = useState(null);
    const [error, setError] = useState(null);
    const [recoveredFrom, setRecoveredFrom] = useState(null);
    const lastRejectedWebsite = useRef(null);
    const recordStage = useSignupFunnel(measureFunnel, {
        landing: true,
        homePreview: true,
        recoveredFrom,
        previewDisplayed: typeof result?.preview_token === 'string' && result.preview_token.trim().length > 0,
    });
    const demoRequest = useRef(null);
    const previewCard = useRef(null);
    const websiteInput = useRef(null);
    useEffect(() => {
        // On a direct ad visit the fragment arrives before React mounts its target.
        if (window.location.hash === previewCta.href) {
            previewCard.current?.scrollIntoView({ block: 'start' });
        }
    }, []);
    useEffect(() => () => {
        const pending = demoRequest.current;
        demoRequest.current = null;
        pending?.abort();
    }, []);
    useEffect(() => {
        if (result) {
            previewCard.current?.focus({ preventScroll: true });
            previewCard.current?.scrollIntoView?.({ block: 'start' });
        }
    }, [result]);
    useEffect(() => {
        if (error?.field) websiteInput.current?.focus();
    }, [error]);

    const rememberRejectedWebsite = (reason, address) => {
        const firstReason = lastRejectedWebsite.current?.reason ?? reason;
        lastRejectedWebsite.current = { reason: firstReason, address };
        recordStage('mobile_website_invalid', firstReason);
    };

    const handleDemoSubmit = async e => {
        e.preventDefault();
        if (demoRequest.current) return;
        recordStage('preview_started');
        // Read the field itself because browser autofill can update it without a change event.
        const value = websiteInput.current.value.trim();
        const website = websiteAddress(value);
        if (!website || website.length > 255) {
            let reason = 'website_format';
            let message = 'Enter a valid website address, like yourbusiness.com.';
            if (!value) {
                reason = 'website_empty';
                message = 'Enter your website address to get a preview.';
            } else if (website) {
                reason = 'website_too_long';
                message = 'This link is too long. Try entering just your domain, like yourbusiness.com.';
            }
            websiteInput.current.focus();
            recordStage('preview_failed', reason);
            rememberRejectedWebsite(reason, website || value);
            setError({ field: true, message });
            return;
        }
        const rejection = lastRejectedWebsite.current;
        const correctedFrom = rejection && rejection.address !== website ? rejection.reason : null;
        recordStage('preview_submitted');
        if (correctedFrom) recordStage('mobile_website_corrected', correctedFrom);
        const controller = new AbortController();
        demoRequest.current = controller;
        const timeout = setTimeout(() => controller.abort(), 180000);
        setError(null);
        setLoading(true);
        try {
            const data = await fetchJson('/api/demo/generate-full', {
                method: 'POST', signal: controller.signal,
                json: { url: website },
            });
            if (demoRequest.current !== controller) return;
            if (data?.success !== true || !data.url || !hasUsableAd(data.ad_copy)) {
                recordStage('preview_failed', 'unavailable');
                setError({ allowSignup: true, message: 'We could not create a complete ad from this page. Try the page that describes your product or service.' });
                return;
            }
            setRecoveredFrom(correctedFrom);
            setPreviousWebsite(value);
            setResult(data);
            onDraftChange?.(true);
            trackConversion('try_now');
        } catch (err) {
            if (demoRequest.current !== controller) return;
            const reason = previewFailureReason(err);
            recordStage('preview_failed', reason);
            if (reason === 'validation') rememberRejectedWebsite('website_rejected', website);
            const addressMessage = err instanceof HttpError ? err.body?.errors?.url?.[0] : null;
            const message = err.status === 429 ? 'Too many previews were requested. Please wait a minute and retry.'
                : addressMessage || (err.name === 'AbortError' ? 'The preview took longer than expected. Please retry.' : 'We could not finish your preview. Please retry.');
            setError({ message, allowSignup: true, field: reason === 'validation' });
        } finally {
            clearTimeout(timeout);
            if (demoRequest.current === controller) {
                demoRequest.current = null;
                setLoading(false);
            }
        }
    };

    if (result) return (
        <section id="build-my-ads" ref={previewCard} tabIndex={-1} aria-label="Your ad preview"
            className="scroll-mt-16 bg-white px-4 py-8 focus:outline-none sm:px-6 lg:px-8"
            style={{ backgroundImage: `linear-gradient(to bottom, ${brandTint(7)}, #fff)` }}>
            <DemoResultsPanel
                result={result}
                onRestart={() => {
                    lastRejectedWebsite.current = null;
                    setRecoveredFrom(null);
                    setResult(null);
                    onDraftChange?.(false);
                    requestAnimationFrame(() => websiteInput.current?.select());
                }}
                onSaveClick={() => recordStage('save_clicked')}
            />
        </section>
    );

    return (
        <section className="overflow-hidden border-b border-gray-200 bg-white"
            style={{ backgroundImage: `radial-gradient(ellipse at 82% 55%, ${brandTint(18)}, transparent 56%), linear-gradient(to bottom, white, ${brandTint(3)})` }}>
            <div className="mx-auto grid max-w-7xl items-center gap-8 px-4 py-8 sm:gap-10 sm:px-6 sm:py-16 lg:grid-cols-[1.08fr_1fr] lg:gap-14 lg:px-8 lg:py-20">
                <div ref={previewCard} id="build-my-ads" className="mx-auto w-full max-w-xl scroll-mt-20 lg:ml-0">
                    <p className="flex items-center gap-3 text-xs font-bold uppercase tracking-[0.12em] text-brand-darker sm:text-sm">
                        <span className="h-0.5 w-7 shrink-0 bg-brand-primary" aria-hidden="true" />
                        {content.eyebrow}
                    </p>
                    <h1 className="mt-5 max-w-[8.5em] text-balance text-[clamp(2.25rem,11.4vw,4.5rem)] font-extrabold leading-[1.03] tracking-[-0.05em] text-gray-900 lg:text-[clamp(3.5rem,5.6vw,4.5rem)]">
                        {content.headline}
                    </h1>
                    <div className="mt-5">
                        <p className="max-w-lg text-base leading-relaxed text-gray-600 sm:text-lg">{content.intro}</p>
                        <form aria-label={previewCta.label} aria-describedby="preview-note" aria-busy={loading} noValidate onSubmit={handleDemoSubmit}
                            className="mt-5 flex flex-col gap-2 sm:mt-7 sm:flex-row sm:rounded-xl sm:border sm:border-gray-300 sm:bg-white sm:p-1.5 sm:shadow-md sm:shadow-gray-900/5 sm:focus-within:border-brand-dark sm:focus-within:ring-1 sm:focus-within:ring-brand-dark">
                            <label htmlFor="demo-url" className="relative flex min-w-0 flex-1 items-center">
                                <span className="sr-only">Your website URL</span>
                                <GlobeAltIcon className="pointer-events-none absolute left-3 h-5 w-5 text-gray-500" aria-hidden="true" />
                                <input
                                    ref={websiteInput}
                                    autoComplete="url" autoCapitalize="none" spellCheck={false} inputMode="url" enterKeyHint="go"
                                    id="demo-url" name="url" type="text" required defaultValue={previousWebsite}
                                    onChange={() => {
                                        setError(null);
                                        recordStage('preview_started');
                                    }}
                                    aria-invalid={error?.field || undefined}
                                    aria-describedby={error?.field ? 'demo-url-error demo-url-hint' : 'demo-url-hint'}
                                    placeholder="yourbusiness.com"
                                    className={`w-full min-w-0 rounded-lg py-3 pl-10 text-base text-gray-900 placeholder:text-gray-500 focus:border-brand-dark focus:ring-brand-dark sm:border-0 sm:focus:ring-0 ${error?.field ? 'border-red-600 bg-red-50' : 'border-gray-300'}`}
                                    disabled={loading}
                                />
                            </label>
                            <button type="submit" disabled={loading}
                                className={`${CTA_PRIMARY} ${CTA_SIZE_COMPACT} whitespace-nowrap disabled:cursor-wait disabled:bg-gray-200 disabled:text-gray-700`}>
                                {loading ? 'Building your preview…' : 'Get my free preview'}
                                {!loading && <ArrowRightIcon className="h-4 w-4" aria-hidden="true" />}
                            </button>
                        </form>
                        {error?.field && <p id="demo-url-error" role="alert" className="mt-2 text-sm text-red-700">{error.message}</p>}
                        {error && !error.field && <p role="alert" className="mt-2 text-sm text-red-700">{error.message}</p>}
                        <p id="demo-url-hint" className="mt-2 text-sm text-gray-600">Paste a link or enter a domain.</p>
                        {loading && (
                            <p role="status" className="mt-3 text-sm font-medium text-brand-darker">Reading your site and preparing an ad preview. This can take a few minutes.</p>
                        )}
                        <p id="preview-note" className="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm text-gray-600">
                            {['No signup required', 'No credit card'].map(note => (
                                <span key={note} className="inline-flex items-center gap-1.5">
                                    <CheckIcon className="h-4 w-4 text-brand-dark" strokeWidth={2.5} aria-hidden="true" /> {note}
                                </span>
                            ))}
                        </p>
                        {error?.allowSignup && (
                            <Link href="/register" className="mt-1 inline-block py-3 text-sm font-medium text-brand-darker underline underline-offset-2">
                                Create a free account without a preview
                            </Link>
                        )}
                    </div>
                    {content.managementPrice && (
                        <p className="mt-6 border-t border-gray-200 pt-4 text-sm leading-relaxed text-gray-600">
                            Optional Google Ads management costs <strong className="whitespace-nowrap font-semibold text-gray-900">{content.managementPrice}/month</strong>. Ad spend is separate.
                        </p>
                    )}
                </div>
                <SampleSearchAd />
            </div>
        </section>
    );
}
