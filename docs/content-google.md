# Google Business Profile updates

Content Studio can submit one English standard update to a single Google location. The owner reviews the text, destination, optional photo, optional Learn more link and submission time. The SEO Auditor assignment must be active. A reporting connection alone cannot publish.

## Connect a location

1. In **Content Studio → Publishing access → Manage access**, choose **Continue with Google**. Sign in with a Google account authorised to manage the business. Google grants broad management permission across the accessible profiles. SiteToSpend requests this separately from any sign-in, analytics or advertising permissions.
2. Check the account and location identifiers, choose one profile and click **Connect selected accounts**. Only the chosen location becomes a publishing destination. Connecting never publishes a post.
3. If no suitable locations appear, check that Google lists the account as primary owner, owner or manager. SiteToSpend shows only open, verified locations in good standing. It skips duplicates. If the location is already connected, disconnect it first before changing it. Check pending posts before doing so.

## SiteToSpend setup

1. Use a Google Cloud project approved for the Business Profile APIs. Check [access requirements and quota](https://developers.google.com/my-business/content/prereqs) and [API setup](https://developers.google.com/my-business/content/basic-setup). Approval requires managing an active, verified profile for at least 60 days with a business website. Zero queries per minute means the project still needs approval. Enable Business Profile Account Management, Business Profile Business Information and Google My Business for local posts.
2. Register the production redirect URI `https://sitetospend.com/auth/publishing/google/callback` on a dedicated OAuth web client. Configure `AGENT_GOOGLE_BUSINESS_CLIENT_ID` and `AGENT_GOOGLE_BUSINESS_CLIENT_SECRET` on the web service and workers. Use separate credentials from Google login, reporting, Google Ads, YouTube and the platform Google client.
3. The [Google OAuth flow](https://developers.google.com/identity/protocols/oauth2/web-server) requests offline access solely to `https://www.googleapis.com/auth/business.manage`. The authorization code exchange uses S256 proof of possession. The service checks the granted scope at connection and refresh. A missing refresh token or extra scopes require a fresh connection.
4. Discovery reads [the signed-in user's accounts](https://developers.google.com/my-business/reference/accountmanagement/rest/v1/accounts/list) and the [locations for each eligible account](https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations/list). The picker uses titles for identification. Keep provider credentials server-side and store just the selected account ID, location ID and refresh token in the encrypted binding.

## Optional operator setup

For an independently verified destination, an operator can also supply a binding using private standard input. Keep tokens out of shell arguments, chat and tickets. The example uses placeholders.

```json
{"account_id":"12345678901234567890","location_id":"9876543210987654321","refresh_token":"<dedicated-business-profile-grant>"}
```

```sh
php artisan agents:execution-bind "$BUSINESS_UUID" google_business_profile --confirm-ownership < "$PRIVATE_BINDING_FILE"
```

## Approval and scheduling

Require a signed-in business owner to approve every exact post and time. A saved draft, a connected AI app or a standing instruction cannot approve future posts. Google requires specific consent and limits indirect or programmatic third-party access to a shared project. Confirm that the intended operating model meets [Google’s Business Profile API policies](https://developers.google.com/my-business/content/policies) before enabling a business. Keep customer scripts and API-driven approvals out of this flow.

For a scheduled post SiteToSpend holds the approved job until the selected time in the business timezone. At execution the adapter submits an immediate update. It does not send Google's `scheduledTime` field, create a second remote schedule or repeat the post. The time is a submission target. Google controls publication and review.

- Enter up to 1,500 characters of plain text without markup, phone numbers or inline links. Check [Google’s content guidance](https://support.google.com/business/answer/7342169?hl=en).
- Optionally choose one approved Creative Studio photo. The approval binds the exact image digest and dimensions. Google receives a temporary HTTPS download link only at submission.
- The optional Learn more button requires a simple HTTPS URL on the exact host shared by the workspace website and the Google profile. Use a plain path without credentials, query strings, fragments or a port. Check the final destination manually.
- The adapter checks the account role, [open location and Voice of Merchant](https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations#Metadata) and access to that account’s location posts before preview and again before sending. Google retired the old `canOperateLocalPost` field. A successful read alone does not guarantee publication.

## Verification and withdrawal

The worker makes one [create request](https://developers.google.com/my-business/reference/rest/v4/accounts.locations.localPosts/create) and reads the returned post by its exact account and location. It compares the text, post type, button and photo. A receipt distinguishes [Google’s live and processing states](https://developers.google.com/my-business/reference/rest/v4/accounts.locations.localPosts#LocalPostState). A processing receipt confirms submission only. Check Google Business Profile for the final moderation result.

A timeout, rejection, unexpected state or mismatched readback requires manual verification in Google Business Profile. Check whether the update exists before reconciling, even if it is under review. Do not replay a write. The adapter keeps Google profile details, response bodies, token values and temporary media links out of the owner preview and receipt. It uses a digest to detect profile changes. Keep any separate caches of Google content within [Google’s storage rules](https://developers.google.com/my-business/content/policies).

Use **Manage access → Disconnect → Confirm disconnect** to remove the local grant and cancel pending publications. Operators can also run `php artisan agents:execution-bind "$BUSINESS_UUID" google_business_profile --revoke`. Check any post already in progress directly with Google. Review the relevant app in [Google Account connections](https://myaccount.google.com/connections) to remove provider-side access. Check for other Google connections before revoking a shared project’s permissions. Revocation does not remove a previously published update. Provide prompt disconnection and complete the Google-side disassociation within Google’s required seven business days.

Run `vendor/bin/phpunit tests/Feature/GooglePublishingTest.php tests/Feature/BusinessProfilePostTest.php` against the local test database. The suite fakes Google API responses and media delivery.
