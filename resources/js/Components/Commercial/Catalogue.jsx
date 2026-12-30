import { Link } from '@inertiajs/react';
import {
    ArrowUpRightIcon, ChartBarIcon, ChartPieIcon, ChatBubbleLeftRightIcon, CodeBracketIcon, CursorArrowRaysIcon,
    DocumentTextIcon, IdentificationIcon, MagnifyingGlassIcon, MapPinIcon, MegaphoneIcon, PhotoIcon, ScaleIcon,
    ShoppingBagIcon, TagIcon, UserGroupIcon,
} from '@heroicons/react/24/outline';
import { BookLink } from './Layout';

const symbols = {
    'mcp-and-ai-integration': [CodeBracketIcon, 'bg-[#dfd7ff]'],
    'paid-advertising': [MegaphoneIcon, 'bg-[#ffd9c1]'],
    'in-house-marketing': [UserGroupIcon, 'bg-[#c8edda]'],
    'analytics-and-tracking': [ChartBarIcon, 'bg-[#ffeba6]'],
    'seo-and-ai-search': [MagnifyingGlassIcon, 'bg-[#cee4ff]'],
    'agentic-commerce': [ShoppingBagIcon, 'bg-[#ffd7d9]'],
    'maps-and-business-profiles': [MapPinIcon, 'bg-[#d6edb7]'],
    seo_auditor: [MagnifyingGlassIcon, 'bg-[#cee4ff]'],
    tag_manager: [TagIcon, 'bg-[#ffeba6]'],
    conversion_manager: [CursorArrowRaysIcon, 'bg-[#c8edda]'],
    reporting_analyst: [ChartPieIcon, 'bg-[#dfd7ff]'],
    paid_media_manager: [MegaphoneIcon, 'bg-[#ffd9c1]'],
    competitor_analyst: [ScaleIcon, 'bg-[#cee4ff]'],
    ad_creative_producer: [PhotoIcon, 'bg-[#ffd7d9]'],
    crm_lifecycle_manager: [IdentificationIcon, 'bg-[#ffeba6]'],
    social_media_manager: [ChatBubbleLeftRightIcon, 'bg-[#c8edda]'],
    content_marketing_manager: [DocumentTextIcon, 'bg-[#dfd7ff]'],
};

export function SymbolIcon({ id }) {
    const [Icon, colour] = symbols[id] ?? [UserGroupIcon, 'bg-[#ffd9c1]'];
    return <span className={'inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl ' + colour}>
        <Icon aria-hidden="true" className="h-6 w-6" strokeWidth={1.7} />
    </span>;
}

export function ServiceGrid({ services }) {
    return (
        <div className="mt-10 grid gap-5 md:grid-cols-2 lg:grid-cols-3">
            {services.map(({ slug, url, name, summary }) => (
                <Link key={slug} href={url} className="group rounded-2xl border border-stone-200 bg-white p-7 transition-colors hover:border-stone-500">
                    <div className="flex items-center justify-between">
                        <SymbolIcon id={slug} />
                        <ArrowUpRightIcon aria-hidden="true" className="h-5 w-5 transition-transform group-hover:-translate-y-1 group-hover:translate-x-1" />
                    </div>
                    <h3 className="mb-2 mt-6 text-2xl font-bold tracking-tight">{name}</h3>
                    <p className="leading-7 text-stone-600">{summary}</p>
                </Link>
            ))}
            <div className="flex flex-col items-start justify-center gap-5 rounded-2xl bg-[#191c24] p-8 text-white sm:p-10 lg:col-span-2">
                <h3 className="text-3xl font-bold tracking-tight">Where should you start?</h3>
                <p className="max-w-lg text-lg leading-7 text-stone-200">Bring one question about your marketing. We’ll help you work out which tools, data and people you need to answer it.</p>
                <BookLink />
            </div>
        </div>
    );
}

export function AgentList({ agents }) {
    return (
        <ul className="grid gap-x-10 gap-y-8 sm:grid-cols-2">
            {agents.map(agent => <li key={agent.key} className="flex items-start gap-4 border-t border-stone-300 pt-6">
                <SymbolIcon id={agent.key} />
                <div>
                    <h3 className="text-xl font-bold tracking-tight">{agent.name}</h3>
                    <p className="mt-2 leading-7 text-stone-600">{agent.description}</p>
                </div>
            </li>)}
        </ul>
    );
}
