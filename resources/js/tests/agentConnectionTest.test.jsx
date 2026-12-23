import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import ConnectionTest from '@/Components/AgentConnections/ConnectionTest';
import { fetchJson } from '@/utils/http';

vi.mock('@/utils/http', () => ({ fetchJson: vi.fn() }));

const connection = { uuid: 'abc', client: 'Claude', testUrl: '/connections/abc/test' };
const status = (revision, agents = ['SEO Auditor']) => ({ revision, agents });
const tick = (ms = 0) => act(() => vi.advanceTimersByTimeAsync(ms));
const click = (name) => fireEvent.click(screen.getByRole('button', { name }));
const onVerified = vi.fn();
const close = vi.fn();
const props = { connection, close, onVerified };

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('ResizeObserver', class { observe() {} disconnect() {} unobserve() {} });
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.resetAllMocks();
    vi.unstubAllGlobals();
});

describe('Live connection test', () => {
    it('waits for a fresh list_agents call, shows authorised names and only reports success once', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        fetchJson.mockResolvedValueOnce(status(6)).mockResolvedValueOnce(status(6))
            .mockResolvedValue(status(7, ['SEO Auditor', 'Tag Manager']));
        const { rerender } = render(<ConnectionTest {...props} />);
        expect(screen.getByRole('dialog')).toHaveAccessibleName('Test connection');
        expect(screen.queryByLabelText('Test prompt')).toBeNull();
        await tick();
        expect(fetchJson).toHaveBeenCalledWith(connection.testUrl, expect.any(Object));
        click('Copy prompt');
        await tick();
        expect(writeText).toHaveBeenCalledWith(expect.stringContaining('list_agents'));
        expect(screen.getByText('Prompt copied.')).toBeVisible();
        await tick(5000);
        expect(onVerified).not.toHaveBeenCalled();
        await tick(5000);
        expect(screen.getByText('Connection verified')).toBeVisible();
        expect(screen.getByText(/SEO Auditor, Tag Manager/)).toBeVisible();
        rerender(<ConnectionTest {...props} onVerified={() => onVerified()} />);
        await tick(100000);
        expect(onVerified).toHaveBeenCalledTimes(1);
        expect(fetchJson).toHaveBeenCalledTimes(3);
        click('Close test');
        expect(close).toHaveBeenCalledOnce();
    });

    it('selects the public prompt for manual copying if clipboard access is denied', async () => {
        vi.stubGlobal('navigator', { clipboard: { writeText: vi.fn().mockRejectedValue(new Error('denied')) } });
        fetchJson.mockResolvedValue(status(0));
        render(<ConnectionTest {...props} />);
        await tick();
        click('Copy prompt');
        await tick();
        const field = screen.getByLabelText('Test prompt');
        expect(field).toHaveFocus();
        expect(field.value.slice(field.selectionStart, field.selectionEnd)).toContain('list_agents');
        expect(screen.getByText('Copy the selected prompt manually.')).toBeVisible();
    });

    it('times out and establishes a fresh baseline for each retry', async () => {
        fetchJson.mockResolvedValue(status(0));
        render(<ConnectionTest {...props} />);
        await tick();
        await tick(90000);
        expect(screen.getByRole('alert')).toHaveTextContent('90 seconds');
        const calls = fetchJson.mock.calls.length;
        await tick(10000);
        expect(fetchJson).toHaveBeenCalledTimes(calls);
        fetchJson.mockResolvedValueOnce(status(8)).mockResolvedValue(status(9));
        click('Try again');
        await tick();
        expect(onVerified).not.toHaveBeenCalled();
        await tick(5000);
        expect(onVerified).toHaveBeenCalledOnce();
    });

    it('rejects a list with no eligible agents even if the revision increased', async () => {
        fetchJson.mockResolvedValueOnce(status(3)).mockResolvedValue(status(4, []));
        render(<ConnectionTest {...props} />);
        await tick();
        await tick(5000);
        expect(screen.getByRole('alert')).toHaveTextContent('no eligible agents');
        expect(onVerified).not.toHaveBeenCalled();
    });

    it('stops on repeated errors or a malformed response and keeps sensitive details out of the dialog', async () => {
        fetchJson.mockRejectedValueOnce(new Error('sensitive details')).mockResolvedValue(status('5'));
        render(<ConnectionTest {...props} />);
        await tick();
        await tick(10000);
        expect(fetchJson).toHaveBeenCalledTimes(2);
        expect(screen.getByRole('alert')).toHaveTextContent('couldn’t check');
        expect(screen.queryByText(/sensitive details/)).toBeNull();
        expect(onVerified).not.toHaveBeenCalled();
    });

    it('cancels stale requests and does not compare different connections', async () => {
        fetchJson.mockResolvedValueOnce(status(2)).mockImplementationOnce(() => new Promise(() => {}))
            .mockResolvedValueOnce(status(30)).mockImplementation(() => new Promise(() => {}));
        const { rerender, unmount } = render(<ConnectionTest {...props} />);
        await tick();
        await tick(5000);
        const oldRequest = fetchJson.mock.calls.at(-1)[1];
        rerender(<ConnectionTest {...props} connection={{ ...connection, uuid: 'def', testUrl: '/connections/def/test' }} />);
        await tick();
        expect(oldRequest.signal.aborted).toBe(true);
        expect(onVerified).not.toHaveBeenCalled();
        await tick(5000);
        const newRequest = fetchJson.mock.calls.at(-1)[1];
        unmount();
        expect(newRequest.signal.aborted).toBe(true);
    });
});
