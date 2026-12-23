import AgentLayout from '@/Layouts/AgentLayout';

export default function GuestLayout({ children }) {
    return <AgentLayout account>
        <div className="mx-auto w-full max-w-md">{children}</div>
    </AgentLayout>;
}
