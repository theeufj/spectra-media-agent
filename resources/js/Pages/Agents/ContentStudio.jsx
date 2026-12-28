import { useState } from 'react';
import { Head, Link, router, usePoll } from '@inertiajs/react';
import {
    ArrowLeftIcon, CalendarDaysIcon, ChevronLeftIcon, ChevronRightIcon, LinkIcon, ListBulletIcon, PaintBrushIcon, PlusIcon,
} from '@heroicons/react/24/outline';
import AgentLayout from '@/Layouts/AgentLayout';
import { BUTTON, LINK } from '@/Components/CreativeStudio/StudioControls';
import { ChannelIcon, PRIMARY, Status, colours, states, dayLabel } from '@/Components/ContentStudio/Controls';
import PostComposer from '@/Components/ContentStudio/PostComposer';
import PublishingAccess, { PublishingSummary } from '@/Components/ContentStudio/PublishingAccess';
import PostReview from '@/Components/ContentStudio/PostReview';

const stamp = date => date.toISOString().slice(0,10);
function monthDays(month) {
    const start = new Date(month + '-01T12:00:00Z');
    const first = (start.getUTCDay() + 6) % 7;
    const last = new Date(start);
    last.setUTCMonth(last.getUTCMonth() + 1, 0);
    return Array.from({length: Math.ceil((first + last.getUTCDate()) / 7) * 7}, (_, index) => {
        const day = new Date(start);
        day.setUTCDate(1 - first + index);
        return stamp(day);
    });
}
const dateFor = (day, month, today) => day.startsWith(month) ? day : today.startsWith(month) ? today : month + '-01';
const time = item => item.schedule ? item.schedule.slice(11) : 'No time';
const days = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
const panel = 'min-w-0 rounded-2xl border border-stone-200 bg-white shadow-sm';

function Updates() {
    usePoll(15000, { only: ['posts', 'channels', 'assets', 'today'] });
    return null;
}

function MonthGrid({ month, today, selected, choose, grouped, channels, show }) {
    return <div className="border-t border-stone-200">
        <div className="grid grid-cols-7 bg-stone-50">
            {days.map(name => <span key={name} className="py-3 text-center text-xs font-semibold text-slate-600">{name}</span>)}
        </div>
        <div className="grid grid-cols-7">
            {monthDays(month).map(day => {
                const posts = grouped[day] || [];
                const label = dayLabel(day, {dateStyle:'full'});
                const active = day === selected;
                const muted = !day.startsWith(month);
                return <div key={day} className={'relative min-h-[4.6rem] min-w-0 border-r border-t border-stone-200 p-1 last:border-r-0 sm:min-h-28 sm:p-1.5 [&:nth-child(7n)]:border-r-0 ' +
                    (muted ? 'bg-stone-50' : active ? 'bg-orange-50/60 ring-2 ring-inset ring-brand-dark' : 'hover:bg-stone-50')}>
                    <button type="button" aria-label={label + ', ' + posts.length + ' posts'} aria-pressed={active} disabled={muted}
                        onClick={() => choose(day)} className="absolute inset-0 flex w-full items-start justify-center p-1 pt-2 sm:justify-start sm:p-2">
                        <span className={'inline-flex h-7 w-7 items-center justify-center rounded-full text-sm font-medium ' +
                            (day === today ? 'bg-brand-dark text-white' : muted ? 'text-stone-400' : 'text-slate-900')}>{Number(day.slice(-2))}</span>
                    </button>
                    <div className="pointer-events-none relative mt-9 flex flex-wrap justify-center gap-1 sm:block sm:space-y-1">
                        {posts.slice(0,2).map(p => <button key={p.uuid} type="button" onClick={() => { choose(day); show(p); }}
                            title={channels[p.channel].label + ' · ' + states[p.status] + ' · ' + p.input.message}
                            aria-label={channels[p.channel].label + ' ' + time(p) + ', ' + states[p.status] + ', ' + p.input.message}
                            className={'pointer-events-auto flex max-w-full items-center gap-1 rounded-md border p-0.5 text-left text-xs sm:w-full sm:py-1 ' + colours[p.channel]}>
                            <ChannelIcon channel={p.channel} />
                            <span className="hidden truncate sm:block">{p.status === 'scheduled' ? time(p) : p.status === 'review' ? 'Review' : states[p.status]}</span>
                        </button>)}
                        {posts.length > 2 && <span className="block px-1 text-xs font-semibold text-slate-600">+{posts.length - 2}</span>}
                    </div>
                </div>;
            })}
        </div>
    </div>;
}

