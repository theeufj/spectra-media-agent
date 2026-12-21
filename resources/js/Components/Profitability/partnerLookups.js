import { fetchJson } from '@/utils/http';

// The public preview sends only the site origin in the referrer, with
// no session, cookies or referring page. Each URL is separately signed.
export function partnerLookups(scanUrl, keywordUrl, competitorUrl, reviewUrl) {
    return {
        requestReview: reviewUrl ? (evidence, signal) => fetchJson(reviewUrl, {
            method: 'POST', credentials: 'omit', mode: 'same-origin', redirect: 'error', referrerPolicy: 'origin',
            signal, json: { consent: true, evidence },
        }) : undefined,
        lookupWebsite: (website, signal) => read(scanUrl, { website: clean(website) }, signal),
        lookupKeywords: ({ website, service, market }, signal) =>
            read(keywordUrl, { website: clean(website), service, market }, signal),
        lookupCompetitors: competitorUrl ? ({ website, service, market }, signal) => {
            // A page path may contain customer identifiers. Competitor research
            // needs only a domain to exclude the owner's own business.
            const address = clean(website);
            const url = new URL(/^https?:\/\//i.test(address) ? address : 'https://' + address);
            return read(competitorUrl, { website: url.hostname, service, market }, signal);
        } : undefined,
    };
}

const clean = website => website.trim().split(/[?#]/)[0];

async function read(endpoint, data, signal) {
    const response = await fetch(endpoint, {
        method: 'POST', credentials: 'omit', mode: 'cors', redirect: 'error',
        referrerPolicy: 'origin', signal, body: new URLSearchParams(data),
    });
    if (!response.ok) {
        const error = new Error('Report lookup failed');
        error.status = response.status;
        if (response.status === 403) error.reason = 'expired';
        if (response.status === 422) error.reason = (await response.json()).reason;
        throw error;
    }
    return response.json();
}
