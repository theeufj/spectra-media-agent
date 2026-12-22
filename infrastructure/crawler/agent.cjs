// Agent checks execute in Chromium with no working network proxy. Only this
// node process can retrieve the approved document and its static scripts.
// It uses the crawler's public-only DNS-pinning proxy for every GET.
const {setTimeout: wait} = require('node:timers/promises');

const offlineArgs = [
    '--proxy-server=http://127.0.0.1:9', '--proxy-bypass-list=<-loopback>',
    '--host-resolver-rules=MAP * ~NOTFOUND', '--disable-quic', '--disable-extensions',
    '--disable-background-networking', '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
];

async function readAsset(url, document) {
    // Both agents ship with the pinned Puppeteer image. No direct network fallback.
    const secure = url.protocol === 'https:';
    const client = secure ? require('node:https') : require('node:http');
    const ProxyAgent = secure ? require('https-proxy-agent').HttpsProxyAgent : require('http-proxy-agent').HttpProxyAgent;
    const response = await new Promise((resolve, reject) => {
        client.get(url, {
            agent: new ProxyAgent('http://proxy:8080'),
            headers: {'Accept-Encoding': 'identity', 'User-Agent': 'Mozilla/5.0 (compatible; SiteToSpend/1.0)'},
            signal: AbortSignal.timeout(6500),
        }, resolve).once('error', reject);
    });
    const type = response.headers['content-type'] || '';
    const mime = type.split(';')[0].trim().toLowerCase();
    const approved = document ? ['text/html', 'application/xhtml+xml']
        : ['application/javascript', 'text/javascript', 'application/ecmascript', 'text/ecmascript'];
    // Redirects, challenge pages and binary downloads are never replayed.
    if (response.statusCode !== 200 || !approved.includes(mime) || (response.headers['content-encoding'] || 'identity') !== 'identity') {
        response.destroy();
        throw new Error('Asset not available');
    }
    const chunks = [];
    let size = 0;
    for await (const chunk of response) {
        size += chunk.length;
        if (size > 2_000_000) throw new Error('Asset too large');
        chunks.push(chunk);
    }
    const headers = {};
    if (document && response.headers['content-security-policy']) {
        headers['content-security-policy'] = response.headers['content-security-policy'];
    }
    return {body: Buffer.concat(chunks), contentType: type, headers};
}

function approvedScript(url, origin, declared, journey) {
    if (url.username || url.password || url.hash) return null;
    if (url.origin === origin && declared.has(url.href) && /^\/[a-zA-Z0-9_./-]+\.m?js$/.test(url.pathname)
        && !/\/(api|checkout|account|login|logout|purchase|admin|pay|delete)\//i.test(url.pathname)
        && (!url.search || /^\?(v|ver|version)=[a-zA-Z0-9._-]{1,48}$/.test(url.search))) return url;

    if (journey && url.origin === 'https://www.googletagmanager.com') {
        const id = url.searchParams.get('id');
        const allowed = url.pathname === '/gtm.js' && id === journey.container_id
            || url.pathname === '/gtag/js' && [journey.destination, journey.container_id].includes(id);
        // Never forward tracking or preview parameters from the page.
        if (allowed && /^(GTM|GT|G)-[A-Z0-9]{1,36}$/.test(id)) return new URL(url.origin + url.pathname + '?id=' + id);
    }
    return null;
}

function collect(url, body, journey, counts) {
    if (!/\/g\/collect\/?$/.test(url.pathname)) return;
    if (body.length > 131072) throw new Error('Oversized measurement');
    for (const line of body.split(/\r?\n/).filter(Boolean).concat(body ? [] : [''])) {
        const params = new URLSearchParams(line);
        const get = name => params.get(name) ?? url.searchParams.get(name);
        if (get('en') !== journey.event_name) continue;
        if (url.protocol !== 'https:' || url.port || !/^(www\.|region[0-9]+\.)?google-analytics\.com$/.test(url.hostname)
            || get('tid') !== journey.destination) {
            counts.unexpected++;
            continue;
        }
        counts.sends++;
        if (journey.value_cents != null) {
            const amount = get('epn.value') ?? get('ep.value') ?? get('value');
            if (!/^\d+(\.\d{1,2}0*)?$/.test(amount) || Math.round(Number(amount) * 100) !== journey.value_cents) {
                counts.wrong_value = true;
            }
        }
    }
}

// Runs inside the isolated page. Return no data layer contents or identifiers.
function observeLayer({event_name, required_fields, value_cents}) {
    const layer = window.dataLayer ?? [];
    if (!Array.isArray(layer) || layer.length > 10000) throw new Error('Unsupported data layer');
    const fields = required_fields ? required_fields.split(',') : [];
    const result = {events: 0, missing: false, wrong_value: false};
    for (const item of layer) {
        let data;
        if (item?.event === event_name) data = item;
        else if (item?.[0] === 'event' && item[1] === event_name) data = item[2] ?? {};
        else continue;
        result.events++;
        for (const field of fields) {
            const value = field.split('.').reduce((obj, key) => obj != null && Object.hasOwn(obj, key) ? obj[key] : null, data);
            if (value == null || value === '') result.missing = true;
        }
        const value = data.value ?? data.ecommerce?.value;
        if (value_cents != null && (!/^\d+(\.\d{1,2}0*)?$/.test(String(value)) || Math.round(Number(value) * 100) !== value_cents)) {
            result.wrong_value = true;
        }
    }
    return result;
}