function Entry({ item, show, assets, channels }) {
    const image = assets.find(a => a.uuid === item.input.asset_uuid);
    return <button type="button" onClick={() => show(item)}
        className="block w-full min-w-0 space-y-2 rounded-xl border border-stone-200 bg-white p-4 text-left hover:border-brand-dark focus:ring-brand-dark">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="inline-flex items-center gap-2 text-sm font-semibold">
                <span className={'rounded-md border p-1 ' + colours[item.channel]}><ChannelIcon channel={item.channel} /></span>
                {channels[item.channel].label}
            </span>
            <Status status={item.status} />
        </div>
        <div className="flex items-start gap-3">
            {image && <img className="h-14 w-14 shrink-0 rounded-lg object-cover" src={image.thumbnailUrl} alt="" />}
            <p className="line-clamp-3 break-words text-sm leading-6 text-slate-700">{item.input.message}</p>
        </div>
        <div className="flex items-center justify-between text-xs font-medium text-slate-600">
            <span>{dayLabel(item.day)} · {time(item)}</span>
            <ChevronRightIcon className="h-4 w-4" />
        </div>
    </button>;
}

export default function ContentStudio({ business, indexUrl, workspaceUrl, studioUrl, month, today, timezone, channels, posts, focus, assets, copy, socialDrafts = [], showSocialDrafts, publishing, publishingError }) {
    const focused = posts.find(p => p.uuid === focus);
    const [selected, setSelected] = useState(focused?.day || dateFor(today, month, today));
    const [filter, setFilter] = useState('');
    const [list, setList] = useState(false);
    const [dialog, setDialog] = useState(focused ? { uuid: focus } : null);
    const viewing = posts.find(item => item.uuid === dialog?.uuid);
    const visible = posts.filter(p => !filter || p.channel === filter);
    const grouped = visible.reduce((items, item) => { (items[item.day] ??= []).push(item); return items; }, {});
    const selectedDay = dateFor(selected,month,today);
    const entries = grouped[selectedDay] || [];
    const show = post => setDialog({uuid:post.uuid});
    const close = () => setDialog(null);
    const manage = publishing ? () => setDialog({ access: true }) : null;
    const accessing = publishing && (dialog?.access || publishing.pending);
    const add = day => setDialog({compose:true, day:day > today ? day : ''});
    function navigate(delta) {
        const date = new Date(month + '-01T12:00:00Z');
        date.setUTCMonth(date.getUTCMonth() + delta);
        const next = delta ? stamp(date).slice(0,7) : today.slice(0,7);
        if (month === next) return setSelected(today);
        router.get(indexUrl, { month:next }, { preserveState:true, preserveScroll:true,
            onSuccess: () => { setSelected(dateFor(today,next,today)); close(); } });
    }
    function saved({ props }) {
        const next = props.posts?.find(p => p.uuid === props.focus);
        if (next) {
            setSelected(next.day);
            setFilter('');
            show(next);
        } else close();
    }
    const rows = items => items.map(item => <Entry key={item.uuid} item={item} channels={channels} assets={assets} show={show} />);
    const title = dayLabel(month + '-01', {month:'long',year:'numeric'});
    return <AgentLayout businessUuid={business.uuid}>
        <Head title={'Content Studio · ' + business.name} />
        {!accessing && !dialog?.compose && posts.some(p => ['running','queued','review','scheduled'].includes(p.status)) && <Updates />}
        <div className="-my-4 space-y-6 sm:-my-8">
            <header className="flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    <Link href={workspaceUrl} className={LINK + ' inline-flex items-center gap-2'}><ArrowLeftIcon className="h-4 w-4" />{business.name}</Link>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl">Content Studio</h1>
                    <p className="mt-2 text-sm text-slate-600">Plan posts across your channels. Review each one before it goes live.</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {manage && <button className={BUTTON} onClick={manage}><LinkIcon className="h-4 w-4"/>
                        {Object.values(channels).some(target => target.bound) ? 'Manage channels' : 'Connect channels'}
                    </button>}
                    {studioUrl && <Link href={studioUrl} className={BUTTON}><PaintBrushIcon className="h-4 w-4" />Creative Studio</Link>}
                    <button className={PRIMARY} onClick={()=>add(selectedDay)}><PlusIcon className="h-4 w-4" />New post</button>
                </div>
            </header>
            {showSocialDrafts && !socialDrafts.length && <p role="status" className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
                These suggestions are no longer available. Check the latest Social Media Manager report and source access.
            </p>}
            {socialDrafts.length > 0 && <details open={showSocialDrafts} className={panel + ' p-4 sm:p-5'}>
                <summary className="cursor-pointer font-semibold">Caption ideas from Social Media Manager · {socialDrafts.length}</summary>
                <p className="mt-2 text-sm text-slate-600">Check the suggested dates against your calendar. Starting a draft leaves the publishing time blank.</p>
                <div className="mt-4 grid gap-4 md:grid-cols-3">
                    {socialDrafts.map(draft => <article key={draft.channel} className="flex flex-col gap-3 rounded-xl bg-stone-50 p-4 text-sm">
                        <h3 className="flex items-center gap-2 font-semibold"><ChannelIcon channel={draft.channel} />{channels[draft.channel].label}</h3>
                        <p className="leading-6 text-slate-700">{draft.message}</p>
                        <p className="mt-auto text-slate-600">{draft.day ? 'Consider ' + dayLabel(draft.day, { dateStyle: 'medium' }) : 'Choose a new date'}</p>
                        <button type="button" className={LINK + ' self-start'} onClick={() => setDialog({ compose:true, draft })}>
                            Start {channels[draft.channel].label} draft
                        </button>
                    </article>)}
                </div>
            </details>}
            {!accessing && publishingError && <p role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">{publishingError}</p>}
            <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Filter by channel">
                <button className={BUTTON + (!filter ? ' ring-2 ring-inset ring-slate-700' : '')} aria-pressed={!filter} onClick={() => setFilter('')}>All channels</button>
                {Object.entries(channels).map(([key,value]) => <button key={key} onClick={() => setFilter(filter === key ? '' : key)}
                    aria-pressed={filter===key} aria-label={value.label + (value.connected ? ' Connected' : ' Drafts only')} className={BUTTON + (filter===key ? ' ring-2 ring-inset ring-slate-700' : '')}>
                    <span className={'rounded p-0.5 ' + colours[key]}><ChannelIcon channel={key} /></span>
                    {value.label}
                    <span className={'h-2 w-2 rounded-full ' + (value.connected ? 'bg-emerald-600' : 'bg-stone-300')} />

                </button>)}
                <span className="text-sm text-slate-600 sm:ml-auto">Times in {timezone}</span>
            </div>
            <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <section className={panel + ' self-start overflow-hidden'} aria-label="Publishing calendar">
                    <div className="flex flex-wrap items-center justify-between gap-3 p-4 sm:p-5">
                        <div className="flex items-center gap-2">
                            <button aria-label="Previous month" className={BUTTON} onClick={()=>navigate(-1)}><ChevronLeftIcon className="h-4 w-4" /></button>
                            <h2 className="min-w-36 text-center text-lg font-semibold tracking-tight sm:min-w-44 sm:text-xl">{title}</h2>
                            <button aria-label="Next month" className={BUTTON} onClick={()=>navigate(1)}><ChevronRightIcon className="h-4 w-4" /></button>
                        </div>
                        <div className="flex gap-2">
                            <button className={LINK + ' mr-2'} onClick={()=>navigate(0)}>Today</button>
                            <button aria-pressed={!list} aria-label="Month view" className={BUTTON + (!list ? ' ring-1 ring-slate-700' : '')} onClick={()=>setList(false)}><CalendarDaysIcon className="h-5 w-5" /></button>
                            <button aria-pressed={list} aria-label="List view" className={BUTTON + (list ? ' ring-1 ring-slate-700' : '')} onClick={()=>setList(true)}><ListBulletIcon className="h-5 w-5" /></button>
                        </div>
                    </div>
                    {list ? <div className="space-y-3 border-t border-stone-200 p-4">
                        {visible.length ? rows(visible) : <p className="p-8 text-center text-sm text-slate-600">No posts this month for this selection.</p>}
                    </div> : <MonthGrid month={month} today={today} selected={selectedDay} choose={setSelected} grouped={grouped} channels={channels} show={show} />}
                </section>
                <aside className="min-w-0 space-y-4">
                    {!list && <section className={panel + ' space-y-4 p-4'}>
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-lg font-semibold">{dayLabel(selectedDay, { weekday:'long', day:'numeric',month:'short' })}</h2>
                            <button className={LINK} onClick={()=>add(selectedDay)}>+ Add post</button>
                        </div>
                        {entries.length ? rows(entries) : <p className="rounded-xl bg-stone-50 px-4 py-8 text-center text-sm text-slate-600">No posts for this day.</p>}
                    </section>}
                    <section className={panel + ' space-y-4 p-5'}>
                        <PublishingSummary channels={channels} manage={manage} />
                    </section>
                </aside>
            </div>
        </div>
        {accessing ? <PublishingAccess key={publishing.pending?.id || 'manage'} channels={channels} publishing={publishing} error={publishingError} close={close} /> :
            dialog?.compose ? <PostComposer post={viewing} duplicate={dialog.duplicate} day={dialog.day} defaults={dialog.draft?.channel || filter} initialCaption={dialog.draft?.message}
            channels={channels} assets={assets} studioUrl={studioUrl} copy={copy} timezone={timezone} indexUrl={indexUrl} close={close} saved={saved} /> :
            viewing && <PostReview key={viewing.uuid + viewing.status} post={viewing} channels={channels} assets={assets} timezone={timezone}
                manage={manage} close={close} saved={saved} edit={duplicate => setDialog({uuid:viewing.uuid,compose:true,duplicate})} />}
    </AgentLayout>;
}
