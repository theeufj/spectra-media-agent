import AgentLayout from '@/Layouts/AgentLayout';
import Layout from '@/Components/Commercial/Layout';
import PageTitle from '@/Components/PageTitle';

export default function HubLayout({ services, children }) {
    if (!services?.length) return <AgentLayout><PageTitle />{children}</AgentLayout>;
    return (
        <Layout services={services}>
            <div className="mx-auto max-w-6xl px-5 py-12 sm:px-10 sm:py-20">{children}</div>
        </Layout>
    );
}
