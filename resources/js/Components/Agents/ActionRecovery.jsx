export default function ActionRecovery({ execution, status }) {
    const recovery = execution?.recovery;
    if (!recovery) return null;

    return <div className="space-y-1 rounded-xl bg-stone-50 p-4 text-sm leading-6 text-slate-700">
        <h4 className="font-semibold text-slate-900">{recovery.title}</h4>
        <p>{recovery.detail}</p>
        {recovery.at && <time dateTime={recovery.at}>{new Date(recovery.at).toLocaleString()}</time>}
        {status !== 'review' && <p className="break-all text-xs text-slate-600">Support reference · {execution.uuid}</p>}
    </div>;
}
