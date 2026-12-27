# Owner-approved marketing actions

## What the owner can do

The Marketing Manager can recommend work through MCP or a [recurring marketing plan](marketing-plans.md). The owner opens the review link, chooses checks or drafts, and approves that work. This approval leaves external accounts unchanged. Every provider change requires a separate review in **Content Studio** or **Live actions**.

| Assigned agent | Destination | Change available in this version |
| --- | --- | --- |
| Paid Media Manager | [Google Ads](execution-google.md) | Pause or enable one existing campaign at its current budget |
| Ad Creative Producer | [Mailchimp](execution-outreach.md) | Send one unsent regular draft to one subscribed audience with an operator limit of 1–500 |
| Ad Creative Producer | [Facebook Page and Instagram](content-meta.md) | Publish a Page update or Instagram feed photo |
| SEO Auditor | [Google Business Profile](content-google.md) | Publish a standard local update |
| SEO Auditor | [WordPress](execution-wordpress.md) | Change the title or excerpt on one published page |

For social posts, use the [Content Studio and publishing calendar](content-studio.md). The original Facebook text action remains available in Live actions.

## Using Live actions

1. Open **Live actions** in the business workspace, or **Preview a separate live action** on a matching investigation task. If the task needs evidence, resolve that gap before proceeding.
2. Choose the destination and change. When the agent has prepared an SEO snippet or headline comparison, the owner can copy candidate text into editable fields. A WordPress excerpt and an SEO description can appear in different places. Check the theme. For email, check Mailchimp’s rendered draft and audience.
3. Select **Preview only**. Check the target and every field. Review the ceiling on an ad’s existing average daily budget. Enabling a campaign can start spending immediately and the ceiling does not cap actual charges.
4. Tick the authorisation and choose the specific live action. Only the verified owner who created the preview can approve it. A preview expires after 15 minutes, including queue time. Cancel before the worker claims it to stop the action.
5. Check the result. A successful send request can still be processing at Mailchimp. Verify delivery separately. The same MCP connection can read the channel, status and finish time of approved linked actions. It cannot see destination credentials, private previews, audiences or provider receipts. Standalone actions stay outside MCP.

## Enabling a destination

Run the migration and deploy matching web, queue and scheduler builds before configuring destinations. No destination is enabled by default. Assign the relevant agent in an invite-only business and verify the business’s authority over the exact destination independently. Existing read permissions stay unchanged. Use a dedicated test destination first.

An operator binds one target per business and channel using the field names in the linked guides. Pipe one JSON object from a private secret source on standard input. Keep credentials out of chat, shell arguments, logs and tracked files.

```sh
php artisan agents:execution-bind "$BUSINESS_UUID" "$CHANNEL" --confirm-ownership < "$PRIVATE_BINDING_FILE"
php artisan agents:execution-bind "$BUSINESS_UUID" "$CHANNEL" --revoke
```

Use the first command to bind and the second only to revoke. Channels are `google_ads`, `mailchimp`, `facebook`, `instagram`, `google_business_profile` and `wordpress`. Binding credentials and action content are encrypted in the database. Replacing a binding cancels outstanding previews, scheduled posts and queued requests. Revoking clears credentials immediately. A worker already in flight may finish. Check the provider before moving a reserved target to another workspace.

## Verification and recovery

The worker checks ownership, the current assignment, the reviewed destination and relevant provider state again. It makes one write attempt. A provider can still change between the last check and the write. Keep the destination, campaign, budget, email draft and audience stable during review and execution.

- **Blocked** means the checks stopped a change before the write. Correct the cause and prepare a new preview.
- **Unconfirmed** means the write might have taken effect. Further actions on that destination are blocked. Do not retry the job. Check the provider’s campaign history, send activity, social feed, Google location or page revisions for the exact change. Confirm there is no outstanding request. Leave unresolved cases blocked.
- After verifying the final state, an operator can record `applied` or `not-applied` with the business and action UUIDs. The command does not contact the provider or replay the action. It releases a revoked target after recording the outcome.

```sh
php artisan agents:execution-reconcile "$BUSINESS_UUID" "$ACTION_UUID" "$VERIFIED_OUTCOME" --confirm-checked
```

Monitor the worker for `Marketing execution finished` and the operator log for `Marketing execution manually verified`. A manual outcome does not undo a send, publication or spend. Use the provider’s controls for remediation.

## Release checks

Run the execution adapter tests, MarketingLifecycleTest, MarketingManagerTest, AgentScheduleTest, AuthorizationCoverageTest and the frontend suite against an isolated test database. The provider tests simulate external calls. Before enabling a business, use an owner-approved test account for each channel, with a controlled recipient list or page and an independently verified campaign. Check the provider’s actual history and the linked MCP status. Do not exercise a paid activation on a production advertiser as a smoke test.
