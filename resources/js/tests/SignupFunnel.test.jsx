import React from 'react';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import WebsiteAdPreview from '@/Components/Marketing/WebsiteAdPreview';
import MarketingService from '@/Pages/MarketingService';
import Register from '@/Pages/Auth/Register';
import Landing from '@/Pages/Landing';
import Pricing from '@/Pages/Pricing';
import HowItWorks from '@/Pages/HowItWorks';
import Features from '@/Pages/Features';
import About from '@/Pages/About';
import Guides from '@/Pages/Blog/Index';
import Guide from '@/Pages/Blog/Article';
import { initConversions } from '@/utils/conversions';
import { previewContactFor } from '@/utils/previewContact';

const { submit, oauth } = vi.hoisted(() => ({ submit: vi.fn(), oauth: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, onClick }) => <a href={href} onClick={e => { e.preventDefault(); onClick?.(e); }}>{children}</a>,
    router: { post: oauth },
    usePage: () => ({ props: {} }),
    useForm: initial => {
        const [data, update] = React.useState(initial);
        return {
            data, errors: {}, processing: false, reset: vi.fn(), post: submit,
            setData: (key, value) => update(current => ({ ...current, [key]: value })),
        };
    },
}));
vi.mock('@/Layouts/GuestLayout', () => ({ default: ({ children }) => <>{children}</> }));
vi.mock('@/Components/PageTitle', () => ({ default: () => null }));
vi.mock('@/Components/Header', () => ({ default: () => null }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));

const tenant = { key: 'sitetospend' };
const website = 'https://business.example/private-offer';
const completed = {
    success: true, url: website, preview_token: 'private-token',
    ad_copy: { headlines: ['Local roof inspections'], descriptions: ['Book a visit to check leaking tiles.'] },
};
let preview;
let events;

beforeEach(() => {
    vi.clearAllMocks();
    initConversions({});
    preview = vi.fn();
    events = [];
    vi.stubGlobal('gtag', vi.fn());
    vi.stubGlobal('fetch', vi.fn((path, options) => {
        if (path === '/api/demo/generate-full') return preview(JSON.parse(options.body));
        if (path === '/funnel/stages') {
            events.push(JSON.parse(options.body));
        }
        return Promise.resolve(new globalThis.Response(null, { status: 204 }));
    }));
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    window.history.replaceState(null, '', '/');
});

function fillPreview() {
    fireEvent.change(screen.getByLabelText('Your website URL'), { target: { value: website } });
    return screen.getByRole('form', { name: 'Free ad preview' });
}

