# Content Studio and publishing calendar

An invited business owner opens **Content Studio** from the agent workspace or Creative Studio. Drafts belong to their author in that business. There is no public posting API or MCP approval. The calendar uses the business timezone. Each scheduled entry is a single publication.

## Connect channels

Choose **Connect channels** or **Manage access**. Select Facebook, Instagram or both and continue with Meta. Sign in separately for Google Business Profile. Pick the precise Page, linked professional account or location, then confirm the selection. Skipping an account leaves it disconnected. The selection expires after ten minutes and never grants permission to post without review. A disconnected channel still accepts drafts.

Use **Manage access** to disconnect a destination. This cancels outstanding approvals and schedules. Check the provider for anything already in progress. Also remove the app in the provider's own settings to withdraw its wider permission.

## Plan a post

1. Select a date or choose **New post**. Select one or more channels. Each gets a separate draft, so a failed publication cannot silently send the others.
2. Write the caption or insert a headline or description from Ad Creative Producer. Use **Tailor each caption** for individual versions. Choose an approved Creative Studio photo. After approving a new photo in another tab, use **Refresh images** to keep your caption. Instagram needs a photo. Facebook and Google also accept text alone.
3. For Google, optionally add a Learn more link on the business website. Plan a local time or leave the time empty for immediate publication after approval.
4. Save. A draft with a date is still a draft. Review all versions in Month or List view. Unscheduled drafts appear on the date they were created. You can edit or delete drafts before review.

## Review and publish

Open the entry and choose **Preview for approval**. Check the destination, text, image, link and exact time, including the UTC offset. Read-only connections cannot publish. A configured destination and an active assignment are required for review. The preview expires after 15 minutes or at the planned publication time, whichever comes first. Select the approval checkbox and confirm that single post. Each channel needs its own confirmation.

Use **Cancel publication** before the worker starts to stop a scheduled post. To change an approved post, cancel it and copy it to a new draft. A cancelled review or expired post can also be copied. A successful submission does not guarantee the post is publicly visible. Check the provider receipt. Google may still be reviewing the update.

## Operator setup

Apply the Content Studio migration after the marketing execution migration. Deploy the web, worker and scheduler from the same release. Set the public HTTPS application origin and make the Creative Studio private disk available to both the web service and worker. The scheduler enqueues a dispatch job every minute. The five-minute agent sweep expires unattended requests and flags lost workers.

| Channel | Required assignment | Input and setup |
| --- | --- | --- |
| Instagram | Ad Creative Producer | [One feed photo and caption on a linked professional account](content-meta.md) |
| Facebook | Ad Creative Producer | [Text or one photo on a verified Page](content-meta.md) |
| Google Business Profile | SEO Auditor | [A standard update with optional image and Learn more button at one verified location](content-google.md) |

Owners can connect publishing destinations when the platform is configured. Operators can also bind independently verified destinations with the existing [approval infrastructure](marketing-execution.md). Each channel uses one destination per business. No new reporting or sign-in scopes are requested. Test with an authorised non-production destination before enabling a business. A single profile, Page or location cannot be assigned to another workspace at the same time.

The image worker creates a [ten-minute signed URL](content-images.md) for the provider after approval. Validate HTTPS routing to the image endpoint and prevent query logging or caching, including at the edge. Removing image approval invalidates previous previews, even if the image is approved again.

## Timing and recovery

- The calendar rejects missing and repeated local times at daylight-saving boundaries. The approved instant is stored in UTC.
- The worker rechecks owner access, the assignment, destination, provider identity and approved photo. A later schedule cannot publish while an earlier result at the same destination is unconfirmed.
- The dispatcher can redeliver a due job. The database claim permits one publication attempt. A worker cannot start early or 15 minutes or more after the approved time. An unavailable destination, a changed image or an Instagram photo that is still processing can prevent publication.
- For an uncertain outcome, check the provider directly before authorising anything else. Follow the [reconciliation procedure](marketing-execution.md). Revoking a destination cancels pending reviews and schedules. Check any publication already underway.

This version supports one-off posts. Video, Reels, Stories, carousels, recurring schedules and Google event or offer post formats are outside this release.
