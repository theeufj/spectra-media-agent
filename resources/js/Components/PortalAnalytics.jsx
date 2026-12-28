import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { chooseAnalytics, preference, visit } from '@/utils/portalAnalytics';
import PortalConsent from './PortalConsent';

const screens = ['Agents/Discover', 'Agents/Workspace', 'Agents/Invitation', 'Auth/Login', 'Legal/Terms', 'Legal/Privacy'];

export default function PortalAnalytics({ initialPage }) {
    const [page, setPage] = useState(initialPage);
    const [choice, setChoice] = useState(preference);

    useEffect(() => {
        function update(next, fresh) {
            setChoice(preference());
            setPage(next);
            visit(next, fresh);
        }
        update(initialPage, true);
        // History restores can show a previous flash. Only fresh responses carry new milestones.
        const offNavigate = router.on('navigate', event => update(event.detail.page, false));
        const offSuccess = router.on('success', event => update(event.detail.page, true));
        return () => { offNavigate(); offSuccess(); };
    }, [initialPage]);

    useEffect(() => {
        const sync = () => { setChoice(preference()); visit(page, false); };
        const channel = typeof window.BroadcastChannel === 'function' && new window.BroadcastChannel('sts-analytics');
        if (channel) channel.onmessage = sync;
        window.addEventListener('pageshow', sync);
        window.addEventListener('focus', sync);
        return () => {
            if (channel) channel.close();
            window.removeEventListener('pageshow', sync);
            window.removeEventListener('focus', sync);
        };
    }, [page]);

    if (!screens.includes(page.component) || page.props.operator || navigator.globalPrivacyControl === true) return null;

    return <PortalConsent choice={choice} onChoose={allowed => {
        setChoice(chooseAnalytics(allowed));
        if (typeof window.BroadcastChannel === 'function') {
            const channel = new window.BroadcastChannel('sts-analytics');
            channel.postMessage('changed');
            channel.close();
        }
    }} />;
}
