import { fetchJson } from '@/utils/http';

export function isPageVisible() {
    return document.visibilityState === 'visible' && !document.prerendering;
}

// Only the visibility markers are retried. Their unique (journey, stage) key
// also covers the case where the response was lost after a successful write.
export function observeVisibility(stage) {
    const delays = [350, 1400];
    let retries = 0;
    let deadline;
    let retry;
    let pending = false;
    let stopped = false;

    function stop() {
        stopped = true;
        clearTimeout(retry);
        document.removeEventListener('visibilitychange', send);
        document.removeEventListener('prerenderingchange', send);
        window.removeEventListener('pageshow', send);
        window.removeEventListener('online', send);
    }

    async function send() {
        if (stopped || pending || !isPageVisible()) return;
        // Avoid replaying stale signals from a suspended tab in a later session.
        if (retries && Date.now() > deadline) return stop();
        if (!retries) deadline = Date.now() + 10000;
        pending = true;
        clearTimeout(retry);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 3000);
        try {
            await fetchJson('/funnel/stages', {
                method: 'POST',
                json: { stage },
                signal: controller.signal,
                keepalive: true,
                referrerPolicy: 'no-referrer',
                redirect: 'error',
            });
            stop();
        } catch (error) {
            // A privacy exclusion, invalid session or rate limit must stand.
            if (stopped || retries >= delays.length ||
                (error.status && error.status !== 408 && error.status < 500)) return stop();
            retry = setTimeout(send, delays[retries++]);
        } finally {
            clearTimeout(timeout);
            pending = false;
        }
    }

    document.addEventListener('visibilitychange', send);
    document.addEventListener('prerenderingchange', send);
    window.addEventListener('pageshow', send);
    window.addEventListener('online', send);
    send();
    return stop;
}
