// Only the selected metrics and five display labels leave this module. Never
// upload an export or keep raw rows, click IDs or destination query strings.
const maxBytes = 5 * 1024 * 1024;
const maxRows = 50000;
const sizeError = 'Choose a Google Ads CSV or TSV under 5 MB with up to 50,000 rows.';
const formatError = 'Check the columns and quotation marks, or export a fresh Google Ads CSV.';
const conversionScale = 1000000;

export async function readReviewCsv(file) {
    if (!file || !Number.isSafeInteger(file.size) || file.size > maxBytes) throw new Error(sizeError);
    if (file.name && !/\.(csv|tsv|txt)$/i.test(file.name)) throw new Error('Choose a CSV or TSV export, not an Excel workbook.');
    let text;
    try {
        const buffer = file.arrayBuffer ? await file.arrayBuffer() : await new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reader.onabort = reject;
            reader.readAsArrayBuffer(file);
        });
        const bytes = new Uint8Array(buffer);
        const encoding = bytes[0] === 255 && bytes[1] === 254 ? 'utf-16le'
            : bytes[0] === 254 && bytes[1] === 255 ? 'utf-16be' : 'utf-8';
        text = new globalThis.TextDecoder(encoding, { fatal: true }).decode(bytes);
    } catch {
        throw new Error('Could not read this file. Export a UTF-8 or UTF-16 CSV or TSV.');
    }
    return parseReviewCsv(text);
}

// Stream records so even a file full of empty cells cannot allocate a large table.
function* records(text, separator) {
    let row = [], field = '', quoted = false, closed = false;
    for (let i = 0; i <= text.length; i++) {
        const c = text[i] ?? '\n';
        if (field.length > 16384 || row.length > 256) throw new Error(sizeError);
        if (quoted) {
            if (c !== '"') field += c;
            else if (text[i + 1] === '"') { field += '"'; i++; }
            else { quoted = false; closed = true; }
        } else if (c === separator || c === '\n') {
            row.push(field.trim());
            field = '';
            closed = false;
            if (c === '\n') {
                if (row.some(Boolean)) yield row;
                row = [];
            }
        } else if (c === '"' && !field.trim() && !closed) {
            field = '';
            quoted = true;
        } else if (c === '"' || (closed && c !== ' ')) {
            throw new Error(formatError);
        } else field += c;
    }
    if (quoted) throw new Error(formatError);
}

const months = 'january february march april may june july august september october november december'.split(' ');
function isoDate(value) {
    const iso = value.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
    let year, month, day;
    if (iso) [, year, month, day] = iso;
    else {
        // Unquoted preambles may lose spaces after commas during CSV parsing.
        const us = value.match(/^([a-z]{3,9})\.?\s+(\d{1,2})(?:,\s*|\s+)(\d{4})$/i);
        const international = value.match(/^(\d{1,2})\s+([a-z]{3,9})\.?\s+(\d{4})$/i);
        if (!us && !international) return null;
        const name = (us?.[1] ?? international[2]).toLowerCase();
        month = months.findIndex(m => m === name || m.slice(0, 3) === name || (m === 'september' && name === 'sept')) + 1;
        year = us?.[3] ?? international[3];
        day = us?.[2] ?? international[1];
    }
    const date = new Date(Date.UTC(+year, +month - 1, +day));
    if (date.getUTCFullYear() !== +year || date.getUTCMonth() + 1 !== +month || date.getUTCDate() !== +day) return null;
    return date.toISOString().slice(0, 10);
}

function dateRange(line) {
    const parts = line.replace(/^date range:\s*/i, '').split(/\s+(?:-|–|—|to)\s+/i);
    const start = isoDate(parts[0]);
    if (!start) return null;
    const end = parts.length === 1 ? start : isoDate(parts[1]);
    if (!end || start > end || parts.length > 2) throw new Error('Check the start and end dates in the export.');
    return { start, end };
}

