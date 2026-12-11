import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { act, render, fireEvent, waitFor } from '@testing-library/react';

const toast = vi.hoisted(() => ({ error: vi.fn(), success: vi.fn(), warning: vi.fn() }));
const stripe = vi.hoisted(() => ({ createPaymentMethod: vi.fn(), publishableKey: 'pk_test_fixture', load: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: { reload: vi.fn() },
    // The billing panels read the active customer's currency from shared
    // props now, rather than printing a hardcoded dollar sign.
    usePage: () => ({ props: { stripePublishableKey: stripe.publishableKey, auth: { user: { active_customer: { currency_code: 'AUD' } } } } }),
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({
    default: ({ children }) => <div>{children}</div>,
}));
vi.mock('@/Components/Toast', () => ({
    useToast: () => toast,
}));
vi.mock('@stripe/stripe-js/pure', () => ({ loadStripe: key => stripe.load(key) }));
vi.mock('@stripe/react-stripe-js', () => ({
    Elements: ({ children }) => <div>{children}</div>,
    CardElement: () => null,
    useStripe: () => stripe,
    useElements: () => ({ getElement: () => ({}) }),
}));
vi.mock('@/Components/Modal', () => ({
    default: ({ children, show }) => (show ? <div>{children}</div> : null),
}));

import AdSpend from '@/Pages/Billing/AdSpend';
import AdSpendSetupModal from '@/Components/AdSpendSetupModal';
import { router } from '@inertiajs/react';

const auth = { user: { name: 'Test', active_customer: { uuid: 'workspace-a' } } };
const recoveryQuote = { customer_uuid: 'workspace-a', operation_id: 'a'.repeat(64), currency: 'AUD', authorized_amount_cents: 5000 };

/**
 * The ledger printed a doubled minus.
 *
 * formatCurrency() already emits the sign, so the `type === 'deduction' ? '-'`
 * prefix rendered a $50 daily charge as "--$50.00" and a negative manual
 * adjustment as "+-$25.00". The stored sign is not consistent across types
 * either (deduct() writes negative, the legacy 'debit' rows are positive), so
 * the direction cannot be read off the type alone.
 */
describe('ad spend transaction history', () => {
    const renderLedger = (transactions) =>
        render(<AdSpend auth={auth} credit={null} transactions={transactions} paymentFailed={false} />);

    it('prints a single minus for a deduction', () => {
        const { getByText, queryByText } = renderLedger([
            { id: 1, type: 'deduction', amount: '-50.00', balance_after: '150.00', description: 'Daily ad spend charge', created_at: '2026-09-01T06:00:00Z' },
        ]);

        expect(getByText('-$50.00')).toBeInTheDocument();
        expect(queryByText('--$50.00')).toBeNull();
    });

    it('prints a plus for a credit', () => {
        const { getByText } = renderLedger([
            { id: 2, type: 'credit', amount: '100.00', balance_after: '250.00', description: 'Top-up', created_at: '2026-09-01T06:00:00Z' },
        ]);

        expect(getByText('+$100.00')).toBeInTheDocument();
    });

    it('prints a negative adjustment as a single minus, not "+-"', () => {
        const { getByText, queryByText } = renderLedger([
            { id: 3, type: 'adjustment', amount: '-25.00', balance_after: '125.00', description: 'Reconciliation', created_at: '2026-09-01T06:00:00Z' },
        ]);

        expect(getByText('-$25.00')).toBeInTheDocument();
        expect(queryByText('+-$25.00')).toBeNull();
    });

    it('prints the legacy positive-signed debit rows as money leaving', () => {
        const { getByText } = renderLedger([
            { id: 4, type: 'debit', amount: '12.34', balance_after: '87.66', description: 'Legacy debit', created_at: '2026-09-01T06:00:00Z' },
        ]);

        expect(getByText('-$12.34')).toBeInTheDocument();
    });

    it('colours a credit rather than leaving it the unknown-row grey', () => {
        const { getByText } = renderLedger([
            { id: 5, type: 'credit', amount: '100.00', balance_after: '250.00', description: 'Top-up', created_at: '2026-09-01T06:00:00Z' },
        ]);

        expect(getByText('credit').className).toContain('text-green-600');
    });
});

/**
 * The retry button posted to /billing/ad-spend/retry; the route is
 * /billing/ad-spend/retry-payment. Every retry 404'd, and the hand-rolled
 * response.json() turned the 404's HTML into a parse error, so a working card
 * and a declined one both read "An error occurred."
 */
describe('ad spend payment retry', () => {
    beforeEach(() => {
        toast.error.mockReset();
        toast.success.mockReset();
        toast.warning.mockReset();
        router.reload.mockReset();
        stripe.createPaymentMethod.mockReset();
        global.fetch = vi.fn();
    });

    afterEach(() => {
        delete global.fetch;
    });

    it('posts to the named retry route with the CSRF header', async () => {
        global.fetch.mockResolvedValue({
            ok: true,
            status: 200,
            text: async () => JSON.stringify({ success: true }),
        });

        const { getByText } = render(
            <AdSpend auth={auth} credit={null} transactions={[]} paymentFailed={true} recoveryQuote={recoveryQuote} />
        );

        fireEvent.click(getByText('Retry Payment'));

        await waitFor(() => expect(global.fetch).toHaveBeenCalled());

        const [url, init] = global.fetch.mock.calls[0];
        expect(url).toBe('/__route__/billing.ad-spend.retry');
        expect(init.method).toBe('POST');
        expect(JSON.parse(init.body)).toEqual(recoveryQuote);
        expect(getByText(/Retrying will charge/)).toHaveTextContent('50.00');
        expect(init.headers['X-CSRF-TOKEN']).toBeDefined();
    });

    it('shows the reason the server gave rather than a generic error', async () => {
        global.fetch.mockResolvedValue({
            ok: false,
            status: 400,
            text: async () => JSON.stringify({ success: false, error: 'Your card was declined.' }),
        });

        const { getByText } = render(
            <AdSpend auth={auth} credit={null} transactions={[]} paymentFailed={true} recoveryQuote={recoveryQuote} />
        );

        fireEvent.click(getByText('Retry Payment'));

        await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Your card was declined.'));
    });

    it.each([
        [{ resumed: 0, failed: 1, skipped: 0 }, 'Payment successful. Some campaigns could not be restarted. Review their status before assuming ads are running.'],
        [{ resumed: 0, failed: 0, skipped: 1 }, 'Payment successful. Some campaigns still need review before further restart attempts.'],
    ])('shows the campaign recovery warning after refreshing a successful payment', async (recovery, message) => {
        global.fetch.mockResolvedValue({
            ok: true,
            status: 200,
            text: async () => JSON.stringify({ success: true, message, campaign_recovery: recovery }),
        });
        const { getByText } = render(
            <AdSpend auth={auth} credit={null} transactions={[]} paymentFailed={true} recoveryQuote={recoveryQuote} />
        );

        fireEvent.click(getByText('Retry Payment'));
        await waitFor(() => expect(router.reload).toHaveBeenCalledOnce());
        expect(toast.warning).not.toHaveBeenCalled();

        act(() => router.reload.mock.calls[0][0].onSuccess());
        expect(toast.warning).toHaveBeenCalledWith(message);
        expect(toast.error).not.toHaveBeenCalled();
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('preserves a recovery warning when a new card pays successfully', async () => {
        const message = 'Payment method updated and payment successful. Some campaigns could not be restarted. Review their status before assuming ads are running.';
        stripe.createPaymentMethod.mockResolvedValue({ paymentMethod: { id: 'pm_replacement' } });
        global.fetch.mockResolvedValue({
            ok: true,
            status: 200,
            text: async () => JSON.stringify({ success: true, message, campaign_recovery: { resumed: 0, failed: 1, skipped: 0 } }),
        });
        const { getAllByText, getByRole } = render(
            <AdSpend auth={auth} credit={null} transactions={[]} paymentFailed={true} recoveryQuote={recoveryQuote} />
        );

        fireEvent.click(getAllByText('Update Payment Method')[0]);
        fireEvent.click(getByRole('button', { name: 'Update & Retry Payment' }));
        await waitFor(() => expect(router.reload).toHaveBeenCalledOnce());
        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toEqual({ ...recoveryQuote, payment_method_id: 'pm_replacement', retry_payment: true });
        act(() => router.reload.mock.calls[0][0].onSuccess());

        expect(toast.warning).toHaveBeenCalledWith(message);
        expect(toast.error).not.toHaveBeenCalled();
        expect(toast.success).not.toHaveBeenCalled();
    });

    it('can save a card without a fallback charge when no channel allocation is due', async () => {
        stripe.createPaymentMethod.mockResolvedValue({ paymentMethod: { id: 'pm_new' } });
        global.fetch.mockResolvedValue({ ok: true, status: 200, text: async () => JSON.stringify({ success: true }) });
        const page = render(<AdSpend auth={auth} credit={{ payment_status: 'paused' }} transactions={[]} paymentFailed recoveryQuote={null} />);
        expect(page.getByText(/No payment is due for the current channel allocations/)).toBeInTheDocument();
        expect(page.queryByText('Retry Payment')).toBeNull();
        fireEvent.click(page.getAllByText('Update Payment Method')[0]);
        expect(page.queryByRole('button', { name: 'Update & Retry Payment' })).toBeNull();
        fireEvent.click(page.getAllByRole('button', { name: 'Update Payment Method' }).at(-1));
        await waitFor(() => expect(global.fetch).toHaveBeenCalledOnce());
        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toEqual({
            customer_uuid: 'workspace-a', payment_method_id: 'pm_new', retry_payment: false,
        });
    });

    it('requires a recovery quote for the displayed workspace before either payment', () => {
        const page = render(
            <AdSpend auth={auth} credit={null} transactions={[]} paymentFailed recoveryQuote={{ ...recoveryQuote, customer_uuid: 'other' }} />
        );
        expect(page.getByText('Retry Payment')).toBeDisabled();
        fireEvent.click(page.getAllByText('Update Payment Method')[0]);
        expect(page.getByRole('button', { name: 'Update & Retry Payment' })).toBeDisabled();
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it('shows the exact retry amount beside the new card and recovers from a card transport failure', async () => {
        stripe.createPaymentMethod.mockRejectedValueOnce(new Error('offline'));
        const page = render(<AdSpend auth={auth} credit={null} transactions={[]} paymentFailed recoveryQuote={recoveryQuote} />);
        fireEvent.click(page.getAllByText('Update Payment Method')[0]);
        expect(page.getByText(/Updating this card will charge/)).toHaveTextContent('50.00');
        const button = page.getByRole('button', { name: 'Update & Retry Payment' });
        fireEvent.click(button);
        expect(await page.findByText(/We could not update your payment method/)).toBeVisible();
        expect(button).toBeEnabled();
        expect(global.fetch).not.toHaveBeenCalled();
    });
});

/**
 * The deploy-funding modal hand-rolled the CSRF header and read the body with a
 * bare response.json(). The refusals a payer most needs to read — self-funded
 * account, unconfirmed budget, no card on file — all arrive as 4xx, and the
 * 419/HTML case made .json() throw, so every one of them showed as "An error
 * occurred. Please try again."
 */
describe('ad spend setup modal', () => {
    beforeEach(() => {
        global.fetch = vi.fn();
    });

    afterEach(() => {
        delete global.fetch;
    });

    const quote = { ...recoveryQuote, campaign_id: 9, daily_budget: 30, days_to_charge: 7, authorized_amount_cents: 0 };
    const campaign = { id: 9, name: 'Spring Sale', total_budget: 900, start_date: '2026-09-01', end_date: '2026-09-30' };

    it('saves the payment method for launch review without charging before approval', async () => {
        const onSuccess = vi.fn();
        global.fetch.mockResolvedValue({
            ok: true,
            status: 200,
            text: async () => JSON.stringify({ success: true, deferred: true, credit_amount: 0 }),
        });

        const { getByText } = render(
            <AdSpendSetupModal
                show
                onClose={() => {}}
                onSuccess={onSuccess}
                campaign={campaign}
                quote={quote}
                campaignName="Spring Sale"
                existingCredit={null}
                hasPaymentMethod
            />
        );

        fireEvent.click(getByText('Continue to launch review'));

        await waitFor(() => expect(global.fetch).toHaveBeenCalled());

        const [url, init] = global.fetch.mock.calls[0];
        expect(url).toBe('/billing/ad-spend/setup-for-deployment');
        expect(init.headers['X-CSRF-TOKEN']).toBeDefined();
        expect(init.headers.Accept).toBe('application/json');
        expect(onSuccess).toHaveBeenCalledWith({ success: true, deferred: true, credit_amount: 0 });
        expect(JSON.parse(init.body)).toMatchObject({ campaign_id: 9, daily_budget: 30, days_to_charge: 7 });
        expect(JSON.parse(init.body)).toEqual(quote);
    });

    it('saves the card with zero payment authority and surfaces stale quotes', async () => {
        stripe.createPaymentMethod.mockResolvedValue({ paymentMethod: { id: 'pm_new' } });
        global.fetch.mockResolvedValue({ ok: false, status: 409, text: async () => JSON.stringify({
            success: false, error: 'Your balance changed. Reload to review the current amount.',
        }) });
        const onSuccess = vi.fn();
        const approved = { ...quote };
        const { getByText, findByText } = render(
            <AdSpendSetupModal show onClose={() => {}} onSuccess={onSuccess} campaign={campaign}
                quote={approved} existingCredit={{ status: 'active', current_balance: '160.01' }} />
        );
        expect(getByText(/49\.99/)).toBeInTheDocument();
        fireEvent.click(getByText('Continue to launch review'));
        expect(await findByText(/Your balance changed/)).toBeVisible();
        expect(JSON.parse(global.fetch.mock.calls[0][1].body)).toEqual({ ...approved, payment_method_id: 'pm_new' });
        expect(onSuccess).not.toHaveBeenCalled();
    });

    it('shows the server’s refusal instead of a generic error', async () => {
        global.fetch.mockResolvedValue({
            ok: false,
            status: 422,
            text: async () => JSON.stringify({
                success: false,
                error: 'Please confirm this campaign’s daily budget before funding it.',
            }),
        });

        const { getByText, findByText } = render(
            <AdSpendSetupModal
                show
                onClose={() => {}}
                onSuccess={() => {}}
                campaign={campaign}
                quote={quote}
                campaignName="Spring Sale"
                existingCredit={null}
                hasPaymentMethod
            />
        );

        fireEvent.click(getByText('Continue to launch review'));

        expect(await findByText('Please confirm this campaign’s daily budget before funding it.')).toBeInTheDocument();
    });
});

describe('card configuration', () => {
    it('explains unavailable card entry and never invokes Stripe with an absent publishable key', () => {
        const old = stripe.publishableKey;
        stripe.publishableKey = '';
        vi.stubEnv('VITE_STRIPE_KEY', '');
        stripe.load.mockClear();
        try {
            const view = render(<AdSpendSetupModal show campaign={{ daily_budget: 10 }} campaignName="QA" />);
            expect(view.getByText(/Card entry is currently unavailable/)).toBeTruthy();
            expect(stripe.load).not.toHaveBeenCalled();
        } finally {
            stripe.publishableKey = old;
            vi.unstubAllEnvs();
        }
    });
});
