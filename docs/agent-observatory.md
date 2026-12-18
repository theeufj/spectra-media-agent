# Agent Observatory

Open **Admin → Agent Observatory**. The page is read-only. Choose a period and a campaign ID, select a job and open a run. The header cards cover the selected period and campaign. Tabs and job filters narrow the run list. The page shows dates in Sydney time. The daily report uses Sydney calendar days, including daylight saving changes.

## Following an action

1. Check the initiator. Scheduled work inherits the scheduler origin through the queue. Signed-in web requests carry the user ID. Console, unsigned requests and older jobs with unknown provenance are kept separate. An authenticated request can still be a user asking an agent to act.
2. Open the trace IDs. A trace follows a dispatch tree. Each attempt has its own run ID. Retries of the same queue payload share a queue ID. A batch can touch multiple campaigns. Use the campaign filter to limit the evidence displayed.
3. Expand the decision evidence. Search research records themes, forecast candidates, selection and forecast deltas. For a quiet campaign, check complete reporting hours, blocking reasons, eligibility and verification. A queued check, a model invocation and a proposed change are distinct events.
4. Check the platform readback. A confirmed resource proves a configuration change only. A missing, rejected or mismatched result requires review before another attempt. See [platform verification](platform-verification.md).
5. Look for delivery. For a keyword test, **Same keyword test** links separate scheduled observations by campaign and original trial start. Clicks on older criteria do not belong to the test. Each provider snapshot is cumulative and can include an incomplete account day. Totals can change as reporting catches up. The daily report takes the last observation per trial within the window. A missing observation stays unknown. Clicks and a paid subscription are separate outcomes.
6. Check [Automation Health](agent-health.md) for a missed check or repeated warning. Watchdog escalation records an alert request. Delivery and incident closure each need their own evidence.

## Interpreting the numbers

- **Traced attempts** counts recorded executions, including retries and individual synchronous activity or AI receipts. A finished job without steps proves only that its handler ended. Historical summaries have no reconstructed initiator or platform proof.
- **Verified changes** divides matched readbacks by recorded write results. An operation can affect multiple resources. A later reconciliation is a separate observation. The scheduled share uses verified changes as its denominator. Neither metric measures uninstrumented requests.
- **Incidents** includes issues open at any point in the selected period. The closure share counts those closed before the end. An ineligible campaign can also close an incident. Mean escalation time uses the first observed issue or missed deadline through the alert request.
- **AI cost** uses recorded US dollar costs. Per-customer cost divides attributed cost by the number of distinct customers with recorded calls. Calls without a customer remain visible in total spend. A model receipt links usage and duration without retaining raw prompts, API credentials or completions.
- **Effectiveness** includes keyword trial clicks and verified recoveries, comparison evidence for eligible competitive recommendations, and A/B test decisions. Before-and-after measurements are observational. Use the signup funnel for visible visits, drafts, saves, subscriptions and payment.

## Implementation

The additive migrations must run before the new web pages serve requests. Application queue hooks propagate IDs, record attempt starts before handling, and finish after the queue reports the attempt. Workers that cannot insert the execution skip the extra receipt fields. A PostgreSQL savepoint isolates failed instrumentation inside an existing transaction. A crash can leave an unfinished execution. The health monitor checks for those separately.

Use the scoped AgentTrace service for decisions and structured facts. Pass the campaign ID explicitly for batch work. Set the batch target while making AI calls and clear it in a finally block. Add only safe keys to Evidence and cover them with a redaction test. No event should contain raw requests or responses. Execution and step records expire after 90 days. Existing activity and cost retention policies are unchanged. Edits outside Site to Spend, calls without instrumentation and historical decisions cannot be reconstructed from these traces.
