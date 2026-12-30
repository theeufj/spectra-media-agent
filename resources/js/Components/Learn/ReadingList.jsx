import { Link } from '@inertiajs/react';
import {
    ArrowRightIcon, BookOpenIcon, BriefcaseIcon, ChatBubbleLeftRightIcon, ListBulletIcon, QuestionMarkCircleIcon,
} from '@heroicons/react/24/outline';

const formats = {
    faqs: [QuestionMarkCircleIcon, 'FAQ', 'text-brand-darker'],
    'service-faqs': [ChatBubbleLeftRightIcon, 'Service FAQs', 'text-brand-darker'],
    'how-to': [ListBulletIcon, 'How-to guide', 'text-teal-800'],
    glossary: [BookOpenIcon, 'Glossary', 'text-indigo-800'],
    'use-cases': [BriefcaseIcon, 'Use case', 'text-sky-800'],
};

export function Format({ section }) {
    const [Icon, label, colour] = formats[section];
    return <span className={`inline-flex shrink-0 items-center gap-1.5 font-semibold ${colour}`}>
        <Icon aria-hidden="true" className="h-5 w-5" /> {label}
    </span>;
}

export function readingLength(item) {
    if (item.section === 'service-faqs') {
        return `${item.questionCount} ${item.questionCount === 1 ? 'question' : 'questions'}`;
    }
    return `${item.minutes} min read`;
}

export default function ReadingList({ items, topics }) {
    return (
        <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {items.map(item => (
                <li key={item.url} className="min-w-0">
                    <Link href={item.url} aria-label={item.title}
                        className="group flex h-full flex-col rounded-2xl border border-stone-200 bg-white p-6 shadow-sm transition hover:border-stone-400 hover:shadow-md focus-visible:outline-brand-dark">
                        <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-slate-600">
                            <Format section={item.section} />
                            <span aria-hidden="true">/</span>
                            {topics.find(({ key }) => key === item.topic)?.label}
                        </div>
                        <h3 className="mb-2 mt-4 text-xl font-semibold leading-snug tracking-tight group-hover:text-brand-darker">{item.title}</h3>
                        <p className={`mb-6 leading-6 text-slate-600 ${item.section === 'service-faqs' ? '' : 'line-clamp-3'}`}>{item.summary}</p>
                        <div className="mt-auto flex items-center justify-between text-sm text-slate-600">
                            {readingLength(item)}
                            <ArrowRightIcon aria-hidden="true" className="h-5 w-5 text-brand-dark motion-safe:transition-transform motion-safe:group-hover:translate-x-1" />
                        </div>
                    </Link>
                </li>
            ))}
        </ul>
    );
}
