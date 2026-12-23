import { Head, useForm } from '@inertiajs/react';
import { Field, SUBMIT } from '@/Components/Forms';
import GuestLayout from '@/Layouts/GuestLayout';

export default function ResetPassword({ token, email }) {
    const { data, setData, post, processing, errors, reset } = useForm({
        token, email, password: '', password_confirmation: '',
    });
    const input = (id) => ({ id, value: data[id], error: errors[id], onChange: (event) => setData(id, event.target.value) });

    function submit(event) {
        event.preventDefault();
        post(route('password.store'), { onFinish: () => reset('password', 'password_confirmation') });
    }

    return <GuestLayout>
        <Head title="Reset password" />
        <form onSubmit={submit} className="space-y-5 rounded-xl border border-stone-200 bg-white p-6 shadow-sm">
            <h1 className="text-2xl font-semibold tracking-tight">Reset your password</h1>
            <Field {...input('email')} label="Email" type="email" autoComplete="username" required />
            <Field {...input('password')} label="New password" type="password" autoComplete="new-password" autoFocus required />
            <Field {...input('password_confirmation')} label="Confirm new password" type="password" autoComplete="new-password" required />
            <button type="submit" disabled={processing} className={SUBMIT}>{processing ? 'Saving…' : 'Reset password'}</button>
        </form>
    </GuestLayout>;
}
