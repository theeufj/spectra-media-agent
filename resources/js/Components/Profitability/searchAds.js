// Pick whole assets that can stand alone in any order. Never chop off the
// end of a claim to meet a limit. Google counts wide characters twice.
function units(text) {
    let length = 0;
    for (const char of text) {
        length += /[\p{Script=Han}\p{Script=Hangul}\p{Script=Katakana}\p{Script=Hiragana}\u3000-\u303f\u30fc\uff01-\uff60\uffe0-\uffe6]/u.test(char) ? 2 : 1;
    }
    return length;
}

function assets(options, min, max, count) {
    const result = [];
    for (const text of options) {
        if (!text) continue;
        const length = units(text);
        if (length < min || length > max) continue;
        if (!result.some(item => item.toLowerCase() === text.toLowerCase())) result.push(text);
        if (result.length === count) break;
    }
    return result;
}

function destination(website) {
    try {
        const url = new URL(/^[a-z][\w+.-]*:/i.test(website) ? website : 'https://' + website);
        if (!['https:', 'http:'].includes(url.protocol) || !url.hostname.includes('.') || url.username || url.password) return '';
        return url.origin + url.pathname;
    } catch {
        return '';
    }
}

const clean = value => (value || '').replace(/[<>!]+/g, ' ').replace(/\s+/g, ' ').trim().replace(/[.?]+$/, '');
const title = text => text.replace(/(^|[\s-])([a-z]+)\b/g, (word, space, name) =>
    space && /^(for|to|of|and|in|with|on|the)$/.test(name) ? word : space + name[0].toUpperCase() + name.slice(1));
const sentence = text => text.replace(/^[A-Z](?=[a-z])/, letter => letter.toLowerCase());

