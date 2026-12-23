import { useEffect, useRef, useState } from 'react';
import { CheckCircleIcon, ClipboardDocumentIcon } from '@heroicons/react/24/outline';
import { BUTTON, StudioDialog, TEXTAREA } from '@/Components/CreativeStudio/StudioControls';
import { usePolling } from '@/hooks/usePolling';

const PROMPT = 'Use SiteToSpend to call list_agents now and show me the names of my shared agents.';

function TestPrompt() {
    const field = useRef(null);
    const [feedback, setFeedback] = useState('');

    async function copy() {
        try {
            await navigator.clipboard.writeText(PROMPT);
            setFeedback('Prompt copied.');
        } catch {
            field.current?.focus();
            field.current?.select();
            setFeedback('Copy the selected prompt manually.');
        }
    }

    return <>
        <p>Open a new chat in your AI app, select SiteToSpend and send this prompt. Leave this window open.</p>
        <textarea ref={field} aria-label="Test prompt" readOnly rows={3} className={TEXTAREA}
            value={PROMPT} onFocus={(event) => event.target.select()} />
        <div className="flex flex-wrap items-center gap-3">
            <button type="button" className={BUTTON} onClick={copy}>
                <ClipboardDocumentIcon className="h-4 w-4" />Copy prompt
            </button>
            <span aria-live="polite">{feedback}</span>
        </div>
        <p role="status" className="text-slate-600">Waiting up to 90 seconds for your app to list the agents…</p>
    </>;
}

function Attempt({ connection, onVerified, retry }) {
    const baseline = useRef(null);
    const notified = useRef(false);
    const [timedOut, setTimedOut] = useState(false);
    const { data, error, isPolling } = usePolling(connection.testUrl, {
        enabled: !timedOut,
        requestTimeout: 10000,
        maxFailures: 2,
        parse(value) {
            if (!Number.isSafeInteger(value?.revision) || value.revision < 0 || !Array.isArray(value.agents)
                || !value.agents.every((name) => typeof name === 'string' && name.trim())) {
                throw new Error('Invalid connection status.');
            }
            // An earlier list or an OAuth handshake does not verify this attempt.
            const verified = baseline.current !== null && value.revision > baseline.current && value.agents.length > 0;
            return { agents: value.agents, revision: value.revision, verified };
        },
        until(value) {
            baseline.current ??= value.revision;
            return !value.agents.length || value.verified;
        },
    });

    useEffect(() => {
        if (!isPolling) return;
        const timer = setTimeout(() => setTimedOut(true), 90000);
        return () => clearTimeout(timer);
    }, [isPolling]);

    const verified = !timedOut && data?.verified;
    useEffect(() => {
        if (verified && !notified.current) {
            notified.current = true;
            onVerified();
        }
    }, [verified, onVerified]);

    if (verified) return <div role="status" className="rounded-xl bg-emerald-50 p-4 text-emerald-950">
        <p className="flex items-center gap-2 font-semibold">
            <CheckCircleIcon className="h-5 w-5" />Connection verified
        </p>
        <p className="mt-1">Your app listed {data.agents.join(', ')}.</p>
    </div>;

    let problem;
    if (timedOut) {
        problem = 'No agent list request arrived in 90 seconds. Check that you selected the right connection, then try again.';
    } else if (error && !isPolling) {
        problem = 'We couldn’t check this connection. Check that you’re signed in and the connection is still active.';
    } else if (data && !data.agents.length) {
        problem = 'This connection has no eligible agents. Set up a connection with at least one current agent.';
    }

    if (problem) return <>
        <p role="alert">{problem}</p>
        <button type="button" className={BUTTON} onClick={retry}>Try again</button>
    </>;
    if (!data) return <p role="status">Checking the connection…</p>;
    return <TestPrompt />;
}

export default function ConnectionTest({ connection, close, onVerified }) {
    const [attempt, setAttempt] = useState(0);
    return <StudioDialog title="Test connection" close={close}>
        <div className="space-y-3 break-words text-sm leading-6 text-slate-700">
            <p className="font-semibold">{connection.client}</p>
            <Attempt key={connection.uuid + ':' + attempt} connection={connection}
                onVerified={onVerified} retry={() => setAttempt((value) => value + 1)} />
        </div>
        <div className="flex justify-end">
            <button type="button" className={BUTTON} onClick={close}>Close test</button>
        </div>
    </StudioDialog>;
}
