import { FIELD, Field } from '@/Components/Forms';
import { useForm } from '@inertiajs/react';

export function monitorFields(role, saved = {}) {
    const shared = {
        monitor: true, paths: saved.paths ?? '', page_limit: saved.page_limit ?? 10,
        monitor_frequency: saved.monitor_frequency ?? 'weekly',
    };
    return role === 'seo_auditor'
        ? { ...shared, search_console: saved.search_console ?? false, rendered: saved.rendered ?? false }
        : {
            ...shared, event_name: saved.event_name ?? '', destination: saved.destination ?? '',
            required_fields: saved.required_fields ?? '', value_cents: saved.value_cents ?? '', managed_gtm: saved.managed_gtm ?? false,
        };
}

function Toggle({ title, children, checked, onChange }) {
    return <label className="flex cursor-pointer items-start gap-3">
        <input type="checkbox" className="mt-1 rounded border-stone-400 text-brand-dark focus:ring-brand-dark" checked={checked}
            onChange={(e) => onChange(e.target.checked)} />
        <span className="text-sm font-medium text-slate-800">{title}
            <span className="mt-1 block text-xs font-normal leading-5 text-slate-600">{children}</span>
        </span>
    </label>;
}

export function MonitorFields({ data, update, onMode, owner = false }) {
    const input = (key) => ({ id: key, value: data[key], onChange: (e) => update(key, e.target.value) });
    return <div className="space-y-4">
        <label className="block text-sm font-medium text-slate-700">Inspection scope
            <select className={FIELD + ' mt-1.5'} value={data.monitor ? 'monitor' : 'single'} onChange={(e) => onMode(e.target.value === 'monitor')}>
                <option value="single">Single page · source only</option>
                <option value="monitor">Monitored pages · track issues and fixes</option>
            </select>
        </label>
        {data.monitor && <div className="space-y-5 rounded-xl border border-stone-200 bg-stone-50 p-4">
            <div>
                <label htmlFor="paths" className="text-sm font-semibold text-slate-800">Additional approved paths</label>
                <textarea {...input('paths')} placeholder={'/contact\n/services/*'} maxLength={5000} rows={3} className={FIELD + ' mt-1.5 font-mono'} />
                <p className="mt-1 text-xs leading-5 text-slate-600">Enter one path per line on the business website. Exact paths are always checked. Use /services/* to follow links under that path, or /* for all public paths. Leave blank for the starting page only.</p>
            </div>
            <div className="grid items-start gap-4 sm:grid-cols-2">
                <Field {...input('page_limit')} type="number" required min="1" max="20" step="1" label="Page limit (1–20)" />
                {!owner && <label className="block text-sm font-medium text-slate-700">Frequency if scheduled
                    <select {...input('monitor_frequency')} className={FIELD + ' mt-1.5'}>
                        <option value="weekly">Weekly</option><option value="daily">Daily</option>
                    </select>
                </label>}
            </div>
            {data.role === 'seo_auditor' ? !owner && <>
                <Toggle title="Inspect rendered HTML" checked={data.rendered} onChange={(v) => update('rendered', v)}>
                    Use the isolated browser to check pages after JavaScript runs. Source-only results are labelled if rendering fails.
                </Toggle>
                <Toggle title="Include Search Console evidence" checked={data.search_console} onChange={(v) => update('search_console', v)}>
                    Uses a verified property bound to this business. Missing access leaves indexing and search traffic unknown.
                </Toggle>
            </> : <>
                <div className="border-t border-stone-200 pt-4">
                    <h3 className="text-sm font-semibold">Test an event (optional)</h3>
                    <p className="mt-1 text-xs leading-5 text-slate-600">The starting page needs the siteToSpendTagTest hook. Test completion, repeat, abandonment and denied consent with synthetic data. The browser blocks delivery.</p>
                </div>
                <div className="grid items-start gap-4 sm:grid-cols-2">
                    <Field {...input('event_name')} label="Event name" maxLength={40} placeholder="generate_lead" />
                    <Field {...input('destination')} label="GA4 destination" required={!!data.event_name} maxLength={34} placeholder="G-XXXXXXXXXX" />
                    <Field {...input('required_fields')} label="Required fields" placeholder="transaction_id, currency" maxLength={500} />
                    <Field {...input('value_cents')} label="Expected value in cents" type="number" min="0" step="1" placeholder="10000" />
                </div>
                {!owner && <Toggle title="Review the managed GTM container" checked={data.managed_gtm} onChange={(v) => update('managed_gtm', v)}>
                    Requires an existing container linked by SiteToSpend. Inspection is read-only. Pausing or restoring a verified duplicate requires separate business approval for that version.
                </Toggle>}
            </>}
        </div>}
    </div>;
}

export function ChangeReview({ plan, children }) {
    return <section className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950">
        <div><h4 className="font-semibold">{plan.title}</h4>
            <p className="break-all font-mono text-xs">{plan.container_id} · Live version {plan.version}</p></div>
        <p>{plan.detail}</p>
        <dl className="grid grid-cols-2 gap-3 rounded-lg bg-white p-3">
            <div><dt className="text-xs text-slate-500">Current</dt><dd className="font-semibold">{plan.before}</dd></div>
            <div><dt className="text-xs text-slate-500">Proposed</dt><dd className="font-semibold">{plan.after}</dd></div>
        </dl>
        <p>{plan.risk} {plan.recovery}</p>
        {children}
    </section>;
}

export function PagesChecked({ pages }) {
    return <details className="mt-4 border-t border-stone-200 pt-4 text-sm">
        <summary className="cursor-pointer font-semibold text-brand-darker">Page evidence · {pages.length}</summary>
        <ul className="mt-2 divide-y divide-stone-200">
            {pages.map((page) => <li key={page.url} className="py-3">
                <p className="break-all font-medium">{page.url}</p>
                <p className="mt-1 break-words text-slate-600">{page.result}</p>
            </li>)}
        </ul>
    </details>;
}

export function OwnerMonitor({ hire, business }) {
    const form = useForm({
        ...monitorFields(hire.role, hire.monitorScope || {}), monitor: hire.monitored, version: hire.monitorVersion,
    });
    return <details className="mt-4 text-sm">
        <summary className="cursor-pointer font-semibold text-brand-darker">{hire.monitored ? 'Edit monitored pages' : 'Track issues and retest fixes'}</summary>
        <form className="mt-3 space-y-3" onSubmit={(e) => {
            e.preventDefault();
            form.post(route('agents.monitor', [business.uuid, hire.uuid]), { preserveScroll: true });
        }}>
            <MonitorFields owner data={{ ...form.data, role: hire.role }} update={form.setData} onMode={(monitor) => form.setData('monitor', monitor)} />
            <p className="text-xs leading-5 text-slate-600">Saving changes starts a new read-only check and replaces any check in progress. The same scope applies to future runs. Changing the paths or event starts a separate issue history.</p>
            {Object.keys(form.errors).length > 0 && <p role="alert" className="text-red-800">{Object.values(form.errors)[0]}</p>}
            <button disabled={form.processing || (!form.data.monitor && !hire.monitored)} className="rounded-lg bg-brand-dark px-4 py-2 font-semibold text-white disabled:opacity-50">
                {form.processing ? 'Starting…' : hire.monitored && !form.isDirty ? 'Recheck now' : 'Save changes and check'}
            </button>
        </form>
    </details>;
}

function Receipt({ proof }) {
    return <p className="break-words text-xs leading-5 text-slate-600">
        {proof.reference} · {proof.tester} · {proof.recorded_at} · Issues {proof.issues.map((id) => id.slice(-12)).join(', ')}
    </p>;
}

export function DeliveryEvidence({ item, business, canRecord, retest }) {
    const { delivery } = item.report;
    const recorded = item.recordedReceipt;
    const form = useForm({ receipt_suffix: '', confirmed: false, retest: !!retest });
    return <section className="mt-4 space-y-2 break-words rounded-xl border border-stone-200 bg-stone-50 p-4 text-sm leading-6">
        <h4 className="font-semibold">Event delivery · {delivery.event} → {delivery.destination}</h4>
        <p>Browser check <strong>{delivery.browser}</strong>. Synthetic requests are blocked.</p>
        {delivery.verified
            ? <p className="font-medium text-emerald-800">The owner verified a separate GA4 receipt and the retest passed.</p>
            : <p className="font-medium text-amber-900">Delivery unverified{delivery.issues.length ? ' · Event issues remain open' : ''}.</p>}
        {delivery.receipt && <>
            <Receipt proof={delivery.receipt} />
            <p className="text-xs">Retest {delivery.retest.slice(-12)}{!delivery.verified && ' did not confirm the fix. Use a fresh test event.'}</p>
        </>}
        {recorded && <>
            <p>Receipt recorded after this inspection. Check the next inspection for the retest result.</p>
            <Receipt proof={recorded} />
        </>}
        {!recorded && canRecord && delivery.issues.length > 0 && <details className="pt-1">
            <summary className="cursor-pointer font-semibold text-brand-darker">Record a GA4 receipt</summary>
            <form className="mt-3 space-y-3" onSubmit={(e) => {
                e.preventDefault();
                form.post(route('agents.receipt', [business.uuid, item.uuid]), { preserveScroll: true });
            }}>
                <p>After fixing the issue, verify a separate, consented test in GA4. Use only the last four letters or numbers of your test reference. Keep personal details and raw event data private.</p>
                <Field id="receipt_suffix" label="Last four characters of test reference" value={form.data.receipt_suffix}
                    onChange={(e) => form.setData('receipt_suffix', e.target.value)} required pattern="[a-zA-Z0-9]{4}" maxLength={4} />
                <Toggle title={'I verified that ' + delivery.event + ' arrived exactly once in ' + delivery.destination + '.'}
                    checked={form.data.confirmed} onChange={(v) => form.setData('confirmed', v)}>
                    {retest ? 'A read-only retest will start now.' : 'The next scheduled or operator check will retest this event.'}
                </Toggle>
                {Object.keys(form.errors).length > 0 && <p role="alert" className="text-red-800">{Object.values(form.errors)[0]}</p>}
                <button disabled={form.processing || !form.data.confirmed} className="rounded-lg bg-brand-dark px-4 py-2 font-semibold text-white disabled:opacity-50">
                    {retest ? 'Record receipt and retest' : 'Record receipt'}
                </button>
            </form>
        </details>}
    </section>;
}
