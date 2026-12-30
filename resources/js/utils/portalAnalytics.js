// Product analytics only. Never forward raw URLs, user, business, report or form data.
export const publicPages = new Map([
    ['Agents/Discover', ['/', 'SiteToSpend']],
    ['Legal/Privacy', ['/privacy-policy', 'Privacy policy']],
    ['Legal/Terms', ['/terms-of-service', 'Terms of service']],
]);
const milestones = new Set(['invitation_accepted', 'business_setup_complete', 'source_connected']);
const sent = new Set();
const lifetime = 180 * 86400;
const origin = 'https://sitetospend.com';
const articlePath = /^\/learn\/(?:faqs|service-faqs|how-to|glossary|use-cases)\/[a-z0-9]+(?:-[a-z0-9]+)*$/;
let current;
let landing = true;
let lastPage;
let frame;
let queue = [];
let emit;

function cookieValue(name) {
    try {
        return document.cookie.split('; ').find(value => value.startsWith(name + '='))?.slice(name.length + 1);
    } catch { /* Blocked cookies mean no collection. */ }
}

export function preference(name = 'sts_analytics') {
    if (navigator.globalPrivacyControl === true) return false;
    const value = cookieValue(name);
    if (value === 'v1.yes' || (name === 'sts_analytics' && value === 'v2.yes')) return true;
    if (value === 'v1.no') return false;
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
        const version = name === 'sts_analytics' && allowed ? 'v2' : 'v1';
        document.cookie = name + '=' + version + '.' + (allowed ? 'yes' : 'no')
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

function send(name, [path, title, source = ''] = ['/', 'SiteToSpend']) {
    if (!permitted()) return;
    const event = [name, { page_location: origin + path, page_title: title, page_referrer: source, ignore_referrer: !source }];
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
            page_location: origin + path, page_title: title, page_referrer: source, ignore_referrer: !source,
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

// Only the first document landing can inherit a search source. Never send a
// referring path, search term, campaign parameter or opaque click identifier.
function searchSource() {
    if (!landing || !document.referrer) return '';
    for (const [key, value] of new URLSearchParams(location.search)) {
        if (/^(gclid|gbraid|wbraid|msclkid|dclid|gad_source|fbclid|gclsrc|gad_campaignid)$/i.test(key)
            || (/^utm_medium$/i.test(key) && !/^organic$/i.test(value))) return '';
    }
    try {
        const url = new URL(document.referrer);
        if (url.protocol !== 'https:' || url.port || url.username || url.password) return '';
        const host = url.hostname.replace(/^www\./, '');
        if (/^google\.(com|com\.au|co\.nz|co\.uk|ca|co\.in|de|fr|es)$/.test(host)) return 'https://www.google.com/';
        if (host === 'bing.com') return 'https://www.bing.com/';
        if (host === 'duckduckgo.com') return 'https://duckduckgo.com/';
        if (host === 'search.yahoo.com') return 'https://search.yahoo.com/';
    } catch { /* Missing or malformed attribution remains unattributed. */ }
    return '';
}

function publicRoute(page) {
    if (page.component === 'Learn/Show') {
        // Only a published server-supplied article that matches the canonical
        // and browser path is eligible. Earlier consent retains generic counts.
        const path = page.props.article?.url;
        if (!page.props.auth?.user && !page.props.operator && cookieValue('sts_analytics') === 'v2.yes'
            && typeof path === 'string' && path === location.pathname && articlePath.test(path)
            && page.props.meta?.canonical === origin + path) {
            return [path, 'Knowledge hub article', searchSource()];
        }
    }
    return ['Learn/Index', 'Learn/Show'].includes(page.component)
        ? ['/learn', 'Knowledge hub'] : publicPages.get(page.component);
}

export function visit(page, acceptMilestone = true) {
    if (current && (current.component !== page.component || current.url !== page.url)) landing = false;
    current = page;
    if (!permitted()) {
        stop();
        return;
    }
    const route = publicRoute(page);
    const key = route && page.component + ':' + route[0];
    if (route && lastPage !== key) send('page_view', route);
    lastPage = key;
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
