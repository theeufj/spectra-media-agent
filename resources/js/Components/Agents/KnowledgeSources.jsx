const methods = { direct: 'Note', text: 'Text match', semantic: 'Meaning match', exact: 'Exact rate' };

export function Citation({ source }) {
    return <span className="break-words">
        <span className="font-semibold text-slate-800">{source.title}</span>
        {' · v' + source.version + ' · ' + methods[source.method]}
        {source.position != null && ' · Section ' + source.position}
    </span>;
}

export default function KnowledgeSources({ label, sources }) {
    if (!sources?.length) return null;
    return <details className="min-w-0 rounded-xl bg-stone-50 px-4 py-3 text-sm text-slate-600">
        <summary className="cursor-pointer font-semibold text-slate-800">{label} ({sources.length})</summary>
        <ul className="mt-2 space-y-1 text-xs leading-5">
            {sources.map((source, index) => <li key={index}><Citation source={source} /></li>)}
        </ul>
    </details>;
}
