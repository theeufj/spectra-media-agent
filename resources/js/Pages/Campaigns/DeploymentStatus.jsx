import { SetupStages } from '@/Components/SetupJourney';
import React, { useState, useEffect } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { usePolling } from '@/hooks/usePolling';
import { useToast } from '@/Components/Toast';
import GoogleReadinessCard, { googleReadinessStatus } from '@/Components/GoogleReadinessCard';

const isDeployed = d => ['deployed', 'verified', 'active'].includes(d.status);
const isCreating = d => ['pending', 'awaiting_launch', 'queued', 'deploying'].includes(d.status) || !d.status;
const isVerified = d => isDeployed(d) && (typeof d.deployment_complete === 'boolean' ? d.deployment_complete : d.status === 'verified');
const isTerminal = d => {
    // A setup-only campaign is paused throughout creation. That delivery state
    // must not stop its creation/verification watch or imply work has finished.
    if (isCreating(d)) return false;
    if (['failed', 'deploy_unverified', 'skipped_plan'].includes(d.status)) return true;
    if (d.delivery_status && typeof d.deployment_complete === 'boolean') {
        if (['unknown', 'under_review', 'awaiting_activation'].includes(d.delivery_status?.status)) return false;
        return isVerified(d) || d.delivery_status?.status === 'needs_review';
    }
    return ['verified', 'active'].includes(d.status);
};

/**
 * DeploymentStatus - Shows real-time deployment progress and status
 */
function ChannelEvidence({ channel }) {
    if (!channel) return null;
    const money = (amount) => new Intl.NumberFormat(undefined, {style: 'currency', currency: channel.currency || 'USD'}).format(amount);
    const label = (value) => String(value || 'Awaiting evidence').replaceAll('_', ' ');
    const rows = [
        ['Approved daily budget', channel.daily_budget == null ? 'Awaiting approval' : money(channel.daily_budget)],
        ['Reserved media funds', money(channel.reserved_cents / 100)],
        ['Payer', label(channel.payer)], ['Funding', label(channel.funding_status)],
        ['Ad account', channel.account_id || 'Awaiting verification'],
        ['Platform campaigns', channel.resources.join(', ') || 'Awaiting submission'],
        ['Submission', channel.submitted ? 'Submitted' : 'Awaiting submission'],
        ...(channel.checked_at ? [['Account permissions', label(channel.permissions)]] : []),
        ['First reported campaign impressions', channel.first_impression_date || 'Awaiting impressions'],
        ...(channel.creative_version ? [['Creative version', channel.creative_version], ['Publication', label(channel.creative_phase)],
            ...(channel.has_replacement ? [['Replacement eligibility', channel.replacement_eligible ? 'Eligible' : 'Awaiting provider review']] : []),
            ...(channel.platform === 'google' ? [['Google ad strength', label(channel.ad_strength || 'Pending')]] : [])] : []),
        ...(channel.event?.goal ? [
            ['Selected event', label(channel.event.goal)],
            ['Destination', label(channel.event.binding_status)],
            ['Website installation', label(channel.event.installation_status || 'awaiting_verification')],
            ['Website event', label(channel.event.source_status)],
            ['Provider receipt', label(channel.event.delivery_status)],
            ['Ad attribution', label(channel.event.provider_attribution)],
        ] : []),
    ];
    return <div className="mt-4 border-t border-gray-200 pt-3">
        <dl className="grid gap-2 text-sm sm:grid-cols-2">
            {rows.map(([title, value]) => <div key={title}><dt className="text-gray-500">{title}</dt><dd className="break-words text-gray-900">{value}</dd></div>)}
        </dl>
        {channel.next_action && <p className="mt-3 font-medium">{channel.owner} · {channel.next_action}
            {channel.setup_url && <Link className="ml-2 underline" href={channel.setup_url}>{channel.blocker_code === 'conversion_test_required' ? 'Verify website event' : 'Resolve payment'}</Link>}
        </p>}
    </div>;
}