async function renderAgent(browser, {url, action, journey}, read = readAsset) {
    const target = new URL(url);
    if (!['https:', 'http:'].includes(target.protocol) || target.port || target.username || target.password
        || target.search || target.hash || !/^\/[a-zA-Z0-9_./-]*$/.test(target.pathname)) throw new Error('Invalid target');
    if (action === 'agent_html') journey = null;
    else if (action !== 'tag_journey' || !/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/.test(journey?.event_name || '')
        || !/^G-[A-Z0-9]{1,32}$/.test(journey?.destination || '')) throw new Error('Invalid journey');

    const documentResponse = await read(target, true);
    const parser = await browser.newPage();
    let declared;
    try {
        const sources = await parser.evaluate(html => Array.from(
            new DOMParser().parseFromString(html, 'text/html').querySelectorAll('script[src], link[rel="modulepreload"][href]'),
            element => element.getAttribute('src') || element.getAttribute('href'),
        ).slice(0, 100), documentResponse.body.toString('utf8'));
        declared = new Set(sources.filter(Boolean).map(src => new URL(src, target).href));
    } finally {
        await parser.close();
    }
    // Reuse an immutable document and scripts across scenarios, never cookies or storage.
    const cache = new Map();
    let bytes = 0;
    async function script(url) {
        if (!cache.has(url.href)) {
            if (cache.size >= 24) throw new Error('Too many scripts');
            cache.set(url.href, read(url, false).then(response => {
                bytes += response.body.length;
                if (bytes > 8000000) throw new Error('Script budget exceeded');
                return response;
            }));
        }
        return cache.get(url.href);
    }

    const result = {};
    for (const scenario of journey ? ['complete', 'repeat', 'abandon', 'denied'] : ['render']) {
        const context = await browser.createBrowserContext();
        try {
            const page = await context.newPage();
            await page.setViewport({width: 1440, height: 900});
            await page.setBypassServiceWorker(true);
            await page.setRequestInterception(true);
            let initial = true;
            let incomplete = false;
            let requests = 0;
            const counts = {sends: 0, unexpected: 0, wrong_value: false};
            const pending = new Set();
            page.on('pageerror', () => { incomplete = true; });
            async function intercept(request) {
                if (++requests > 250) throw new Error('Request budget exceeded');
                const address = new URL(request.url());
                if (initial && request.isNavigationRequest() && request.frame() === page.mainFrame()
                    && request.method() === 'GET' && address.href === target.href) {
                    initial = false;
                    return request.respond(documentResponse);
                }
                if (request.isNavigationRequest() && request.frame() === page.mainFrame()) incomplete = true;
                if (request.resourceType() === 'script' && request.method() === 'GET') {
                    const allowed = approvedScript(address, target.origin, declared, journey);
                    if (allowed) return request.respond(await script(allowed));
                    // An incomplete application bundle cannot verify a repair.
                    // SEO deliberately excludes public Google measurement loaders.
                    if (journey || address.origin !== 'https://www.googletagmanager.com') incomplete = true;
                }
                if (journey && /\/g\/collect\/?$/.test(address.pathname)) {
                    // A preflight can carry the event in the URL even if
                    // the browser never attempts the actual measurement.
                    if (!['GET', 'POST'].includes(request.method())) throw new Error('Unsupported measurement method');
                    const body = request.hasPostData() ? request.postData() ?? await request.fetchPostData() : '';
                    if (body == null) throw new Error('Measurement unavailable');
                    collect(address, body, journey, counts);
                    return request.respond({status: 204, headers: {'access-control-allow-origin': '*'}});
                }
                // Includes form submissions, fetches, frames, beacons and images.
                return request.abort('blockedbyclient');
            }
            page.on('request', request => {
                const task = intercept(request).catch(() => {
                    incomplete = true;
                    return request.abort().catch(() => {});
                });
                pending.add(task);
                task.finally(() => pending.delete(task));
            });

            await page.goto(target.href, {waitUntil: 'load', timeout: 9500});
            if (journey) {
                const hook = await page.evaluate(async (scenario) => {
                    if (typeof window.siteToSpendTagTest !== 'function') return false;
                    await window.siteToSpendTagTest({scenario, consent: scenario === 'denied' ? 'denied' : 'granted'});
                    return true;
                }, scenario);
                if (!hook && !incomplete) return {status: 'missing_hook'};
            }
            await wait(1000);
            await Promise.all([...pending]);
            if (incomplete || initial || page.url() !== target.href) throw new Error('Incomplete page test');
            if (!journey) return await page.content();
            const layer = await page.evaluate(observeLayer, journey);
            result[scenario] = {
                events: layer.events, sends: counts.sends, unexpected: counts.unexpected, missing: layer.missing,
                wrong_value: layer.wrong_value || counts.wrong_value,
            };
        } finally {
            await context.close();
        }
    }
    return result;
}

module.exports = {renderAgent, offlineArgs};
