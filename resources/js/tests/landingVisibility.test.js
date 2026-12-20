import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { observeVisibility } from '@/utils/landingVisibility';

let stop;
let state;
let visible;
const status = code => Promise.resolve(new globalThis.Response(null, { status: code }));

beforeEach(() => {
    vi.useFakeTimers();
    visible = 'visible';
    state = vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visible);
    vi.stubGlobal('fetch', vi.fn(() => status(204)));
});

afterEach(() => {
    stop?.();
    stop = null;
    state.mockRestore();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('homepage visibility', () => {
    it('confirms visible server-rendered content independently of the app bundle', async () => {
        document.body.innerHTML = '<div id="app"><main>Preview your ad</main></div>';
        await import('@/visibleHomepage');
        expect(fetch).toHaveBeenCalledExactlyOnceWith('/funnel/stages', expect.objectContaining({
            method: 'POST', credentials: 'same-origin', keepalive: true, referrerPolicy: 'no-referrer',
            body: JSON.stringify({ stage: 'landing_visible' }),
        }));
    });

    it('waits for visibility on restore and deduplicates concurrent notifications', async () => {
        visible = 'hidden';
        stop = observeVisibility('home_preview_ready');
        window.dispatchEvent(new Event('online'));
        expect(fetch).not.toHaveBeenCalled();
        visible = 'visible';
        window.dispatchEvent(new Event('pageshow'));
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.advanceTimersByTimeAsync(5000);
        window.dispatchEvent(new Event('online'));
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ stage: 'home_preview_ready' });
    });

    it('recovers after network and temporary server failures without retrying in the background', async () => {
        fetch.mockRejectedValueOnce(new TypeError('network')).mockImplementationOnce(() => status(503));
        stop = observeVisibility('landing_visible');
        await vi.advanceTimersByTimeAsync(360);
        expect(fetch).toHaveBeenCalledTimes(2);
        visible = 'hidden';
        await vi.advanceTimersByTimeAsync(2000);
        expect(fetch).toHaveBeenCalledTimes(2);
        visible = 'visible';
        document.dispatchEvent(new Event('visibilitychange'));
        await vi.runAllTimersAsync();
        expect(fetch).toHaveBeenCalledTimes(3);
        expect(new Set(fetch.mock.calls.map(([, init]) => init.body)).size).toBe(1);
    });

    it.each([403, 419, 422, 429])('stops after HTTP %i', async code => {
        fetch.mockImplementation(() => status(code));
        stop = observeVisibility('landing_visible');
        await vi.runAllTimersAsync();
        window.dispatchEvent(new Event('online'));
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('bounds retries even if the server never responds', async () => {
        fetch.mockImplementation((_, { signal }) => new Promise((resolve, reject) =>
            signal.addEventListener('abort', () => reject(signal.reason))));
        stop = observeVisibility('landing_visible');
        await vi.runAllTimersAsync();
        expect(fetch).toHaveBeenCalledTimes(3);
    });

    it('drops a pending retry when the suspended tab is stale', async () => {
        fetch.mockRejectedValue(new TypeError('offline'));
        stop = observeVisibility('landing_visible');
        visible = 'hidden';
        await vi.advanceTimersByTimeAsync(12000);
        visible = 'visible';
        window.dispatchEvent(new Event('pageshow'));
        expect(fetch).toHaveBeenCalledTimes(1);
    });
});
