import { useEffect, useState } from 'react';
import { dateTime } from '@/utils/format';
import { usePolling } from '@/hooks/usePolling';

const statuses = {
    pending_native_automation: ['Preparing Google AI Max', 'Purchase-import validation and campaign checks must complete before native bidding can be activated.'],
    native_automation: ['Google AI Max manages this pilot', 'Google manages bidding and search matching. Spending and purchase-delivery checks continue during the approved pilot.'],
    collecting_evidence: ['Gathering delivery evidence', 'We are measuring a complete reporting period before deciding whether a repair is needed.'],
    delivering: ['Ads are receiving traffic', 'Google reported traffic in the measured period. This does not confirm that the campaign is generating signups or sales.'],
    low_reach: ['Limited search reach', 'The campaign is receiving little traffic. The diagnosis below explains the constraints and possible next steps.'],
    low_traffic: ['Too few clicks to assess results', 'Google has shown the ad, but the measured clicks do not yet support a useful campaign test.'],
    approval_required: ['Changes need your approval', 'The proposed changes have not been applied. Review them with your administrator before changing the campaign.'],
    repairing: ['Applying a delivery repair', 'A repair is in progress. Its effect on traffic has not been confirmed yet.'],
    verifying: ['Checking traffic after the repair', 'The changes are in place. We are waiting for measured traffic before calling the repair successful.'],
    recovered: ['Traffic recovery confirmed', 'Google reported traffic after the repair. Signups and sales still need to be assessed separately.'],
    needs_review: ['Delivery needs review', 'The campaign needs attention. Review the measured results and proposed next steps below.'],
    unavailable: ['Delivery check unavailable', 'The last check could not confirm the current delivery diagnosis. These figures do not establish that the campaign is healthy.'],
    paused: ['Campaign is paused', 'The campaign is paused. Automatic delivery repairs will not restart it or change its approved spending limits.'],
};

const holdReasons = {
    ai_max_request_pending: 'AI Max setup is pending. The current spending limits remain in place while purchase imports and the approved configuration are checked.',
    ai_max_pilot_owns_optimization: 'Google manages this pilot. Review measured setup purchases and acquisition cost; manual keyword forecasts do not predict AI Max results.',
    approved_bounded_trial: 'Automatic changes are on hold to preserve the approved test. Keyword research and delivery checks continue.',
    active_trial: 'Automatic changes are on hold to preserve the approved test. Keyword research and delivery checks continue.',
    spend_safety_hold: 'Spending is on hold for review. Research does not restart the campaign or increase its spending limits.',
    campaign_not_active: 'The campaign is inactive. Research does not enable it or change its budget.',
    google_campaign_paused: 'Google has paused the campaign. Research does not restart it.',
    campaign_paused: 'The campaign is paused. Research does not restart it.',
    setup_only: 'This one-time setup does not include automatic ongoing campaign changes.',
    auto_healing_disabled: 'Automatic repairs are turned off. The diagnosis remains available for review.',
    approval_required: 'Review and approve the proposed changes before they can be applied.',
    automatic_management_not_enabled: 'Automatic campaign management is not enabled for this campaign. Review the diagnosis before making changes.',
    approved_budget_unverified: 'The approved daily budget needs to be verified before automatic repairs can run.',
    existing_cpc_cap_required: 'A verified maximum cost-per-click bid is required before a keyword repair can be applied.',
    forecasted_relevant_keywords_required: 'No suitable keyword additions have been verified to improve reach within the current bid and budget limits.',
    repair_attempt_limit: 'This campaign has reached its automatic repair attempt limit. Review the results before approving another change.',
    repair_did_not_restore_search_traffic: 'The repair has not restored measured Google Search traffic. Review the targeting, keywords and bid limit before trying again.',
    partial_repair_unresolved: 'Some repair changes could not be confirmed. Review those changes before another repair is attempted.',
    ad_rank_evidence_unavailable: 'Current auction evidence could not be verified. A fresh check is needed before an automatic ad repair.',
    ad_rank_diagnosis_pending: 'A complete reporting period is needed to assess auction competitiveness after the last change.',
    ad_rank_creative_permission_required: 'Ad-copy repairs need authorization for this controlled test. Its spending limits remain in place.',
    ad_rank_repair_held: 'The ad repair is on hold. Review its evidence and the approved spending limits.',
    ad_rank_repair_attempt_limit: 'The ad repair attempt limit has been reached. Review actual traffic before another change.',
    ad_rank_recovery_not_confirmed: 'The ad repair has not yet restored useful traffic or confirmed improved auction competitiveness.',
    awaiting_policy_review: 'Google is reviewing the replacement ad and assets. The working approved ad continues serving.',
    observing_delivery: 'Google approved the replacement. Fresh auction and click evidence is needed to confirm its effect.',
    weekly_creative_repair_limit: 'The weekly ad repair limit has been reached. Review the measured outcome before another change.',
    rank_improvement_not_verified: 'The replacement has not demonstrated improved auction competitiveness and useful clicks within the observation period.',
    replacement_policy_not_approved: 'Google has not approved the replacement ad. The working ad has been preserved for review.',
    replacement_asset_policy_not_approved: 'Google has not approved a replacement asset. Review its policy status before activating the repair.',
    creative_repair_or_readback_failed: 'Some ad repair changes could not be confirmed. Review the recorded live status before another attempt.',
    creative_repair_trial_limits_or_remaining_spend_unverified: 'The approved trial limits or remaining spend could not be verified. The ad repair is on hold.',
    staging_assets: 'Preparing paused replacement assets. The working approved ad continues serving.',
    interrupted_asset_staging: 'An asset submission could not be confirmed. The working ad has been preserved; review the recorded result before another attempt.',
    creative_staging_interrupted: 'Replacement preparation was interrupted. The working ad has been preserved; review the recorded result before another attempt.',
    replacement_copy_review_failed: 'The proposed replacement did not pass ad review. Review its feedback before another attempt; the working ad has been preserved.',
    replacement_asset_evidence_review_failed: 'The proposed assets did not pass the website evidence review. The working ad has been preserved.',
    google_api_quota_cooldown: 'Google temporarily limited API requests. The saved repair will resume after the cooldown; spending limits remain in place.',
    google_read_quota_after_creative_write: 'Google limited verification after a creative change. Review the recorded status before another change.',
    activating: 'Google approved the replacements. Their activation is being verified in batches within the existing spending limits.',
};

