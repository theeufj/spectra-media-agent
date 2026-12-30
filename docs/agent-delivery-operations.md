# Running the pilot delivery desk

Open **Admin → Businesses → Needs attention** as a full administrator. The page groups open issues by business. Use **Refresh delivery status** to check for changes. Source credentials, report bodies and owner approval controls stay out of this view.

## Triage a delivery

1. Open the affected business, assignment or weekly review from the issue. The original deadline and your follow-up time are separate. The browser displays both in your local time.
2. Choose **Assign or set due date**. Select a current administrator, set a follow-up date and save. Reassigning clears the previous acknowledgement. **Acknowledge** records who picked up the issue. No messages are sent.
3. For a missing day, first confirm the business date, revision and token with the source owner. Use **Check for data** after the upload. For a failed native import, repair its connection or upstream data. **Retry import** brings its next attempt forward. A due import is already eligible for dispatch.
4. Use **Retry report** for a failed or incomplete standalone delivery. The original reporting period, current rules, source versions and any required approvals still apply. Provider work runs on the existing queue. Refresh to see the status and retry history. A new attempt cannot by itself clear an incomplete report.
5. For a recurring plan or delegated investigation, check its team and authority with the owner in Marketing Manager. A new manual request cannot stand in for a delegated task. For a cancelled approval, consult the owner before any new request.
6. An unconfirmed change needs a provider check. Follow [Approved changes and incident recovery](approved-changes.md). Never replay the job to find out whether the first write succeeded. For a Tag Manager change, inspect the live container and version before considering another action.

A repeat failure on the same assignment, action and reporting period keeps the original issue and deadline. An active request stays visible while the replacement is pending. Valid completion ends the issue. Pausing, revoking access or changing the assignment can take it out of the current workload without implying success. Past requests remain in work history. A later failure after a successful delivery starts a new issue.

## Automatic report recovery

Recovery starts off. In **Admin → Agents → Needs attention → Automatic report recovery**, a full administrator can nominate another current administrator or themselves for each business. Save to enable. Select **Off** to stop future recovery. A queued recovery checks this permission again before reading. If the nominated administrator loses access, choose a new administrator.

The existing five-minute dispatcher queues a separate check for each opted-in business. After a five-minute cooldown it can retry a newly scheduled automatic report once. The latest assignment, action, website, source access and automatic permission must still match. The failure must be less than a day old, within its deadline, and explicitly identified as a temporary read failure. Eligible reads include public page connection failures and gateway outages, and a single-source Analytics read interrupted by a connection failure or a busy shared import. A later request, changed permission, active work or human handling prevents automatic replay.

Rate limits, manual work, delegated investigations, approval requests, closed-period imports, multi-page scans, creative generation and live changes have no automatic retry. Other provider failures need human review. Failed, incomplete or otherwise unresolved deliveries are assigned on this board with a reason and a four-hour follow-up. This includes existing unresolved incidents, which never trigger historical replay. New assignments do not send email. Human assignments, acknowledgements and retry histories stay intact. A successful replacement clears the issue through the same completion checks as a manual retry. The worker changes at most 20 tickets per business in one pass.

## Weekly reviews

**Weekly review deadlines** applies to businesses on the pilot tracker. The default deadline for the previous Monday to Sunday is the following Monday at noon in the business’s time zone. Change the day and time for each business as agreed. The recurring deadline follows local daylight saving. Changing it does not schedule new reports or authorise changes.

The desk checks closed weeks since tracking began, up to the 52 weeks available in Weekly Review. The business owner confirms the totals after the week closes. A draft, time zone change or revised activity requires another review. A confirmed shortfall still counts as a submitted decision and remains a shortfall in the four-week result. Use the [private cost sheet](delivery-costs.md) for commercial measures.

## Monitoring outside the scheduler

The five-minute agent dispatcher records a heartbeat only after its queue job finishes. It uses the shared Laravel database cache table, so the monitor, web service and workers need the same database and cache prefix. A cold deployment can show no heartbeat until the first successful dispatch.

Run the following from an independent uptime monitor or infrastructure timer every five minutes. Use the same application release and environment as the workers. Do not run it through Laravel’s scheduler or the queue being monitored.

```sh
php artisan agents:delivery-health
```

Exit code 0 means a successful dispatch within the last 15 minutes and no active agent request stuck in queued or running state for 15 minutes. Alert on a nonzero exit, timeout or missed invocation. The command emits only the health flag, latest successful dispatch time in UTC and stalled request count. It does not run jobs, send alerts or write to providers. Check the scheduler process, the agents queue, worker logs and database connectivity before restarting anything. A healthy heartbeat does not prove a provider is available.

## Deployment and acceptance

- Apply the additive delivery-cost, issue and approval migrations. Follow the [worker rollout sequence](approved-changes.md#rollout) to avoid mixing old and new approval rules.
- Check a simulated outage, repeat the same retry request and confirm that only one job is queued. Confirm an incomplete replacement stays open, then deliver a valid report. Stop the test worker and confirm the independent check fails after 15 minutes.
- Verify a [read-only source](source-setup.md) and [reconcile a full week of CRM or booking records](agent-sources.md#connect-a-crm-or-booking-system) against the customer’s own totals. Record operator support time before quoting another rollout. A fixture run cannot establish actual customer costs or time savings.
