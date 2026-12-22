import Header from '@/Components/Header';
import AgentLayout from '@/Layouts/AgentLayout';
import Footer from '@/Components/Footer';
import TenantTheme from '@/Components/TenantTheme';
import { usePage } from '@inertiajs/react';

export default function GuestLayout({ children }) {
    const { auth, inviteOnly } = usePage().props;

    if (inviteOnly) {
        return <AgentLayout account><div className="mx-auto w-full max-w-md">{children}</div></AgentLayout>;
    }

    return (
        <div className="flex flex-col min-h-screen bg-gray-50">
            <TenantTheme />
            <Header auth={auth} />
            <main className="flex-1 flex items-center justify-center py-12 px-4 sm:px-6 lg:px-8">
                <div className="w-full max-w-md">
                    {children}
                </div>
            </main>
            <Footer />
        </div>
    );
}