function holdReason(reason) {
    if (typeof reason !== 'string') return null;
    return holdReasons[reason.trim().toLowerCase().replace(/[ _]+/g, '_')] || null;
}

function reviewReason(reason) {
    return holdReason(reason) || reason;
}

function observedNumber(value) {
    if (value == null || value === '' || typeof value === 'boolean') return null;
    const result = Number(value);
    return Number.isFinite(result) && result >= 0 ? result : null;
}

function measuredCount(value) {
    const result = observedNumber(value);
    return result === null ? 'Not available' : new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 }).format(result);
}

function measuredSpend(value, currency) {
    const result = observedNumber(value);
    if (result === null) return 'Not available';
    const amount = result / 1_000_000;
    if (!/^[A-Z]{3}$/.test(currency || '')) return `${amount.toFixed(2)} in ad account currency`;
    return new Intl.NumberFormat(undefined, { style: 'currency', currency, currencyDisplay: 'code' }).format(amount);
}

function measuredShare(value) {
    const result = observedNumber(value);
    if (result === null || result > 1) return 'Not available';
    if (result === 0.9001) return 'Over 90%';
    if (result === 0.0999) return 'Under 10%';
    return new Intl.NumberFormat(undefined, { style: 'percent', maximumFractionDigits: 1 }).format(result);
}

function validTime(value) {
    return typeof value === 'string' && value !== '' && Number.isFinite(Date.parse(value));
}

function Time({ value }) {
    return validTime(value) ? <time dateTime={value}>{dateTime(value)}</time> : 'Not available';
}

function deliveryDiagnosis(state) {
    // Pre-deployment research shares this storage field without creating a
    // delivery diagnosis. Preserve the other fields used by legacy checks.
    return state && typeof state === 'object' && Object.keys(state).some(key => key !== 'market_research') ? state : null;
}

