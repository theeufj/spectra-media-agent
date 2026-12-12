import { useEffect, useRef } from 'react';

export default function SampleCampaignReport() {
    const report = useRef(null);
    useEffect(() => {
        if (window.location.hash === '#sample-report') {
            report.current?.scrollIntoView({ block: 'start' });
        }
    }, []);

    return (
        <section ref={report} id="sample-report" aria-labelledby="sample-report-title" className="scroll-mt-16 bg-white py-12 sm:py-16 lg:py-20">
            <div className="mx-auto grid max-w-6xl items-center gap-8 px-4 sm:px-6 lg:grid-cols-[2fr_3fr] lg:gap-16 lg:px-8">
                <div>
                    <h2 id="sample-report-title" className="text-3xl font-bold tracking-tight text-gray-900 sm:text-4xl">What did the ads buy?</h2>
                    <p className="mt-4 leading-relaxed text-gray-700">In this example, 56 clicks led to seven enquiry forms. The plumber can check those enquiries against booked jobs before increasing the budget.</p>
                    <div className="mt-6 border-l-2 border-brand-primary pl-4">
                        <h3 className="font-bold text-gray-900">Campaign change · 6 November</h3>
                        <p className="mt-1 leading-relaxed text-gray-700">We added “plumbing courses” as a negative keyword so the repair ad would stop appearing for people looking for training.</p>
                    </div>
                </div>
                <figure className="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                    <figcaption className="bg-gray-900 px-5 py-4 text-white sm:px-7">
                        <p className="text-xs font-semibold uppercase tracking-wider text-gray-300">Example report · Fictional campaign</p>
                        <p className="mt-1 text-xl font-semibold">Harbour Plumbing · Leak repairs</p>
                        <p className="mt-1 text-sm text-gray-300">2–8 November 2026 · Google Search</p>
                    </figcaption>
                    <dl className="grid grid-cols-2 gap-x-4 gap-y-5 px-5 py-6 sm:px-7">
                        {[
                            ['Google ad spend', 'US$280'],
                            ['Clicks', '56'],
                            ['Enquiry forms', '7'],
                            ['Cost per enquiry', 'US$40'],
                        ].map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-sm text-gray-600">{label}</dt>
                                <dd className="mt-1 text-2xl font-bold tabular-nums text-gray-900 sm:text-3xl">{value}</dd>
                            </div>
                        ))}
                    </dl>
                    <p className="border-t border-gray-200 bg-gray-50 px-5 py-4 text-sm leading-relaxed text-gray-600 sm:px-7">
                        US$280 in media spend ÷ 7 tracked forms = US$40 per enquiry. The monthly management fee is separate.
                    </p>
                </figure>
            </div>
        </section>
    );
}
