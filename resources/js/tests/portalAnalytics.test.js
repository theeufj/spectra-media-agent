// @vitest-environment-options {"url":"https://sitetospend.com/"}
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const home = { component: 'Agents/Discover', props: {} };
const workspace = { component: 'Agents/Workspace', props: { operator: false } };
let analytics;
const getFrame = () => document.querySelector('iframe');

beforeEach(async () => {
    vi.resetModules();
    analytics = await import('@/utils/portalAnalytics');
    window.portalTag = { id: 'G-ABCDEF1234', load: vi.fn() };
});

afterEach(() => {
    analytics.chooseAnalytics(false);
    document.cookie = 'sts_analytics=; Max-Age=0; Path=/';
    window.history.replaceState({}, '', '/');
    vi.restoreAllMocks();
    delete window.portalTag;
    delete navigator.globalPrivacyControl;
});

it('never loads Google or replays pre-consent work after declining or dismissing', () => {
    analytics.visit(home);
    expect(analytics.preference()).toBeNull();
    expect(getFrame()).toBeNull();
    analytics.chooseAnalytics(false);
    analytics.visit({ ...workspace, props: { ...workspace.props, portalMilestone: { name: 'source_connected', nonce: '1' } } });
    analytics.reportViewed('work');
    expect(analytics.preference()).toBe(false);
    expect(getFrame()).toBeNull();
    analytics.chooseAnalytics(true);
    expect(getFrame()).toBeNull();
    expect(window.portalTag.load).not.toHaveBeenCalled();
});

