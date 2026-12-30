import { StrictMode } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router } from '@inertiajs/react';
import Consultation from '@/Pages/Commercial/Consultation';

vi.mock('@/Components/Commercial/Layout', () => ({
    default: ({ children }) => <main>{children}</main>,
    Container: ({ children }) => <div>{children}</div>,
    Kicker: ({ children }) => <p>{children}</p>,
}));
vi.mock('@inertiajs/react', async original => ({
    ...await original(),
    Link: ({ children, href }) => <a href={href}>{children}</a>,
    usePage: () => ({ props: { flash: { success: 'Unrelated notice' }, turnstileSiteKey: siteKey } }),
}));

let siteKey;
const widget = () => window.turnstile.render.mock.lastCall[1];
const verify = token => act(() => widget().callback(token));
const scripts = () => document.head.querySelectorAll('script[src^="https://challenges.cloudflare.com/turnstile/"]');

const service = { slug: 'paid-advertising', name: 'Paid advertising' };
const change = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const click = name => fireEvent.click(screen.getByRole('button', { name }));
const fill = () => {
    change('Your name', 'Jamie');
    change('Business name', 'Example Bikes');
    change('Email address', 'jamie@example.org');
    change(/What would you like/, 'Which ads bring in bookings?');
    if (siteKey) verify('token');
};

beforeEach(() => {
    siteKey = 'test';
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.stubGlobal('turnstile', { render: vi.fn().mockReturnValue('id'), remove: vi.fn() });
});
afterEach(() => {
    cleanup();
    scripts().forEach(script => script.remove());
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

it('prefills a service and confirms receipt only after the request is saved', async () => {
    render(<Consultation services={[service]} heading="Book a consultation" interest={service.slug} />);
    expect(screen.getByRole('combobox')).toHaveValue(service.slug);
    expect(screen.getByRole('link', { name: 'privacy policy' })).toHaveAttribute('href', '/__route__/privacy');
    fill();
    change(/Availability/, 'Thursday, Sydney time');
    click('Send request');
    expect(router.post).toHaveBeenCalledExactlyOnceWith('/__route__/consultations.store', {
        name: 'Jamie', email: 'jamie@example.org', business: 'Example Bikes', service: service.slug,
        message: 'Which ads bring in bookings?', preferred_time: 'Thursday, Sydney time', cf_turnstile_response: 'token',
    }, expect.anything());
    expect(screen.queryByRole('status')).toBeNull();
    await act(async () => { await router.post.mock.calls[0][2].onSuccess({ props: { errors: {} } }); });
    expect(screen.getByRole('status')).toHaveTextContent('We’ll email you to arrange a time');
    expect(screen.queryByRole('form')).toBeNull();
});

it('keeps the enquiry after invalid input but clears the single-use security token', async () => {
    render(<Consultation services={[service]} heading="Book a consultation" />);
    fill();
    click('Send request');
    await act(async () => { await router.post.mock.calls[0][2].onError({ email: 'Check your email' }); });
    expect(screen.getByRole('alert')).toHaveTextContent('Check your email');
    expect(screen.getByLabelText('Email address')).toHaveFocus();
    expect(screen.getByLabelText(/What would you like/)).toHaveValue('Which ads bring in bookings?');
    change('Email address', 'hello@example.org');
    expect(window.turnstile.remove).toHaveBeenCalledWith('id');
    expect(screen.getByRole('button', { name: 'Send request' })).toBeDisabled();
    verify('fresh');
    click('Send request');
    expect(router.post.mock.calls[1][1]).toMatchObject({ email: 'hello@example.org', service: '', cf_turnstile_response: 'fresh' });
});

it('requires a fresh check after expiry or rejection and ignores late callbacks from removed widgets', async () => {
    render(<StrictMode><Consultation services={[service]} heading="Book a consultation" /></StrictMode>);
    expect(window.turnstile.render).toHaveBeenCalledTimes(2);
    fill();
    const first = widget();
    act(() => first['expired-callback']());
    fireEvent.submit(screen.getByRole('form'));
    expect(router.post).not.toHaveBeenCalled();
    verify('expired-during-submit');
    click('Send request');
    await act(async () => { await router.post.mock.calls[0][2].onError({ cf_turnstile_response: 'Retry verification' }); });
    expect(screen.getByRole('alert')).toHaveTextContent('Retry verification');
    act(() => first.callback('late'));
    expect(screen.getByRole('button', { name: 'Send request' })).toBeDisabled();
    verify('new-token');
    expect(screen.queryByRole('alert')).toBeNull();
    click('Send request');
    expect(router.post.mock.calls[1][1]).toMatchObject({ business: 'Example Bikes', cf_turnstile_response: 'new-token' });
});

it('mounts only the current widget after a delayed script load', () => {
    const api = window.turnstile;
    vi.stubGlobal('turnstile', undefined);
    render(<StrictMode><Consultation services={[service]} heading="Book a consultation" /></StrictMode>);
    expect(screen.getByRole('button', { name: 'Send request' })).toBeDisabled();
    vi.stubGlobal('turnstile', api);
    fireEvent.load(scripts()[0]);
    expect(api.render).toHaveBeenCalledTimes(1);
    expect(widget()).toMatchObject({ sitekey: 'test', action: 'consultation' });
    verify('new-token');
    expect(screen.getByRole('button', { name: 'Send request' })).toBeEnabled();
});

it('shows a recovery message when the Turnstile script cannot load', () => {
    vi.stubGlobal('turnstile', undefined);
    render(<StrictMode><Consultation services={[service]} heading="Book a consultation" /></StrictMode>);
    expect(scripts()).toHaveLength(1);
    fireEvent.error(scripts()[0]);
    expect(screen.getByRole('alert')).toHaveTextContent('The security check could not load');
    expect(screen.getByRole('button', { name: 'Send request' })).toBeDisabled();
    expect(scripts()).toHaveLength(0);
});

it('allows submission without a widget only when the server has not configured one', () => {
    siteKey = null;
    render(<Consultation services={[service]} heading="Book a consultation" />);
    fill();
    click('Send request');
    expect(window.turnstile.render).not.toHaveBeenCalled();
    expect(router.post).toHaveBeenCalledTimes(1);
});