export default function DeploymentStatus({ campaign, deployments: initialDeployments, setupOnly = false, unassignedResources = [], historicalRowsForReview = 0 }) {
    const { auth } = usePage().props;
    const toast = useToast();
    const [deployments, setDeployments] = useState(initialDeployments || []);
    // 'verified' is the state VerifyDeployment promotes 'deployed' to once it
    // confirms the objects exist on the platform — success, terminally so.
    // 'deploy_unverified' is its "couldn't confirm" outcome, and
    // 'skipped_plan' means the platform isn't in the user's plan: terminal.
    const isConfirmedLive = d => !setupOnly && isDeployed(d) && d.deployment_complete === true && d.delivery_status?.status === 'live';
    // Stop once every strategy has reached a terminal state.
    const allComplete = deployments.length > 0 && deployments.every(isTerminal);
    const allDeployed = deployments.length > 0 && deployments.every(isDeployed);
    const allVerified = deployments.length > 0 && deployments.every(isVerified);
    const setupPauseConfirmed = setupOnly && allDeployed && deployments.every(d => d.delivery_status?.status === 'paused');
    const pauseUnconfirmed = setupOnly && allDeployed && !setupPauseConfirmed;
    const allServing = deployments.length > 0 && deployments.every(isConfirmedLive);
    const failedStrategy = deployments.find(deployment => deployment.status === 'failed' && deployment.uuid);
    const campaignReview = route('campaigns.show', campaign.uuid || campaign.id);
    const launchReview = failedStrategy
        ? route('campaigns.collateral.show', { campaign: campaign.uuid || campaign.id, strategy: failedStrategy.uuid })
        : campaignReview;
    const awaitingLaunch = deployments.some(d => d.status === 'awaiting_launch');
    const legacyManualSetup = campaign.status === 'pending_admin_deployment' && !awaitingLaunch
        && deployments.every(d => d.status === 'pending');
    // A page opened after creation can watch approval more slowly. Keep this
    // cadence stable during polling so it does not trigger an extra request.
    const pollInterval = initialDeployments?.length > 0 && initialDeployments.every(isDeployed) ? 15000 : 3000;
    const googleDeployments = deployments.filter(d => d.platform?.toLowerCase().includes('google'));
    const googleNeedsAttention = googleDeployments.some(d => ['needs_review', 'unknown'].includes(googleReadinessStatus(d.google_readiness, d.conversion_goal_readiness)));
    const googleReadinessPending = googleDeployments.some(d => googleReadinessStatus(d.google_readiness, d.conversion_goal_readiness) !== 'verified');

    // Cap the watch at 15 minutes: a deploy that long has stalled, and an
    // uncapped 3-second poll ran forever on any strategy that never reached a
    // terminal state.
    const [pollTimedOut, setPollTimedOut] = useState(false);
    const [watchAttempt, setWatchAttempt] = useState(0);
    const notifiedRef = React.useRef((initialDeployments || []).length > 0 && initialDeployments.every(isDeployed));

    useEffect(() => {
        setDeployments(initialDeployments || []);
    }, [initialDeployments]);

    // The deadline must also run when requests fail or never return.
    useEffect(() => {
        if (allComplete || legacyManualSetup || awaitingLaunch) return;
        const timer = setTimeout(() => setPollTimedOut(true), 15 * 60 * 1000);
        return () => clearTimeout(timer);
    }, [campaign.id, legacyManualSetup, awaitingLaunch, allComplete, watchAttempt]);

    const { data: polled, error: pollingError, failureStreak } = usePolling(
        route('api.campaigns.deployment-status', { campaign: campaign.uuid || campaign.id }),
        {
            interval: awaitingLaunch ? 15000 : pollInterval,
            restartKey: watchAttempt,
            enabled: !allComplete && !pollTimedOut && !legacyManualSetup,
            parse: (data) => {
                if (!Array.isArray(data?.deployments)) throw new Error('Invalid deployment status response');
                return data;
            },
            until: (data) => data.deployments.length > 0 && data.deployments.every(isTerminal),
        }
    );

    useEffect(() => {
        if (!polled) return;
        setDeployments(polled.deployments);
    }, [polled]);

    useEffect(() => {
        if (allDeployed && !pauseUnconfirmed && !notifiedRef.current) {
            toast.success(setupOnly ? 'Your paused ads have been created.' : 'Your campaign has been deployed.', 10000);
            notifiedRef.current = true;
        }
    }, [allDeployed, pauseUnconfirmed, setupOnly, toast]);

    const checkAgain = () => {
        router.reload({
            only: ['campaign', 'deployments'],
            onSuccess: () => {
                setPollTimedOut(false);
                setWatchAttempt(attempt => attempt + 1);
            },
        });
    };

    /*
       Derive progress locally too, so Echo-pushed updates move the bar without
       waiting for the next poll.

       Counted in steps, not in platforms. The previous version scored each
       platform as finished or not — terminalCount / deployments.length — and
       then overwrote the server's figure with it. A campaign on one platform
       has exactly two possible values under that rule, and a deploy uploading
       twenty-seven images sat at 0% for five minutes before jumping to 100%.
       Watched it happen.

       The server already reports four steps per strategy (collateral, started,
       live, verified), which is what this now sums. Failed still counts as
       terminal — progress means "how far through the process", and a platform
       that has failed is not going to move again — which is what the old
       version was written to fix and is kept.
    */
    const overallProgress = deployments.length === 0 ? 0 : Math.round(
        deployments.reduce((total, d) => {
                return total + (isCreating(d) ? Math.min(d.progress ?? (d.status === 'deploying' ? 2 : 0), 2)
                    : isVerified(d) ? 4 : Math.min(d.progress ?? (isDeployed(d) ? 3 : 0), 3));
        }, 0) / (deployments.length * 4) * 100
    );


    // Listen for real-time updates if Echo is available
    useEffect(() => {
        if (typeof window !== 'undefined' && window.Echo) {
            const channel = window.Echo.private(`campaigns.${campaign.id}`);
            
            channel.listen('.deployment.progress', (e) => {
                setDeployments(prev => prev.map(d => {
                    if (d.id !== e.strategy_id) return d;
                    const update = e.deployment || {};
                    const next = { ...d, ...update };
                    const startingWork = ['queued', 'deploying', 'pending'].includes(update.status);
                    const freshPresentation = Object.prototype.hasOwnProperty.call(update, 'deployment_complete')
                        && Object.prototype.hasOwnProperty.call(update, 'delivery_status');
                    if (startingWork && !freshPresentation) {
                        // New work cannot inherit the previous deployment's
                        // completion or serving proof from this partial event.
                        return { ...next, deployment_complete: false,
                            delivery_status: d.delivery_status ? { status: 'unknown', checked_at: null, reason: null } : null,
                            configuration_verification: null,
                            progress: update.progress ?? (update.status === 'deploying' ? 2 : 0) };
                    }
                    return next;
                }));
            });
            
            channel.listen('.deployment.completed', (e) => {
                setDeployments(prev => prev.map(d => 
                    d.id === e.strategy_id && d.status !== 'verified' && !d.deployment_complete ? { ...d, status: 'deployed', progress: 3, deployed_at: new Date() } : d
                ));
            });
            
            channel.listen('.deployment.failed', (e) => {
                setDeployments(prev => prev.map(d => 
                    d.id === e.strategy_id ? { ...d, status: 'failed', deployment_complete: false, delivery_status: { status: 'needs_review' }, error_message: e.error } : d
                ));
            });
            
            return () => {
                channel.stopListening('.deployment.progress');
                channel.stopListening('.deployment.completed');
                channel.stopListening('.deployment.failed');
            };
        }
    }, [campaign.id]);
    
    const getOverallStatus = () => {
        // No strategies yet is "pending", not "completed" — [].every() is true,
        // and this used to greet an empty campaign with "Deployment Complete!".
        if (deployments.length === 0) return 'pending';
        if (awaitingLaunch) return 'awaiting_launch';

        const hasFailure = deployments.some(d => d.status === 'failed');
        const stillRunning = deployments.some(d => !isTerminal(d) && !isDeployed(d));

        // While anything is still running, report progress — one early platform
        // failure shouldn't label the whole deploy "failed" mid-flight.
        if (stillRunning) return 'processing';
        if (deployments.some(d => !isTerminal(d)) && deployments.some(d => ['failed', 'deploy_unverified', 'skipped_plan'].includes(d.status))) return 'verifying';
        if (hasFailure) return 'failed';
        if (deployments.some(d => ['deploy_unverified', 'skipped_plan'].includes(d.status))) return 'attention';
        if (pauseUnconfirmed) return 'attention';
        // The one-time package delivers verified paused objects. Billing,
        // tracking and Google quality checks belong to the handover, not to
        // whether creation completed successfully.
        if (setupOnly && allVerified) return 'completed';
        if (allServing) return 'live';
        if (allDeployed && !setupOnly && deployments.some(d => d.delivery_status)) {
            if (deployments.some(d => d.delivery_status?.status === 'needs_review')) return 'attention';
            if (deployments.some(d => d.delivery_status?.status === 'under_review')) return 'under_review';
            if (deployments.some(d => d.delivery_status?.status === 'paused')) return 'paused';
            if (deployments.every(d => ['live', 'learning', 'eligible'].includes(d.delivery_status?.status))) {
                return deployments.some(d => d.delivery_status.status === 'learning') ? 'learning' : 'eligible';
            }
            return 'unknown';
        }
        if (allVerified) return googleNeedsAttention ? 'attention' : googleReadinessPending ? 'readiness_pending' : 'completed';
        if (allDeployed && allComplete && googleReadinessPending) return googleNeedsAttention ? 'attention' : 'readiness_pending';
        if (allDeployed) return 'verifying';
        // Everything terminal, nothing live, nothing failed: unverified or
        // plan-skipped rows only. "Pending" here read as stuck-forever.
        return 'attention';
    };
    
    const getStatusColor = (status) => {
        const colors = {
            pending: 'bg-yellow-100 text-yellow-800',
            awaiting_launch: 'bg-blue-100 text-blue-800',
            deploying: 'bg-blue-100 text-blue-800',
            processing: 'bg-blue-100 text-blue-800',
            verifying: 'bg-blue-100 text-blue-800',
            deployed: 'bg-green-100 text-green-800',
            active: 'bg-blue-100 text-blue-800',
            verified: 'bg-green-100 text-green-800',
            deploy_unverified: 'bg-yellow-100 text-yellow-800',
            skipped_plan: 'bg-gray-200 text-gray-700',
            completed: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
            attention: 'bg-yellow-100 text-yellow-800',
            readiness_pending: 'bg-yellow-100 text-yellow-800',
            live: 'bg-green-100 text-green-800',
            under_review: 'bg-blue-100 text-blue-800',
            learning: 'bg-blue-100 text-blue-800',
            eligible: 'bg-blue-100 text-blue-800',
            paused: 'bg-gray-100 text-gray-800',
            unknown: 'bg-yellow-100 text-yellow-800',
        };
        return colors[status] || 'bg-gray-100 text-gray-800';
    };
    
    const getStatusIcon = (status) => {
        const icons = {
            pending: '⏳',
            awaiting_launch: '⏳',
            deploying: '🔄',
            processing: '🔄',
            verifying: '✅',
            deployed: '✅',
            active: '📋',
            verified: '✅',
            deploy_unverified: '⚠️',
            skipped_plan: '🔒',
            completed: '✅',
            failed: '❌',
            attention: '⚠️',
            readiness_pending: '⏳',
            live: '✅',
            under_review: '⏳',
            learning: '⏳',
            eligible: '✓',
            paused: '⏸',
            unknown: '⏳',
        };
        return icons[status] || '📋';
    };
    
    const overallStatus = getOverallStatus();
    const updatesUnavailable = !allComplete && (pollTimedOut || failureStreak >= 4);
    const statusLabels = {
        pending: 'Waiting to start', awaiting_launch: 'Waiting for account or funding', queued: 'Queued for creation', deploying: 'Creating ads', deployed: 'Deployed · verifying',
        verified: 'Verified', deploy_unverified: 'Needs verification', skipped_plan: 'Not in your plan',
        active: 'Deployed · verifying',
        processing: 'Creating ads', verifying: 'Deployed · verifying', completed: 'Deployment complete',
        failed: 'Deployment needs attention', attention: 'Needs attention',
        readiness_pending: 'Readiness checks pending',
        live: 'Live', under_review: 'Waiting for Google review', unknown: 'Delivery not confirmed',
        learning: 'Eligible · bidding learning', eligible: 'Eligible to serve',
        awaiting_activation: 'Waiting for activation', enabled: 'Enabled',
        paused: deployments.every(d => d.delivery_status?.status === 'paused') ? 'Paused' : 'Some platforms paused',
    };
    if (setupOnly) Object.assign(statusLabels, {
        processing: googleDeployments.length === deployments.length ? 'Creating Google Ads' : 'Creating ads',
        verifying: 'Checking created ads', deployed: 'Created · checking', active: 'Created · checking',
        verified: 'Created and checked', completed: 'Paused ads ready', failed: 'Ad setup needs attention',
        readiness_pending: 'Pre-launch checks pending',
    });
    const displayStatus = deployment => {
        if (isConfirmedLive(deployment)) return 'live';
        if (setupOnly && isDeployed(deployment)) return deployment.delivery_status?.status === 'paused' ? 'paused' : 'unknown';
        if (!setupOnly && isDeployed(deployment) && deployment.delivery_status?.status) {
            const status = deployment.delivery_status.status;
            return status === 'needs_review' ? 'attention' : status === 'live' ? 'unknown' : status;
        }
        return deployment.status === 'verified' && !isVerified(deployment) ? 'verifying' : deployment.status;
    };
    const assetSummary = deployment => [
        `${deployment.ad_copies_count || 0} ${deployment.ad_copies_count === 1 ? 'ad' : 'ads'}`,
        ...(deployment.images_count > 0 ? [`${deployment.images_count} ${deployment.images_count === 1 ? 'image' : 'images'}`] : []),
        ...(deployment.videos_count > 0 ? [`${deployment.videos_count} ${deployment.videos_count === 1 ? 'video' : 'videos'}`] : []),
    ].join(' · ');
    
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex flex-col sm:flex-row sm:justify-between sm:items-start gap-3">
                    <div>
                        <Link 
                            href={`/campaigns/${campaign.id}/strategies`}
                            className="text-sm text-brand-dark hover:text-brand-darker mb-1 block"
                        >
                            ← Back to Campaign
                        </Link>
                        <h2 className="font-semibold text-lg sm:text-xl text-gray-800 leading-tight">
                            {setupOnly ? 'Ad setup' : 'Deployment Status'}: {campaign.name}
                        </h2>
                    </div>
                    <span className={`px-3 py-1 rounded-full text-xs sm:text-sm font-medium self-start flex-shrink-0 ${getStatusColor(overallStatus)}`}>
                        <span aria-hidden="true">{getStatusIcon(overallStatus)}</span>{' '}<span>{updatesUnavailable ? 'Status updates unavailable' : statusLabels[overallStatus]}</span>
                    </span>
                </div>
            }
        >
            {setupOnly && <div className="mx-auto max-w-7xl px-4 pt-6"><SetupStages stage={2} /></div>}
            <Head title={`${setupOnly ? 'Ad setup' : 'Deployment'} - ${campaign.name}`} />
            
            <div className="py-12">
                {(legacyManualSetup || awaitingLaunch) && <div role="status" className="mx-auto mb-6 max-w-4xl rounded-lg border border-blue-200 bg-blue-50 p-5 text-blue-900"><h3 className="font-semibold">Waiting for account setup</h3><p className="mt-2 text-sm">{awaitingLaunch ? 'Your approval is saved. Ads will be created once account access and funding are ready.' : 'We will notify you when account access is ready.'}</p><Link href={route('support-tickets.index')} className="mt-3 inline-block text-sm font-semibold underline">Contact support</Link></div>}
                <div className="max-w-4xl mx-auto">
                    {updatesUnavailable && (
                        <div role="alert" className="mb-6 bg-yellow-50 border border-yellow-200 rounded-lg p-4 text-sm text-yellow-800">
                            <p>{pollingError?.status === 401
                                ? 'Your session expired, so we cannot receive deployment updates. Sign in again, then check the status. Your deployment may still have completed.'
                                : 'We cannot confirm the latest deployment status. The information below is the last update received; your ads may already have been created.'}</p>
                            <button type="button" onClick={checkAgain} className="mt-3 font-semibold underline">Check status again</button>
                        </div>
                    )}

                    {pauseUnconfirmed && (
                        <div role="alert" className="mb-6 rounded-lg border border-amber-300 bg-amber-50 p-6 text-amber-950">
                            <h3 className="text-lg font-semibold">Pause not confirmed</h3>
                            <p className="mt-2">Your ads were created. We could not confirm that every placement is paused. Check Google Ads now for active campaigns and spend.</p>
                            <button type="button" onClick={checkAgain} className="mt-3 font-semibold underline">Check pause again</button>
                        </div>
                    )}

                    {allDeployed && !pauseUnconfirmed && (
                        <div role="status" aria-live="polite" className="mb-6 bg-green-50 border border-green-200 rounded-lg p-6">
                            <h3 className="text-lg font-semibold text-green-800">
                                {setupOnly ? 'Your paused ads have been created' : allServing ? 'Your campaign is live' : 'Your campaign has been deployed'}
                            </h3>
                            <p className="mt-2 text-green-700">{allServing
                                ? 'Deployment is complete. The platform has confirmed your campaign is enabled and its ads are approved.'
                                : allVerified
                                ? 'The campaign and ads have also been verified on the platform.'
                                : (updatesUnavailable
                                    ? 'Your ads were created, but we cannot confirm the latest verification result. Check the status again for an update.'
                                    : 'We are confirming the campaign and ads on the platform. This screen will update when verification finishes.')}</p>
                            <p className="mt-2 text-sm text-green-700">{setupOnly
                                ? 'Your ads remain paused. Complete your handover checks before switching them on.'
                                : allServing ? 'Ad strength is monitored separately below. Delivery remains subject to billing, targeting and your campaign schedule.'
                                    : 'Ad delivery depends on platform approval, billing and your campaign start date.'}</p>
                            {setupOnly && allVerified && overallStatus !== 'completed' && (
                                <Link href="/dashboard" className="mt-4 inline-flex min-h-[44px] items-center rounded-lg bg-brand-dark px-4 text-sm font-semibold text-white">
                                    View handover checklist →
                                </Link>
                            )}
                        </div>
                    )}

                    {/* Overall Progress */}
                    <div className="bg-white rounded-lg shadow-md p-6 mb-6">
                        <div className="flex items-center justify-between mb-4">
                            <h3 className="text-lg font-semibold text-gray-900">{setupOnly ? 'Setup progress' : 'Deployment progress'}</h3>
                            <span className="text-2xl font-bold text-brand-dark">{overallProgress}%</span>
                        </div>
                        <div className="w-full bg-gray-200 rounded-full h-3">
                            <div 
                                className="bg-gradient-to-r from-brand-primary to-purple-500 h-3 rounded-full transition-all duration-500"
                                style={{ width: `${overallProgress}%` }}
                            />
                        </div>
                    </div>
                    
                    {/* Platform Status Cards */}
                    <div className="grid grid-cols-1 gap-4 mb-6">
                        {historicalRowsForReview > 0 && <p className="mb-4 text-sm text-amber-800">Site to Spend is checking which approved strategy owns {historicalRowsForReview} historical daily {historicalRowsForReview === 1 ? 'report' : 'reports'}.</p>}
                        {unassignedResources.length > 0 && <p className="mb-4 text-sm text-amber-800">Site to Spend is verifying strategy ownership for {unassignedResources.map(row => row.platform + ' ' + row.id).join(', ')}.</p>}
                        {deployments.map((deployment) => (
                            <div 
                                key={deployment.id}
                                className={`bg-white rounded-lg shadow-md p-4 sm:p-6 border-l-4 ${
                                    isDeployed(deployment) ? 'border-green-500' :
                                    deployment.status === 'failed' ? 'border-red-500' :
                                    deployment.status === 'deploying' ? 'border-blue-500' :
                                    'border-gray-300'
                                }`}
                            >
                                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                                    <div className="flex items-center space-x-2 sm:space-x-3">
                                        <span className="text-xl sm:text-2xl">
                                            {deployment.platform?.toLowerCase().includes('google') ? '🔍' : 
                                             deployment.platform?.toLowerCase().includes('facebook') ? '👥' :
                                             deployment.platform?.toLowerCase().includes('microsoft') || deployment.platform?.toLowerCase().includes('bing') ? '🪟' :
                                             deployment.platform?.toLowerCase().includes('linkedin') ? '💼' : '📢'}
                                        </span>
                                        <div>
                                            <h4 className="font-semibold text-sm sm:text-base text-gray-900">{deployment.platform === 'Google Ads (SEM)' ? 'Google Search ads' : deployment.platform}</h4>
                                            <p className="text-xs sm:text-sm text-gray-500">
                                                {assetSummary(deployment)}
                                            </p>
                                        </div>
                                    </div>
                                    <span className={`px-2 sm:px-3 py-1 rounded-full text-xs sm:text-sm font-medium whitespace-nowrap self-start flex-shrink-0 ${getStatusColor(displayStatus(deployment))}`}>
                                        <span aria-hidden="true">{getStatusIcon(displayStatus(deployment))}</span>{' '}<span>{displayStatus(deployment) === 'paused' ? 'Paused' : setupOnly && deployment.status === 'deploying' && deployment.platform?.toLowerCase().includes('google') ? 'Creating Google Ads' : statusLabels[displayStatus(deployment)] || deployment.status}</span>
                                    </span>
                                </div>
                                
                                <ChannelEvidence channel={deployment.channel} />
                                {deployment.error_message && !deployment.channel?.next_action && (
                                    <div className="mt-3 p-3 bg-red-50 rounded-lg">
                                        <p className="text-sm text-red-700">{deployment.error_message}</p>
                                    </div>
                                )}
                                {['learning', 'eligible'].includes(deployment.delivery_status?.status) && (
                                    <p className="mt-3 text-sm text-gray-700">{deployment.delivery_status.reason}</p>
                                )}
                                
                                {['learning', 'eligible'].includes(deployment.delivery_status?.status) && (
                                    <p className="mt-3 text-sm text-gray-700">{deployment.delivery_status.reason}</p>
                                )}
                                {deployment.deployed_at && (
                                    <p className="mt-3 text-xs text-gray-500">
                                        {setupOnly ? 'Created at' : 'Deployed at'}: {new Date(deployment.deployed_at).toLocaleString()}
                                    </p>
                                )}
                                {deployment.platform?.toLowerCase().includes('google') && (isCreating(deployment)
                                    ? <div role="status" className="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
                                        <p className="font-semibold">{deployment.status === 'deploying' ? 'Creating your campaign and ads' : 'Waiting to create your campaign and ads'}</p>
                                        <p className="mt-1">We’ll check the ads and settings in Google once creation finishes. {setupOnly ? 'Your ads will remain paused for handover.' : 'This screen will update as the work progresses.'}</p>
                                    </div>
                                    : isDeployed(deployment) && !deployment.google_readiness && !deployment.conversion_goal_readiness
                                        ? <div role="status" className="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
                                            <p className="font-semibold">{isVerified(deployment) ? 'Pre-launch checks have not completed yet' : 'Checking your created campaign and ads'}</p>
                                            <p className="mt-1">{isVerified(deployment) ? 'Creation is verified. Conversion tracking and other launch checks are separate.' : 'We are waiting for confirmation from Google. This screen will update when the checks finish.'}</p>
                                        </div>
                                        : (deployment.google_readiness || deployment.conversion_goal_readiness) && <GoogleReadinessCard readiness={deployment.google_readiness} conversionGoals={deployment.conversion_goal_readiness} live={isConfirmedLive(deployment)} assetGroupStrength={deployment.delivery_status?.ad_strength} />)}
                            </div>
                        ))}
                    </div>
                    {allComplete && (googleReadinessPending || ['learning', 'eligible'].includes(overallStatus)) && <button type="button" onClick={checkAgain} className="mb-6 inline-flex min-h-[44px] items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-brand-dark">{setupOnly ? 'Refresh pre-launch checks' : 'Refresh readiness status'}</button>}
                    
                    {/* Error Details */}
                    {overallStatus === 'failed' && (
                        <div className="mt-6 bg-red-50 border border-red-200 rounded-lg p-6">
                            <h3 className="text-lg font-semibold text-red-800 mb-2">{setupOnly ? 'Ad setup needs attention' : 'Deployment Issues'}</h3>
                            <p className="text-red-700 mb-4">
                                Review the campaign and approve the selected ads again to retry.
                            </p>
                            <div className="mt-4 flex gap-3 flex-wrap">
                                <Link
                                    href={launchReview}
                                    className="inline-flex items-center px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700"
                                >
                                    Review ads and retry
                                </Link>
                                <Link
                                    href={campaignReview}
                                    className="inline-flex items-center px-4 py-2 bg-white text-red-700 border border-red-300 rounded-lg hover:bg-red-50"
                                >
                                    Review Campaign →
                                </Link>
                            </div>
                        </div>
                    )}

                    {/* Needs attention: nothing failed outright, but nothing is confirmed live either */}
                    {!pauseUnconfirmed && (overallStatus === 'attention' || setupOnly && allVerified && googleNeedsAttention) && (
                        <div className="mt-6 bg-yellow-50 border border-yellow-200 rounded-lg p-6">
                            <h3 className="text-lg font-semibold text-yellow-800 mb-2">⚠️ Needs a closer look</h3>
                            <p className="text-yellow-700">
                                {googleNeedsAttention ? 'Google conversion goals or ad strength need attention. Review the current check results above. Created ads and a verified deployment do not confirm readiness to deliver.' : 'We could not verify every platform, or a platform was not included in your plan. Each platform card above explains what needs review.'}
                            </p>
                        </div>
                    )}
                    
                    {/* Success Actions */}
                    {['completed', 'live'].includes(overallStatus) && (
                        <div className="mt-6 bg-green-50 border border-green-200 rounded-lg p-6">
                            <h3 className="text-lg font-semibold text-green-800 mb-2">
                                {setupOnly ? '🎉 Your ads are built' : '🎉 Deployment Complete!'}
                            </h3>
                            {/* The same promise the confirmation dialog made, kept on the
                                screen where they watch it happen. A setup-only campaign is
                                paused as it deploys; telling them it starts serving tomorrow
                                is telling them money goes out tonight. */}
                            <p className="text-green-700 mb-4">
                                {setupOnly
                                    ? 'Your campaign has been created and verified. Open your handover checklist to confirm access, billing and tracking before you switch on ads.'
                                    : 'Deployment is complete and verified. You can follow campaign performance from your dashboard.'}
                            </p>
                            <div className="flex gap-4">
                                <Link
                                    href="/dashboard"
                                    className="inline-flex min-h-[44px] items-center px-4 bg-brand-dark text-white rounded-lg hover:bg-brand-darker"
                                >
                                    {setupOnly ? 'View handover checklist →' : 'View dashboard →'}
                                </Link>
                                {!setupOnly && <Link
                                    href="/campaigns/wizard"
                                    className="inline-flex items-center px-4 py-2 bg-white text-green-700 border border-green-300 rounded-lg hover:bg-green-50"
                                >
                                    Create Another Campaign
                                </Link>}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
