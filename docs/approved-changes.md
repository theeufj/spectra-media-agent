# Approved changes and incident recovery

This is the operator runbook for [Live actions](marketing-execution.md), the [Content Studio calendar](content-studio.md) and the weekly Google Ads pause rule. Each write needs a verified destination in one invite-only business and the assigned, active agent. Reading reports or accepting a recommendation through MCP never grants publishing or spending authority.

## Rollout

1. Stop dispatching live actions and drain the previous workers. Check outstanding reviews and scheduled posts with the owners. Allow any request already at a provider to finish.
2. Run the additive migration `2026_12_31_000004` and deploy matching web, worker and scheduler releases. Restart the workers before resuming dispatch. A mixed release could allow an older worker to skip the final checks.
3. Older receipts remain readable. Old pending reviews have no approval digest. Cancel and recreate them from a fresh preview. Copy calendar posts to a new draft after cancellation. Previously queued or scheduled changes without a digest will be blocked at execution.
4. Verify the private preview and cancellation flow first. For a code rollback, stop dispatch again, drain workers and cancel pending approvals before restoring the previous build. Keep the added columns to preserve recovery history.

## What the owner reviews

| Destination | Reviewed state and permitted result | Recovery |
| --- | --- | --- |
| Google Ads | One verified advertiser. Approve paused Search creation or a single bound campaign change. An owner ceiling is mandatory for activation and for changes to the daily budget or default bid. | Check current state before separately approving the opposite status. Enabling may spend money. Prior spend cannot be undone. |
| HubSpot | One open deal in the named pipeline. Assign its designated owner or create one internal task. | Verify the owner and open tasks before correcting a deal. |
| WordPress | One published page and revision. Edit a title or excerpt, append a landing section or remove the exact verified addition. | Check for later edits. Restore prior values only with fresh authority, then verify against page history. |
| Mailchimp | One unsent regular draft, exact audience, count, limit, sender, subject and message. Each step in a series needs fresh approval. | Check send activity, escalate incorrect recipients or copy immediately. Delivery cannot be recalled. |
| Facebook, Instagram and Google Business Profile | A private draft, exact Page, professional account or location, text, image, link and publish time where applicable. | Verify post history and moderation status. Escalate public exposure. Deleting content cannot undo shares or notifications. |

The owner has 15 minutes to approve, or until the scheduled time if sooner. An immediate change must run within the original window. An approved scheduled post runs from its selected time until 15 minutes later. The weekly pause has 15 minutes from its investigation. It still requires the original plan revision, consent, target and budget condition.

While a plan is active, its literal brand rules apply to Search ad copy, proposed WordPress fields, social copy and both Mailchimp message formats including subject and preview text. The checks cannot judge visual content, dynamically rendered mail or legal compliance. The plan's pause threshold also blocks enables, budget and bid changes above the limit. A daily budget setting cannot guarantee an actual daily spend cap.

## Safe handling of unknown outcomes

A worker claims the action once under the business lock. The adapter reads current provider state, calls the shared authorisation check immediately before a write and verifies the provider's response. Instagram also rechecks before publishing the staged image. Changes during a provider request may still take effect. Never manually replay a job or change a row to queued.

- **Blocked, expired or cancelled** means a fresh preview and approval are required before trying again.
- **Unconfirmed** means the provider may have acted. The destination remains reserved, even if its credentials are revoked. Use the business UUID and action UUID from the incident and owner's support reference. Compare the exact account, target, time and proposed changes against provider history. For email, inspect campaign activity and delivery. For posts, check unpublished and processing states too. A missing item in a public feed is insufficient evidence of absence.
- **Escalation** records an existing internal case. It does not open a case, send a message or release an uncertain destination. Keep account details and provider evidence inside the restricted case. Use only an opaque ticket identifier on the command line.

```sh
php artisan agents:execution-reconcile "$BUSINESS_UUID" "$ACTION_UUID" escalated --case=OPS-123 --confirm-checked
```

After conclusive provider verification, record exactly one matching outcome. If evidence remains ambiguous, keep the action unconfirmed. Neither command sends a provider request.

```sh
php artisan agents:execution-reconcile "$BUSINESS_UUID" "$ACTION_UUID" applied --confirm-checked
php artisan agents:execution-reconcile "$BUSINESS_UUID" "$ACTION_UUID" not-applied --confirm-checked
```

For a verified WordPress or Google Ads reversal, first obtain fresh owner approval, perform a separate authorised change, then compare the resulting state against the original preview. Record the completed reversal against the **original action** and link the original and reversal evidence in the case. Only successful or manually confirmed changes support this entry. The original receipt and status remain intact.

```sh
php artisan agents:execution-reconcile "$BUSINESS_UUID" "$ACTION_UUID" rolled-back --case=OPS-124 --confirm-checked
```

Case references are encrypted and excluded from owner screens and MCP. The original owner can see the recovery outcome on the action or post. No command above can automatically undo a change.

## Adding a future action

Keep new actions unavailable until an operator or authorised owner binds the precise account and resource. Extend `Destinations` with validation and a unique target key, then add an `ExecutionChannel` adapter with a read-only full preview, a frozen credential-free payload, explicit before and after values, and a provider readback. Define the account, active plan rules and recovery type in `ApprovedChanges` and `ActionRecovery`. Route consent and dispatch through `MarketingActions`. Never dispatch an adapter directly from an agent, MCP tool or controller.

Call the required write guard after the last read and before each mutation. Use `ExecutionBlocked` only when no live change could have occurred. An uncertain response or missing confirmation must stop the action for reconciliation. Return only a safe reference and summary. Test stale and revoked permissions during the last read, changed targets, duplicate delivery, uncertain writes and recovery with fake providers before binding a single test workspace.