// The confirmed offer determines the audience. Related searches and their
// prices are never evidence that the advertiser offers a feature.
export function searchAds({ brief, task, page }) {
    const url = destination(brief.website);
    const brand = clean(page?.business) || (url && new URL(url).hostname.replace(/^www\./, ''));
    const market = clean(brief.market).split(',')[0];
    const service = clean(brief.service);
    const name = title(service);
    const offer = sentence(service);
    const feature = clean(task);
    const demo = /\bdemo\b/i.test(page?.cta) && (/\btry\b/i.test(page.cta) ? 'Try the Demo' : 'See the Demo');

    function ad(angle, headlines, descriptions) {
        return {
            angle, url,
            headlines: assets([...headlines, name, brand, 'See How It Works', 'View Details', 'Explore Your Options'], 5, 30, 3),
            descriptions: assets(descriptions, 10, 90, 2),
        };
    }

    const inbox = /\boutlook\b/i.test(service) ? 'Outlook' : /\bgmail\b/i.test(service) ? 'Gmail' : '';
    if (inbox && /\bAI\b/i.test(service) && /\bsales\b/i.test(service) && /\b(agent|assistant|copilot)\b/i.test(service)) {
        const evidence = [feature, ...(page?.tasks || []), page?.headline, page?.description]
            .join('. ').split(/[.?!]/).filter(line => !/\b(no|not|never|cannot|can’t|can't)\b/i.test(line)).join('. ');
        const drafts = /\b(?:draft (?:email )?replies|(?:outlook|gmail|email) drafts|prepare .{0,24}replies)\b/i.test(evidence);
        const follow = /\btrack (?:sales )?follow[- ]ups\b/i.test(evidence);
        const control = drafts && /\breview and send\b/i.test(evidence);
        const prices = /\bquotes?\b[^.]*\byour (?:own )?prices\b/i.test(evidence);
        const product = 'Sales AI for ' + inbox;
        return [
            ad('Sales inbox', [
                name, units(name) > 30 && product, drafts ? 'Draft Sales Replies' : 'AI for Your Sales Emails',
                brand && 'Meet ' + brand, 'See How It Works',
            ], [
                drafts && brand && 'See how ' + brand + ' turns a sales email into a draft reply in ' + inbox + '.',
                prices && 'Prepare quotes using your own prices while you work through sales enquiries.',
                'See how an AI sales assistant fits into your ' + inbox + ' inbox.',
                'Explore what AI can do for your day-to-day sales conversations.',
            ]),
            ad(follow ? 'Follow-up tracking' : 'Sales conversations', [
                follow ? 'Track Sales Follow-Ups' : 'Selling by Email?',
                'AI for Your ' + inbox + ' Inbox', brand, 'Explore the Features',
            ], [
                follow && 'Waiting to hear back? Track sales follow-ups on the emails you send in ' + inbox + '.',
                follow && /without a CRM/i.test(evidence) && 'Stay on top of sales conversations without adding a CRM.',
                'How much of your sales day happens in ' + inbox + '? See where an AI assistant could help.',
                'Bring your usual sales questions and explore how the assistant works.',
            ]),
            ad(control ? 'Control over replies' : 'Product walkthrough', [
                control ? 'Review Before You Send' : 'How Does Sales AI Work?',
                drafts ? inbox + ' Drafts With AI' : product, demo || 'Explore the Sales Assistant',
            ], [
                control && 'Let AI draft the reply in ' + inbox + '. You review the wording and send it yourself.',
                demo && brand && 'See how ' + brand + ' handles a sales enquiry in the demo.',
                'Take a closer look at the steps involved in using AI for ' + inbox + ' sales emails.',
                'Compare the sales assistant with the way you work through your inbox today.',
            ]),
        ];
    }

    const local = /\b(plumb\w*|electrician\w*|repairs?|installations?|maintenance|cleaning|landscaping|roofing|painting|renovations?)\b/i.test(service)
        && !/\b(app|software|platform|tools?|supplies|kits?|products?)\b/i.test(service);
    if (local) {
        const job = /^(plumber|electrician)$/i.test(service) ? 'an appointment' : offer;
        const location = market && !name.includes(market) ? ' in ' + market : '';
        return [
            ad('Service area', [name, location && 'Need Help' + location + '?', brand, 'Check Availability'], [
                'Need ' + job + location + '? Ask if we cover your area.',
                'Tell us what needs doing and check when we can visit.',
                'Get in touch to discuss the job and your location.',
            ]),
            ad('Cost of the job', ['What Will the Work Cost?', name, 'Discuss Your Job'], [
                'Ask ' + brand + ' what goes into the cost of the job.',
                'Share the job details and find out what could affect the price.',
                'Ask about labour and materials before you book.',
            ]),
            ad('Scheduling', ['Plan Your Appointment', location && market + ' ' + name, 'Check Times With Us', name], [
                'Planning ' + job + '? Tell us your preferred date and location.',
                'Ask ' + brand + ' how long to allow and what to prepare before the visit.',
                'Check how long the work could take and what to prepare in advance.',
                'Get in touch to discuss timing and access to the property.',
            ]),
        ];
    }

    const product = brand ? brand + '’s ' + offer : name;
    return [
        ad('Offer and brand', [name, brand, feature && title(feature), 'See What’s Included'], [
            'Explore ' + product + '. Find out what’s included and how it works.',
            feature && 'See how to ' + sentence(feature) + ' and decide if it fits the way you work.',
            'Have a particular use in mind? Get in touch with your questions.',
            'Check the details before you choose and see how to get started.',
        ]),
        ad('Comparing options', [feature && title(feature), 'Comparing Your Options?', name, 'Check the Details', brand], [
            'Compare ' + product + ' with what you use today.',
            feature && 'Need to ' + sentence(feature) + '? See how it works before you decide.',
            'Start with the features you need. Check which ones are included before you buy.',
            'See what ' + brand + ' offers and check it against your list of priorities.',
            'Explore the details and check which requirements are covered.',
        ]),
        ad('Next step', [demo || 'Ask About Pricing', name, demo && brand, 'How to Get Started'], [
            demo && 'See ' + brand + ' in action and compare it with your current setup.',
            'Interested in ' + product + '? Ask about pricing for ' + market + '.',
            'Check what’s included in the price and ask about any extras.',
            'Get in touch to discuss your needs and the next steps.',
        ]),
    ];
}
