import { useSignupFunnel } from '@/hooks/useSignupFunnel';
import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import DemoResultsPanel, { hasUsableAd } from '@/Components/DemoResultsPanel';
import Hero, { brandTint, CTA_PRIMARY, CTA_SIZE_COMPACT } from '@/Components/Marketing/Hero';
import { trackConversion } from '@/utils/conversions';
import { fetchJson, HttpError } from '@/utils/http';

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

export default function WebsiteAdPreview({ measureFunnel = false, ...hero }) {
    const [loading, setLoading] = useState(false);
    const [result, setResult] = useState(null);
    const [error, setError] = useState(null);
    const [recoveredFrom, setRecoveredFrom] = useState(null);
    const lastRejectedWebsite = useRef(null);
    const recordStage = useSignupFunnel(measureFunnel, {
        landing: true,
        recoveredFrom,
        previewDisplayed: typeof result?.preview_token === 'string' && result.preview_token.trim().length > 0,
    });
    const demoRequest = useRef(null);
    const previewCard = useRef(null);
    const websiteInput = useRef(null);
    useEffect(() => {
        // On a direct ad visit the fragment arrives before React mounts its target.
        if (window.location.hash === '#build-my-ads') {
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
                setError({ message: 'We could not create a complete ad from this page. Try the page that describes your product or service.' });
                return;
            }
            setRecoveredFrom(correctedFrom);
            setResult(data);
            trackConversion('try_now');
        } catch (err) {
            if (demoRequest.current !== controller) return;
            const reason = previewFailureReason(err);
            recordStage('preview_failed', reason);
            if (reason === 'validation') rememberRejectedWebsite('website_rejected', website);
            const addressMessage = err instanceof HttpError ? err.body?.errors?.url?.[0] : null;
            const message = err.status === 429 ? 'Too many previews were requested. Please wait a minute and retry.'
                : addressMessage || (err.name === 'AbortError' ? 'The preview took longer than expected. Please retry.' : 'We could not finish your preview. Please retry.');
            setError({ message, field: reason === 'validation' });
        } finally {
            clearTimeout(timeout);
            if (demoRequest.current === controller) {
                demoRequest.current = null;
                setLoading(false);
            }
        }
    };

    if (result) return (
        <section id="build-my-ads" ref={previewCard} tabIndex={-1} aria-label="Your ad preview" className="scroll-mt-20 bg-white px-4 py-10 sm:px-6 lg:px-8"
            style={{ backgroundImage: `linear-gradient(to bottom, ${brandTint(10)}, #fff)` }}>
            <DemoResultsPanel result={result} onSaveClick={() => recordStage('save_clicked')} />
        </section>
    );

    return (
        <Hero {...hero}>
            <div id="build-my-ads" ref={previewCard} className="scroll-mt-20 rounded-xl border border-gray-200 bg-white p-4 text-left shadow-lg">
                <p className="mb-3 text-sm text-gray-600">Enter your website to see a Google Search ad written for your business. You can save the draft after you read it.</p>
                <form aria-label="Preview my Google ad" aria-busy={loading} noValidate
                    onSubmit={handleDemoSubmit} className="flex flex-col gap-3">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                        <div className="min-w-0 flex-1">
                            <label htmlFor="demo-url" className="sr-only">Your website URL</label>
                            <input
                                ref={websiteInput}
                                autoComplete="url" autoCapitalize="none" spellCheck={false} inputMode="url" enterKeyHint="go"
                                id="demo-url"
                                name="url"
                                type="text"
                                required
                                onChange={() => {
                                    setError(null);
                                    recordStage('preview_started');
                                }}
                                aria-invalid={error?.field || undefined}
                                aria-describedby={error?.field ? 'demo-url-error demo-url-hint' : 'demo-url-hint'}
                                placeholder="yourbusiness.com"
                                className={`w-full rounded-md py-3 text-base shadow-sm focus:border-brand-dark focus:ring-brand-dark ${error?.field ? 'border-red-600' : 'border-gray-300'}`}
                                disabled={loading}
                            />
                            <p id="demo-url-hint" className="mt-1 text-sm text-gray-600">Paste a full link or enter a domain like yourbusiness.com.</p>
                            {error?.field && <p id="demo-url-error" role="alert" className="mt-1 text-sm text-red-700">{error.message}</p>}
                        </div>
                        <button
                            type="submit"
                            disabled={loading}
                            className={`${CTA_PRIMARY} ${CTA_SIZE_COMPACT} w-full whitespace-nowrap disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-600 sm:w-auto`}
                        >
                            {loading ? 'Building your preview…' : 'Preview my Google ad'}
                        </button>
                    </div>
                </form>
                {error && !error.field && <p role="alert" className="mt-2 text-sm text-red-700">{error.message}</p>}
                {loading && (
                    <div className="mt-4">
                        <p role="status" className="text-center text-sm font-medium text-brand-darker">Reading your site and preparing an ad preview. This can take a few minutes.</p>
                    </div>
                )}
                <Link href="/register" className="mt-4 inline-block text-sm font-medium text-brand-darker underline underline-offset-2">
                    Create a free account without a preview
                </Link>
            </div>
        </Hero>
    );
}
