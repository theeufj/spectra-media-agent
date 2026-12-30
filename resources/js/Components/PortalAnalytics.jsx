import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { chooseAnalytics, preference, visit } from '@/utils/portalAnalytics';
import { chooseClarity, clarityPreference, showClarityChoice, syncClarity } from '@/utils/portalClarity';
import PortalConsent from './PortalConsent';

const screens = ['Learn/Index', 'Learn/Show', 'Agents/Discover', 'Agents/Workspace', 'Agents/Invitation', 'Auth/Login', 'Legal/Terms', 'Legal/Privacy'];

function broadcastChoice() {
    if (typeof window.BroadcastChannel === 'function') {
        const channel = new window.BroadcastChannel('sts-analytics');
        channel.postMessage('changed');
        channel.close();
    }
}

export default function PortalAnalytics({ initialPage }) {
    const [page, setPage] = useState(initialPage);
    const [choice, setChoice] = useState(preference);
    const [clarityChoice, setClarityChoice] = useState(clarityPreference);

    useEffect(() => {
        function update(next, fresh) {
            setChoice(preference());
            setClarityChoice(clarityPreference());
            setPage(next);
            if (window.portalTag) visit(next, fresh);
            syncClarity(next);
        }
        update(initialPage, true);
        // History restores can show a previous flash. Only fresh responses carry new milestones.
        const offNavigate = router.on('navigate', event => update(event.detail.page, false));
        const offSuccess = router.on('success', event => update(event.detail.page, true));
        return () => { offNavigate(); offSuccess(); };
    }, [initialPage]);

    useEffect(() => {
        const sync = () => {
            setChoice(preference());
            setClarityChoice(clarityPreference());
            if (window.portalTag) visit(page, false);
            syncClarity(page);
        };
        const channel = typeof window.BroadcastChannel === 'function' && new window.BroadcastChannel('sts-analytics');
        if (channel) channel.onmessage = sync;
        window.addEventListener('pageshow', sync);
        window.addEventListener('focus', sync);
        window.addEventListener('hashchange', sync);
        document.addEventListener('visibilitychange', sync);
        return () => {
            if (channel) channel.close();
            window.removeEventListener('pageshow', sync);
            window.removeEventListener('focus', sync);
            window.removeEventListener('hashchange', sync);
            document.removeEventListener('visibilitychange', sync);
        };
    }, [page]);

    if (!screens.includes(page.component) || page.props.operator || navigator.globalPrivacyControl === true) return null;

    const offerClarity = showClarityChoice(page);
    if (!window.portalTag && !offerClarity) return null;
    return <PortalConsent
        googleAvailable={!!window.portalTag}
        choice={choice}
        onChoose={allowed => {
            setChoice(chooseAnalytics(allowed));
            broadcastChoice();
        }}
        clarityChoice={clarityChoice}
        onChooseClarity={offerClarity ? allowed => {
            setClarityChoice(chooseClarity(page, allowed));
            broadcastChoice();
        } : undefined}
    />;
}
