import { Head, Link, useForm } from '@inertiajs/react';
import { Field, SUBMIT } from '@/Components/Forms';
import GuestLayout from '@/Layouts/GuestLayout';

export default function ForgotPassword({ status }) {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    function submit(event) {
        event.preventDefault();
        post(route('password.email'));
    }

    return <GuestLayout>
        <Head title="Forgot password" />
        <form onSubmit={submit} className="space-y-5 rounded-xl border border-stone-200 bg-white p-6 shadow-sm">
            <h1 className="text-2xl font-semibold tracking-tight">Forgot your password?</h1>
            <p className="text-sm leading-6 text-slate-600">Enter your workspace email to request a password reset link.</p>
            {status && <p role="status" className="text-sm font-medium text-green-800">{status}</p>}
            <Field id="email" label="Email" type="email" autoComplete="username" required autoFocus
                value={data.email} error={errors.email} onChange={(event) => setData('email', event.target.value)} />
            <button type="submit" disabled={processing} className={SUBMIT}>{processing ? 'Sending…' : 'Send reset link'}</button>
            <Link href={route('login')} className="block text-center text-sm font-semibold text-brand-darker hover:underline">Back to sign in</Link>
        </form>
    </GuestLayout>;
}
