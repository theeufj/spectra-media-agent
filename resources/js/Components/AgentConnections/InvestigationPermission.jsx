import { useId } from 'react';
import { CHECKBOX } from '@/Components/CreativeStudio/StudioControls';

export function ConnectionAccess({ canInvestigate }) {
    return <span className={'inline-block rounded-full px-2.5 py-1 text-xs font-semibold '
        + (canInvestigate ? 'bg-brand-tint-10 text-brand-darker' : 'bg-stone-100 text-slate-700')}>
        {canInvestigate ? 'Reports & investigations' : 'Read-only access'}
    </span>;
}

export default function InvestigationPermission({ checked, onChange, disabled }) {
    const hint = useId();
    return <div className={'rounded-xl border p-4 text-sm leading-6 '
        + (checked ? 'border-brand-dark bg-brand-tint-10' : 'border-stone-200')}>
        <label className="flex items-start gap-3 font-semibold text-slate-950">
            <input type="checkbox" className={CHECKBOX + ' mt-1 shrink-0'} aria-describedby={hint}
                checked={checked} disabled={disabled} onChange={(event) => onChange(event.target.checked)} />
            Allow Marketing Manager investigations
        </label>
        <p id={hint} className="mt-1 pl-7 text-slate-700">
            Your AI app can start work with the selected active agents. Runs may use credits and create drafts.
            Your usual approvals apply. The app can’t publish or change ads.
            Questions appear in the business workspace. Other apps with access to these agents can read their new reports.
        </p>
    </div>;
}
