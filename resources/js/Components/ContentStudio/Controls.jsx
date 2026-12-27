import { CameraIcon, BuildingStorefrontIcon, ChatBubbleOvalLeftIcon } from '@heroicons/react/24/outline';

export const PRIMARY = 'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-brand-dark px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-darker disabled:opacity-50';
export const FIELD = 'w-full rounded-lg border-stone-300 text-sm shadow-sm focus:border-brand-dark focus:ring-brand-dark';
export const limits = { facebook: 2000, instagram: 2200, google_business_profile: 1500 };
export const states = {
    draft: 'Draft', review: 'Needs approval', queued: 'Queued', scheduled: 'Scheduled', running: 'Posting',
    succeeded: 'Submitted', cancelled: 'Cancelled', expired: 'Expired', blocked: 'Blocked',
    unconfirmed: 'Check provider', confirmed_applied: 'Confirmed', confirmed_absent: 'Not posted',
};
export const colours = {
    facebook: 'bg-blue-50 text-blue-900 border-blue-200',
    instagram: 'bg-fuchsia-50 text-fuchsia-900 border-fuchsia-200',
    google_business_profile: 'bg-emerald-50 text-emerald-900 border-emerald-200',
};
export function ChannelIcon({ channel }) {
    const Icon = { instagram: CameraIcon, facebook: ChatBubbleOvalLeftIcon, google_business_profile: BuildingStorefrontIcon }[channel];
    return <Icon aria-hidden="true" className="h-4 w-4 shrink-0" />;
}
export function Status({ status }) {
    const style = ['expired', 'blocked', 'unconfirmed','review'].includes(status) ? 'bg-amber-50 text-amber-900' :
        ['scheduled','running','queued'].includes(status) ? 'bg-indigo-50 text-indigo-800' :
        ['confirmed_applied','succeeded'].includes(status) ? 'bg-emerald-50 text-emerald-800' : 'bg-stone-100 text-slate-700';
    return <span className={'rounded-full px-2.5 py-1 text-xs font-semibold ' + style}>{states[status]}</span>;
}
export const dayLabel = (value, options = { weekday: 'short', day: 'numeric', month: 'short' }) =>
    new Date(value + 'T12:00:00Z').toLocaleDateString('en-AU', { ...options, timeZone: 'UTC' });
