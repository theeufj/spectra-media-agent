import { useEffect, useRef } from 'react';

const scriptUrl = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

export default function CloudflareTurnstile({ siteKey, action, onVerify, onError, onExpire, theme = 'light' }) {
    const containerRef = useRef(null);

    useEffect(() => {
        let widgetId;
        let script;
        let active = true;

        function renderWidget() {
            try {
                widgetId = window.turnstile.render(containerRef.current, {
                    sitekey: siteKey,
                    theme,
                    ...(action ? { action } : {}),
                    callback: token => { if (active) onVerify?.(token); },
                    'error-callback': () => { if (active) onError?.(); },
                    'expired-callback': () => { if (active) onExpire?.(); },
                });
            } catch {
                // A failed initialisation never reaches the widget's own error callback.
                onError?.();
            }
        }

        function loadFailed() {
            script.remove();
            onError?.();
        }

        if (window.turnstile) {
            renderWidget();
        } else {
            // Share an in-flight script when a form remounts before Cloudflare loads.
            script = document.querySelector(`script[src="${scriptUrl}"]`) ?? document.createElement('script');
            script.addEventListener('load', renderWidget);
            script.addEventListener('error', loadFailed);
            if (!script.isConnected) {
                script.src = scriptUrl;
                script.async = true;
                document.head.appendChild(script);
            }
        }

        return () => {
            active = false;
            script?.removeEventListener('load', renderWidget);
            script?.removeEventListener('error', loadFailed);
            if (widgetId != null) window.turnstile?.remove(widgetId);
        };
    }, [siteKey, action, theme]);

    return <div ref={containerRef} className="cf-turnstile" />;
}
