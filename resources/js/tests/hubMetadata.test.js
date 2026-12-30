import { expect, it } from 'vitest';
import { trackHubMetadata } from '@/utils/hubMetadata';

it('switches between filtered lists, articles and private pages without leaving an old canonical or schema', () => {
    const originalHead = document.head.innerHTML;
    let navigate;
    try {
        document.head.innerHTML = '<meta name="description" content="Initial"><meta name="robots" content="noindex, nofollow">';
        trackHubMetadata({ component: 'Auth/Login' }, {
            on: (event, handler) => {
                expect(event).toBe('navigate');
                navigate = (component, meta, commercial = false) => handler({ detail: { page: { component, props: { meta, commercial } } } });
            },
        });
        const list = { canonical: 'https://sitetospend.com/learn', title: 'Knowledge hub', description: 'Explore the hub' };
        const article = { canonical: list.canonical + '/faqs/test', title: 'Article', description: 'An answer',
            schema: { name: 'Example </script><img src=x>' } };
        navigate('Learn/Index', { ...list, noindex: true });
        expect(document.head.querySelector('meta[name="robots"]').content).toBe('noindex, follow');
        navigate('Learn/Show', article);
        expect(document.head.querySelector('meta[name="robots"]')).toBeNull();
        expect(document.head.querySelectorAll('link[rel="canonical"]')).toHaveLength(1);
        expect(document.head.querySelector('link[rel="canonical"]').href).toBe(article.canonical);
        expect(document.head.querySelector('meta[property="og:title"]').content).toBe(article.title);
        expect(document.head.querySelector('meta[name="description"]').content).toBe(article.description);
        expect(JSON.parse(document.head.querySelector('script').textContent)).toEqual(article.schema);
        expect(document.querySelector('img')).toBeNull();
        const service = { ...list, canonical: 'https://sitetospend.com/services/paid-advertising', ogType: 'website', schema: { '@type': 'Service' } };
        navigate('Commercial/Service', service, true);
        expect(document.head.querySelector('meta[property="og:type"]').content).toBe('website');
        expect(document.head.querySelector('link[rel="canonical"]').href).toBe(service.canonical);
        expect(JSON.parse(document.head.querySelector('script').textContent)).toEqual(service.schema);
        navigate('Learn/Index', list);
        expect(document.head.querySelector('script')).toBeNull();
        navigate('Agents/KnowledgeEditor');
        expect(document.head.querySelector('meta[name="robots"]').content).toBe('noindex, nofollow');
        expect(document.head.querySelector('link[rel="canonical"], meta[property^="og:"]')).toBeNull();
    } finally {
        document.head.innerHTML = originalHead;
    }
});
