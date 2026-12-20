import { describe, expect, it, vi } from 'vitest';
import { parseReviewCsv, readReviewCsv } from '@/Components/Profitability/reviewCsv';

describe('Google Ads review import', () => {
    it('aggregates daily exports in cents, retaining fractional conversions and real dates', () => {
        const report = parseReviewCsv([
            'Day,Campaign,Impressions,Clicks,Cost,Currency code,Conversions',
            '2026-12-20,Search,"1,012",3,13.20,AUD,0.10',
            '2026-12-18,Search,40,1,4.40,AUD,0.20',
            '2026-12-19,"DIY, Search",20,0,0.00,AUD,0',
            ',Total: Campaigns,"1,072",4,17.60,AUD,0.30',
            ',Total: Account,"1,072",4,17.60,AUD,0.30',
        ].join('\r\n'));
        expect(report).toEqual({
            kind: 'campaign', rows: 3, start: '2026-12-18', end: '2026-12-20', currency: 'AUD',
            spend: 1760, impressions: 1072, clicks: 4, conversions: 0.3,
            items: [{ label: 'Search', spend: 1760, clicks: 4, conversions: 0.3 },
                { label: 'DIY, Search', spend: 0, clicks: 0, conversions: 0 }],
        });
    });

    it('preserves a wider reported range, handles quoted cells, English numbers and native keyword totals', () => {
        const report = parseReviewCsv([
            '\ufeffSearch keyword report',
            'December 1, 2026 - December 31, 2026',
            'Keyword status,Keyword,Campaign,Clicks,Impr.,Cost,Conv.,All conv.,Cost / conv.',
            'Enabled,"""ads for\nplumbers""",Leads,"1,000","2,003","A$1,234.56",0.5,4,0.50',
            ' -- ,Total: Search keywords, -- ,1000,2003,1234.56,0.5,4,0.50',
        ].join('\n'));
        expect(report).toMatchObject({
            kind: 'keyword', rows: 1, start: '2026-12-01', end: '2026-12-31', currency: 'AUD',
            items: [{ label: '"ads for plumbers"', clicks: 1000, spend: 123456, conversions: 0.5 }],
        });
    });

    it('prioritises search terms over keywords and campaigns, ranks by spend and never counts rollups twice', () => {
        const report = parseReviewCsv([
            'Search term,Keyword,Campaign,Cost (USD),Clicks',
            ...Array.from({ length: 7 }, (_, i) => 'term ' + i + ',keyword,Brand,' + i + ',1'),
            'term 1,second,Other,10,1',
            'Total: Search terms,,,31,8',
            'Total: Other search terms,,,50,20',
        ].join('\n'));
        expect(report).toMatchObject({ kind: 'search term', rows: 8, currency: 'USD', clicks: 8, spend: 3100, conversions: null, impressions: null });
        expect(report.items.map(item => item.label)).toEqual(['term 1', 'term 6', 'term 5', 'term 4', 'term 3']);
        expect(report.items[0]).toEqual({ label: 'term 1', spend: 1100, clicks: 2, conversions: null });
    });

    it('does not substitute all conversions, conversion value or a dollar symbol for missing data', () => {
        expect(parseReviewCsv('Clicks,Cost,All conv.,Conv. value\n6,$4.40,5,499')).toEqual({
            kind: 'summary', rows: 1, spend: 440, clicks: 6, currency: null, impressions: null, conversions: null,
            items: [], start: null, end: null,
        });
        const partial = parseReviewCsv('Asset,Clicks,Cost,Conversions,Impr.\nDemo,3,2,1,4\nDemo,2,1,--,');
        expect(partial).toMatchObject({ kind: 'asset', conversions: null, impressions: null, items: [{ label: 'Demo', conversions: null }] });
    });

    it('removes credentials, fragments and tracking data before grouping destinations', () => {
        const report = parseReviewCsv('Landing page,Campaign,Clicks,Cost\nhttps://u:secret@site.com/demo?email=secret#private,A,1,4\nhttps://site.com/demo?gclid=private,B,2,5');
        expect(report.kind).toBe('landing page');
        expect(report.items).toEqual([{ label: 'https://site.com/demo', spend: 900, clicks: 3, conversions: null }]);
        expect(JSON.stringify(report)).not.toMatch(/secret|private/);
    });

    it('reads explicit report currency, redacts embedded URLs and ignores unrelated preamble text', () => {
        const report = parseReviewCsv('Clicks report\nCurrency code: AUD\nAsset\tCost\tClicks\nVisit https://owner:hidden@site.com/p?a=secret\t$2.33\t2');
        expect(report.currency).toBe('AUD');
        expect(report.items[0].label).toBe('Visit https://site.com/p');
    });

    it('reads a UTF-16 tab-separated browser File without network access', async () => {
        const text = '\ufeffAsset report\n"1 Dec 2026 - 20 Dec 2026"\nAsset\tClicks\tCost\nCafé\t2\t€4.40';
        const file = new File([new Uint16Array(Array.from(text, c => c.charCodeAt(0)))], 'asset.tsv');
        const fetch = vi.spyOn(globalThis, 'fetch');
        try {
            expect(await readReviewCsv(file)).toMatchObject({ kind: 'asset', spend: 440, currency: 'EUR',
                start: '2026-12-01', end: '2026-12-20', items: [{ label: 'Café' }] });
            expect(fetch).not.toHaveBeenCalled();
        } finally {
            fetch.mockRestore();
        }
    });

    it.each([
        ['mixed currencies', 'Cost,Clicks,Currency code\n1,2,AUD\n3,4,USD'],
        ['conflicting symbols', 'Cost,Clicks,Currency\nUS$1,2,AUD'],
        ['duplicate metrics', 'Cost,Clicks,Cost\n1,2,3'],
        ['missing columns', 'Avg. CPC,Clicks\n1,2'],
        ['total only', 'Campaign,Cost,Clicks\nTotal: Account,1,2'],
        ['missing clicks', 'Cost,Clicks\n1,'],
        ['wrong width', 'Cost,Clicks\n1,222,2'],
        ['extra precision', 'Cost,Clicks\n1.234,1'],
        ['fractional clicks', 'Cost,Clicks\n1,2.5'],
        ['negative spend', 'Cost,Clicks\n-1,2'],
        ['currency in clicks', 'Cost,Clicks\n2,$4'],
        ['unsafe integer', 'Cost,Clicks\n9999999999999999,2'],
        ['invalid date', 'Day,Cost,Clicks\n2026-02-30,3,2'],
        ['unclosed quotes', 'Campaign,Cost,Clicks\n"Test,3,1'],
        ['formula', 'Campaign,Cost,Clicks\n=IMPORTXML(A1),3,1'],
        ['binary', 'Cost,Clicks\n2,3\u0000'],
    ])('rejects %s', (_, text) => expect(() => parseReviewCsv(text)).toThrow(Error));

    it('rejects large files before reading them and handles broken text encoding', async () => {
        const large = { size: 6000000, arrayBuffer: vi.fn() };
        await expect(readReviewCsv(large)).rejects.toThrow('5 MB');
        expect(large.arrayBuffer).not.toHaveBeenCalled();
        await expect(readReviewCsv(new File([new Uint8Array([0x80])], 'broken.csv'))).rejects.toThrow('UTF-8');
    });
});
