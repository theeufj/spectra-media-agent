import { Container } from './Layout';

const tools = [
    ['Google Analytics', <>
        <rect x="20" y="1" width="8" height="30" rx="4" fill="#e37400" />
        <rect x="10.5" y="11" width="8" height="20" rx="4" fill="#f9ab00" />
        <circle cx="5" cy="27" r="4" fill="#f9ab00" />
    </>],
    ['Google Ads', <>
        <path stroke="#fbbc04" strokeWidth="10" strokeLinecap="round" d="M6 25 16 7" />
        <path stroke="#4285f4" strokeWidth="10" strokeLinecap="round" d="M16 7 26 25" />
        <circle cx="6" cy="25" r="5" fill="#34a853" />
    </>],
    ['HubSpot', <g fill="#ff7043">
        <path d="m3 5 17 13V6m0 12L10 28" stroke="#ff7043" strokeWidth="2.6" fill="none" />
        <circle cx="20" cy="18" r="9" /><circle cx="20" cy="18" r="4.2" fill="white" />
        <circle cx="3" cy="5" r="3" /><circle cx="20" cy="4" r="3" /><circle cx="10" cy="28" r="2.5" />
    </g>],
    ['Meta', <path d="M16 15C13 10 11 7 8.5 7 4.7 7 2 14.3 2 20Q2 25 6.1 25C12.5 25 16.6 7 23.4 7 27.5 7 30 14.7 30 20Q30 25 26.1 25C22.8 25 20.8 22.2 16 15Z" stroke="#0876ed" fill="none" strokeWidth="3.6" />],
    ['Microsoft', <>
        <path fill="#f25022" d="M2 2h13v13H2z" /><path fill="#7fba00" d="M17 2h13v13H17z" />
        <path fill="#00a4ef" d="M2 17h13v13H2z" /><path fill="#ffb900" d="M17 17h13v13H17z" />
    </>],
];

export default function Integrations() {
    return (
        <div className="border-y border-stone-200 bg-white/60">
            <Container className="flex flex-col items-center justify-between gap-6 py-8 lg:flex-row lg:py-9">
                <h2 className="shrink-0 text-sm font-semibold text-stone-600 lg:mr-4">Works with your tools</h2>
                <ul className="flex w-full flex-wrap items-center justify-center gap-x-6 gap-y-5 sm:gap-x-8 lg:justify-between lg:gap-3">
                    {tools.map(([name, symbol]) => <li key={name} className="flex items-center gap-2 font-bold tracking-tight text-[#343638] sm:text-lg xl:text-xl">
                        <svg viewBox="0 0 32 32" aria-hidden="true" className="h-6 w-6 xl:h-7 xl:w-7">{symbol}</svg>
                        {name}
                    </li>)}
                </ul>
            </Container>
        </div>
    );
}
