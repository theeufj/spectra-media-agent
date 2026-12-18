# Automation Health

[Automation Health](/admin/automation-health) and the admin JSON endpoint at `/api/admin/agent-health` use the same assessment as `MonitorAgentHealth`. The page reads current evidence. Refreshing it never queues work or changes ads. The watchdog runs on the queue every 15 minutes and shows its last successful scan. An absent heartbeat or one older than 45 minutes gets a separate warning. If the scheduler or queue stops entirely, an external uptime monitor is still needed to send a notification.

## Reading job health

Each job type appears once, using the most serious applicable result. Current issues lists each affected scope separately. An operator can follow the job or campaign link to the Agent Observatory. Completed dispatches measure work queued. Only provider readback establishes the outcome of a change.

- **Healthy** means the most recent applicable run finished without a reported warning or error. A finished queue job can still have no measurable campaign result.
- **Observing** covers short no-action streaks, confirmed spend observations and holds, active verification, collection of complete reporting hours, and the initial monitoring grace period.
- **Idle** means at least three consecutive no-action runs without a recognized wait. Inactivity alone never pages admins.
- **Attention** includes partial results, warnings and recorded errors. **Failed** marks a failed run. Three consecutive unresolved attempts in the same scope trigger escalation. Retries count as attempts.
- **Overdue** means an expected check missed its deadline or the latest attempt started over an hour ago and has no terminal record. An in-flight attempt younger than one hour is allowed to finish.
- **No work due** means the worker has no eligible campaigns.

## Scope and timing

The two registries in `app/Jobs/MonitorAgentHealth.php` contain tolerated gaps in hours. The coverage test compares them with `Schedule::job` entries in `routes/console.php`. Artisan commands are outside this registry.

Scheduled jobs with legacy summaries use their last 12 `agent_runs` records. Scheduled jobs with queue traces only receive a full initial grace period once scheduled tracing starts. Their deadline is satisfied by a finished scheduled root attempt. Manual reruns cannot refresh this deadline. Quarterly reporting uses a 48-hour grace period after the quarter starts and checks only while that period remains within the 90-day trace retention window.

For Google Search delivery and readiness, each active, in-date Google campaign must produce its own check within three hours. Delivery requires a Google ID on the parent campaign. Readiness also accepts a Google strategy ID. Spend safety has a one-hour deadline and also covers serving, guarded or held campaigns, including paused campaigns that still require checks. Sandboxes are excluded. New campaigns receive one full gap from creation. The per-campaign assessment inspects up to 12 receipts per scope over 12 hours, with a fallback to historical campaign scopes before explicit campaign IDs were recorded.

Queue-only failures are checked across the last 30 days, grouped by job and campaign, falling back to customer and then global scope. A healthy result on one account cannot clear a different account's warning. Summary and execution records describing the same issue share a single escalation.

## Incident lifecycle

The watchdog serializes scans, opens an `agent_health_incidents` record for each overdue or repeated problem and requests a grouped admin notification through the existing `critical_agent_alert.agent_health` policy. The message lists up to 25 new issues and links to the complete list. The ledger distinguishes job, scope and condition. `first_seen_at` is the first affected observation available in the streak or the missed deadline. `escalated_at` records a request through the alert policy. Delivery still depends on enabled templates, configured recipients and queue delivery. A dispatch exception leaves the request retryable.

The same open condition does not alert again on every scan. A cleared condition, expired evidence window or change in eligibility closes the incident. A later recurrence receives a fresh ID even on the same day. Closure alone does not prove an agent fixed the underlying issue. Check the trace for the actual action and verified outcome.
