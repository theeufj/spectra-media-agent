import PageTitle from '@/Components/PageTitle';
import AgentLayout from '@/Layouts/AgentLayout';

export default function LegalLayout({ legalContent }) {
    return <AgentLayout>
        <PageTitle />
        <article className="mx-auto w-full max-w-4xl break-words rounded-2xl border border-stone-200 bg-white p-6 shadow-sm sm:p-10"
            dangerouslySetInnerHTML={{ __html: legalContent }} />
    </AgentLayout>;
}
