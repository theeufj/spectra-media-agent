import { useSignupFunnel } from '@/hooks/useSignupFunnel';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import PlatformIcon from '@/Components/PlatformIcon';
import TurnstileField from '@/Components/TurnstileField';
import { Field, OrDivider, OAUTH_BUTTON, SUBMIT } from '@/Components/Forms';
import { brandTint } from '@/Components/Marketing/Hero';
import { SparklesIcon } from '@heroicons/react/24/outline';
import { previewContactFor } from '@/utils/previewContact';

function getDemoUrl() {
    try {
        return new URLSearchParams(window.location.search).get('demo_url') || '';
    } catch {
        return '';
    }
}

/*
 * The signup form. Like Login, it had no heading — it opened on "Create your
 * account to get started." set as body text — and its submit button was white
 * on brand-primary at 3.33:1, below the 4.5:1 a 14px label needs. Both come
 * from Forms.jsx now.
 *
 * The demo banner was violet, which is not a brand token and so ignored the
 * tenant skin entirely: a realpropertyads.com signup showed a violet panel
 * under a navy header.
 */
export default function Register({ tenant, enabledPlatforms = [], previewUrl = null, previewReference = null, previewUnavailable = false }) {
    const recordStage = useSignupFunnel(tenant?.key === 'sitetospend', { landing: true });
    const demoUrl = getDemoUrl();
    let demoDomain = '';
    try { demoDomain = demoUrl ? new URL(demoUrl).hostname.replace(/^www\./, '') : ''; } catch { /* Ignore malformed demo links; registration still works. */ }
    const savingPreview = Boolean(previewUrl && previewReference);
    const demoWebsite = demoDomain ? demoUrl : '';

    const { data, setData, post, processing, errors, reset, setError } = useForm({
        name: '',
        email: '',
        ...previewContactFor(savingPreview ? previewUrl : demoWebsite),
        ad_measurement_consent: 0,
        ad_measurement_consent_version: 'signup-email-v1',
        password: '',
        password_confirmation: '',
        cf_turnstile_response: '',
        demo_url: demoWebsite,
        ...(savingPreview ? { save_preview: true, preview_reference: previewReference } : {}),
    });

    const submit = (e) => {
        e.preventDefault();
        post(route('register'), {
            // A successful server registration is a real website lead. The
            // attribution pixel reports it separately from the Google Ads
            // signup upload, so this does not create a second Ads conversion.
            onSuccess: () => window.SpectraPixel?.trackConversion('signup', 0),
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <GuestLayout>
            <Head title="Register" />

            <div className="mb-6 text-center">
                <h1 className="text-2xl font-bold tracking-tight text-gray-900">Create your account</h1>
                <p className="mt-1.5 text-sm text-gray-600">
                    Create your account free. You review your ads and advertising budget before launch.
                </p>
            </div>

            {(previewUrl || previewUnavailable || errors.save_preview) && (
                <section className="mb-4 rounded-lg border border-gray-200 bg-white p-4 text-sm">
                    {previewUnavailable || errors.save_preview ? (
                        <p role="alert">{errors.save_preview || 'That preview is unavailable in this browser. Build a new preview or create your account without it.'}</p>
                    ) : (
                        <p>
                            Create your account to save the Google Search ad you previewed for <strong className="break-all">{previewUrl}</strong>.
                        </p>
                    )}
                    <Link href={route('register', { without_preview: 1 })} className="mt-2 inline-block font-medium text-brand-darker underline">
                        Continue without this preview
                    </Link>
                </section>
            )}

            {demoDomain && !previewUrl && (
                <div
                    className="mb-4 flex items-start gap-2.5 rounded-lg border px-4 py-3 text-sm text-gray-700"
                    style={{ backgroundColor: brandTint(8), borderColor: brandTint(30) }}
                >
                    <SparklesIcon className="mt-0.5 h-4 w-4 shrink-0 text-brand-darker" aria-hidden="true" />
                    <span>
                        Your website is <strong className="font-semibold">{demoDomain}</strong>.
                        {' '}Confirm it after signup to start building your business profile.
                    </span>
                </div>
            )}

            <div className="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
                <form onChange={() => recordStage('signup_started')}
                    onInvalidCapture={() => {
                        recordStage('signup_started');
                        recordStage('signup_failed', 'validation');
                    }}
                    onSubmit={submit} className="space-y-4">
                    <input type="hidden" name="demo_url" value={data.demo_url} />

                    <Field
                        id="name"
                        label="Name"
                        type="text"
                        value={data.name}
                        autoComplete="name"
                        autoFocus
                        required
                        error={errors.name}
                        onChange={(e) => setData('name', e.target.value)}
                    />

                    <Field
                        id="email"
                        label="Email"
                        type="email"
                        value={data.email}
                        autoComplete="username"
                        required
                        error={errors.email}
                        onChange={(e) => setData('email', e.target.value)}
                    />

                    <Field
                        id="password"
                        label="Password"
                        type="password"
                        value={data.password}
                        autoComplete="new-password"
                        required
                        hint="At least 8 characters."
                        error={errors.password}
                        onChange={(e) => setData('password', e.target.value)}
                    />

                    <Field
                        id="password_confirmation"
                        label="Confirm password"
                        type="password"
                        value={data.password_confirmation}
                        autoComplete="new-password"
                        required
                        error={errors.password_confirmation}
                        onChange={(e) => setData('password_confirmation', e.target.value)}
                    />

                    <TurnstileField
                        onToken={(token) => setData('cf_turnstile_response', token)}
                        error={errors.cf_turnstile_response}
                    />

                    <label className="flex items-start gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="ad_measurement_consent" checked={data.ad_measurement_consent === 1}
                            onChange={e => setData('ad_measurement_consent', e.target.checked ? 1 : 0)} />
                        Optional. Share a hashed version of my email address and my ad click identifiers with Google and Meta to measure which ads led to my signup or a later purchase.
                    </label>

                    <button type="submit" disabled={processing} className={SUBMIT}>
                        {processing ? 'Creating account…' : 'Create account'}
                    </button>

                    <p className="text-center text-xs leading-relaxed text-gray-500">
                        By creating an account you agree to our{' '}
                        <Link href={route('terms')} className="underline hover:text-gray-700">
                            Terms
                        </Link>{' '}
                        and{' '}
                        <Link href={route('privacy')} className="underline hover:text-gray-700">
                            Privacy Policy
                        </Link>
                        .
                    </p>
                </form>

                {enabledPlatforms.length > 0 && (
                    <>
                        <OrDivider />
                        <div className="space-y-3">
                            {enabledPlatforms.map((platform) => (
                                <button
                                    key={platform.slug}
                                    type="button"
                                    onClick={() => router.post(route(`register.${platform.slug}.redirect`), {
                                        ...(demoDomain ? { demo_url: demoUrl } : {}),
                                        ...(data.save_preview ? { save_preview: true, preview_reference: data.preview_reference } : {}),
                                        ad_measurement_consent: data.ad_measurement_consent,
                                        ad_measurement_consent_version: data.ad_measurement_consent_version,
                                    }, {
                                        onError: (validation) => validation.save_preview && setError('save_preview', validation.save_preview),
                                    })}
                                    className={OAUTH_BUTTON}
                                >
                                    <PlatformIcon slug={platform.slug} />
                                    Sign up with {platform.name}
                                </button>
                            ))}
                        </div>
                    </>
                )}
            </div>

            <p className="mt-6 text-center text-sm text-gray-600">
                Already have an account?{' '}
                <Link href={route('login')} className="font-semibold text-brand-darker hover:underline">
                    Sign in
                </Link>
            </p>
        </GuestLayout>
    );
}
