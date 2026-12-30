# Owner-approved CRM changes, email and Facebook publishing

HubSpot deal changes and Mailchimp series require an active, operator-managed CRM & Lifecycle Manager. Single Mailchimp drafts and Facebook posts use the Ad Creative Producer. Verify the business, its owner and the destination independently before binding each channel. Reporting access alone grants no publishing or CRM write authority.

For each channel, supply one JSON object on standard input from a private source to `php artisan agents:execution-bind WORKSPACE_UUID CHANNEL --confirm-ownership`. Keep credentials out of command arguments, logs and tickets. Use `--revoke` in place of `--confirm-ownership` to remove a binding. Check for work in progress directly with the provider.

## HubSpot deal follow-up

Use the `hubspot` channel. Supply a separate private app credential for the verified HubSpot account. Confirm the pipeline ID and active owner ID with the business. The app needs access to [account details](https://developers.hubspot.com/docs/api-reference/legacy/account/account-information/guide), owner lookup, [deal search and assignment](https://developers.hubspot.com/docs/api-reference/legacy/crm/objects/deals/guide), [task reads and creation](https://developers.hubspot.com/docs/api-reference/legacy/crm/activities/tasks/guide) and [task associations](https://developers.hubspot.com/docs/api-reference/latest/crm/associations/associate-records/guide). Keep the existing reporting credential separate.

```json
{"portal_id":"12345","pipeline_id":"default","owner_id":"45678","token":"REDACTED"}
```

1. In **Live actions → HubSpot deal follow-up**, an owner can review up to 30 open candidate deals, oldest first. Compare the numeric deal and owner IDs with HubSpot and check existing workflows. Changes can trigger notifications or other automations in HubSpot.
2. Select one deal to preview an assignment to the designated owner. A deal already assigned to that owner with no next activity can instead receive one internal task due 24 hours after preview. Check history and consent before any contact. SiteToSpend does not contact the person or enrol them in Mailchimp.
3. Review and approve each change separately. The worker verifies the account, owner, assignment, open status, pipeline and deal version before the write. For a task, an existing incomplete task or incomplete history, including more than 100 associated tasks, blocks the change. The same action for a deal is blocked for 24 hours after success. Keep the deal stable during the approval and write because a simultaneous HubSpot edit can still race the final check.
4. A readback confirms the new owner or the linked task before the receipt is marked verified. Check the deal and related tasks in HubSpot for any unconfirmed result. Only the owner picker and live action history present deal IDs. Agent reports stay aggregate.

## Mailchimp email

Use the `mailchimp` channel. Its binding takes an API key with a data-centre suffix such as `-us18`, the verified audience ID, and an integer subscriber limit from 1 to 500.

```json
{"api_key":"REDACTED-us18","list_id":"a123","max_recipients":50}
```

1. Prepare a regular, unsent email in Mailchimp. Address it to the entire bound, stable audience of subscribed contacts. Disable scheduling, segmentation and automatic social posting. Do not use a list with active sign-ups or background membership updates during this operation.
2. The owner opens **Live actions → Mailchimp email** and selects a draft by subject, subscriber count and campaign ID. SiteToSpend [lists drafts](https://mailchimp.com/developer/marketing/api/campaigns/list/) for the bound audience in batches of 25, newest first. If a batch has no matches, try **Older drafts**. **Refresh drafts** returns to the first batch. **Preview only** checks the send checklist and full audience, then shows the sender, subject, preheader, audience, subscribed count, plain text and inert HTML source. Emails must fit in the full preview, under 120,000 bytes of JSON. Also review the rendered email in Mailchimp, including images, personalised merge tags and links.
3. Approve only if the email and audience are correct. The worker rechecks the [draft](https://mailchimp.com/developer/marketing/api/campaigns/get/), [content](https://mailchimp.com/developer/marketing/api/campaigns/get-content/), [send checklist](https://mailchimp.com/developer/marketing/api/campaigns/list-send-checklist/) and [subscribed members](https://mailchimp.com/developer/marketing/api/lists/members/list-members/). The approval fingerprint covers the exact draft settings, HTML, text, audience and sorted subscriber identities with their last change times. Individual subscriber records are discarded.
4. The worker makes one [send request](https://mailchimp.com/developer/marketing/api/campaigns/create-action-send/), then reads the campaign back. **Send accepted** means Mailchimp confirmed it was sending or had sent the campaign.
5. On the receipt, the approving owner can select **Check email results** and refresh as needed. While Mailchimp is processing the send, the view shows progress. Once sent, SiteToSpend verifies the original connection, campaign, subject, audience and send count and reads the [aggregate report](https://mailchimp.com/developer/marketing/api/reports/get/). The view shows sent volume, hard and soft bounces, unsubscribes, complaints and, when tracked, unique opens and clickers. Sent counts cannot confirm individual inbox delivery. Results are read on demand and disappear when you leave the page. These checks never send an email or request individual activity. If access, assignment or the destination changes, check the original send in Mailchimp.

**Sending is irreversible.** Mailchimp evaluates the audience when it processes the send. The send endpoint cannot atomically enforce a revision, recipient list or maximum count. The configured limit is a preflight check. Concurrent edits after the final read can change the email or recipients. Leave this channel disabled if you cannot keep the draft and audience stable or need an absolute provider-enforced cap.

### Ordered follow-ups

To replace the one-off picker with a series, bind `mailchimp` to two to five unique regular draft IDs in order. One series occupies the business’s email destination.

```json
{"api_key":"REDACTED-us18","list_id":"a123","max_recipients":50,"series":["intro123","guide456","check789"]}
```

Every email targets the entire currently subscribed audience. Use a dedicated, stable audience with permission for the whole series. The next step appears only after the preceding steps have matching successful owner-approved receipts under this binding, Mailchimp confirms they were sent, and at least 24 hours have elapsed. The owner must refresh, preview and approve each email separately. No timer sends mail. Review delivery, complaints and unsubscribes before continuing.

Unsubscribed contacts drop out. A current subscriber whose Mailchimp record changed since the first send will block the next preview or send. Changes to the draft, audience or send history between preview and execution also block delivery. External sends and rebinding cannot be used to skip a step. After a binding change, start a new series with unsent drafts after checking prior sends.

## Facebook Page

Use the `facebook` channel. Bind only the verified numeric Page ID as a JSON string.

```json
{"page_id":"12345"}
```

The existing platform system user needs access to the published Page, the `CREATE_CONTENT` task and Meta’s required [Page feed publishing permissions](https://developers.facebook.com/docs/graph-api/reference/page/feed/), including `pages_manage_posts`, `pages_read_engagement` and `pages_show_list`. Check [Page access requirements](https://developers.facebook.com/docs/graph-api/reference/page/) for the business and app. Keep the platform system user token in the existing server configuration. The worker obtains a Page token in memory and confirms its identity before publication.

For scheduled posts and approved photos use [Content Studio](content-meta.md). In Live Actions the owner enters one plain text message of up to 2,000 characters without links, markup, attachments or surrounding whitespace. Review both the Page name and numeric ID before approving. Approval publishes immediately with no paid promotion. The worker reads the [post](https://developers.facebook.com/docs/graph-api/reference/page-post/) back and checks the author, publication status and exact message. Removing the post later cannot retract copies others may have shared.

## Unconfirmed results

If a provider times out or confirmation fails after a write attempt, check the actual campaign activity or Page feed before doing anything else. Record the result against the original action. Repeating the action could send or publish twice. No automatic retry is made.