const dimensions = [
    ['search term', ['search term', 'search query']],
    ['keyword', ['keyword', 'search keyword', 'keyword text']],
    ['asset', ['asset', 'asset text', 'sitelink text']],
    ['landing page', ['landing page', 'expanded landing page', 'final url']],
    ['campaign', ['campaign', 'campaign name']],
];

function columns(row) {
    const names = row.map(name => name.toLowerCase().replace(/\s+/g, ' '));
    const costPattern = /^(?:cost|spend)(?: \(([a-z]{3})\))?$/;
    if (!names.includes('clicks') || !names.some(name => costPattern.test(name))) return null;
    const index = pattern => {
        const position = names.findIndex(name => pattern.test(name));
        if (position !== names.findLastIndex(name => pattern.test(name))) throw new Error('Export one set of metrics without comparison columns.');
        return position;
    };
    const cost = index(costPattern);
    const [kind, keys] = dimensions.find(([, aliases]) => aliases.some(key => names.includes(key))) ?? ['summary', []];
    return {
        kind, label: names.findIndex(name => keys.includes(name)), length: row.length, cost,
        headerCurrency: names[cost].match(costPattern)[1]?.toUpperCase(),
        clicks: index(/^clicks$/), impressions: index(/^(impressions|impr\.?)$/),
        conversions: index(/^(conversions|conv\.?)$/), currency: index(/^(currency( code)?|account currency)$/),
        day: index(/^(day|date)$/),
    };
}

// Parse decimals as scaled integers. A missing optional metric makes the
// corresponding aggregate unknown, not zero. Google conversions can be fractional.
function metric(value, decimals, name, optional = false) {
    if (optional && (!value || /^(--?|—|n\/a)$/i.test(value))) return null;
    const parts = /^(\d+|\d{1,3}(?:,\d{3})+)(?:\.(\d+))?$/.exec(value);
    if (!parts || (parts[2]?.length ?? 0) > decimals) throw new Error('Check the ' + name + ' values. Use English number formatting and non-negative amounts.');
    const scaled = Number(parts[1].replaceAll(',', '') + (parts[2] ?? '').padEnd(decimals, '0'));
    if (!Number.isSafeInteger(scaled)) throw new Error('Check the unusually large ' + name + ' value in this export.');
    return scaled;
}

function add(total, value) {
    if (total === null || value === null) return null;
    if (!Number.isSafeInteger(total + value)) throw new Error('The export contains unusually large numbers. Choose a shorter date range.');
    return total + value;
}

const symbols = { 'A$': 'AUD', 'AU$': 'AUD', 'US$': 'USD', 'CA$': 'CAD', 'NZ$': 'NZD', '£': 'GBP', '€': 'EUR' };
const currencies = new Set(Intl.supportedValuesOf?.('currency') ?? []);
function cost(value, currency) {
    const match = value.match(/^(A\$|AU\$|US\$|CA\$|NZ\$|[£€$]|[a-z]{3})?\s*([\d,.]+)\s*([a-z]{3})?$/i);
    if (!match) throw new Error('Check the Cost column. Use a non-negative amount in dollars or other currency units.');
    const prefix = match[1]?.toUpperCase();
    if (prefix && prefix !== '$') currency(symbols[prefix] ?? prefix);
    if (match[3]) currency(match[3]);
    return metric(match[2], 2, 'Cost');
}

