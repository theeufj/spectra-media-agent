import { preference, publicPages, savePreference } from './portalAnalytics';

const origin = 'https://sitetospend.com';
const publicUrls = new Set([...publicPages.values()].map(([path]) => origin + path));
const anchors = new Set(['#site-analytics', '#google-data', '#google-publishing', '#publishing']);
const cookie = '__Host-sts_clarity';
const withdrawal = 'sts_clarity_withdrawn';
let guestPage;
let tag;

export function clarityPreference() {
    const choice = preference(cookie);
    if (choice !== true) return choice;
    try {
        return window.localStorage.getItem(withdrawal) === null;
    } catch { return false; }
}

// Only a full server-rendered guest response can start a recording. Never
// mount a login, invitation or workspace into a document containing the SDK.
export function isolatePublicDocument(el, page, router) {
    if (location.origin !== origin) return;
    const guest = !!window.portalClarityId;
    router.on('before', event => {
        const { method, url } = event.detail.visit;
        if (!guest && !(method === 'get' && publicUrls.has(url.origin + url.pathname))) return;
        event.preventDefault();
        if (method === 'get' && url.origin === origin) window.location.assign(url.href);
    });
    if (!guest) return;

    el.removeAttribute('data-page');
    el.setAttribute('data-clarity-mask', 'true');
    // Back/forward restores must not replace this guest page with cached
    // Inertia props from an earlier session. Native legal anchors still work.
    if (window.history.state) window.history.replaceState(null, '');
    window.addEventListener('popstate', event => {
        event.stopImmediatePropagation();
        if (!safeLocation(page)) stop();
    }, true);
    guestPage = page;
}

function safeLocation(page) {
    return location.origin === origin && !location.search
        && publicPages.get(page.component)?.[0] === location.pathname
        && (!location.hash || (page.component === 'Legal/Privacy' && anchors.has(location.hash)));
}

function eligible(page) {
    return guestPage && page === guestPage && !page.props.auth?.user && !page.props.operator
        && window.top === window && /^[a-z0-9]{6,32}$/.test(window.portalClarityId)
        && safeLocation(page) && (!document.referrer || publicUrls.has(document.referrer));
}

export function showClarityChoice(page) {
    // Allow withdrawal from a legal page even after signing in.
    return eligible(page) || (publicPages.has(page.component) && clarityPreference() !== null);
}

function stop() {
    if (tag) {
        tag.remove();
        try {
            window.clarity('consentv2', { ad_Storage: 'denied', analytics_Storage: 'denied' });
            window.clarity('stop');
        } catch { /* Always unload the recorder, even if the provider failed. */ }
    }
    try {
        for (const name of ['_clck', '_clsk']) {
            const expired = name + '=; Max-Age=0; Path=/; Secure; SameSite=Lax';
            document.cookie = expired;
            document.cookie = expired + '; Domain=sitetospend.com';
        }
    } catch { /* Cookies may be blocked. */ }
    if (tag) {
        tag = undefined;
        // Denied storage alone still allows cookieless measurement.
        window.location.reload();
    }
}

export function syncClarity(page) {
    if (!eligible(page) || clarityPreference() !== true) {
        if (tag) stop();
        return;
    }
    // A preference may have changed in a different tab while navigating
    // away. Never start the SDK in a hidden or unloading document.
    if (document.hidden || tag || window.clarity) return;
    function clarity() { clarity.q.push(arguments); }
    clarity.q = [];
    window.clarity = clarity;
    clarity('consentv2', { ad_Storage: 'denied', analytics_Storage: 'granted' });
    tag = document.createElement('script');
    tag.async = true;
    tag.referrerPolicy = 'no-referrer';
    tag.src = 'https://www.clarity.ms/tag/' + window.portalClarityId;
    document.head.appendChild(tag);
}

export function chooseClarity(page, allowed) {
    const saved = savePreference(cookie, allowed);
    // Some browsers can still read an old opt-in but silently reject the
    // replacement cookie. This fallback can only veto an opt-in, never grant it.
    try {
        if (!allowed && saved !== false) window.localStorage.setItem(withdrawal, '1');
        if (allowed && saved === true) window.localStorage.removeItem(withdrawal);
    } catch { /* No readable storage means no recording. */ }
    const choice = clarityPreference();
    if (!allowed || choice !== true) stop();
    else syncClarity(page);
    return choice;
}
