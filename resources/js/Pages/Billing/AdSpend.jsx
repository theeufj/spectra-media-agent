import React, { useState, useEffect } from 'react';
import { fetchJson } from '@/utils/http';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useToast } from '@/Components/Toast';
import { Head, router } from '@inertiajs/react';
import StripeCardElements from '@/Components/StripeCardElements';
import { CardElement, useStripe, useElements } from '@stripe/react-stripe-js';
import { brandTint } from '@/Components/Marketing/Hero';
import { money, dateTime } from '@/utils/format';
import { useCurrency } from '@/hooks/useCurrency';


// Card styling
const CARD_ELEMENT_OPTIONS = {
    style: {
        base: {
            color: '#32325d',
            fontFamily: '"Helvetica Neue", Helvetica, sans-serif',
            fontSmoothing: 'antialiased',
            fontSize: '16px',
            '::placeholder': {
                color: '#aab7c4'
            }
        },
        invalid: {
            color: '#fa755a',
            iconColor: '#fa755a'
        }
    }
};

// Payment Form Component
const PaymentForm = ({ customerUuid, recoveryQuote, onSuccess, buttonText = 'Update Payment Method', isRetry = false }) => {
    const stripe = useStripe();
    const elements = useElements();
    const [error, setError] = useState(null);
    const [processing, setProcessing] = useState(false);
    const [succeeded, setSucceeded] = useState(false);

    const handleSubmit = async (event) => {
        event.preventDefault();
        if (processing || succeeded || !customerUuid || (isRetry && !recoveryQuote)) return;
        setProcessing(true);
        setError(null);

        if (!stripe || !elements) {
            setProcessing(false);
            setError('The card form is still loading. Please try again shortly.');
            return;
        }

        try {
            const { error: pmError, paymentMethod } = await stripe.createPaymentMethod({
                type: 'card',
                card: elements.getElement(CardElement),
            });
            if (pmError) {
                setError(pmError.message);
                return;
            }

            const result = await fetchJson('/billing/ad-spend/update-payment-method', {
                method: 'POST',
                json: {
                    customer_uuid: customerUuid,
                    ...(isRetry ? recoveryQuote : {}),
                    payment_method_id: paymentMethod.id,
                    retry_payment: isRetry,
                },
            });

            if (result.success) {
                setSucceeded(true);
                if (onSuccess) onSuccess(result);
            } else {
                setError(result.error || 'Failed to update payment method');
            }
        } catch (err) {
            setError(err?.body?.error || 'We could not update your payment method. Please try again.');
        } finally {
            setProcessing(false);
        }
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div className="p-4 border border-gray-300 rounded-lg bg-white">
                <CardElement options={CARD_ELEMENT_OPTIONS} />
            </div>
            
            {error && (
                <div role="alert" className="p-3 bg-red-50 border border-red-200 rounded-lg text-red-700 text-sm">
                    {error}
                </div>
            )}
            
            {succeeded && (
                <div className="p-3 bg-green-50 border border-green-200 rounded-lg text-green-700 text-sm">
                    Payment method updated successfully!
                </div>
            )}
            
            {isRetry && recoveryQuote && (
                <p className="text-sm font-medium text-gray-900">
                    Updating this card will charge {money(recoveryQuote.authorized_amount_cents / 100, recoveryQuote.currency)} for ad spend credit.
                </p>
            )}
            <button
                type="submit"
                disabled={!stripe || processing || succeeded || !customerUuid || (isRetry && !recoveryQuote)}
                className={`w-full py-3 px-4 rounded-lg font-medium text-white transition-colors ${
                    processing || succeeded
                        ? 'bg-gray-400 cursor-not-allowed'
                        : isRetry
                            ? 'bg-red-600 hover:bg-red-700'
                            : 'bg-brand-dark hover:bg-brand-darker'
                }`}
            >
                {processing ? 'Processing...' : succeeded ? 'Updated!' : buttonText}
            </button>
        </form>
    );
};

