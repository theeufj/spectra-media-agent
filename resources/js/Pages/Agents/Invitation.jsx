import { Head, useForm } from '@inertiajs/react';
import AgentLayout from '@/Layouts/AgentLayout';
import { Field, SUBMIT } from '@/Components/Forms';

export default function Invitation({ businessName, email, existing, token }) {
    const { data, setData, errors, processing, post } = useForm(existing ? {} : { name: '', password: '', password_confirmation: '' });
    const input = (id) => ({ id, value: data[id], error: errors[id], onChange: (e) => setData(id, e.target.value), required: true });

    return (
        <AgentLayout account={!existing}>
            <Head title="Workspace invitation" />
            <form className="mx-auto w-full max-w-md space-y-5 rounded-2xl border border-stone-200 bg-white p-6 sm:p-9"
                onSubmit={(e) => { e.preventDefault(); post(route('agents.accept', token)); }}>
                <p className="text-sm font-semibold text-brand-darker">Workspace invitation</p>
                <h1 className="break-words text-3xl font-semibold tracking-tight">Join {businessName}</h1>
                <p className="text-sm leading-relaxed text-slate-600">Review your agents’ reports and approve requests as <strong className="break-all">{email}</strong>.</p>
                {!existing && <>
                    <Field label="Your name" autoComplete="name" {...input('name')} />
                    <Field label="Create a password" type="password" autoComplete="new-password" {...input('password')} />
                    <Field label="Confirm password" type="password" autoComplete="new-password" {...input('password_confirmation')} />
                </>}
                <button type="submit" disabled={processing} className={SUBMIT}>{processing ? 'Joining…' : 'Accept invitation'}</button>
            </form>
        </AgentLayout>
    );
}
