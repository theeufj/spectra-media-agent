# Google Business Profile updates

Content Studio can submit one English standard update to a single Google location. The owner reviews the text, destination, optional photo, optional Learn more link and submission time. The SEO Auditor assignment must be active. A reporting connection alone cannot publish.

## Before enabling

1. Independently verify the business owner, Google account, location ID and authority to publish. Use an approved Business Profile API project. Google describes [access prerequisites](https://developers.google.com/my-business/content/prereqs) and [API setup](https://developers.google.com/my-business/content/basic-setup). Enable Business Profile Account Management, Business Profile Business Information and Google My Business for local posts.
2. Configure a dedicated OAuth web client using `AGENT_GOOGLE_BUSINESS_CLIENT_ID` and `AGENT_GOOGLE_BUSINESS_CLIENT_SECRET` on the web service and workers. Keep the credentials separate from login, read-only tools, Ads reporting and the platform Google client.
3. Have an authorised Google account owner or manager sign in and consent through the dedicated client. Request offline access only for `https://www.googleapis.com/auth/business.manage`. This is a broad management scope. The adapter uses it for the location checks and the single approved update. A refresh response must confirm that exact scope. OAuth enrollment is a separate operator setup step that this adapter does not implement.
4. Use a private secret source to supply the binding through standard input. Do not paste a refresh token into a shell command, chat or ticket. The example shows the shape with fictional IDs and a placeholder.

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

To disconnect, run `php artisan agents:execution-bind "$BUSINESS_UUID" google_business_profile --revoke`, remove the separate Google authorization and confirm any in-flight post directly with Google. Revocation does not remove a previously published update. Provide prompt disconnection and complete the Google-side disassociation within Google’s required seven business days.

Run `vendor/bin/phpunit tests/Feature/BusinessProfilePostTest.php` against the local test database. The suite fakes Google API responses and media delivery.
