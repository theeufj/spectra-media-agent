# Facebook and Instagram in Content Studio

Owners can approve one organic post for one destination. Facebook accepts plain text with an optional photo. Instagram requires a caption and one photo. Publishing creates no ad or boost. The SiteToSpend worker handles timing, so the scheduled time is absent from the request to Meta.

## Connect a verified destination

Verify the business owns the Page and, for Instagram, the professional account linked to it. Confirm the Ad Creative Producer assignment is active. Supply the appropriate JSON object on private standard input to `php artisan agents:execution-bind WORKSPACE_UUID CHANNEL --confirm-ownership`.

| Channel | Example binding |
| --- | --- |
| `facebook` | `{"page_id":"12345"}` |
| `instagram` | `{"page_id":"12345","instagram_id":"78901"}` |

Use numeric strings. The Instagram ID is the ID Meta returns for the linked professional account. A changed Page, link or Instagram handle invalidates the preview. Revoke a binding with `--revoke` in place of `--confirm-ownership`. Check any work already running with Meta.

Both channels reuse the managed system user and configured Graph version. The worker obtains a Page token in memory, verifies which Page it represents, and checks the published Page again at execution. No Meta permissions are granted by binding a destination. Confirm existing access with the provider before enabling publishing.

- **Facebook** requires the Page's `CREATE_CONTENT` task and the appropriate [Page publishing permissions](https://developers.facebook.com/docs/graph-api/reference/page/feed/), including `pages_manage_posts`, `pages_read_engagement` and `pages_show_list`. Check [Page access requirements](https://developers.facebook.com/docs/graph-api/reference/page/) for the business and app.
- **Instagram** uses Meta's [Facebook Login publishing flow](https://developers.facebook.com/docs/instagram-platform/content-publishing/) through the linked Page. Confirm `instagram_basic`, `instagram_content_publish` and `pages_read_engagement`, the `MANAGE` or `CREATE_CONTENT` task and any additional requirements for Business Manager access or Page Publishing Authorization. A successful preview checks identity and read access. Meta still decides whether publication is allowed.

## Review the content

Supply `message` and, for a photo, the approved Creative Studio `asset_uuid`. Use plain text without links or markup. Facebook accepts up to 2,000 characters. Instagram accepts up to 2,200 characters with up to 30 hashtags and 20 mentions. A mention can notify the named account.

Use a current, owner-approved JPEG from this business of up to 8 MB. Instagram requires an [aspect ratio between 4:5 and 1.91:1](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-user/media/). Meta may resize or recompress it. Review the destination, exact caption and selected image. The worker compares the approved image ID, dimensions and fingerprint against the current Studio record and bytes before publishing.

Only at execution does the worker mint a temporary HTTPS link for Meta. The deployment's public SiteToSpend address must be reachable by Meta over HTTPS without a sign-in prompt. The link expires after ten minutes. Treat its entire query string as a secret and exclude it from access logs. The provider can keep a copy once fetched.

## Check the result

- **Facebook** sends one request to the Page feed or [Page photos](https://developers.facebook.com/docs/graph-api/reference/page/photos/). It reads the [post](https://developers.facebook.com/docs/graph-api/reference/page-post/) back, and for a photo also checks the [photo record](https://developers.facebook.com/docs/graph-api/reference/photo/), author and caption.
- **Instagram** creates a private container, waits four seconds and checks [processing status](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-container/) once. Only a matching `FINISHED` container proceeds to [publication](https://developers.facebook.com/documentation/instagram-platform/instagram-graph-api/reference/ig-user/media_publish). A slow or failed container blocks publication. A new attempt requires a new preview. After publication the worker checks the [media record](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-media/) for the account ID, caption and feed photo type.

If a publication is unconfirmed, inspect the actual Page or Instagram feed before attempting another post. The worker never automatically repeats a publication request. Deleting a published post cannot undo notifications or retrieve copies that people have shared.
