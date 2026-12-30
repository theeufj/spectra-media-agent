import Layout, { BookLink, Container, Kicker, TextLink } from '@/Components/Commercial/Layout';
import { AgentList } from '@/Components/Commercial/Catalogue';
import agentArt from '@/Components/Commercial/marketing-team.svg';

export default function Agents({ services, heading, intro, agents }) {
    const [manager, ...specialists] = agents;
    return (
        <Layout services={services}>
            <Container className="py-12 sm:py-20">
                <Kicker>Meet our agents</Kicker>
                <h1 className="mt-5 text-5xl font-bold tracking-[-0.045em] sm:text-6xl">{heading}</h1>
                <p className="mt-5 max-w-3xl text-lg leading-8 text-stone-600">{intro}</p>
                <div className="mt-10 grid items-center gap-5 rounded-3xl bg-[#eeeafa] px-6 py-8 sm:px-12 md:grid-cols-[1.5fr_1fr] md:py-10">
                    <div>
                        <h2 className="text-3xl font-bold tracking-tight sm:text-4xl">{manager.name}</h2>
                        <p className="mt-4 max-w-xl text-lg leading-8 text-stone-700">{manager.description}</p>
                        <p className="mb-5 mt-3 max-w-xl leading-7 text-stone-700">Ask a question in a connected AI assistant such as ChatGPT or Claude. You choose which agents can read the data and approve any work that needs extra permissions.</p>
                        <BookLink />
                    </div>
                    <img width="600" height="500" className="mx-auto w-full max-w-[22rem]" src={agentArt} alt="" />
                </div>
                <h2 className="mb-8 mt-16 text-3xl font-bold tracking-tight sm:text-4xl">Meet the specialists</h2>
                <AgentList agents={specialists} />
                <div className="mt-14 flex flex-wrap items-center gap-x-10 gap-y-4 border-t border-stone-300 pt-10">
                    <BookLink /><TextLink href={route('commercial.services')}>Explore our services</TextLink>
                </div>
            </Container>
        </Layout>
    );
}
