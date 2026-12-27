import { Head, useForm, usePage } from '@inertiajs/react';
import AgentLayout from '@/Layouts/AgentLayout';
import PlatformIcon from '@/Components/PlatformIcon';
import { Field, OAUTH_BUTTON, SUBMIT } from '@/Components/Forms';

export default function Invitation({ businessName, email, existing, token, googleOnly = false, member = false, agents = [] }) {
    const { data, setData, errors, processing, post } = useForm(existing || googleOnly ? {} : { name: '', password: '', password_confirmation: '' });
    const googleError = usePage().props.errors?.google;
    const input = (id) => ({ id, value: data[id], error: errors[id], onChange: (e) => setData(id, e.target.value), required: true });

    return (
        <AgentLayout account={!existing}>
            <Head title="Workspace invitation" />
            <form className="mx-auto w-full max-w-md space-y-5 rounded-2xl border border-stone-200 bg-white p-6 sm:p-9"
                onSubmit={(e) => { e.preventDefault(); post(route('agents.accept', token)); }}>
                <p className="text-sm font-semibold text-brand-darker">Workspace invitation</p>
                <h1 className="break-words text-3xl font-semibold tracking-tight">
                    {googleOnly && businessName === email ? 'Meet your agents' : <>Join {businessName}</>}
                </h1>
                {agents.length > 0 && <ul aria-label="Your agents" className="divide-y divide-stone-200 rounded-xl border border-stone-200 bg-stone-50 px-4">
                    {agents.map((agent) => <li key={agent} className="py-3 font-medium">{agent}</li>)}
                </ul>}
                {googleOnly ? <>
                    <p className="text-sm leading-relaxed text-slate-600">
                        Sign in as <strong className="break-all">{email}</strong> to accept your invitation. {member ? 'You can view workspace reports and review drafts shared with you.' : 'You’ll then choose which tools to share with your agents.'}
                    </p>
                    {googleError && <p role="alert" className="text-sm font-medium text-red-700">{googleError}</p>}
                    <button type="submit" disabled={processing} className={OAUTH_BUTTON}>
                        <PlatformIcon slug="google" />{processing ? 'Opening Google…' : 'Sign in with Google'}
                    </button>
                    <p className="text-sm leading-relaxed text-slate-600">Signing in only confirms your identity. {member ? 'Owners manage connections and approvals.' : 'Tool access starts read-only. Changes require your approval.'}</p>
                </> : <>
                    <p className="text-sm leading-relaxed text-slate-600">Review your agents’ reports and approve requests as <strong className="break-all">{email}</strong>.</p>
                    {!existing && <>
                        <Field label="Your name" autoComplete="name" {...input('name')} />
                        <Field label="Create a password" type="password" autoComplete="new-password" {...input('password')} />
                        <Field label="Confirm password" type="password" autoComplete="new-password" {...input('password_confirmation')} />
                    </>}
                    <button type="submit" disabled={processing} className={SUBMIT}>{processing ? 'Joining…' : 'Accept invitation'}</button>
                </>}
            </form>
        </AgentLayout>
    );
}
