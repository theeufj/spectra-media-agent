import { Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AdminSearch from '@/Components/AdminSearch';

const NavLink = ({ href, active, children }) => (
    <Link
        href={href}
        className={`flex items-center px-4 py-2 text-sm font-medium rounded-md transition-colors duration-150 ${
            active
                ? 'bg-brand-primary text-white'
                : 'text-gray-600 hover:bg-gray-100 hover:text-gray-900'
        }`}
    >
        {children}
    </Link>
);

const SectionHeader = ({ children }) => (
    <div className="px-4 py-2 text-xs font-semibold text-gray-500 uppercase tracking-wider mt-4 first:mt-0">
        {children}
    </div>
);

export default function SideNav() {
    const { url, props } = usePage();
    const [expanded, setExpanded] = useState(false);

    /*
     * w-64 is a quarter of a 390px screen, and the admin shell is a plain flex
     * row — so on a phone the sidebar took 256px and squeezed every admin
     * page's content column down to about 100px, which then pushed the
     * document sideways. Full width above the content on small screens, fixed
     * column from lg.
     */
    return (
        <div className="w-full shrink-0 bg-white shadow-lg lg:min-h-screen lg:w-64">
            <div className="px-6 py-4 flex items-center justify-between">
                <h2 className="text-lg font-semibold text-gray-800">Admin Menu</h2>
                <button type="button" onClick={() => setExpanded(value => !value)} aria-expanded={expanded} aria-controls="admin-navigation" className="lg:hidden rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700">
                    {expanded ? 'Close menu' : 'Open menu'}
                </button>
            </div>
            <AdminSearch />
            <nav id="admin-navigation" aria-label="Administration" className={`${expanded ? 'block' : 'hidden'} lg:block mt-4 px-4 pb-4`}>
                {/* Users & Customers */}
                <SectionHeader>Users & Customers</SectionHeader>
                <div className="space-y-2">
                    {props?.agentOperations && <NavLink href={route('admin.agents.index')} active={url.startsWith('/admin/agents')}>
                        Agent workspaces
                    </NavLink>}
                    <NavLink href={route('admin.users.index')} active={url.startsWith('/admin/users')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M15 21a6 6 0 00-9-5.197m0 0A5.975 5.975 0 005 10a5.975 5.975 0 00-2-3.354m12 0a5.975 5.975 0 00-2-3.354M4 21a6 6 0 009 5.197"></path></svg>
                        <span>Users</span>
                    </NavLink>
                    <NavLink href={route('admin.customers.index')} active={url.startsWith('/admin/customers')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                        <span>Customers</span>
                    </NavLink>
                </div>

                {/* Analytics & Monitoring */}
                <SectionHeader>Analytics & Monitoring</SectionHeader>
                <div className="space-y-2">
                    <NavLink href={route('admin.dashboard')} active={url.startsWith('/admin/dashboard')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M16 8v8m-4-5v5m-4-2v2m-2 4h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
                        <span>Usage &amp; Adoption</span>
                    </NavLink>
                    <NavLink href={route('admin.revenue.index')} active={url.startsWith('/admin/revenue')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        <span>Revenue</span>
                    </NavLink>
                    <NavLink href={route('admin.execution.metrics')} active={url.startsWith('/admin/execution')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path></svg>
                        <span>Execution Metrics</span>
                    </NavLink>
                    <NavLink href={route('admin.activity.index')} active={url.startsWith('/admin/activity')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        <span>Activity Logs</span>
                    </NavLink>
                    <NavLink href={route('admin.conversions.index')} active={url.startsWith('/admin/conversions')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                        <span>Conversion Tracking</span>
                    </NavLink>
                    <NavLink href={route('admin.ai-costs.index')} active={url.startsWith('/admin/ai-costs')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" /></svg>
                        <span>AI Costs</span>
                    </NavLink>
                    <NavLink href={route('admin.agent-observatory')} active={url.startsWith('/admin/agent-observatory')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M2 12h5l3-8 4 16 3-8h5" /></svg>
                        <span>Agent Observatory</span>
                    </NavLink>
                    <NavLink href={route('admin.automation-health')} active={url.startsWith('/admin/automation-health')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M13 10V3L4 14h7v7l9-11h-7z" /></svg>
                        <span>Automation Health</span>
                    </NavLink>
                </div>

                {/* System */}
                <SectionHeader>System</SectionHeader>
                <div className="space-y-2">
                    <NavLink href={route('admin.health.index')} active={url.startsWith('/admin/system-health')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                        <span>System Health</span>
                    </NavLink>
                    <NavLink href={route('admin.platforms.index')} active={url.startsWith('/admin/platforms')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
                        <span>Platforms</span>
                    </NavLink>
                    <NavLink href={route('admin.settings.index')} active={url.startsWith('/admin/settings')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                        <span>Settings</span>
                    </NavLink>
                    <NavLink href={route('admin.plans.index')} active={url.startsWith('/admin/plans')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path></svg>
                        <span>Plans</span>
                    </NavLink>
                    <NavLink href={route('admin.mcc-accounts.index')} active={url.startsWith('/admin/mcc-accounts')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
                        <span>MCC Accounts</span>
                    </NavLink>
                    <NavLink href={route('admin.feature-flags.index')} active={url.startsWith('/admin/feature-flags')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 21v-4m0 0V5a2 2 0 012-2h6.5l1 1H21l-3 6 3 6h-8.5l-1-1H5a2 2 0 00-2 2zm9-13.5V9"></path></svg>
                        <span>Feature Flags</span>
                    </NavLink>
                    <NavLink href={route('admin.runtime-exceptions.index')} active={url.startsWith('/admin/runtime-exceptions')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path></svg>
                        <span>Runtime Exceptions</span>
                    </NavLink>
                </div>

                {/* Communication */}
                <SectionHeader>Communication</SectionHeader>
                <div className="space-y-2">
                    <NavLink href={route('admin.notifications.index')} active={url === '/admin/notifications'}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                        <span>Notifications</span>
                    </NavLink>
                    <NavLink href={route('admin.email-sequences.index')} active={url.startsWith('/admin/email-sequences')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" /></svg>
                        <span>Email Sequences</span>
                    </NavLink>
                    <NavLink href={route('admin.notification-templates.index')} active={url.startsWith('/admin/notification-templates')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                        <span>Email Templates</span>
                    </NavLink>
                    <NavLink href={route('admin.support-tickets.index')} active={url.startsWith('/admin/support-tickets')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M7 8h10M7 12h4m1 8l-4-4H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-3l-4 4z"></path></svg>
                        <span>Support Tickets</span>
                    </NavLink>
                </div>

                {/* Help */}
                <SectionHeader>Help</SectionHeader>
                <div className="space-y-2">
                    <NavLink href={route('admin.help')} active={url.startsWith('/admin/help')}>
                        <svg className="w-5 h-5 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                        <span>Platform Setup Guide</span>
                    </NavLink>
                </div>
            </nav>
        </div>
    );
}
