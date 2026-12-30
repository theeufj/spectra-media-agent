// Inertia keeps the same document across visits. Keep the server's canonical,
// sharing tags and indexing instructions in sync with the visible page.
export function trackHubMetadata(initialPage, router) {
    const isHub = page => page.props?.commercial === true || ['Learn/Index', 'Learn/Show'].includes(page.component);
    let wasHub = isHub(initialPage);
    return router.on('navigate', ({ detail: { page } }) => {
        const hub = isHub(page);
        if (!hub && !wasHub) return;
        wasHub = hub;
        const meta = page.props.meta ?? {};
        const publicPage = ['Agents/Discover', 'Legal/Privacy', 'Legal/Terms'].includes(page.component);
        const canonical = hub ? meta.canonical : (publicPage ? location.origin + location.pathname : null);
        const head = document.head;
        head.querySelectorAll('link[rel="canonical"], meta[name="robots"], meta[property^="og:"], script[type="application/ld+json"]')
            .forEach(element => element.remove());
        function add(tag, attrs) {
            const node = document.createElement(tag);
            Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, value));
            head.appendChild(node);
            return node;
        }
        const description = head.querySelector('meta[name="description"]');
        if (description) description.content = meta.description ?? 'Review work, reports and requests from your SiteToSpend agents.';
        if (canonical) add('link', { rel: 'canonical', href: canonical });
        if (!canonical || meta.noindex) add('meta', { name: 'robots', content: canonical ? 'noindex, follow' : 'noindex, nofollow' });
        if (!hub) return;
        add('meta', { property: 'og:title', content: meta.title });
        add('meta', { property: 'og:description', content: meta.description });
        add('meta', { property: 'og:url', content: meta.canonical });
        add('meta', { property: 'og:type', content: meta.ogType ?? (meta.schema ? 'article' : 'website') });
        if (meta.schema) add('script', { type: 'application/ld+json' }).textContent = JSON.stringify(meta.schema);
    });
}
