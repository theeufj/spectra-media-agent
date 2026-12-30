import Layout, { BookLink, Container, Kicker, TextLink } from './Layout';
import { ServiceGrid } from './Catalogue';
import Integrations from './Integrations';
import agentArt from './marketing-team.svg';

const steps = [
    ['Paid Media Manager', 'Checks which campaigns cost more and whether they still bring in enquiries.'],
    ['Conversion Manager', 'Looks for a drop in completed forms or a tracking issue between the website and your sales records.'],
    ['Marketing Manager', 'Brings the findings together and recommends a change, a budget limit and a way to measure the result.'],
];

export default function Home({ heading, intro, services, children }) {
    const split = heading.lastIndexOf(' ') + 1;
    return (
        <Layout services={services}>
            <Container className="grid items-center gap-5 pb-8 pt-12 sm:pt-16 md:grid-cols-[1.12fr_1fr] md:gap-0 md:py-14 xl:py-[68px]">
                <div>
                    <Kicker>Your AI enablement partner</Kicker>
                    <h1 className="mt-6 text-[clamp(2.8rem,7.8vw,4rem)] font-[780] leading-[1.02] tracking-[-0.055em] md:text-[clamp(3.25rem,5.75vw,4.8rem)]">
                        {heading.slice(0, split)}<span className="relative inline-block">{heading.slice(split)}
                            <svg aria-hidden="true" className="absolute -bottom-[0.15em] left-0 h-[0.21em] w-full text-brand-primary" viewBox="0 0 200 16" preserveAspectRatio="none">
                                <path fill="currentColor" d="M2 12Q85 -8 192 6Q203 8 196 12Q101 5 5 16Q-1 16 2 12Z" />
                            </svg>
                        </span>
                    </h1>
                    <p className="mt-8 max-w-[31rem] text-lg leading-[1.55] text-[#55555c] xl:text-xl">{intro}</p>
                    <div className="mt-8 flex flex-wrap items-center gap-x-7 gap-y-3">
                        <BookLink />
                        <TextLink href={route('commercial.agents')}>Meet our agents</TextLink>
                    </div>
                </div>
                <img src={agentArt} width="600" height="500" alt="" className="mx-auto w-full max-w-[27rem] md:max-w-none" />
            </Container>
            <Integrations />
            <Container className="py-16 sm:py-24">
                <Kicker>Our services</Kicker>
                <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-4xl font-bold tracking-[-0.04em] sm:text-5xl">What do you want to improve?</h2>
                    <TextLink href={route('commercial.services')}>All services</TextLink>
                </div>
                <ServiceGrid services={services} />
            </Container>
            <div className="bg-[#eeeafa]">
                <Container className="grid gap-10 py-16 sm:py-20 md:grid-cols-2 md:gap-16">
                    <div>
                        <Kicker>Agents at work</Kicker>
                        <h2 className="mt-5 max-w-lg text-4xl font-bold leading-tight tracking-[-0.035em] xl:text-5xl">“Why are we spending more on ads but getting fewer bookings?”</h2>
                        <div className="mt-5"><TextLink href={route('commercial.agents')}>See who investigates</TextLink></div>
                    </div>
                    <ol className="space-y-6">
                        {steps.map(([agent, task], index) => <li className="flex gap-5" key={agent}>
                            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-stone-800 font-bold">0{index + 1}</span>
                            <div><h3 className="text-xl font-bold">{agent}</h3><p className="mt-1 leading-7 text-stone-700">{task}</p></div>
                        </li>)}
                    </ol>
                </Container>
            </div>
            <Container className="grid items-center gap-9 py-16 sm:py-24 md:grid-cols-[0.8fr_1fr] md:gap-16">
                <div>
                    <Kicker>Permissions</Kicker>
                    <h2 className="mt-4 text-4xl font-bold tracking-tight">You decide what agents can see and do.</h2>
                    <p className="mb-5 mt-4 text-lg leading-8 text-stone-600">Start with read-only reporting. Choose the accounts to share and set spending limits. Changes to campaigns and publishing need separate approval.</p>
                    <TextLink href={route('learn.index')}>Explore the Knowledge Hub</TextLink>
                </div>
                {children}
            </Container>
        </Layout>
    );
}
