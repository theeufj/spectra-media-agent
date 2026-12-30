import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import PortalAnalytics from './Components/PortalAnalytics';
import { isolatePublicDocument } from './utils/portalClarity';
import { trackHubMetadata } from './utils/hubMetadata';
import ErrorBoundary from './Components/ErrorBoundary';
import { ToastProvider } from './Components/Toast';

// Reload the page when the session CSRF token has expired (419).
// This gets a fresh session cookie + token instead of showing an error.
router.on('invalid', (event) => {
    if (event.detail.response.status === 419) {
        event.preventDefault();
        window.location.reload();
    }
});

const pages = import.meta.glob([
    './Pages/Agents/*.jsx',
    './Pages/Commercial/*.jsx',
    './Pages/Learn/*.jsx',
    './Pages/Auth/*.jsx',
    '!./Pages/Auth/Register.jsx',
    './Pages/Legal/*.jsx',
]);

createInertiaApp({
    title: (title) => /sitetospend/i.test(title) ? title : title + ' · SiteToSpend',
    resolve: (name) => resolvePageComponent('./Pages/' + name + '.jsx', pages),
    setup({ el, App, props }) {
        isolatePublicDocument(el, props.initialPage, router);
        trackHubMetadata(props.initialPage, router);
        const root = createRoot(el);

        root.render(
            <ErrorBoundary>
                <ToastProvider>
                    <App {...props} />
                    {(window.portalTag || window.portalClarityId) && <PortalAnalytics initialPage={props.initialPage} />}
                </ToastProvider>
            </ErrorBoundary>
        );
    },
    progress: {
        color: '#4B5563',
    },
});
