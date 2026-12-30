import { Link, useForm } from '@inertiajs/react';
import { CHECKBOX, Errors, LINK } from '@/Components/CreativeStudio/StudioControls';
import { ChannelIcon, PRIMARY, dayLabel } from './Controls';

export default function WeeklyDrafts({ ideas, channels, timezone, prepareUrl, compose, saved }) {
    const available = ideas.filter(idea => idea.day && !idea.preparedUrl);
    const form = useForm({
        work: ideas[0].work,
        channels: available.filter(idea => channels[idea.channel].connected).map(idea => idea.channel),
        time: '10:00',
    });
    function toggle(channel) {
        const chosen = form.data.channels;
        form.setData('channels', chosen.includes(channel) ? chosen.filter(item => item !== channel) : [...chosen, channel]);
    }
    function prepare(event) {
        event.preventDefault();
        if (form.processing || !form.data.channels.length) return;
        form.post(prepareUrl, { onSuccess: saved });
    }
    return <form onSubmit={prepare} className="mt-3 space-y-4">
        <p className="text-sm leading-6 text-slate-600">
            Save private drafts on the suggested dates or start one separately without a time. Each post needs its own approval before publishing.
        </p>
        <div className="grid gap-4 md:grid-cols-3">
            {ideas.map(idea => <article key={idea.channel} className="flex flex-col gap-3 rounded-xl bg-stone-50 p-4 text-sm">
                <h3 className="flex items-center gap-2 font-semibold">
                    <ChannelIcon channel={idea.channel} />{channels[idea.channel].label}
                </h3>
                <p className="leading-6 text-slate-700">{idea.message}</p>
                {idea.preparedUrl ? <Link className={LINK + ' mt-auto self-start'} href={idea.preparedUrl}>Open calendar entry</Link> : <>
                    {prepareUrl && idea.day ? <label className="mt-auto flex cursor-pointer items-center gap-2 font-medium">
                        <input className={CHECKBOX} type="checkbox" disabled={form.processing}
                            aria-label={'Include ' + channels[idea.channel].label}
                            checked={form.data.channels.includes(idea.channel)} onChange={() => toggle(idea.channel)} />
                        {dayLabel(idea.day, { dateStyle: 'medium' })}
                    </label> : <p className="mt-auto text-slate-600">{idea.day ? 'Consider ' + dayLabel(idea.day, { dateStyle: 'medium' }) : 'Choose a new date'}</p>}
                    <button type="button" className={LINK + ' self-start'} disabled={form.processing} onClick={() => compose(idea)}>
                        Start {channels[idea.channel].label} draft
                    </button>
                </>}
            </article>)}
        </div>
        {available.length > 0 && prepareUrl && <div className="flex flex-wrap items-center gap-3">
            <label className="flex flex-wrap items-center gap-3 text-sm font-medium">Planned time · {timezone}
                <input type="time" required className="rounded-lg border-stone-300" value={form.data.time}
                    disabled={form.processing} onChange={event => form.setData('time', event.target.value)} />
            </label>
            <button type="submit" className={PRIMARY} disabled={form.processing || !form.data.channels.length}>
                {form.processing ? 'Preparing…' : 'Save selected drafts'}
            </button>
        </div>}
        <Errors errors={form.errors} />
    </form>;
}
