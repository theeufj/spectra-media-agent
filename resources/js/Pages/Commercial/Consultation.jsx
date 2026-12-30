import { useEffect, useRef, useState } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { ArrowRightIcon, CheckCircleIcon } from '@heroicons/react/24/outline';
import Layout, { Container, Kicker } from '@/Components/Commercial/Layout';
import { Field, FIELD, SUBMIT } from '@/Components/Forms';
import TurnstileField from '@/Components/TurnstileField';

const agenda = [
    'Pick one question your team needs to answer.',
    'Check which of your existing tools can help.',
    'Agree on a first task and how to measure the result.',
];

export default function Consultation({ services, heading, intro, interest = '' }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '', email: '', business: '', service: interest, message: '', preferred_time: '', cf_turnstile_response: '',
    });
    const { turnstileSiteKey } = usePage().props;
    const awaitingCheck = !!turnstileSiteKey && !data.cf_turnstile_response;
    const [sent, setSent] = useState(false);
    const [challenge, setChallenge] = useState(0);
    const confirmation = useRef(null);
    const form = useRef(null);

    useEffect(() => {
        if (sent) confirmation.current?.focus();
        else if (Object.keys(errors).length) {
            form.current?.querySelector('[aria-invalid="true"], [role="alert"]')?.scrollIntoView?.({ block: 'center' });
            form.current?.querySelector('[aria-invalid="true"]')?.focus();
        }
    }, [sent, errors]);

    const bind = key => ({ value: data[key], onChange: event => setData(key, event.target.value) });

    function submit(event) {
        event.preventDefault();
        if (processing || awaitingCheck) return;
        post(route('consultations.store'), {
            preserveScroll: 'errors',
            onSuccess: () => {
                reset();
                setSent(true);
            },
            onError: () => {
                // A validation retry needs a fresh, single-use Turnstile token.
                setData('cf_turnstile_response', '');
                setChallenge(value => value + 1);
            },
        });
    }

    return <Layout services={services}>
        <Container className="grid items-start gap-9 py-10 sm:py-16 lg:grid-cols-2 lg:gap-16 lg:py-20">
            <div className="max-w-xl">
                <Kicker>Let’s talk</Kicker>
                <h1 className="mt-4 text-4xl font-bold leading-tight tracking-tight sm:text-5xl lg:text-6xl">{heading}</h1>
                <p className="mt-5 text-lg leading-8 text-stone-700">{intro}</p>
                <div className="mt-8 border-t border-stone-200 pt-6">
                    <h2 className="text-xl font-semibold tracking-tight">What we’ll cover</h2>
                    <ol className="mt-4 space-y-4">
                        {agenda.map((item, index) => <li key={item} className="flex items-start gap-3 leading-7">
                            <span aria-hidden="true" className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-orange-100 text-sm font-semibold text-brand-darker">{index + 1}</span>
                            {item}
                        </li>)}
                    </ol>
                </div>
            </div>
            <div className="min-w-0 rounded-2xl border border-stone-200 bg-white p-5 shadow-sm sm:p-8">
                {sent ? <div role="status" ref={confirmation} tabIndex={-1} className="outline-none">
                    <CheckCircleIcon aria-hidden="true" className="h-10 w-10 text-emerald-700" />
                    <h2 className="mt-4 text-2xl font-bold tracking-tight">We’ve received your request</h2>
                    <p className="mt-3 leading-7 text-stone-700">We’ll email you to arrange a time. Your consultation is confirmed once we agree on a time together.</p>
                    <Link href={route('commercial.agents')} className="mt-6 inline-flex items-center gap-2 font-semibold text-brand-darker hover:underline">
                        Meet our agents <ArrowRightIcon aria-hidden="true" className="h-4 w-4" />
                    </Link>
                </div> : <form ref={form} onSubmit={submit} aria-labelledby="request-heading" className="space-y-5">
                    <h2 id="request-heading" className="text-2xl font-bold tracking-tight">Request a consultation</h2>
                    {errors.request && <p role="alert" className="text-sm text-red-700">{errors.request}</p>}
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field id="name" label="Your name" autoComplete="name" required maxLength={100} error={errors.name} {...bind('name')} />
                        <Field id="business" label="Business name" autoComplete="organization" required maxLength={160} error={errors.business} {...bind('business')} />
                    </div>
                    <Field id="email" label="Email address" type="email" autoComplete="email" required maxLength={254} error={errors.email} {...bind('email')} />
                    <div>
                        <label htmlFor="service" className="block text-sm font-medium text-gray-700">Service of interest (optional)</label>
                        <select id="service" name="service" className={`mt-1.5 ${FIELD}`} {...bind('service')}
                            aria-invalid={!!errors.service} aria-describedby={errors.service ? 'service-error' : undefined}>
                            <option value="">Help me choose</option>
                            {services.map(service => <option key={service.slug} value={service.slug}>{service.name}</option>)}
                        </select>
                        {errors.service && <p role="alert" id="service-error" className="mt-1.5 text-sm text-red-700">{errors.service}</p>}
                    </div>
                    <div>
                        <label htmlFor="message" className="block text-sm font-medium text-gray-700">What would you like to improve?</label>
                        <textarea id="message" name="message" required maxLength={2000} rows={4} {...bind('message')}
                            placeholder="For example, we want to see which ads turn into bookings."
                            aria-invalid={!!errors.message} aria-describedby={errors.message ? 'message-error' : 'message-hint'}
                            className="mt-1.5 block w-full rounded-lg border-gray-300 shadow-sm focus:border-brand-dark focus:ring-brand-dark sm:text-sm" />
                        {errors.message ? <p role="alert" id="message-error" className="mt-1.5 text-sm text-red-700">{errors.message}</p>
                            : <p id="message-hint" className="mt-1.5 text-sm text-stone-600">Leave out passwords and customer details.</p>}
                    </div>
                    <Field id="preferred_time" label="Availability and time zone (optional)" placeholder="Tuesday mornings, Sydney time"
                        maxLength={160} error={errors.preferred_time} {...bind('preferred_time')} />
                    <TurnstileField key={challenge} action="consultation" onToken={token => setData('cf_turnstile_response', token)} error={awaitingCheck ? errors.cf_turnstile_response : undefined} />
                    <p className="text-sm leading-6 text-stone-600">We’ll use your details to respond to this enquiry. Read our{' '}
                        <Link href={route('privacy')} className="font-semibold text-brand-darker underline underline-offset-2">privacy policy</Link>.
                    </p>
                    <button type="submit" disabled={processing || awaitingCheck} className={SUBMIT}>
                        {processing ? 'Sending…' : 'Send request'} <ArrowRightIcon aria-hidden="true" className="ml-2 h-4 w-4" />
                    </button>
                </form>}
            </div>
        </Container>
    </Layout>;
}
