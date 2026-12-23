import GuestLayout from '@/Layouts/GuestLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { usePolling } from '@/hooks/usePolling';
import { EnvelopeIcon } from '@heroicons/react/24/outline';
import { SUBMIT } from '@/Components/Forms';

export default function VerifyEmail({ status, auth }) {
    const { post, processing } = useForm({});
    const { data: verification } = usePolling(route('verification.notice'), {
        interval: 5000,
        until: (result) => result?.verified === true,
    });

    useEffect(() => {
        if (verification?.verified === true) {
            router.visit(route('dashboard'), { replace: true });
        }
    }, [verification?.verified]);

    const submit = (e) => {
        e.preventDefault();
        post(route('verification.send'));
    };

    return (
        <GuestLayout>
            <Head title="Verify your email" />

            <div className="rounded-xl border border-gray-200 bg-white p-6 text-center shadow-sm sm:p-8">
                <span className="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-brand-tint-10 text-brand-darker">
                    <EnvelopeIcon className="h-8 w-8" aria-hidden="true" />
                </span>

                <h1 className="text-2xl font-bold tracking-tight text-gray-900">Check your email</h1>
                <p className="mx-auto mt-2 max-w-sm text-sm leading-relaxed text-gray-600">
                    We've sent a verification link to{' '}
                    <strong className="break-all font-semibold">{auth?.user?.email || 'your email address'}</strong>.
                    {' '}Follow the link to verify your email and return to your workspace.
                </p>
                <p className="mt-3 text-xs text-gray-500">
                    You can open the link in another tab. This page will continue automatically once your email is verified.
                </p>

                {status === 'verification-link-sent' && (
                    <p
                        role="status"
                        className="mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-800"
                    >
                        A new verification link is on its way.
                    </p>
                )}

                <form onSubmit={submit} className="mt-6">
                    <button type="submit" disabled={processing} className={SUBMIT}>
                        {processing ? 'Sending…' : 'Resend the link'}
                    </button>
                </form>

                <p className="mt-4 text-xs leading-relaxed text-gray-500">
                    Not there? It can take a minute, and it sometimes lands in spam.
                    {' '}If the address above has a typo, sign out below and use the correct address.
                </p>

                <div className="mt-6 border-t border-gray-200 pt-4">
                    <Link
                        href={route('logout')}
                        method="post"
                        as="button"
                        className="inline-flex min-h-[44px] items-center text-sm font-medium text-gray-600 hover:text-gray-900 hover:underline"
                    >
                        Sign out and use a different account
                    </Link>
                </div>
            </div>
        </GuestLayout>
    );
}
