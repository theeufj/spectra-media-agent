import { describe, expect, it } from 'vitest';
import { searchAds } from '@/Components/Profitability/searchAds';

const followForth = {
    brief: { website: 'followforth.com', service: 'AI sales agent for Outlook', market: 'Australia' },
    task: 'Track sales follow-ups',
    page: {
        business: 'FollowForth',
        headline: 'Less time quoting. More time winning work.',
        description: 'Turn enquiries into Outlook drafts, quotes and proposals using your own prices. Track sales follow-ups without a CRM. You review and send every reply.',
        cta: 'Try live demo',
        tasks: ['Prepare Outlook replies, quotes and proposals', 'Track sales follow-ups'],
    },
    data: { keywords: [{ keyword: 'quoting software', fit: 'category' }] },
};

const copy = ad => [...ad.headlines, ...ad.descriptions].join(' ');

function assertAssets(ads) {
    expect(ads).toHaveLength(3);
    expect(new Set(ads.map(ad => ad.angle)).size).toBe(3);
    expect(new Set(ads.map(copy)).size).toBe(3);
    for (const ad of ads) {
        expect(ad.headlines).toHaveLength(3);
        expect(ad.descriptions).toHaveLength(2);
        for (const [items, min, max] of [[ad.headlines, 5, 30], [ad.descriptions, 10, 90]]) {
            expect(new Set(items.map(item => item.toLowerCase())).size).toBe(items.length);
            for (const text of items) {
                const length = text.replace(/[一-龥ぁ-んァ-ヶー가-힣]/gu, 'xx').length;
                expect(length).toBeGreaterThanOrEqual(min);
                expect(length).toBeLessThanOrEqual(max);
                expect(text).not.toMatch(/undefined|null|…|\s{2,}/);
            }
        }
    }
}

describe('Search ads in the profitability report', () => {
    it('turns verified features into distinct inbox, tracking and review messages', () => {
        const ads = searchAds(followForth);
        assertAssets(ads);
        expect(ads[0].headlines).toContain('AI Sales Agent for Outlook');
        expect(copy(ads[0])).toContain('your own prices');
        expect(copy(ads[1])).toMatch(/Track Sales Follow-Ups.*without adding a CRM/);
        expect(copy(ads[2])).toMatch(/Review Before You Send.*Try the Demo/);
        for (const ad of ads) {
            expect(ad.url).toBe('https://followforth.com/');
            expect(copy(ad)).toMatch(/Outlook/);
            expect(copy(ad)).toMatch(/FollowForth/);
            expect(copy(ad)).not.toMatch(/quoting software|send automatically|free|guaranteed/i);
        }
    });

    it('does not infer capabilities from domains or nearby keyword themes', () => {
        const plan = { brief: followForth.brief, data: followForth.data };
        const ads = searchAds(plan);
        assertAssets(ads);
        expect(ads).toEqual(searchAds(plan));
        expect(ads.map(copy).join(' ')).not.toMatch(/demo|follow-up|quote|draft|CRM|pricing/i);
        const other = searchAds({
            brief: { ...plan.brief, website: 'sales.example', service: 'AI sales assistant for Gmail' },
            page: { business: 'Acme', tasks: ['Track sales follow-ups'], description: 'Cannot draft replies.' },
        });
        assertAssets(other);
        expect(copy(other[1])).toMatch(/Track Sales Follow-Ups.*Gmail/);
        expect(other.map(copy).join(' ')).not.toMatch(/Outlook|FollowForth|draft|demo|CRM/i);
    });

    it('keeps the location, service and destination path for a local business', () => {
        const ads = searchAds({
            brief: { website: 'http://pipes.example/services/leaks?token=secret#anchor', service: 'Residential leak repairs', market: 'Sydney, Australia' },
            page: { business: 'Harbour Plumbing' },
        });
        assertAssets(ads);
        expect(copy(ads[0])).toContain('Sydney');
        for (const ad of ads) {
            expect(ad.url).toBe('http://pipes.example/services/leaks');
            expect(copy(ad)).toMatch(/residential leak repairs/i);
            expect(copy(ad)).not.toMatch(/free|same day|24\/7|guaranteed|secret|anchor/i);
        }
    });

    it('uses the supplied feature when advertising a product', () => {
        const ads = searchAds({
            brief: { website: 'accounts.example', service: 'Invoicing software', market: 'United States' },
            task: 'Track unpaid invoices', page: { business: 'FineBooks' },
        });
        assertAssets(ads);
        expect(copy(ads[0])).toMatch(/FineBooks.*track unpaid invoices/i);
        expect(copy(ads[2])).toContain('United States');
    });

    it.each(['CRM', 'Water tank', 'x'.repeat(150), 'Software for large manufacturing teams with multiple offices',
        '業務管理ソフトウェア'.repeat(3), '서비스'.repeat(20)])('uses complete alternatives for %s', service => {
        const ads = searchAds({ brief: { website: 'store.example/pricing', service, market: 'Sydney' } });
        assertAssets(ads);
        for (const ad of ads) expect(ad.url).toBe('https://store.example/pricing');
    });

    it.each(['javascript:alert(1)', 'https://user:pass@shop.example', 'ftp://shop.example', 'https://'])('does not output an invalid destination for %s', website => {
        const ads = searchAds({ brief: { ...followForth.brief, website } });
        assertAssets(ads);
        for (const ad of ads) expect(ad.url).toBe('');
    });
});
