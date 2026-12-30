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
    usePage: () => ({ props: { flash: { success: 'Unrelated notice' }, turnstileSiteKey: 'test' } }),
}));
vi.mock('@/Components/CloudflareTurnstile', () => ({
    default: ({ onVerify }) => <button type="button" onClick={() => onVerify('token')}>Verify</button>,
}));

const service = { slug: 'paid-advertising', name: 'Paid advertising' };
const change = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const click = name => fireEvent.click(screen.getByRole('button', { name }));
const fill = () => {
    change('Your name', 'Jamie');
    change('Business name', 'Example Bikes');
    change('Email address', 'jamie@example.org');
    change(/What would you like/, 'Which ads bring in bookings?');
    click('Verify');
};

beforeEach(() => { vi.spyOn(router, 'post').mockImplementation(() => {}); });
afterEach(() => {
    cleanup();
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
    click('Send request');
    expect(router.post.mock.calls[1][1]).toMatchObject({ email: 'hello@example.org', service: '', cf_turnstile_response: '' });
});
