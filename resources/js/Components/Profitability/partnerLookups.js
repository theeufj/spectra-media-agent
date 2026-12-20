// The public preview sends only the site origin, with
// no session, cookies or referring page. Each URL is separately signed.
export function partnerLookups(scanUrl, keywordUrl) {
    return {
        lookupWebsite: (website, signal) => read(scanUrl, { website: clean(website) }, signal),
        lookupKeywords: ({ website, service, market }, signal) =>
            read(keywordUrl, { website: clean(website), service, market }, signal),
    };
}

const clean = website => website.trim().split(/[?#]/)[0];

async function read(endpoint, data, signal) {
    const response = await fetch(endpoint, {
        method: 'POST', credentials: 'omit', mode: 'cors', redirect: 'error',
        referrerPolicy: 'origin', signal, body: new URLSearchParams(data),
    });
    if (!response.ok) {
        const error = new Error('Website or keyword lookup failed');
        error.status = response.status;
        if (response.status === 403) error.reason = 'expired';
        if (response.status === 422) error.reason = (await response.json()).reason;
        throw error;
    }
    return response.json();
}
