// Run with node --test infrastructure/crawler/agent.test.cjs.
// All pages and scripts are fixtures. The test browser has no live egress.
const {test, before, after} = require('node:test');
const assert = require('node:assert/strict');
const puppeteer = require('puppeteer');
const {renderAgent, offlineArgs} = require('./agent.cjs');
const url = 'https://demo.example/check';
const journey = {
    container_id: 'GTM-CHECK', destination: 'G-ABC', event_name: 'generate_lead',
    required_fields: 'transaction_id,ecommerce.currency', value_cents: 1250,
};
const clean = {events: 1, sends: 1, unexpected: 0, missing: false, wrong_value: false};
const silent = {...clean, events: 0, sends: 0};
let browser;
before(async () => { browser = await puppeteer.launch({headless: true, pipe: true, args: offlineArgs}); });
after(async () => { await browser.close(); });

function fixture(html, scripts = {}) {
    const visited = [];
    return {
        visited,
        read: async (address, document) => {
            visited.push(address.href);
            assert.ok(document ? address.href === url : Object.hasOwn(scripts, address.href));
            return {body: Buffer.from(document ? html : scripts[address.href]), contentType: document ? 'text/html' : 'application/javascript'};
        },
    };
}

const scenario = {url, action: 'tag_journey', journey};

test('synthetic completion, duplicate callback, abandonment and forced denial in independent contexts', async () => {
    const {visited, read} = fixture(
        '<body>Test<script src="/app.js?v=1"></script><script src="https://www.googletagmanager.com/gtm.js?id=GTM-CHECK&secret=PRIVATE"></script></body>',
        {
            [new URL('/app.js?v=1', url)]: [
                'window.dataLayer = [];',
                'window.siteToSpendTagTest = async ({scenario, consent}) => {',
                '  if (scenario === "abandon" || consent === "denied") return;',
                '  for (let i=0; i<(scenario === "repeat" ? 2 : 1); i++) {',
                '    if (localStorage.getItem("handled")) return;',
                '    localStorage.setItem("handled", "1");',
                '    dataLayer.push({event: "generate_lead", transaction_id: "PRIVATE", ecommerce: {value:12.5, currency:"AUD"}});',
                '    await window.send();',
                '  }',
                '};',
            ].join('\n'),
            'https://www.googletagmanager.com/gtm.js?id=GTM-CHECK': [
                'window.send = () => navigator.sendBeacon("https://www.google-analytics.com/g/collect?v=2&tid=G-ABC",',
                ' "en=generate_lead&epn.value=12.50&transaction_id=PRIVATE");',
            ].join('\n'),
        },
    );
    const result = await renderAgent(browser, scenario, read);
    assert.deepEqual(result, {complete: clean, repeat: clean, abandon: silent, denied: silent});
    assert.deepEqual(visited.sort(), [url, 'https://demo.example/app.js?v=1', 'https://www.googletagmanager.com/gtm.js?id=GTM-CHECK'].sort());
    assert.ok(!JSON.stringify(result).includes('PRIVATE'));
});

test('counts attempted sends and mismatches, no order requests or measurement payloads leave the browser', async () => {
    const {visited, read} = fixture([
        '<body>Test<script>',
        'window.dataLayer = [];',
        'function gtag(){dataLayer.push(arguments)}',
        'window.siteToSpendTagTest = ({scenario,consent}) => {',
        '  fetch("/place-order", {method:"POST", body:"PRIVATE"}).catch(()=>{});',
        '  fetch("https://orders.example/collect?user=PRIVATE").catch(()=>{});',
        '  gtag("event", "generate_lead", {value:1});',
        '  navigator.sendBeacon("https://www.google-analytics.com/g/collect?tid=G-ABC&en=generate_lead&epn.value=1");',
        '  if (scenario === "repeat") {',
        '    gtag("event", "generate_lead", {value:1});',
        '    navigator.sendBeacon("https://region1.google-analytics.com/g/collect?tid=G-ABC&en=generate_lead&epn.value=1");',
        '  }',
        '  if (scenario === "complete") navigator.sendBeacon("https://www.google-analytics.com/g/collect?tid=G-OTHER&en=generate_lead");',
        '};',
        '</script></body>',
    ].join('\n'));
    const result = await renderAgent(browser, scenario, read);
    const faulty = {...clean, missing: true, wrong_value: true};
    assert.deepEqual(result, {complete: {...faulty, unexpected: 1}, repeat: {...faulty, events: 2, sends: 2}, abandon: faulty, denied: faulty});
    assert.deepEqual(visited, [url]);
    assert.ok(!JSON.stringify(result).includes('PRIVATE'));
});

test('rendered HTML allows one exact document and declared scripts only', async () => {
    const {visited, read} = fixture('<body><div id="app"></div><iframe src="/out"></iframe><img src="/pixel"><script src="/app.js"></script></body>', {
        'https://demo.example/app.js': 'document.getElementById("app").textContent = "Hydrated"; fetch("/api/private").catch(()=>{});',
    });
    const result = await renderAgent(browser, {url, action: 'agent_html'}, read);
    assert.ok(result.includes('Hydrated'));
    assert.deepEqual(visited, [url, 'https://demo.example/app.js']);
});

test('missing hooks and redirected, unsafe or unsupported destinations never produce passing results', async () => {
    const simple = fixture('<body>Static only</body>');
    assert.deepEqual(await renderAgent(browser, scenario, simple.read), {status: 'missing_hook'});
    const redirect = fixture('<body><script>location.href="/other"</script></body>');
    await assert.rejects(renderAgent(browser, {url, action:'agent_html'}, redirect.read));
    assert.deepEqual(redirect.visited, [url]);
    const unsupported = fixture('<body>Partial<script src="https://assets.example/dynamic.js"></script></body>');
    await assert.rejects(renderAgent(browser, {url, action:'agent_html'}, unsupported.read));
    assert.deepEqual(unsupported.visited, [url]);
    for (const target of ['file:///home/app.js', 'https://user:password@demo.example/', url + '?private=1']) {
        await assert.rejects(renderAgent(browser, {url:target, action:'agent_html'}, simple.read));
    }
    assert.deepEqual(simple.visited, [url]);
});

test('a preflight carrying the event name cannot verify a send', async () => {
    const {read} = fixture(`<body>Test<script>
        window.siteToSpendTagTest = async () => {
            await fetch("https://www.google-analytics.com/g/collect?tid=G-ABC&en=generate_lead", {
                method: "POST", headers: {"Content-Type":"application/json"}, body: "{}"
            }).catch(() => {});
        };
    </script></body>`);
    await assert.rejects(renderAgent(browser, scenario, read), /Incomplete page test/);
});
