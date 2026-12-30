import { Link } from '@inertiajs/react';
import { useTenant } from '@/hooks/useTenant';

export default function AgentWordmark() {
    const tenant = useTenant();
    return (
        <Link href={route('landing')} className="inline-flex items-center gap-2 text-2xl font-bold tracking-tight">
            <svg aria-hidden="true" viewBox="0 0 32 32" className="h-8 w-8 text-brand-primary" fill="none" stroke="currentColor" strokeWidth="4">
                <path d="M2 16h28M16 2v28M6 6l20 20M6 26 26 6" />
            </svg>
            {tenant.logo_text}
        </Link>
    );
}
