# Owner-approved marketing actions

## What the owner can do

The Marketing Manager can recommend work in an MCP investigation or a [recurring marketing plan](marketing-plans.md). The owner can select checks and drafts from a review link. For recurring plans, the owner can also pre-approve [specific follow-ups for the selected agents](marketing-plans.md#what-each-agent-can-do-automatically). These checks and drafts leave external accounts unchanged. An MCP request cannot use the plan’s standing permissions or approve a live action.

**One optional live change can run automatically.** An owner can allow Paid Media Manager to pause one verified Google Ads campaign above a specified average daily budget setting. All other live changes require individual approval in **Content Studio** or **Live actions**.

| Assigned agent | Destination | Change available in this version |
| --- | --- | --- |
| Paid Media Manager | [Google Ads](execution-google.md) | Pause or enable one existing campaign at its current budget |
| Ad Creative Producer | [Mailchimp](execution-outreach.md) | Send one unsent regular draft to one subscribed audience with an operator limit of 1–500 |
| Ad Creative Producer | [Facebook Page and Instagram](content-meta.md) | Publish a Page update or Instagram feed photo |
| SEO Auditor | [Google Business Profile](content-google.md) | Publish a standard local update |
| SEO Auditor | [WordPress](execution-wordpress.md) | Change the title or excerpt on one published page |

For social posts, use the [Content Studio and publishing calendar](content-studio.md). The original Facebook text action remains available in Live actions.

## Standing permissions

Automatic follow-ups and campaign pauses are disabled by default. A verified owner selects tasks, sets the number of automatic follow-ups per investigation and reviews brand rules for drafts and publishing. The active rules also apply to WordPress edits, social posts and Mailchimp sends. The owner confirms each enabled permission group separately when activating or resuming the plan. Saving edits stops the current schedule. The new draft needs fresh approval.

The optional [weekly pause](execution-google.md#optional-weekly-pause) requires an automatic Paid Media Manager and one campaign bound through SiteToSpend’s Google Ads manager account. The check reads the configured average daily budget at each investigation, including a check brought forward by the owner. Only an enabled campaign above the agreed threshold can be paused. A planning budget, reported spend, missing activity or a read-only connection cannot trigger a change. The check cannot enable ads or edit budgets. **Actual charges can exceed the threshold between checks.**

Pausing the plan or saving a replacement cancels unclaimed automatic pauses. The worker checks the active owner permission and campaign again after Google’s last read. A write already in flight may finish. Review the outcome in **Live actions**. A paused campaign stays paused until someone separately approves a restart.

## Using Live actions

1. Open **Live actions** in the business workspace, or **Preview a separate live action** on a matching investigation task. If the task needs evidence, resolve that gap before proceeding.
2. Choose the destination and change. When the agent has prepared an SEO snippet or headline comparison, the owner can copy candidate text into editable fields. A WordPress excerpt and an SEO description can appear in different places. Check the theme. For email, check Mailchimp’s rendered draft and audience.
3. Select **Preview only**. Check the target and every field. Review the ceiling on an ad’s existing average daily budget. Enabling a campaign can start spending immediately and the ceiling does not cap actual charges.
4. Tick the authorisation and choose the specific live action. Only the verified owner who created the preview can approve it. A preview expires after 15 minutes, including queue time. Cancel before the worker claims it to stop the action.
5. Check the result. A successful send request can still be processing at Mailchimp. Verify delivery separately. For actions linked to an MCP investigation, the originating connection can read the channel, status and finish time. It cannot see credentials, previews, audiences or provider receipts. Standalone actions and recurring plan actions stay outside MCP.

## Enabling a destination

Run the migration and deploy matching web, queue and scheduler builds before configuring destinations. No destination is enabled by default. Assign the relevant agent in an invite-only business and verify the business’s authority over the exact destination independently. Existing read permissions stay unchanged. Use a dedicated test destination first.

An operator binds one target per business and channel using the field names in the linked guides. Pipe one JSON object from a private secret source on standard input. Keep credentials out of chat, shell arguments, logs and tracked files.

```sh
php artisan agents:execution-bind "$BUSINESS_UUID" "$CHANNEL" --confirm-ownership < "$PRIVATE_BINDING_FILE"
php artisan agents:execution-bind "$BUSINESS_UUID" "$CHANNEL" --revoke
```

Use the first command to bind and the second only to revoke. Channels are `google_ads`, `mailchimp`, `facebook`, `instagram`, `google_business_profile` and `wordpress`. Binding credentials and action content are encrypted in the database. Replacing a binding cancels outstanding previews, scheduled posts and queued requests. Revoking clears credentials immediately. A worker already in flight may finish. Check the provider before moving a reserved target to another workspace.

## Verification and recovery

See the [approved change runbook](approved-changes.md) for rollout, verification, escalation and rollback records.

The worker checks ownership, the current assignment, the reviewed destination and relevant provider state again. It makes one write attempt. A provider can still change between the last check and the write. Keep the destination, campaign, budget, email draft and audience stable during review and execution.

- **Blocked** means the checks stopped a change before the write. Correct the cause and prepare a new preview.
- **Unconfirmed** means the write might have taken effect. Further actions on that destination are blocked. Do not retry the job. Check the provider’s campaign history, send activity, social feed, Google location or page revisions for the exact change. Confirm there is no outstanding request. Leave unresolved cases blocked.
- After verifying the final state, an operator can record `applied` or `not-applied` with the business and action UUIDs. The command does not contact the provider or replay the action. It releases a revoked target after recording the outcome.

```sh
php artisan agents:execution-reconcile "$BUSINESS_UUID" "$ACTION_UUID" "$VERIFIED_OUTCOME" --confirm-checked
```

Monitor the worker for `Marketing plan follow-ups selected`, `Marketing plan budget checked`, `Marketing plan budget check blocked` and `Marketing execution finished`. The operator log records `Marketing execution manually verified`. A manual outcome does not undo a send, publication or spend. Use the provider’s controls for remediation.

## Release and rollback

1. Run the execution adapter, marketing plan, follow-up, budget guard, lifecycle, authorisation and frontend tests against an isolated test database. The provider tests simulate external calls. Never activate paid delivery on a production advertiser as a smoke test.
2. Apply the standing follow-up and plan budget migrations. Deploy matching web, worker and scheduler builds. **Drain old workers before enabling standing permissions.** Older workers cannot enforce the new approval checks. Verify that all services are on the same release before allowing activation.
3. Test with a controlled workspace and owner-approved destinations. Start with private checks and drafts. Verify the approval queue, blocked cases and cancellation. Only test live changes with explicit permission for that destination and action. Check the provider’s actual history when a write was authorised.
4. **Before rollback**, pause affected plans and stop new assignments. Drain workers while the current version can still enforce the permissions. Check in-flight writes and reconcile uncertain results before downgrading. The budget migration cancels unclaimed automatic pauses before removing the link to the investigation. Rollback does not reverse a provider change. Restore matching builds and review permissions before resuming.