it('sends fixed public paths and deduplicated success events to the isolated tag without private data', () => {
    window.history.replaceState({}, '', '/?token=secret');
    analytics.visit(home);
    analytics.chooseAnalytics(true);
    analytics.visit(home);
    const frame = getFrame();
    expect(frame.src).toBe('https://sitetospend.com/analytics-frame.html');
    expect(frame.referrerPolicy).toBe('no-referrer');
    frame.onload();
    expect(window.portalTag.load).toHaveBeenCalledWith(frame.contentDocument);
    const commands = frame.contentWindow.dataLayer;
    expect(commands[0][2]).toMatchObject({ analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' });
    expect(commands.find(c => c[0] === 'config')[2]).toMatchObject({ send_page_view: false, allow_google_signals: false });
    analytics.visit({ component: 'Agents/Invitation', url: '/agent-invitations/secret', props: {} });
    analytics.visit({ component: 'Auth/Login', props: {} });
    analytics.visit({ component: 'Agents/Workspace', props: { operator: true } });
    analytics.reportViewed('admin');
    const open = name => analytics.visit({ ...workspace, url: '/secret', props: {
        operator: false, portalMilestone: { name, nonce: 'secret-' + name }, auth: { user: { email: 'secret@example.com' } },
    } });
    for (const name of ['invitation_accepted', 'business_setup_complete', 'source_connected', 'untrusted']) {
        open(name);
        open(name);
    }
    analytics.reportViewed('secret-work');
    analytics.reportViewed('secret-work');
    analytics.visit({ component: 'Legal/Privacy', props: {} });
    const events = commands.filter(entry => entry[0] === 'event');
    expect(events.map(entry => entry[1])).toEqual(['page_view', 'invitation_accepted', 'business_setup_complete', 'source_connected', 'report_viewed', 'page_view']);
    expect(events.at(-1)[2].page_location).toBe('https://sitetospend.com/privacy-policy');
    expect(JSON.stringify(commands)).not.toMatch(/secret|admin|example.com|agent-invitations/);
});

it('disables implicit page views before Google initialises on a private milestone', () => {
    analytics.chooseAnalytics(true);
    analytics.visit({ ...workspace, props: {
        operator: false, portalMilestone: { name: 'invitation_accepted', nonce: 'new' },
    } });
    const frame = getFrame();
    frame.onload();
    const commands = frame.contentWindow.dataLayer;
    expect(commands.map(c => c[0])).toEqual(['consent', 'set', 'js', 'config', 'event']);
    expect(commands[1][1]).toMatchObject({
        send_page_view: false, allow_google_signals: false, allow_ad_personalization_signals: false,
        page_location: 'https://sitetospend.com/', page_referrer: '', cookie_prefix: 'sts',
    });
    expect(commands[3][2]).toEqual(commands[1][1]);
    expect(commands[4][1]).toBe('invitation_accepted');
});

it('honours Global Privacy Control even with an earlier opt-in', () => {
    document.cookie = 'sts_analytics=v1.yes; Path=/; Secure';
    Object.defineProperty(navigator, 'globalPrivacyControl', { configurable: true, value: true });
    analytics.visit(home);
    expect(getFrame()).toBeNull();
    expect(analytics.preference()).toBe(false);
});

it('withdraws consent before an in-flight tag loads and only clears the site analytics cookies', () => {
    analytics.visit(home);
    analytics.chooseAnalytics(true);
    const load = getFrame().onload;
    document.cookie = 'sts_ga=ab; Path=/';
    document.cookie = 'sts_ga_ABCDEF1234=cd; Path=/';
    document.cookie = 'other=ok; Path=/';
    analytics.chooseAnalytics(false);
    load();
    analytics.visit(home);
    expect(window.portalTag.load).not.toHaveBeenCalled();
    expect(getFrame()).toBeNull();
    expect(document.cookie).not.toContain('sts_ga');
    expect(document.cookie).toContain('other=ok');
});

it('keeps hub queries and unverified article paths out of analytics and the replay allowlist', () => {
    analytics.chooseAnalytics(true);
    const page = { url: '/learn?q=confidential', props: { query: 'confidential' }, component: 'Learn/Index' };
    analytics.visit(page);
    const frame = getFrame();
    frame.onload();
    analytics.visit({ ...page, component: 'Learn/Show', url: '/learn/faqs/confidential' });
    const calls = frame.contentWindow.dataLayer.filter(command => command[0] === 'event');
    expect(calls.map(call => call[2].page_location)).toEqual(Array(2).fill('https://sitetospend.com/learn'));
    expect(JSON.stringify(calls)).not.toContain('confidential');
    expect(analytics.publicPages.has('Learn/Index')).toBe(false);
    expect(analytics.publicPages.has('Learn/Show')).toBe(false);
});

function article(path, suffix = '') {
    window.history.replaceState({}, '', path + suffix);
    return { component: 'Learn/Show', url: path + suffix, props: {
        auth: { user: null }, article: { url: path, title: 'confidential' },
        meta: { canonical: 'https://sitetospend.com' + path },
    } };
}

function pageViews() {
    getFrame().onload();
    return getFrame().contentWindow.dataLayer.filter(cmd => cmd[0] === 'event' && cmd[1] === 'page_view').map(cmd => cmd[2]);
}

it.each(['faqs', 'service-faqs'])('measures only published canonical %s paths after consent and attributes just the initial landing', section => {
    vi.spyOn(document, 'referrer', 'get').mockReturnValue('https://www.google.com.au/search?q=confidential');
    const first = article(`/learn/${section}/search-console`, '?utm_source=confidential#private');
    analytics.visit(first);
    expect(getFrame()).toBeNull();
    analytics.chooseAnalytics(true);
    analytics.visit(first);
    analytics.visit(article(first.props.article.url, '#another-question'));
    const next = article('/learn/how-to/another-article');
    analytics.visit(next);
    analytics.visit(next);
    const views = pageViews();
    expect(views).toHaveLength(2);
    expect(getFrame().contentWindow.dataLayer.find(cmd => cmd[0] === 'config')[2]).toMatchObject({
        page_location: first.props.meta.canonical, page_referrer: 'https://www.google.com/', send_page_view: false,
    });
    expect(views[0]).toMatchObject({
        page_location: first.props.meta.canonical, page_referrer: 'https://www.google.com/', ignore_referrer: false,
    });
    expect(views[1]).toMatchObject({
        page_location: next.props.meta.canonical, page_referrer: '', ignore_referrer: true,
    });
    expect(JSON.stringify(getFrame().contentWindow.dataLayer)).not.toMatch(/private|confidential|utm_source|another-question/);
});

it.each(['v1.yes', 'signed-in', 'alternate canonical', 'private path'])('uses only the generic hub label for %s', condition => {
    vi.spyOn(document, 'referrer', 'get').mockReturnValue('https://www.google.com/');
    document.cookie = 'sts_analytics=' + (condition === 'v1.yes' ? 'v1.yes' : 'v2.yes') + '; Path=/; Secure';
    const page = article(condition === 'private path' ? '/admin/agents/learn/48' : '/learn/glossary/example');
    if (condition === 'signed-in') page.props.auth.user = { id: 1 };
    if (condition === 'alternate canonical') page.props.meta.canonical = 'https://example.com/';
    analytics.visit(page);
    expect(pageViews()[0]).toMatchObject({ page_location: 'https://sitetospend.com/learn', page_referrer: '' });
});

it.each([
    ['https://google.com.evil.test/path', ''],
    ['https://www.google.com/', '?gclid=secret'],
    ['https://bing.com/', '?utm_medium=cpc'],
    ['https://sitetospend.com/admin/agents/learn', ''],
])('never forwards an unrecognised or paid source from %s %s', (referrer, suffix) => {
    vi.spyOn(document, 'referrer', 'get').mockReturnValue(referrer);
    analytics.chooseAnalytics(true);
    const page = article('/learn/use-cases/another-example', suffix);
    analytics.visit(page);
    expect(pageViews()[0]).toMatchObject({ page_location: page.props.meta.canonical, page_referrer: '', ignore_referrer: true });
});