function ForecastEvidence({ forecast, label, currency }) {
    if (!forecast || typeof forecast !== 'object' || !Object.keys(forecast).length) return null;
    return <div className="mt-3 rounded-lg border border-gray-200 bg-white p-3">
        <h4 className="text-sm font-medium text-gray-900">{label}</h4>
        {typeof forecast.summary === 'string' && <p className="mt-1 text-sm text-gray-700">{forecast.summary}</p>}
        {forecast.success === false && <p className="mt-1 text-sm text-gray-700">A fresh forecast could not be confirmed. Proposed changes still need review.</p>}
        {forecast.success === true && <>
            {observedNumber(forecast.period_days) > 0 && <p className="mt-1 text-xs text-gray-600">Estimate over {measuredCount(forecast.period_days)} days at the assessed bid and targeting.</p>}
            <dl className="mt-2 grid grid-cols-3 gap-3 text-sm">
                {[['Estimated impressions', measuredCount(forecast.impressions)], ['Estimated clicks', measuredCount(forecast.clicks)],
                    ['Estimated ad spend', measuredSpend(forecast.cost_micros, forecast.context?.currency_code || currency)]].map(([name, value]) => <div key={name}>
                    <dt className="text-xs text-gray-600">{name}</dt><dd className="mt-1 font-medium text-gray-900">{value}</dd>
                </div>)}
            </dl>
            {forecast.auto_repair_safe === false && <p className="mt-2 text-xs text-gray-700">This estimate does not fully account for all live restrictions. Changes need review.</p>}
        </>}
    </div>;
}

export function searchDeliveryStatus(state, now = Date.now()) {
    if (!deliveryDiagnosis(state)) return null;
    if (state.error || state.errors?.length || state.status === 'unavailable') return 'unavailable';
    const configuredHours = observedNumber(state.stale_after_hours);
    const staleHours = configuredHours > 0 ? configuredHours : 3;
    if (state.stale === true || !validTime(state.checked_at) || now - Date.parse(state.checked_at) > staleHours * 3_600_000) return 'needs_review';
    if (state.repair?.errors?.length || state.verification?.errors?.length) return 'needs_review';
    if (state.ad_rank?.repair?.issues?.length && ['needs_review', 'unavailable'].includes(state.ad_rank.repair.status)) return 'needs_review';
    if (state.ad_rank?.repair?.status === 'verifying') return 'verifying';
    if (['delivering', 'recovered'].includes(state.status) && state.ad_rank?.diagnosis?.status === 'rank_limited') return 'low_traffic';
    if (state.status === 'recovered' && !(observedNumber(state.verification?.impressions ?? state.verification?.measurement?.impressions) > 0)) return 'verifying';
    return Object.hasOwn(statuses, state.status) ? state.status : 'unavailable';
}

