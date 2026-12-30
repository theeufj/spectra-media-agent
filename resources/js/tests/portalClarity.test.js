// @vitest-environment-options {"url":"https://sitetospend.com/"}
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const home = { component: 'Agents/Discover', props: { auth: { user: null } } };
const tag = () => document.querySelector('script[src*="clarity.ms"]');
const el = document.createElement('div');
let clarity, router, browser;

beforeEach(async () => {
    vi.resetModules();
    clarity = await import('@/utils/portalClarity');
    router = { on: vi.fn() };
    const storage = new Map();
    browser = {
        portalClarityId: 'abc123demo',
        history: window.history,
        localStorage: {
            getItem: key => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
            removeItem: key => storage.delete(key),
        },
        location: { assign: vi.fn(), reload: vi.fn() },
        addEventListener: vi.fn(),
    };
    browser.top = browser;
    vi.stubGlobal('window', browser);
    window.history.replaceState(null, '', '/');
    el.setAttribute('data-page', 'private');
});

afterEach(() => {
    vi.restoreAllMocks();
    tag()?.remove();
    for (const key of ['sts_analytics', '__Host-sts_clarity', '_clck', '_clsk']) {
        document.cookie = key + '=; Path=/; Max-Age=0; Secure';
    }
    vi.unstubAllGlobals();
    delete navigator.globalPrivacyControl;
});

it('requires separate explicit consent, queues denied ad storage first and starts once', () => {
    document.cookie = 'sts_analytics=v1.yes; Path=/';
    clarity.isolatePublicDocument(el, home, router);
    expect(el.hasAttribute('data-page')).toBe(false);
    expect(el.getAttribute('data-clarity-mask')).toBe('true');
    clarity.syncClarity(home);
    expect(tag()).toBeNull();
    clarity.chooseClarity(home, false);
    expect(tag()).toBeNull();
    expect(clarity.chooseClarity(home, true)).toBe(true);
    const first = tag();
    expect(first.src).toBe('https://www.clarity.ms/tag/abc123demo');
    expect(first.referrerPolicy).toBe('no-referrer');
    expect(Array.from(browser.clarity.q[0])).toEqual(['consentv2', { ad_Storage: 'denied', analytics_Storage: 'granted' }]);
    clarity.syncClarity(home);
    expect(document.querySelectorAll('script[src*="clarity.ms"]')).toHaveLength(1);
    expect(document.cookie).toContain('sts_analytics=v1.yes');
});

it.each([
    ['/', home], ['/privacy-policy#site-analytics', { component: 'Legal/Privacy', props: {} }],
    ['/terms-of-service', { component: 'Legal/Terms', props: {} }],
])('allows Clarity independently of Google on %s', (url, page) => {
    window.history.replaceState(null, '', url);
    document.cookie = 'sts_analytics=v1.no; Path=/';
    clarity.isolatePublicDocument(el, page, router);
    clarity.chooseClarity(page, true);
    expect(tag()).not.toBeNull();
    expect(document.cookie).toContain('sts_analytics=v1.no');
});

it.each([
    ['/login', home], ['/agent-invitations/private', home], ['/?token=secret', home],
    ['/#secret', home], ['/', { ...home, props: { auth: { user: { id: 1 } } } }],
    ['/', { component: 'Agents/Workspace', props: {} }], ['/', { component: 'Auth/Login', props: {} }],
])('refuses an unsafe path or page even with consent at %s', (url, page) => {
    window.history.replaceState(null, '', url);
    clarity.isolatePublicDocument(el, page, router);
    clarity.chooseClarity(page, true);
    expect(tag()).toBeNull();
});

