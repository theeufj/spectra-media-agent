import Layout, { Container, Kicker } from '@/Components/Commercial/Layout';
import { ServiceGrid } from '@/Components/Commercial/Catalogue';

export default function Services({ services, heading, intro }) {
    return (
        <Layout services={services}>
            <Container className="py-12 sm:py-20">
                <Kicker>Our services</Kicker>
                <h1 className="mt-5 text-5xl font-bold tracking-[-0.045em] sm:text-6xl">{heading}</h1>
                <p className="mt-5 max-w-3xl text-lg leading-8 text-stone-600">{intro}</p>
                <h2 className="sr-only">Service directory</h2>
                <ServiceGrid services={services} />
            </Container>
        </Layout>
    );
}