function displayUrl(value) {
    let url;
    try { url = new URL(/^https?:\/\//i.test(value) ? value : 'https://' + value); }
    catch { throw new Error('Check the landing page addresses in the export.'); }
    return url.origin + url.pathname;
}

function displayLabel(value, kind) {
    if (!value || value === '--') return null;
    if (/^[=+@-]|[<>]|^(?:javascript|data|file):/i.test(value)) throw new Error('Remove formulas and unsafe labels from the export.');
    const label = value.replace(/\s+/g, ' ');
    if (kind === 'landing page') return displayUrl(label);
    return label.replace(/(?:https?:\/\/|www\.)\S+/gi, displayUrl);
}

export function parseReviewCsv(text) {
    if (typeof text !== 'string' || text.length > maxBytes || new globalThis.TextEncoder().encode(text).length > maxBytes) throw new Error(sizeError);
    if (/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffd\u202a-\u202e\u2066-\u2069]/.test(text)) throw new Error(formatError);
    text = text.replace(/^\ufeff/, '').replace(/\r\n?/g, '\n');
    const header = text.slice(0, 65536).split('\n').find(line => /\bclicks\b/i.test(line) && /\b(cost|spend)\b/i.test(line));
    const separator = header?.includes('\t') ? '\t' : ',';
    let fields, range, start = null, end = null, currency = null, rows = 0, lines = 0;
    const groups = new Map();
    const totals = { spend: 0, clicks: 0, conversions: 0, impressions: 0 };
    function trackCurrency(value) {
        if (!value || value === '--') return;
        const code = value.toUpperCase();
        if (!/^[A-Z]{3}$/.test(code) || (currencies.size && !currencies.has(code))) throw new Error('Use a valid three-letter currency code such as AUD.');
        if (currency && currency !== code) throw new Error('This export mixes currencies. Export one currency at a time.');
        currency = code;
    }
    for (const row of records(text, separator)) {
        lines++;
        if (!fields) {
            fields = columns(row);
            if (fields) trackCurrency(fields.headerCurrency);
            else if (lines > 20) break;
            else {
                const metadata = row.join(separator);
                const code = metadata.match(/^currency(?: code)?[:\s,]+([a-z]{3})$/i);
                if (code) trackCurrency(code[1]);
                range = dateRange(metadata) ?? range;
            }
            continue;
        }
        const first = row.find(cell => cell && cell !== '--');
        if (/^(?:grand )?total(?:\s*:|$)/i.test(first)) continue;
        if (row.length !== fields.length) throw new Error(formatError);
        if (++rows > maxRows) throw new Error(sizeError);
        trackCurrency(row[fields.currency]);
        const spend = cost(row[fields.cost], trackCurrency);
        const clicks = metric(row[fields.clicks], 0, 'Clicks');
        const conversions = metric(row[fields.conversions], 6, 'Conversions', true);
        const impressions = metric(row[fields.impressions], 0, 'Impressions', true);
        if (fields.day >= 0) {
            const day = isoDate(row[fields.day]);
            if (!day || (range && (day < range.start || day > range.end))) throw new Error('Check the Day column. Use YYYY-MM-DD dates within the report period.');
            if (!start || day < start) start = day;
            if (!end || day > end) end = day;
        }
        totals.spend = add(totals.spend, spend);
        totals.clicks = add(totals.clicks, clicks);
        totals.conversions = add(totals.conversions, conversions);
        totals.impressions = add(totals.impressions, impressions);
        const label = displayLabel(row[fields.label], fields.kind);
        if (!label) continue;
        const group = groups.get(label) ?? { label, spend: 0, clicks: 0, conversions: 0 };
        group.spend = add(group.spend, spend);
        group.clicks = add(group.clicks, clicks);
        group.conversions = add(group.conversions, conversions);
        if (fields.kind === 'keyword') {
            group.impressions = add(group.impressions === undefined ? 0 : group.impressions, impressions);
        }
        groups.set(label, group);
    }
    if (!fields) throw new Error('Export a Google Ads report with Clicks and Cost columns in English.');
    if (!rows) throw new Error('No detail rows found. Export the individual rows as well as the totals.');
    const unscale = item => ({ ...item, conversions: item.conversions === null ? null : item.conversions / conversionScale });
    const items = [...groups.values()].sort((a, b) => b.spend - a.spend).slice(0, 5).map(unscale);
    return { ...unscale(totals), currency, ...(range ?? { start, end }), rows, kind: fields.kind, items };
}