describe('owned first-party signup funnel', () => {
    it('waits for a visible rendered landing, sends it once, and excludes unrelated service pages and tenants', () => {
        let state = 'hidden';
        vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => state);
        const service = slug => ({ slug, faqs: [], content: '', headline: 'Service' });
        const page = render(<MarketingService service={service('google-ads-setup')} tenant={tenant} />);
        page.rerender(<MarketingService service={service('google-ads-management')} tenant={{ key: 'another-site' }} />);
        page.rerender(<MarketingService service={service('google-ads-management')} tenant={tenant} />);
        expect(events).toEqual([]);
        state = 'visible';
        fireEvent(document, new Event('visibilitychange'));
        fireEvent(document, new Event('visibilitychange'));
        expect(events).toEqual([{ stage: 'landing_visible' }]);
    });

    it.each([
        ['home', Landing], ['pricing', Pricing], ['features', Features], ['how it works', HowItWorks],
        ['about', About], ['guide index', Guides], ['guide article', Guide], ['AI service', MarketingService],
    ])('recognizes a visible %s entry for flagship guests only', (name, Component) => {
        const props = { publicContent: { sections: [], links: [] }, article: { title: 'A guide', content: '' },
            service: { slug: 'ai-ads-management', faqs: [], content: '' } };
        const page = render(<Component {...props} tenant={{ key: 'realpropertyads' }} />);
        page.rerender(<Component {...props} tenant={tenant} auth={{ user: { id: 5 } }} />);
        expect(events).toEqual([]);
        page.rerender(<Component {...props} tenant={tenant} />);
        expect(events).toEqual([{ stage: name === 'home' ? 'home_preview_ready' : 'landing_visible' }]);
    });

    it('keeps hidden form events from confirming visibility', () => {
        vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
        render(<WebsiteAdPreview measureFunnel />);
        fillPreview();
        expect(events).toEqual([{ stage: 'preview_started' }]);
        expect(fetch.mock.calls.at(-1)[1].headers).not.toHaveProperty('X-Preview-Visible');
    });

    it('tracks only real preview interactions and visible results, keeping the website and contact details out of telemetry', async () => {
        let resolve;
        preview.mockImplementation(() => new Promise(r => { resolve = r; }));
        window.history.replaceState(null, '', '/?gclid=private-click');
        render(<WebsiteAdPreview measureFunnel />);
        expect(events).toEqual([{ stage: 'home_preview_ready' }]);
        const form = fillPreview();
        expect(fetch.mock.calls.at(-1)[1].headers['X-Preview-Visible']).toBe('1');
        fireEvent.submit(form);
        fireEvent.submit(form);
        expect(preview).toHaveBeenCalledTimes(1);
        expect(events).toEqual(['home_preview_ready', 'preview_started', 'preview_submitted'].map(stage => ({ stage })));
        let state = 'hidden';
        vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => state);
        await act(async () => resolve(new globalThis.Response(JSON.stringify(completed))));
        expect(screen.getByRole('region', { name: 'Your ad preview' })).toBeVisible();
        expect(events.some(event => event.stage === 'preview_succeeded')).toBe(false);
        state = 'visible';
        fireEvent(document, new Event('visibilitychange'));
        fireEvent(document, new Event('visibilitychange'));
        const save = screen.getByRole('link', { name: 'Save this ad draft' });
        expect(save.getAttribute('href')).toBe('/register?preview_token=private-token');
        expect(events).not.toContainEqual({ stage: 'save_clicked' });
        fireEvent.click(save);
        fireEvent.click(save);
        expect(events).toEqual(['home_preview_ready', 'preview_started', 'preview_submitted', 'preview_succeeded', 'save_clicked'].map(stage => ({ stage })));
        for (const [, options] of fetch.mock.calls.filter(([path]) => path === '/funnel/stages')) {
            expect(options).toMatchObject({ method: 'POST', keepalive: true, credentials: 'same-origin', referrerPolicy: 'no-referrer' });
        }
        expect(gtag).not.toHaveBeenCalled();
    });

    it('requests follow-up only after opt-in and prefills registration for the saved website without recounting the preview', async () => {
        const url = 'https://contact.example/quote';
        preview.mockResolvedValueOnce(globalThis.Response.json({ ...completed, url }));
        const page = render(<WebsiteAdPreview measureFunnel />);
        expect(screen.queryByRole('button', { name: 'Request a follow-up' })).toBeNull();
        fireEvent.change(screen.getByLabelText('Your website URL'), { target: { value: url } });
        fireEvent.submit(screen.getByRole('form', { name: 'Free ad preview' }));
        const request = await screen.findByRole('button', { name: 'Request a follow-up' });
        expect(preview).toHaveBeenCalledExactlyOnceWith({ url });
        expect(screen.queryByLabelText('Your email address')).toBeNull();
        fireEvent.click(request);
        const form = screen.getByRole('form', { name: 'Request a follow-up' });
        fireEvent.change(screen.getByLabelText('First name'), { target: { value: ' Jordan ' } });
        const email = screen.getByLabelText('Your email address');
        fireEvent.change(email, { target: { value: 'Jordan@example.test' } });
        expect(fetch.mock.calls.some(([path]) => path === '/api/demo/follow-up')).toBe(false);

        fetch.mockResolvedValueOnce(globalThis.Response.json({ errors: { email: ['Check your email address.'] } }, { status: 422 }));
        fireEvent.submit(form);
        expect(await screen.findByRole('alert')).toHaveTextContent('Check your email address.');
        expect(email).toHaveValue('Jordan@example.test');
        expect(previewContactFor(url)).toEqual({});
        fetch.mockResolvedValueOnce(globalThis.Response.json({ success: true }));
        fireEvent.submit(form);
        fireEvent.submit(form);
        expect(form).toHaveAttribute('aria-busy', 'true');
        expect(await screen.findByRole('status')).toHaveTextContent('Our team will follow up by email.');

        const requests = fetch.mock.calls.filter(([path]) => path === '/api/demo/follow-up');
        expect(requests).toHaveLength(2);
        for (const [, options] of requests) {
            expect(options.method).toBe('POST');
            expect(JSON.parse(options.body)).toEqual({ preview_token: 'private-token', first_name: 'Jordan', email: 'jordan@example.test' });
        }
        const conversions = fetch.mock.calls.filter(([path]) => path === '/spectra/conversion');
        expect(conversions.map(([, options]) => JSON.parse(options.body))).toEqual([{ event: 'try_now' }]);
        expect(events).toEqual(['home_preview_ready', 'preview_started', 'preview_submitted', 'preview_succeeded'].map(stage => ({ stage })));
        expect(screen.getByRole('link', { name: 'Save this ad draft' })).toHaveAttribute('href', '/register?preview_token=private-token');

        page.rerender(<Register tenant={tenant} previewUrl={url} previewReference="draft-reference" />);
        expect(screen.getByLabelText('Name')).toHaveValue('Jordan');
        expect(screen.getByLabelText('Email')).toHaveValue('jordan@example.test');
        expect(screen.getByRole('checkbox', { name: /hashed version/i })).not.toBeChecked();
        page.rerender(<Register key="unverified" tenant={tenant} previewUrl={url} />);
        expect(screen.getByLabelText('Email')).toHaveValue('');
        page.rerender(<Register key="unrelated" tenant={tenant} previewUrl={website} previewReference="other-reference" />);
        expect(screen.getByLabelText('Name')).toHaveValue('');
        expect(screen.getByLabelText('Email')).toHaveValue('');
    });

    it('excludes incomplete results and displays without a server-issued draft token', async () => {
        preview.mockResolvedValueOnce(new globalThis.Response(JSON.stringify({ ...completed, ad_copy: { headlines: ['One headline'] } })))
            .mockResolvedValueOnce(new globalThis.Response(JSON.stringify({ ...completed, preview_token: null })));
        render(<WebsiteAdPreview measureFunnel />);
        fireEvent.submit(fillPreview());
        await screen.findByRole('alert');
        expect(screen.queryByRole('button', { name: 'Request a follow-up' })).toBeNull();
        fireEvent.submit(fillPreview());
        const account = await screen.findByRole('link', { name: 'Create a free account' });
        expect(screen.queryByRole('button', { name: 'Request a follow-up' })).toBeNull();
        expect(events).not.toContainEqual({ stage: 'preview_succeeded' });
        fireEvent.click(account);
        expect(events).toContainEqual({ stage: 'signup_cta_clicked' });
        expect(events).not.toContainEqual({ stage: 'save_clicked' });
    });

    it('helps a visitor correct an empty or malformed address and preview a bare domain', async () => {
        preview.mockResolvedValue(new globalThis.Response(JSON.stringify(completed)));
        render(<WebsiteAdPreview measureFunnel />);
        const input = screen.getByLabelText('Your website URL');
        const button = screen.getByRole('button', { name: 'Get my free preview' });

        fireEvent.click(button);
        expect(screen.getByRole('alert')).toHaveTextContent('Enter your website address');
        expect(input).toHaveFocus();
        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input).toHaveAccessibleDescription(/Enter your website address/);

        fireEvent.change(input, { target: { value: 'not a website' } });
        expect(screen.queryByRole('alert')).toBeNull();
        fireEvent.click(button);
        expect(screen.getByRole('alert')).toHaveTextContent('Enter a valid website address');
        expect(preview).not.toHaveBeenCalled();
        expect(events).not.toContainEqual({ stage: 'preview_submitted' });

        fireEvent.change(input, { target: { value: ' business.example ' } });
        expect(input).not.toHaveAttribute('aria-invalid');
        expect(screen.queryByRole('alert')).toBeNull();
        fireEvent.click(button);
        expect(preview).toHaveBeenCalledExactlyOnceWith({ url: 'https://business.example/' });
        expect(await screen.findByRole('region', { name: 'Your ad preview' })).toBeVisible();
        expect(screen.getByRole('link', { name: 'Save this ad draft' })).toBeVisible();
        expect(events).toEqual([
            { stage: 'home_preview_ready' }, { stage: 'preview_started' }, { stage: 'preview_failed', reason: 'website_empty' },
            { stage: 'mobile_website_invalid', reason: 'website_empty' }, { stage: 'preview_failed', reason: 'website_format' },
            { stage: 'preview_submitted' }, { stage: 'mobile_website_corrected', reason: 'website_empty' },
            { stage: 'preview_succeeded' }, { stage: 'mobile_recovery_shown', reason: 'website_empty' },
        ]);
    });

    it.each([
        ['//business.example', 'https://business.example/'],
        ['https:/business.example/service', 'https://business.example/service'],
        ['business.example/my service', 'https://business.example/my%20service'],
        ['https://café.example/résumé', 'https://xn--caf-dma.example/r%C3%A9sum%C3%A9'],
    ])('submits the normalized address after a visitor replaces invalid text', async (inputValue, normalized) => {
        preview.mockResolvedValue(new globalThis.Response(JSON.stringify(completed)));
        render(<WebsiteAdPreview measureFunnel />);
        const input = screen.getByLabelText('Your website URL');
        const form = screen.getByRole('form', { name: 'Free ad preview' });

        fireEvent.change(input, { target: { value: 'not a website' } });
        fireEvent.submit(form);
        expect(screen.getByRole('alert')).toBeVisible();
        expect(preview).not.toHaveBeenCalled();

        fireEvent.change(input, { target: { value: inputValue } });
        fireEvent.submit(form);

        expect(preview).toHaveBeenCalledExactlyOnceWith({ url: normalized });
        expect(await screen.findByRole('link', { name: 'Save this ad draft' })).toBeVisible();
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('uses a silently autofilled address when the visitor retries the form', async () => {
        preview.mockResolvedValue(new globalThis.Response(JSON.stringify(completed)));
        render(<WebsiteAdPreview measureFunnel />);
        const input = screen.getByLabelText('Your website URL');
        const form = screen.getByRole('form', { name: 'Free ad preview' });

        fireEvent.submit(form);
        expect(input).toHaveFocus();
        input.value = website; // The visible value can change without a React change event.
        fireEvent.submit(form);

        expect(preview).toHaveBeenCalledExactlyOnceWith({ url: website });
        expect(await screen.findByRole('link', { name: 'Save this ad draft' })).toBeVisible();
    });

    it('suggests a bare domain for an overlong link without transmitting the invalid value', () => {
        render(<WebsiteAdPreview measureFunnel />);
        const input = screen.getByLabelText('Your website URL');
        const pasted = website + '?ref=' + 'a'.repeat(255);
        fireEvent.change(input, { target: { value: pasted } });
        fireEvent.submit(screen.getByRole('form', { name: 'Free ad preview' }));

        expect(screen.getByRole('alert')).toHaveTextContent('Try entering just your domain');
        expect(input).toHaveValue(pasted);
        expect(preview).not.toHaveBeenCalled();
        expect(events).toContainEqual({ stage: 'preview_failed', reason: 'website_too_long' });
    });

    it('counts a corrected server-rejected address only after the resulting draft is visible', async () => {
        let visibility = 'visible';
        vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility);
        preview.mockResolvedValueOnce(new globalThis.Response(
            '{"errors":{"url":["That address does not look like a reachable public website."]}}',
            { status: 422 },
        )).mockResolvedValueOnce(new globalThis.Response(JSON.stringify(completed)));
        render(<WebsiteAdPreview measureFunnel />);
        const input = screen.getByLabelText('Your website URL');
        const button = screen.getByRole('button', { name: 'Get my free preview' });

        fireEvent.change(input, { target: { value: 'typo.example' } });
        fireEvent.click(button);
        expect(await screen.findByRole('alert')).toHaveTextContent('reachable public website');
        expect(input).toBeEnabled();
        expect(input).toHaveFocus();
        expect(input).toHaveValue('typo.example');

        visibility = 'hidden';
        fireEvent.change(input, { target: { value: website } });
        expect(screen.queryByRole('alert')).toBeNull();
        fireEvent.click(button);
        expect(preview.mock.calls).toEqual([[{ url: 'https://typo.example/' }], [{ url: website }]]);
        expect(await screen.findByRole('region', { name: 'Your ad preview' })).toBeVisible();
        expect(events).toContainEqual({ stage: 'mobile_website_corrected', reason: 'website_rejected' });
        expect(events.some(event => event.stage === 'mobile_recovery_shown')).toBe(false);

        visibility = 'visible';
        fireEvent(document, new Event('visibilitychange'));
        expect(events).toContainEqual({ stage: 'preview_succeeded' });
        expect(events).toContainEqual({ stage: 'mobile_recovery_shown', reason: 'website_rejected' });
    });

    it('does not count a retry of the same rejected address as a correction', async () => {
        preview.mockResolvedValueOnce(new globalThis.Response(
            '{"errors":{"url":["Website could not be verified."]}}',
            { status: 422 },
        )).mockResolvedValueOnce(new globalThis.Response(JSON.stringify(completed)));
        render(<WebsiteAdPreview measureFunnel />);
        const form = fillPreview();

        fireEvent.submit(form);
        await screen.findByRole('alert');
        fireEvent.submit(form);
        expect(await screen.findByRole('region', { name: 'Your ad preview' })).toBeVisible();
        expect(events).toContainEqual({ stage: 'mobile_website_invalid', reason: 'website_rejected' });
        expect(events.some(event => ['mobile_website_corrected', 'mobile_recovery_shown'].includes(event.stage))).toBe(false);
    });

    it('records the pricing page signup link without requiring a preview', () => {
        render(<Pricing tenant={tenant} publicContent={{ sections: [], links: [] }} plans={[{
            id: 1, slug: 'starter', price_cents: 9900, is_active: true, billing_interval: 'month',
        }]} />);
        fireEvent.click(screen.getByRole('link', { name: 'Create your workspace' }));
        expect(events).toEqual([{ stage: 'landing_visible' }, { stage: 'signup_cta_clicked' }]);
    });

    it.each([
        [422, 'validation'], ['422-generation', 'unavailable'], [429, 'rate_limited'], [503, 'unavailable'], ['timeout', 'timeout'], ['offline', 'network'],
    ])('reports a bounded reason for %s and leaves the signup action available', async (failure, expected) => {
        if (failure === 'timeout') preview.mockRejectedValue(new globalThis.DOMException('Private detail', 'AbortError'));
        else if (failure === 'offline') preview.mockRejectedValue(new TypeError('Private network detail'));
        else if (failure === '422-generation') preview.mockResolvedValue(new globalThis.Response('{"success":false,"errors":{"url":["We could not finish the ad preview. Try again in a moment."]}}', { status: 422 }));
        else preview.mockResolvedValue(new globalThis.Response('{"errors":{"email":["Provided private value"]}}', { status: failure }));
        render(<WebsiteAdPreview measureFunnel />);
        fireEvent.submit(fillPreview());
        await screen.findByRole('alert');
        fireEvent.click(screen.getByRole('link', { name: 'Create a free account without a preview' }));
        expect(events).toContainEqual({ stage: 'preview_failed', reason: expected });
        expect(events).toContainEqual({ stage: 'signup_cta_clicked' });
        expect(events.some(e => e.stage === 'preview_succeeded')).toBe(false);
    });

    it('does not label leaving a pending preview as a service failure', async () => {
        let reject;
        preview.mockImplementation(() => new Promise((resolve, r) => { reject = r; }));
        const page = render(<WebsiteAdPreview measureFunnel />);
        fireEvent.submit(fillPreview());
        page.unmount();
        await act(async () => reject(new globalThis.DOMException('Aborted', 'AbortError')));
        expect(events.some(e => e.stage === 'preview_failed')).toBe(false);
    });

    it('can display the real preview when the diagnostics endpoint is unavailable', async () => {
        fetch.mockImplementation(path => {
            if (path === '/funnel/stages') return Promise.reject(new TypeError('Offline'));
            if (path === '/api/demo/generate-full') return Promise.resolve(new globalThis.Response(JSON.stringify(completed)));
            return Promise.resolve(new globalThis.Response(null, { status: 204 }));
        });
        render(<WebsiteAdPreview measureFunnel />);
        fireEvent.submit(fillPreview());
        expect(await screen.findByRole('region', { name: 'Your ad preview' })).toBeVisible();
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('leaves auditing password and Google submissions to their server endpoints without transmitting form values', () => {
        window.history.replaceState(null, '', '/register?demo_url=' + encodeURIComponent(website));
        render(<Register tenant={tenant} enabledPlatforms={[{ slug: 'google', name: 'Google' }]} />);
        expect(events).toEqual([{ stage: 'landing_visible' }]);
        fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Private name' } });
        fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'private@example.test' } });
        const consent = screen.getByRole('checkbox', { name: /hashed version/i });
        expect(consent).not.toBeChecked();
        fireEvent.click(consent);
        const form = screen.getByRole('button', { name: 'Create account' }).closest('form');
        fireEvent.invalid(screen.getByLabelText('Name'));
        fireEvent.submit(form);
        submit.mock.calls[0][1].onSuccess();
        fireEvent.click(screen.getByRole('button', { name: 'Sign up with Google' }));
        expect(oauth).toHaveBeenCalledOnce();
        expect(events).toEqual([
            { stage: 'landing_visible' }, { stage: 'signup_started' }, { stage: 'signup_failed', reason: 'validation' },
        ]);
        expect(gtag).not.toHaveBeenCalled();
    });
});
