import { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import GuestLayout from '@/Layouts/GuestLayout';
import PlatformIcon from '@/Components/PlatformIcon';
import TurnstileField from '@/Components/TurnstileField';
import { Field, OrDivider, OAUTH_BUTTON, SUBMIT } from '@/Components/Forms';

export default function Login({ status, enabledPlatforms = [], canResetPassword = false }) {
    const google = enabledPlatforms.some(({ slug }) => slug === 'google');
    const { turnstileSiteKey, errors: pageErrors } = usePage().props;
    const signInError = pageErrors?.email;
    const [challenge, setChallenge] = useState(0);
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
        cf_turnstile_response: '',
    });

    const awaitingCheck = !!turnstileSiteKey && !data.cf_turnstile_response;
    const submit = (e) => {
        e.preventDefault();
        if (processing || awaitingCheck) return;
        post(route('login'), {
            onError: () => {
                setData('cf_turnstile_response', '');
                setChallenge(value => value + 1);
            },
            onFinish: () => reset('password'),
        });
    };

    return (
        <GuestLayout>
            <Head title="Log in" />

            <div className="mb-6 text-center">
                <h1 className="text-2xl font-bold tracking-tight text-gray-900">Sign in to your workspace</h1>
                <p className="mt-1.5 text-sm text-gray-600">Use the email address on your SiteToSpend invitation.</p>
            </div>

            {status && (
                <p role="status" className="mb-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-800">
                    {status}
                </p>
            )}

            <div className="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
                {signInError && !errors.email && <p role="alert" className="mb-4 text-sm font-medium text-red-700">{signInError}</p>}
                {google && <>
                    <a href={route('google.redirect')} className={OAUTH_BUTTON}>
                        <PlatformIcon slug="google" />Sign in with Google
                    </a>
                    <OrDivider>Or use your password</OrDivider>
                </>}
                <form onSubmit={submit} className="space-y-4">
                    <Field
                        id="email"
                        label="Email"
                        type="email"
                        value={data.email}
                        autoComplete="username"
                        autoFocus
                        required
                        error={errors.email}
                        onChange={(e) => setData('email', e.target.value)}
                    />

                    <Field
                        id="password"
                        label="Password"
                        type="password"
                        value={data.password}
                        autoComplete="current-password"
                        required
                        error={errors.password}
                        onChange={(e) => setData('password', e.target.value)}
                    />

                    <div className="flex items-center justify-between gap-4">
                        {/* py-3 so the label, which is the real target, clears 44px. */}
                        <label className="flex min-h-[44px] cursor-pointer items-center">
                            <input
                                type="checkbox"
                                name="remember"
                                checked={data.remember}
                                onChange={(e) => setData('remember', e.target.checked)}
                                className="h-4 w-4 rounded border-gray-300 text-brand-dark shadow-sm focus:ring-brand-dark"
                            />
                            <span className="ml-2 text-sm text-gray-600">Remember me</span>
                        </label>

                        {canResetPassword && (
                            <Link
                                href={route('password.request')}
                                className="inline-flex min-h-[44px] items-center text-sm font-medium text-brand-darker hover:underline"
                            >
                                Forgot password?
                            </Link>
                        )}
                    </div>

                    <TurnstileField
                        key={challenge}
                        onToken={(token) => setData('cf_turnstile_response', token)}
                        error={awaitingCheck ? errors.cf_turnstile_response : undefined}
                    />

                    <button type="submit" disabled={processing || awaitingCheck} className={SUBMIT}>
                        {processing ? 'Signing in…' : 'Sign in'}
                    </button>
                </form>
            </div>

            <p className="mt-6 text-center text-sm text-gray-600">First visit? Open the invitation in your email to get started.</p>
        </GuestLayout>
    );
}
