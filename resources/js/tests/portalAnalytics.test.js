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

it('keeps hub queries and article paths out of analytics and the replay allowlist', () => {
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