export default function SearchDeliveryCard({ campaign }) {
    const initial = deliveryDiagnosis(campaign?.search_delivery_state);
    const [now, setNow] = useState(Date.now);
    const [refreshAttempt, setRefreshAttempt] = useState(0);
    const { data: refreshed, error: refreshError } = usePolling(
        initial && campaign.uuid ? route('api.campaigns.show', { campaign: campaign.uuid }) : null,
        {
            interval: 60_000,
            enabled: Boolean(initial && campaign.uuid),
            immediate: refreshAttempt > 0,
            restartKey: refreshAttempt,
            parse: value => {
                if (!value || value.uuid !== campaign.uuid || !Object.hasOwn(value, 'search_delivery_state')) throw new Error('Delivery status could not be refreshed.');
                return value;
            },
        }
    );
    useEffect(() => {
        if (!initial) return undefined;
        const timer = setInterval(() => setNow(Date.now()), 60_000);
        return () => clearInterval(timer);
    }, [Boolean(initial)]);
    if (!initial) return null;
    const hasMatchingRefresh = Boolean(refreshed && campaign?.uuid && refreshed.uuid === campaign.uuid);
    const latest = hasMatchingRefresh ? deliveryDiagnosis(refreshed.search_delivery_state) : initial;
    // Inertia may return a newer state without remounting this card. Keep the
    // newest evidence rather than overwriting it with an older poll response.
    const initialIsNewer = validTime(initial?.checked_at) && validTime(latest?.checked_at) && Date.parse(initial.checked_at) > Date.parse(latest.checked_at);
    const observed = hasMatchingRefresh && !latest ? { ...initial, status: 'unavailable' } : initialIsNewer ? initial : latest;
    const state = refreshError && observed ? { ...observed, status: 'unavailable' } : observed;
    const status = searchDeliveryStatus(state, now);
    if (!status) return null;
    const measurement = state.measurement || {};
    const enabledKeywords = state.keyword_bid_status?.enabled_keywords;
    const belowFirstPageBid = state.keyword_bid_status?.below_first_page_bid;
    const hasKeywordBidCounts = Number.isSafeInteger(enabledKeywords) && enabledKeywords > 0
        && Number.isSafeInteger(belowFirstPageBid) && belowFirstPageBid >= 0 && belowFirstPageBid <= enabledKeywords;
    const waitingForReportingHours = observedNumber(measurement.complete_hours) === 0
        && validTime(measurement.from) && validTime(measurement.through)
        && Date.parse(measurement.from) > Date.parse(measurement.through);
    const diagnosis = state.diagnosis || {};
    const rank = state.ad_rank || {};
    const rankEvidence = rank.diagnosis?.evidence;
    const rankRepair = rank.repair;
    const proposal = diagnosis.proposal || {};
    const keywords = proposal.candidate_keywords || diagnosis.candidate_keywords || [];
    const issues = [...new Map([...(Array.isArray(diagnosis.issues) ? diagnosis.issues : []),
        ...(Array.isArray(rank.diagnosis?.issues) ? rank.diagnosis.issues : [])]
        .filter(issue => typeof issue?.message === 'string').map(issue => [issue.message, issue])).values()];
    const blocked = state.blocked_reason || (typeof proposal.blocked_reason === 'string' ? proposal.blocked_reason : null);
    const holdText = blocked || state.mutation_allowed === false && ['approval_required', 'needs_review', 'low_reach'].includes(status)
        ? holdReason(blocked) || 'Automatic changes are on hold. Review the diagnosis and proposed next steps before making changes.' : null;
    const blockedBy = Array.isArray(proposal.blocked_by)
        ? [...new Set(proposal.blocked_by.filter(reason => typeof reason === 'string').map(reviewReason))].filter(reason => reason !== holdText) : [];
    const actions = Array.isArray(proposal.suggested_actions) ? proposal.suggested_actions.filter(action => typeof action === 'string') : [];
    const isHealthy = ['delivering', 'recovered'].includes(status);
    const needsAttention = ['low_reach', 'low_traffic', 'approval_required', 'needs_review', 'unavailable'].includes(status);
    const styles = isHealthy ? 'border-green-200 bg-green-50' : needsAttention ? 'border-amber-200 bg-amber-50' : 'border-blue-200 bg-blue-50';
    const phase = rankRepair?.metadata?.phase;
    const quotaCooldown = status === 'verifying' && rankRepair?.metadata?.reason === 'google_api_quota_cooldown';
    const [label, explanation] = quotaCooldown
        ? ['Waiting for Google API cooldown', holdReasons.google_api_quota_cooldown]
        : status === 'verifying' && phase === 'staging_assets'
        ? ['Preparing ad replacements', 'The reviewed replacement is being prepared in paused batches. The working approved ad continues serving.']
        : status === 'verifying' && phase === 'awaiting_policy_review'
            ? ['Waiting for Google approval', 'The replacement ad and assets are paused while Google reviews them. The working approved ad continues serving.']
            : status === 'verifying' && phase === 'activating'
                ? ['Applying approved ad improvements', holdReasons.activating]
            : statuses[status];
    const forecast = diagnosis.forecast;
    const hasForecast = [forecast, diagnosis.combined_forecast].some(value => value && typeof value === 'object' && Object.keys(value).length > 0);
    const configuredHours = observedNumber(state.stale_after_hours);
    const stale = state.stale === true || !validTime(state.checked_at)
        || now - Date.parse(state.checked_at) > (configuredHours > 0 ? configuredHours : 3) * 3_600_000;

    return <section aria-label="Google Search delivery diagnosis" className={`rounded-xl border p-5 ${styles}`}>
        <div className="flex flex-wrap items-start justify-between gap-3">
            <h2 className="text-lg font-semibold text-gray-900">Google Search delivery</h2>
            <span className="rounded-full bg-white px-3 py-1 text-sm font-semibold text-gray-900">{label}</span>
        </div>
        <p className="mt-2 text-sm text-gray-800">{explanation}</p>
        {quotaCooldown && validTime(rankRepair.metadata?.next_check_at) && <p className="mt-2 text-sm text-gray-700">The next check can run after <Time value={rankRepair.metadata.next_check_at} />.</p>}
        {stale && <p className="mt-2 text-sm text-amber-900">This delivery check is out of date. A new check is needed before the campaign can be confirmed healthy.</p>}

        <div className="mt-4 rounded-lg border border-gray-200 bg-white p-4">
            <h3 className="text-sm font-semibold text-gray-900">Measured results</h3>
            {quotaCooldown && <p className="mt-1 text-xs text-gray-600">These are the last available results. Live delivery has not been checked again during the API cooldown.</p>}
            {waitingForReportingHours
                ? <p className="mt-1 text-xs text-gray-600">Waiting for complete reporting hours after the latest change.</p>
                : <p className="mt-1 text-xs text-gray-600">From <Time value={measurement.from} /> through <Time value={measurement.through} />.</p>}
            {observedNumber(measurement.complete_hours) !== null && <p className="mt-1 text-xs text-gray-600">{measuredCount(measurement.complete_hours)} complete reporting hours. Recent Google figures can still change.</p>}
            {hasKeywordBidCounts && <p className="mt-2 text-sm text-gray-700">
                At the last check, Google flagged {measuredCount(belowFirstPageBid)} of {measuredCount(enabledKeywords)} enabled keywords for bids below its first-page estimates.
            </p>}
            <dl className="mt-3 grid grid-cols-2 gap-4 sm:grid-cols-4">
                {[['Impressions', measuredCount(measurement.impressions)], ['Clicks', measuredCount(measurement.clicks)],
                    ['Ad spend', measuredSpend(measurement.cost_micros, state.currency_code)], ['Recorded conversions', measuredCount(measurement.conversions)]].map(([name, value]) => <div key={name}>
                    <dt className="text-xs text-gray-600">{name}</dt><dd className="mt-1 font-semibold text-gray-900">{value}</dd>
                </div>)}
            </dl>
        </div>

        {rankEvidence && <div className="mt-4 rounded-lg border border-gray-200 bg-white p-4" aria-label="Google auction evidence">
            <h3 className="text-sm font-semibold text-gray-900">Auction competitiveness</h3>
            {rankEvidence.status === 'verified' ? <>
                <p className="mt-1 text-xs text-gray-600">Complete account days: {rankEvidence.from} to {rankEvidence.through}{rankEvidence.account_timezone ? ` (${rankEvidence.account_timezone})` : ''}.</p>
                <dl className="mt-3 grid grid-cols-2 gap-4 text-sm">
                    <div><dt className="text-xs text-gray-600">Estimated impressions lost to Ad Rank</dt><dd className="mt-1 font-semibold text-gray-900">{measuredShare(rankEvidence.lost_to_rank)}</dd></div>
                    <div><dt className="text-xs text-gray-600">Estimated impressions lost to budget</dt><dd className="mt-1 font-semibold text-gray-900">{measuredShare(rankEvidence.lost_to_budget)}</dd></div>
                </dl>
            </> : <p className="mt-2 text-sm text-gray-700">Auction metrics are not yet verified for a complete period after the latest change.</p>}
            <p className="mt-2 text-xs text-gray-600">Ad Rank reflects auction competitiveness. Ad Strength feedback alone does not confirm a ranking or traffic improvement.</p>
        </div>}
        {rankRepair && rankRepair.status !== 'no_op' && <div className="mt-4 rounded-lg border border-gray-200 bg-white p-4" aria-label="Ad repair progress">
            <h3 className="text-sm font-semibold text-gray-900">Ad repair progress</h3>
            <p className="mt-2 text-sm text-gray-700">{rankRepair.status === 'verifying'
                ? (quotaCooldown
                    ? 'The saved preparation and resource IDs are preserved. A later check resumes this repair without generating duplicate ads.'
                    : rankRepair.metadata?.phase === 'observing_delivery'
                    ? 'The approved replacement is serving. Its effect on auction competitiveness and useful clicks is still being measured.'
                    : (rankRepair.metadata?.phase === 'staging_assets'
                        ? 'The replacement assets are being staged in paused batches. Google approval and traffic verification follow when preparation is complete.'
                        : rankRepair.metadata?.phase === 'activating'
                            ? 'Approved asset replacements are being activated and checked in batches. The original ad remains enabled until the complete replacement passes verification.'
                        : 'Google is reviewing the replacement ad and assets. The working approved ad continues serving.'))
                : 'The ad repair needs review before further changes can be applied.'}</p>
            <p className="mt-2 text-xs text-gray-600">The approved budget and bid limits remain in place. Applying copy or asset changes does not prove Ad Rank recovery.</p>
        </div>}

        {issues.length > 0 && <div className="mt-4"><h3 className="text-sm font-semibold text-gray-900">What limits delivery</h3>
            <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-800">{issues.map((issue, index) => <li key={`${issue.code}-${index}`}>{issue.message}</li>)}</ul>
        </div>}
        {(proposal.summary || keywords.length > 0 || actions.length > 0) && <div className="mt-4">
            <h3 className="text-sm font-semibold text-gray-900">Proposed next steps</h3>
            {typeof proposal.summary === 'string' && <p className="mt-1 text-sm text-gray-800">{proposal.summary}</p>}
            {Array.isArray(keywords) && keywords.length > 0 && <><p className="mt-2 text-xs text-gray-600">Keywords suggested for review. A suggestion is not an applied change.</p>
                <ul className="mt-2 flex flex-wrap gap-2" aria-label="Proposed keywords">{keywords.filter(keyword => typeof keyword?.text === 'string').map((keyword, index) => <li key={`${keyword.text}-${keyword.match_type}-${index}`} className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-800">
                    {keyword.text}<span className="ml-2 text-xs text-gray-600">{({ EXACT: 'Exact match', PHRASE: 'Phrase match', BROAD: 'Broad match' })[keyword.match_type] || 'Match type not confirmed'}</span>
                </li>)}</ul></>}
            {actions.length > 0 && <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-800" aria-label="Recommended next steps">{actions.map((action, index) => <li key={index}>{action}</li>)}</ul>}
        </div>}
        {hasForecast && <div className="mt-4 text-sm text-gray-700">
            <h3 className="font-semibold text-gray-900">Forecast evidence</h3>
            <ForecastEvidence forecast={forecast} label="Current keywords" currency={state.currency_code} />
            <ForecastEvidence forecast={diagnosis.combined_forecast} label="With proposed keywords" currency={state.currency_code} />
            <p className="mt-1 text-xs">Forecasts help assess possible changes. They are estimates, separate from the measured results above.</p>
        </div>}
        {blockedBy.length > 0 && <div className="mt-4"><h3 className="text-sm font-semibold text-gray-900">What needs review before changes</h3>
            <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-800">{blockedBy.map((reason, index) => <li key={index}>{reason}</li>)}</ul>
        </div>}
        {holdText && <p className="mt-4 text-sm text-gray-800">{holdText}</p>}
        {['verifying', 'recovered'].includes(status) && <div className="mt-4 text-sm text-gray-700">
            <h3 className="font-semibold text-gray-900">After the repair</h3>
            {state.verification && <p className="mt-1">{measuredCount(state.verification.complete_hours)} complete reporting hours · {measuredCount(state.verification.impressions ?? state.verification.measurement?.impressions)} observed impressions.</p>}
            <p className="mt-1 text-xs">Applying changes alone does not prove recovery. Google must report traffic after the repair.</p>
        </div>}
        <p className="mt-4 text-xs text-gray-600">Last delivery check: <Time value={state.checked_at} /></p>
        {(state.measurement_started_at || state.evaluation_started_at) && <p className="mt-1 text-xs text-gray-600">Evaluation started: <Time value={state.measurement_started_at || state.evaluation_started_at} /></p>}
        {(refreshError || stale) && campaign.uuid && <button type="button" onClick={() => setRefreshAttempt(attempt => attempt + 1)} className="mt-3 inline-flex min-h-[44px] items-center text-sm font-semibold text-brand-darker underline">Refresh delivery status</button>}
    </section>;
}