// Main Component
const AdSpend = ({ auth, credit, transactions, paymentFailed, recoveryQuote: quote, paymentMethod = null, topUp = null, reservations = [] }) => {
    const currency = useCurrency();
    const customerUuid = auth.user?.active_customer?.uuid;
    const recoveryQuote = customerUuid && quote?.customer_uuid === customerUuid
        && Number.isSafeInteger(quote.authorized_amount_cents) && quote.authorized_amount_cents > 0 ? quote : null;
    const [showPaymentForm, setShowPaymentForm] = useState(false);
    const [retrying, setRetrying] = useState(false);
    const toast = useToast();

    const reloadAfterPayment = (result) => {
        setShowPaymentForm(false);
        router.reload({
            onSuccess: () => {
                if (result.campaign_recovery?.failed > 0 || result.campaign_recovery?.skipped > 0) {
                    toast.warning(result.message || 'Payment successful. Campaign recovery needs attention.');
                } else if (result.message) {
                    toast.success(result.message);
                }
            },
        });
    };

    const handleRetryPayment = async () => {
        setRetrying(true);
        try {
            // route() rather than a literal: the URI is /billing/ad-spend/retry-payment,
            // and the hand-written '/billing/ad-spend/retry' 404'd — which the old
            // response.json() then turned into a generic "an error occurred", so
            // every retry on this page looked like a declined card.
            const result = await fetchJson(route('billing.ad-spend.retry'), { method: 'POST', json: recoveryQuote });
            if (result.success) {
                reloadAfterPayment(result);
            } else {
                toast.error(result.error || 'Payment retry failed. Please update your payment method.');
                setShowPaymentForm(true);
            }
        } catch (err) {
            // A declined retry comes back 400/404 with the reason in the body;
            // HttpError keeps it rather than losing it to a JSON parse failure.
            toast.error(err?.body?.error || 'An error occurred. Please try again.');
        }
        setRetrying(false);
    };

    /*
     * Hardcoded en-US/USD on the page where a customer reads their own ad-spend
     * balance, the daily budget being drawn against it, and every transaction.
     * Nine of the seventeen production customers are on AUD and were being shown
     * their own money in US dollars — on the billing page, which is the one
     * screen where a wrong currency symbol is not cosmetic.
     */
    const formatCurrency = (amount) => money(amount, currency);

    // The stored sign is not consistent across types — deduct() writes a
    // negative amount, the legacy 'debit' rows are positive, and an adjustment
    // is signed either way (see AdSpendTransaction::DEBIT_TYPES). Read the
    // direction once, here, rather than guessing it from the type at each site.
    const isOutgoing = (transaction) =>
        transaction.type === 'debit' || Number(transaction.amount) < 0;

    // Was pinned to en-US, so an Australian customer read 9/3/2026 as September.
    const formatDate = (dateString) => dateTime(dateString);

    const getStatusColor = (status) => {
        switch (status) {
            case 'active':
                return 'bg-green-100 text-green-800';
            case 'suspended':
                return 'bg-yellow-100 text-yellow-800';
            case 'paused':
                return 'bg-red-100 text-red-800';
            default:
                return 'bg-gray-100 text-gray-800';
        }
    };

    // The types are credit / deduction / refund / adjustment and the legacy
    // debit. There is no 'charge', so branching on it left every credit and
    // every adjustment the same grey as an unknown row.
    const getTransactionTypeColor = (transaction) => {
        if (transaction.type === 'refund') {
            return 'text-blue-600';
        }

        return isOutgoing(transaction) ? 'text-red-600' : 'text-green-600';
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Ad Spend Billing</h2>}
        >
            <Head title="Ad Spend Billing" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto space-y-6">
                    
                    {/* Payment Failed Alert */}
                    {paymentFailed && (
                        <div role="alert" className="bg-red-50 border-l-4 border-red-500 p-4 rounded-lg">
                            <div className="flex items-start">
                                <div className="flex-shrink-0">
                                    <svg className="h-6 w-6 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                    </svg>
                                </div>
                                <div className="ml-3 flex-1">
                                    <h3 className="text-lg font-medium text-red-800">{credit?.payment_status === 'paused' ? 'Billing is on hold' : credit?.payment_status === 'grace_period' ? 'Payment needs attention' : 'Payment failed'}</h3>
                                    <p className="mt-1 text-red-700">
                                        Your last payment attempt failed. Please update your payment method to avoid campaign disruption.
                                        {credit?.payment_status === 'paused' && (
                                            <span className="font-bold"> Check campaign status to confirm whether ads have stopped.</span>
                                        )}
                                    </p>
                                    <p className="mt-2 font-medium text-red-900">{recoveryQuote
                                        ? `Retrying will charge ${money(recoveryQuote.authorized_amount_cents / 100, recoveryQuote.currency)} for ad spend credit.`
                                        : quote === null ? 'No payment is due for the current channel allocations. Check campaign status before restarting.'
                                            : 'Reload to review the payment amount.'}</p>
                                    <div className="mt-4 flex flex-wrap gap-3">
                                        {quote !== null && <button
                                            onClick={handleRetryPayment}
                                            disabled={retrying || !recoveryQuote}
                                            className="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700 disabled:opacity-50"
                                        >
                                            {retrying ? 'Retrying...' : 'Retry Payment'}
                                        </button>}
                                        <button
                                            onClick={() => setShowPaymentForm(true)}
                                            className="px-4 py-2 bg-white text-red-600 border border-red-600 rounded-lg hover:bg-red-50"
                                        >
                                            Update Payment Method
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    )}

                    {reservations.length > 0 && <section className="rounded-lg border bg-white p-5"><h3 className="font-semibold">Reserved advertising credit</h3>
                        <ul>{reservations.map(row => <li key={row.id}>
                            {row.platform === 'facebook' ? 'Meta' : 'Google'} · {row.payer === 'customer' ? 'Paid directly to the platform' : `${formatCurrency(row.held_cents / 100)} reserved`}
                            {row.status === 'collecting' && ' · Payment pending'}
                        </li>)}</ul></section>}
                    {/* Credit Balance Card */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6">
                            <div className="flex items-center justify-between mb-6">
                                <h3 className="text-lg font-semibold text-gray-900">Ad Spend Credit Balance</h3>
                                <span className={`px-3 py-1 rounded-full text-sm font-medium ${getStatusColor(credit?.payment_status === 'paused' || credit?.payment_status === 'failed' ? 'paused' : credit?.status)}`}>
                                    {credit?.payment_status === 'paused' ? 'Payment paused' : credit?.payment_status === 'failed' ? 'Payment failed' : credit?.status?.replaceAll('_', ' ') || 'No account'}
                                </span>
                            </div>

                            {credit ? (
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-6">
                                    <div className="bg-gradient-to-br from-brand-primary to-brand-dark rounded-xl p-6 text-white">
                                        <p className="text-white/80 text-sm">Current Balance</p>
                                        <p className="text-3xl font-bold mt-1">{formatCurrency(credit.current_balance)}</p>
                                        <p className="text-white/80 text-sm mt-2">
                                            {credit.days_remaining == null ? 'No recent spend to estimate runway' : `~${credit.days_remaining} days remaining`}
                                        </p>
                                    </div>
                                    
                                    <div className="bg-gray-50 rounded-xl p-6">
                                        <p className="text-gray-500 text-sm">Daily Budget</p>
                                        <p className="text-2xl font-bold text-gray-900 mt-1">{formatCurrency(credit.daily_budget)}</p>
                                        <p className="text-gray-500 text-sm mt-2">Set across all campaigns</p>
                                    </div>
                                    
                                    <div className="bg-gray-50 rounded-xl p-6">
                                        <p className="text-gray-500 text-sm">Estimated Daily Spend</p>
                                        <p className="text-2xl font-bold text-gray-900 mt-1">{formatCurrency(credit.estimated_daily_spend)}</p>
                                        <p className="text-gray-500 text-sm mt-2">Based on recent activity</p>
                                    </div>
                                </div>
                            ) : (
                                <div className="text-center py-8">
                                    <svg className="mx-auto h-12 w-12 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                                    </svg>
                                    <p className="mt-2 text-gray-500">No ad spend account yet</p>
                                    <p className="text-sm text-gray-500">Your credit account will be created when you launch your first campaign</p>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Payment Method Section */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6">
                            <div className="flex items-center justify-between mb-6">
                                <h3 className="text-lg font-semibold text-gray-900">Payment Method</h3>
                                {!showPaymentForm && (
                                    <button
                                        onClick={() => setShowPaymentForm(true)}
                                        className="text-brand-dark hover:text-brand-darker text-sm font-medium"
                                    >
                                        Update Payment Method
                                    </button>
                                )}
                            </div>

                            {showPaymentForm ? (
                                <StripeCardElements key={customerUuid}>
                                    <PaymentForm
                                        customerUuid={customerUuid}
                                        recoveryQuote={recoveryQuote}
                                        isRetry={paymentFailed && quote !== null}
                                        buttonText={paymentFailed && quote !== null ? 'Update & Retry Payment' : 'Update Payment Method'}
                                        onSuccess={reloadAfterPayment}
                                    />
                                    <button
                                        onClick={() => setShowPaymentForm(false)}
                                        className="mt-3 w-full text-center text-gray-500 hover:text-gray-700 text-sm"
                                    >
                                        Cancel
                                    </button>
                                </StripeCardElements>
                            ) : (
                                <div className="flex items-center p-4 bg-gray-50 rounded-lg">
                                    <svg className="h-8 w-8 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                                    </svg>
                                    <div className="ml-4">
                                        <p className="text-gray-900 font-medium">{paymentMethod ? `${paymentMethod.brand || 'Card'} ending ${paymentMethod.last4 || '••••'}` : 'No payment method on file'}</p>
                                        <p className="text-gray-500 text-sm">{paymentMethod ? `Business billing payer: ${paymentMethod.payer_name}` : 'Add a card before funding your campaign'}</p>
                                    </div>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* How It Works */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6">
                            <h3 className="text-lg font-semibold text-gray-900 mb-4">How Ad Spend Billing Works</h3>
                            <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
                                <div className="text-center p-4">
                                    <div className="w-10 h-10 rounded-full flex items-center justify-center mx-auto mb-3" style={{ backgroundColor: brandTint(20) }}>
                                        <span className="text-brand-dark font-bold">1</span>
                                    </div>
                                    <h4 className="font-medium text-gray-900">Initial Charge</h4>
                                    <p className="text-sm text-gray-500 mt-1">Up to 7 days of estimated spend, less existing credit</p>
                                </div>
                                <div className="text-center p-4">
                                    <div className="w-10 h-10 rounded-full flex items-center justify-center mx-auto mb-3" style={{ backgroundColor: brandTint(20) }}>
                                        <span className="text-brand-dark font-bold">2</span>
                                    </div>
                                    <h4 className="font-medium text-gray-900">Daily Billing</h4>
                                    <p className="text-sm text-gray-500 mt-1">Actual platform spend is deducted daily</p>
                                </div>
                                <div className="text-center p-4">
                                    <div className="w-10 h-10 rounded-full flex items-center justify-center mx-auto mb-3" style={{ backgroundColor: brandTint(20) }}>
                                        <span className="text-brand-dark font-bold">3</span>
                                    </div>
                                    <h4 className="font-medium text-gray-900">Auto Top-Up</h4>
                                    <p className="text-sm text-gray-500 mt-1">Balance is replenished below {topUp?.threshold_days || 3} days of budget. {topUp?.estimated_amount > 0 && `The next estimated top-up is ${formatCurrency(topUp.estimated_amount)} for 7 days.`}</p>
                                </div>
                                <div className="text-center p-4">
                                    <div className="w-10 h-10 rounded-full flex items-center justify-center mx-auto mb-3" style={{ backgroundColor: brandTint(20) }}>
                                        <span className="text-brand-dark font-bold">4</span>
                                    </div>
                                    <h4 className="font-medium text-gray-900">Full Transparency</h4>
                                    <p className="text-sm text-gray-500 mt-1">View all transactions below</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Transaction History */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6">
                            <h3 className="text-lg font-semibold text-gray-900 mb-4">Transaction History</h3>
                            
                            {transactions && transactions.length > 0 ? (
                                <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead className="bg-gray-50">
                                            <tr>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Type</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Description</th>
                                                <th className="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                                                <th className="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Balance</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {transactions.map((transaction) => (
                                                <tr key={transaction.id} className="hover:bg-gray-50">
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        {formatDate(transaction.created_at)}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        <span className={`text-sm font-medium capitalize ${getTransactionTypeColor(transaction)}`}>
                                                            {transaction.type}
                                                        </span>
                                                    </td>
                                                    <td className="px-6 py-4 text-sm text-gray-900">
                                                        {transaction.description}
                                                    </td>
                                                    <td className={`px-6 py-4 whitespace-nowrap text-sm text-right font-medium ${getTransactionTypeColor(transaction)}`}>
                                                        {/* formatCurrency already renders the minus, so prefixing our own
                                                            printed a deduction as "--$50.00". Sign here, magnitude there. */}
                                                        {isOutgoing(transaction) ? '-' : '+'}{formatCurrency(Math.abs(Number(transaction.amount)))}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-right text-gray-900">
                                                        {formatCurrency(transaction.balance_after)}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            ) : (
                                <div className="text-center py-8">
                                    <svg className="mx-auto h-12 w-12 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                    </svg>
                                    <p className="mt-2 text-gray-500">No transactions yet</p>
                                    <p className="text-sm text-gray-500">Transactions will appear here once your campaigns start running</p>
                                </div>
                            )}
                        </div>
                    </div>

                </div>
            </div>
        </AuthenticatedLayout>
    );
};

export default AdSpend;
