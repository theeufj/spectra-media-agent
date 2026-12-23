import { Head, useForm } from '@inertiajs/react';
import { Field, SUBMIT } from '@/Components/Forms';
import GuestLayout from '@/Layouts/GuestLayout';

export default function ConfirmPassword() {
    const { data, setData, post, processing, errors, reset } = useForm({ password: '' });

    function submit(event) {
        event.preventDefault();
        post(route('password.confirm'), { onFinish: () => reset('password') });
    }

    return <GuestLayout>
        <Head title="Confirm password" />
        <form onSubmit={submit} className="space-y-5 rounded-xl border border-stone-200 bg-white p-6 shadow-sm">
            <h1 className="text-2xl font-semibold tracking-tight">Confirm your password</h1>
            <Field id="password" label="Password" type="password" autoComplete="current-password" autoFocus required
                value={data.password} error={errors.password} onChange={(event) => setData('password', event.target.value)} />
            <button type="submit" disabled={processing} className={SUBMIT}>{processing ? 'Checking…' : 'Continue'}</button>
        </form>
    </GuestLayout>;
}