it('never starts on a private document, a private referrer, an embedded view or a privacy signal', () => {
    document.cookie = '__Host-sts_clarity=v1.yes; Path=/; Secure';
    clarity.syncClarity(home);
    expect(tag()).toBeNull();
    clarity.isolatePublicDocument(el, home, router);
    const referrer = vi.spyOn(document, 'referrer', 'get').mockReturnValue('https://sitetospend.com/agent-invitations/secret');
    clarity.syncClarity(home);
    expect(tag()).toBeNull();
    referrer.mockRestore();
    browser.top = {};
    clarity.syncClarity(home);
    expect(tag()).toBeNull();
    browser.top = browser;
    Object.defineProperty(navigator, 'globalPrivacyControl', { configurable: true, value: true });
    clarity.syncClarity(home);
    expect(tag()).toBeNull();
});

it('fails closed when consent cannot be stored', () => {
    clarity.isolatePublicDocument(el, home, router);
    vi.spyOn(document, 'cookie', 'set').mockImplementation(() => { throw Error('blocked'); });
    expect(clarity.chooseClarity(home, true)).toBeNull();
    expect(tag()).toBeNull();
});

it('honours withdrawal across reloads when the old yes cookie is still readable but writes fail', async () => {
    clarity.isolatePublicDocument(el, home, router);
    clarity.chooseClarity(home, true);
    const blocked = vi.spyOn(document, 'cookie', 'set').mockImplementation(() => {});
    expect(clarity.chooseClarity(home, false)).toBe(false);
    expect(document.cookie).toContain('__Host-sts_clarity=v1.yes');
    vi.resetModules();
    const reloaded = await import('@/utils/portalClarity');
    expect(reloaded.clarityPreference()).toBe(false);
    blocked.mockRestore();
    expect(reloaded.chooseClarity(home, true)).toBe(true);
});

it('does not start on a hidden document when consent changes in a different tab', () => {
    clarity.isolatePublicDocument(el, home, router);
    document.cookie = '__Host-sts_clarity=v1.yes; Path=/; Secure';
    const hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
    clarity.syncClarity(home);
    expect(tag()).toBeNull();
    hidden.mockReturnValue(false);
    clarity.syncClarity(home);
    expect(tag()).not.toBeNull();
});

it.each(['here', 'another tab'])('stops the recorder after withdrawal in %s, preserving Google settings', where => {
    clarity.isolatePublicDocument(el, home, router);
    clarity.chooseClarity(home, true);
    browser.clarity = vi.fn();
    document.cookie = 'sts_analytics=v1.yes; Path=/';
    document.cookie = '_clck=client; Path=/';
    document.cookie = '_clsk=session; Path=/';
    if (where === 'here') clarity.chooseClarity(home, false);
    else {
        document.cookie = '__Host-sts_clarity=v1.no; Path=/; Secure';
        clarity.syncClarity(home);
    }
    expect(browser.clarity).toHaveBeenCalledWith('consentv2', { ad_Storage: 'denied', analytics_Storage: 'denied' });
    expect(browser.clarity).toHaveBeenCalledWith('stop');
    expect(tag()).toBeNull();
    expect(document.cookie).not.toMatch(/_clck|_clsk/);
    expect(document.cookie).toContain('sts_analytics=v1.yes');
    expect(browser.location.reload).toHaveBeenCalledOnce();
});

it('forces a fresh document before sign-in and prevents private history restores', () => {
    window.history.replaceState({ page: 'previous workspace' }, '');
    clarity.isolatePublicDocument(el, home, router);
    expect(window.history.state).toBeNull();
    const before = router.on.mock.calls[0][1];
    const event = { preventDefault: vi.fn(), detail: { visit: { method: 'get', url: new URL('/login', location.href) } } };
    before(event);
    expect(event.preventDefault).toHaveBeenCalledOnce();
    expect(browser.location.assign).toHaveBeenCalledWith('https://sitetospend.com/login');
    const pop = { stopImmediatePropagation: vi.fn() };
    browser.addEventListener.mock.calls.find(([name]) => name === 'popstate')[1](pop);
    expect(pop.stopImmediatePropagation).toHaveBeenCalledOnce();
});
