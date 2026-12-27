# Facebook and Instagram in Content Studio

Owners can approve one organic post for one destination. Facebook accepts plain text with an optional photo. Instagram requires a caption and one photo. Publishing creates no ad or boost. The SiteToSpend worker handles timing, so the scheduled time is absent from the request to Meta.

## Owner setup in Content Studio

1. Have SiteToSpend assign and activate Ad Creative Producer. Open **Content Studio → Manage access**.
2. Select Facebook, Instagram or both and choose **Continue with Meta**. Sign in with the Facebook account that can create content for the Page. Approve the requested permissions and share only the required Pages and linked professional Instagram accounts.
   For Pages linked to a Meta business portfolio, choose the optional portfolio access checkbox. Meta [requires this additional permission to list linked Pages](https://developers.facebook.com/docs/graph-api/changelog/non-versioned-changes/nvc-2023). Select only the relevant current portfolio and Page. The person signing in needs a role on the business as well as Page access.
3. Review the available destinations in SiteToSpend. Choose one per channel and select **Connect selected accounts**. You can skip a channel. Connecting a destination leaves drafts unpublished. The owner must review and approve each post separately.

Use **Disconnect** to remove the selected channel and cancel outstanding reviews, queued work and scheduled posts. Check for publications already in progress. Removing a channel from SiteToSpend does not revoke permissions for any other channel linked to the same Page. To revoke the app's grant at Meta, remove it in Facebook's business integration settings.

## Configure Meta

In the [Meta app dashboard](https://developers.facebook.com/apps/), enable [Facebook Login for Business](https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business) with user access tokens. Add `https://sitetospend.com/auth/publishing/meta/callback` as an exact valid OAuth redirect URI. Set `AGENT_META_PUBLISH_CLIENT_ID` and `AGENT_META_PUBLISH_CLIENT_SECRET` in server configuration. These default to `FACEBOOK_APP_ID` and `FACEBOOK_APP_SECRET`. Use a separate organic publishing client if a previous grant includes advertising permissions. Keep the Graph version supported and current.

| User selection | Permissions requested in one sign-in |
| --- | --- |
| Both channels use | `pages_show_list` and `pages_read_engagement` |
| Facebook | Also `pages_manage_posts` |
| Instagram | Also `instagram_basic` and `instagram_content_publish` |
| Optional portfolio discovery | Also `business_management` for portfolio-linked Pages |

For both channels together, grant all five Page and Instagram permissions. Only enable the extra business permission when needed. It can allow changes to business settings. SiteToSpend uses it only to discover eligible Pages and discards the user token. Test with authorised app roles first. Complete [Meta App Review](https://developers.facebook.com/docs/app-review/) and obtain required access for external businesses before onboarding them.

The server verifies granted permissions and uses the [long-lived Page token flow](https://developers.facebook.com/documentation/facebook-login/guides/access-tokens/get-long-lived). Only eligible published Pages are offered. The user token is discarded after account discovery. The selected Page token stays in encrypted publishing credentials. Preview and publication both verify the Page identity. A revoked owner token blocks posting and never switches to a platform credential. If access fails, disconnect the channel and sign in again.

Meta can require additional advertising permissions for [Instagram publishing via Business Manager roles](https://developers.facebook.com/documentation/instagram-platform/content-publishing). SiteToSpend requests no advertising permissions and rejects grants that already contain `ads_read` or `ads_management`. Those roles alone may be insufficient. Use a Facebook account with direct publishing access. Meta may also require Page Publishing Authorization.

## Existing operator setup

Verify the business owns the Page and, for Instagram, the professional account linked to it. Confirm the Ad Creative Producer assignment is active. Supply the appropriate JSON object on private standard input to `php artisan agents:execution-bind WORKSPACE_UUID CHANNEL --confirm-ownership`.

| Channel | Example binding |
| --- | --- |
| `facebook` | `{"page_id":"12345"}` |
| `instagram` | `{"page_id":"12345","instagram_id":"78901"}` |

Use numeric strings. The Instagram ID is the ID Meta returns for the linked professional account. A changed Page, link or Instagram handle invalidates the preview. Revoke a binding with `--revoke` in place of `--confirm-ownership`. Check any work already running with Meta.

Operator bindings without an owner grant use the managed system user and configured Graph version. The worker obtains a Page token in memory, verifies which Page it represents, and checks the published Page again at execution. No Meta permissions are granted by binding a destination. Confirm existing access with the provider before enabling publishing.

- **Facebook** requires the Page's `CREATE_CONTENT` task and the appropriate [Page publishing permissions](https://developers.facebook.com/docs/graph-api/reference/page/feed/), including `pages_manage_posts`, `pages_read_engagement` and `pages_show_list`. Check [Page access requirements](https://developers.facebook.com/docs/graph-api/reference/page/) for the business and app.
- **Instagram** uses Meta's [Facebook Login publishing flow](https://developers.facebook.com/docs/instagram-platform/content-publishing/) through the linked Page. Confirm `instagram_basic`, `instagram_content_publish` and `pages_read_engagement`, the `MANAGE` or `CREATE_CONTENT` task and any additional requirements for Business Manager access or Page Publishing Authorization. A successful preview checks identity and read access. Meta still decides whether publication is allowed.

## Review the content

Supply `message` and, for a photo, the approved Creative Studio `asset_uuid`. Use plain text without links or markup. Facebook accepts up to 2,000 characters. Instagram accepts up to 2,200 characters with up to 30 hashtags and 20 mentions. A mention can notify the named account.

Use a current, owner-approved JPEG from this business of up to 8 MB. Instagram requires an [aspect ratio between 4:5 and 1.91:1](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-user/media/). If a portrait is at most one pixel short of the required width due to rounding, Content Studio uses its 1080 × 1350 portrait export for Instagram. For example, an 895 × 1120 source becomes a 4:5 JPEG. The review shows the exported copy. Both the approved original and the exported bytes must still match at publication. The original and all other channels remain unchanged. Meta may resize or recompress the published copy. Review the destination, exact caption and selected image. The worker compares the approved image ID, dimensions and fingerprint against the current Studio record and bytes before publishing.

Only at execution does the worker mint a temporary HTTPS link for Meta. The deployment's public SiteToSpend address must be reachable by Meta over HTTPS without a sign-in prompt. The link expires after ten minutes. Treat its entire query string as a secret and exclude it from access logs. The provider can keep a copy once fetched.

## Check the result

- **Facebook** sends one request to the Page feed or [Page photos](https://developers.facebook.com/docs/graph-api/reference/page/photos/). It reads the [post](https://developers.facebook.com/docs/graph-api/reference/page-post/) back, and for a photo also checks the [photo record](https://developers.facebook.com/docs/graph-api/reference/photo/), author and caption.
- **Instagram** creates a private container, waits four seconds and checks [processing status](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-container/) once. Only a matching `FINISHED` container proceeds to [publication](https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-user/media_publish). A slow or failed container blocks publication. A new attempt requires a new preview. After publication the worker checks the [media record](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-media/) for the account ID, caption and feed photo type.

If a publication is unconfirmed, inspect the actual Page or Instagram feed before attempting another post. The worker never automatically repeats a publication request. Deleting a published post cannot undo notifications or retrieve copies that people have shared.
