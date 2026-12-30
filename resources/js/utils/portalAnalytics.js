// Product analytics only. Never pass a URL, user, business, report or form field to the tag.
export const publicPages = new Map([
    ['Agents/Discover', ['/', 'SiteToSpend']],
    ['Legal/Privacy', ['/privacy-policy', 'Privacy policy']],
    ['Legal/Terms', ['/terms-of-service', 'Terms of service']],
]);
const milestones = new Set(['invitation_accepted', 'business_setup_complete', 'source_connected']);
const sent = new Set();
const lifetime = 180 * 86400;
const origin = 'https://sitetospend.com';
let current;
let lastPage;
let frame;
let queue = [];
let emit;

export function preference(name = 'sts_analytics') {
    try {
        if (navigator.globalPrivacyControl === true) return false;
        const cookie = document.cookie.split('; ').find(value => value.startsWith(name + '='));
        if (cookie === name + '=v1.yes') return true;
        if (cookie === name + '=v1.no') return false;
    } catch { /* Blocked cookies mean no collection. */ }
    return null;
}

function stop() {
    queue = [];
    emit = undefined;
    lastPage = undefined;
    if (frame) {
        frame.contentWindow['ga-disable-' + window.portalTag.id] = true;
        frame.remove();
        frame = undefined;
    }
    // Only our prefixed first-party analytics cookies belong to this integration.
    try {
        for (const entry of document.cookie.split('; ')) {
            const name = entry.split('=')[0];
            if (/^sts_ga(?:_[A-Z0-9]+)?$/.test(name)) {
                document.cookie = name + '=; Path=/; Max-Age=0; Secure; SameSite=Lax';
            }
        }
    } catch { /* Storage is unavailable. */ }
}

export function savePreference(name, allowed) {
    try {
        document.cookie = name + '=v1.' + (allowed ? 'yes' : 'no')
            + '; Path=/; Max-Age=' + lifetime + '; Secure; SameSite=Lax';
    } catch { /* Read back the actual choice before enabling the tag. */ }
    return preference(name);
}

export function chooseAnalytics(allowed) {
    const choice = savePreference('sts_analytics', allowed);
    if (!allowed || !choice) stop();
    else if (current) visit(current, false);
    return choice;
}

function permitted() {
    return location.origin === origin && window.portalTag && preference() === true;
}

function send(name, [path, title] = ['/', 'SiteToSpend']) {
    if (!permitted()) return;
    const event = [name, { page_location: origin + path, page_title: title, page_referrer: '' }];
    if (emit) return emit(...event);
    queue.push(event);
    if (frame) return;

    // Enhanced measurement must not observe portal links, history, form fields or invitation tokens.
    const el = document.createElement('iframe');
    frame = el;
    el.hidden = true;
    el.title = 'SiteToSpend analytics';
    el.referrerPolicy = 'no-referrer';
    el.src = '/analytics-frame.html';
    el.onload = () => {
        if (el !== frame || !permitted()) return;
        const target = el.contentWindow;
        if (target.location.href !== origin + '/analytics-frame.html') return;
        const { id, load } = window.portalTag;
        target.dataLayer = [];
        function gtag() { target.dataLayer.push(arguments); }
        gtag('consent', 'default', {
            analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied',
        });
        const settings = {
            send_page_view: false, allow_google_signals: false, allow_ad_personalization_signals: false,
            page_location: origin + '/', page_title: 'SiteToSpend', page_referrer: '', ignore_referrer: true,
            cookie_domain: 'none', cookie_prefix: 'sts', cookie_expires: lifetime, cookie_update: false,
            cookie_flags: 'SameSite=Lax;Secure',
        };
        // Google can initialise the destination on 'js' and ignore a later duplicate
        // config. Apply the same privacy defaults before it can send a page view.
        gtag('set', { ...settings });
        gtag('js', new Date());
        gtag('config', id, { ...settings });
        emit = (eventName, fields) => gtag('event', eventName, { ...fields, send_to: id });
        for (const args of queue) emit(...args);
        queue = [];
        load(target.document);
    };
    document.body.appendChild(el);
}

function once(key, event) {
    if (!permitted() || sent.has(key)) return;
    sent.add(key);
    send(event);
}

export function visit(page, acceptMilestone = true) {
    current = page;
    if (!permitted()) {
        stop();
        return;
    }
    // Searches and article paths stay out of product analytics and replay.
    const route = ['Learn/Index', 'Learn/Show'].includes(page.component)
        ? ['/learn', 'Knowledge hub'] : publicPages.get(page.component);
    if (route && lastPage !== page.component) send('page_view', route);
    lastPage = page.component;
    const action = page.props.portalMilestone;
    if (acceptMilestone && isWorkspace(page) && milestones.has(action?.name) && action.nonce) {
        once(action.nonce, action.name);
    }
}

function isWorkspace(page) {
    return page?.component === 'Agents/Workspace' && page.props.operator === false;
}

export function reportViewed(uuid) {
    if (isWorkspace(current)) once('report:' + uuid, 'report_viewed');
}
