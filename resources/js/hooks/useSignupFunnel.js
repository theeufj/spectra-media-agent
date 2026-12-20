import { useCallback, useEffect, useRef } from 'react';
import { fetchJson } from '@/utils/http';
import { isPageVisible, observeVisibility } from '@/utils/landingVisibility';

export function isFunnelGuest(tenant, auth) {
    return tenant?.key === 'sitetospend' && !auth?.user;
}

function useVisibleStage(recordStage, stage, active, reason) {
    useEffect(() => {
        if (!active) return;
        const recordWhenVisible = () => {
            if (!isPageVisible()) return;
            recordStage(stage, reason);
            document.removeEventListener('visibilitychange', recordWhenVisible);
        };
        document.addEventListener('visibilitychange', recordWhenVisible);
        recordWhenVisible();
        return () => document.removeEventListener('visibilitychange', recordWhenVisible);
    }, [recordStage, stage, active, reason]);
}

export function useSignupFunnel(enabled, { landing = false, homePreview = false, previewDisplayed = false, recoveredFrom = null } = {}) {
    const reported = useRef(new Set());
    const recordStage = useCallback((stage, reason) => {
        const key = reason ? stage + ':' + reason : stage;
        if (!enabled || reported.current.has(key)) return;
        reported.current.add(key);
        // The server identifies the journey from its own session. Never send form values or identifiers.
        void fetchJson('/funnel/stages', {
            method: 'POST',
            // A visible interaction can reach the server before either visibility marker.
            headers: homePreview && isPageVisible() && ['preview_started', 'preview_submitted', 'preview_failed'].includes(stage)
                ? { 'X-Preview-Visible': '1' } : {},
            json: reason ? { stage, reason } : { stage },
            keepalive: true,
            referrerPolicy: 'no-referrer',
        }).catch(() => {});
    }, [enabled, homePreview]);

    useEffect(() => {
        if (enabled && landing) return observeVisibility(homePreview ? 'home_preview_ready' : 'landing_visible');
    }, [enabled, landing, homePreview]);

    useVisibleStage(recordStage, 'preview_succeeded', enabled && previewDisplayed);
    useVisibleStage(recordStage, 'mobile_recovery_shown', enabled && previewDisplayed && !!recoveredFrom, recoveredFrom);

    useEffect(() => {
        if (!enabled || !landing) return;
        // Covers regular links and Inertia links in the header, page and footer.
        // The personal draft has its own Save event and server-side handoff.
        const recordSignupLink = event => {
            const link = event.target.closest?.('a[href]');
            if (link?.origin === window.location.origin && link.pathname === '/register' && !link.search) {
                recordStage('signup_cta_clicked');
            }
        };
        document.addEventListener('click', recordSignupLink, true);
        return () => document.removeEventListener('click', recordSignupLink, true);
    }, [enabled, landing, recordStage]);

    return recordStage;
}
