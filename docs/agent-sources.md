# Running Reporting Analyst and Conversion Manager

A business can use either agent independently. Both can read the same confirmed sales. SiteToSpend staff configure the business and decide which work needs approval. The business receives results in its private workspace. Invoicing remains separate.

For the invite-only portal, see [Connect business feeds and attribute revenue](#connect-business-feeds-and-attribute-revenue). Existing calendar assignments can continue using the setup below.

## Set up the business

1. Follow [Enable the portal](agent-work.md#enable-the-portal). Apply the source, calendar and scheduling migrations, run the scheduler and queue workers, and build the frontend. PDF downloads use the existing Browsershot setup with Node and Chromium.
2. As a full administrator, open **Agent workspaces** at `/admin/agents`. Choose the business, check its time zone, then open **Data sources**. Use short account names suitable for the customer's report.
3. Create a **Sales or booking provider**. Add a **Website events** source for Conversion Manager or one **Performance account** per expected account for Reporting Analyst. Use a single currency per assignment. Connect each source using one of the methods below.
4. Choose **Assign agent** or edit an assignment. Select **Connected sources** under **Data input**, choose the relevant sources and set permissions. Enabling a schedule is optional. Saving an assignment does not immediately request a report.
5. Choose **Check conversions** or **Create report**. Leave the period end blank for the most recent closed period or select an earlier date for a backfill. For approval mode, an invited owner approves each run once the required inputs are present. A member can view reports and download PDFs.
6. Review **Recent activity**. Operators can log minutes for data preparation, review, corrections and escalations. Downloading a PDF records the user and version. A download does not establish that anyone accepted the work.

| Assignment | Expected sources | Closed period | Scheduled run in business time |
| --- | --- | --- | --- |
| Conversion Manager | One provider and one website | Local day | 08:00 the following day |
| Reporting Analyst | One provider and 1–20 performance accounts | Monday to Sunday or calendar month | 08:00 on Monday or the first of the month |

Every source must account for every day of the current period. A missing source leaves the figures unknown. A valid empty snapshot confirms zero. A comparison appears only when all days of the previous week or month are available for the same sources. Only the latest revision of a source day contributes.

## Send complete days from a business system

Use an integration running on a server. Copy the one-time token into its secret store. Keep the token out of page scripts, tag managers, URLs and logs. Rotating a token invalidates the old one. Revocation ends access to that source. Use separate tokens for each feed.

Post JSON to the URL shown beside that source. This example sends one confirmed booking worth AUD 100.00. The website and performance feeds each have their own URL and token.

```sh
curl --fail-with-body "$SOURCE_URL" \
  -H "Authorization: Bearer $SOURCE_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  --data '{"day":"2026-12-20","revision":1,"rows":[{"reference":"B123","status":"confirmed","amount_cents":10000}]}'
```

The endpoint is `POST /api/agent-sources/{uuid}/days`. Use a closed local day in YYYY-MM-DD format and a positive integer revision. **Every revision replaces the entire day.** Include unchanged rows too. Keep a copy of each submitted snapshot in source order so operators can investigate row numbers. Use anonymous codes of 1–64 characters, starting with an ASCII letter or digit and containing only letters, digits, dots, underscores and hyphens. Exclude names, emails, contact details, URLs and ad click IDs.

| Kind | Example row | Rules |
| --- | --- | --- |
| Provider | `{"reference":"B123","status":"confirmed","amount_cents":10000,"refunded_cents":2500}` | One stable reference per transaction. Allowed statuses are `confirmed`, `pending` and `cancelled`. Refunds are cumulative and default to zero. |
| Website | `{"reference":"B123","event_id":"W987","kind":"confirmation"}` | Match the case-sensitive provider reference and give each event its own ID. Choose `enquiry`, `booking`, `referral` for link clicks, or `confirmation` (default). Only confirmations count in daily reconciliation. |
| Performance | `{"spend_cents":7500,"clicks":52,"conversions":3.5}` | Send one total per account per day. Attributed conversions can have up to six decimal places. Avoid counting the same spend across feeds. |

Send `"rows":[]` only after checking a genuine zero. Provider and website days allow up to 5,000 rows each. Payloads are limited to 2 MiB. Amounts are nonnegative integer cents. Record changes on the original day. A provider reference or website event ID cannot move between days in the same source.

A new revision returns HTTP 201. An identical replay of the latest revision returns 200. An older revision or conflicting reuse of the same revision returns 409. Fix invalid data on 422. Check the source URL, token and enabled business on 404. Back off on 429.

## Connect business feeds and attribute revenue

1. An administrator creates a source per system in **Data sources**. Use the authenticated server endpoint above for a custom CRM, website or booking system. See [Meta Ads reporting](agent-meta-ads.md) for managed accounts. If a native reader already supplies an account, leave that account out of the custom feed.
2. The business owner opens **Connect your data → Business feeds**. Choose up to one sales provider, one website events feed and 20 ad accounts, all in one currency. Choose which agents may read the selected feeds. Paid Media Manager needs ad costs. CRM & Lifecycle Manager needs events or sales. Conversion Manager and Reporting Analyst can also read business feeds.
3. Run an authorised agent. Reports use the last seven closed days in the business time zone. The reader supports up to 31 days. Keep dates and currency consistent across systems. A missing day makes that feed type unknown for the window. The other complete feed types remain available. Send an empty day only when the source confirms zero activity.

### Check the first week

In **Connect your data → Business feeds**, owners can select **Test a daily feed sample** and paste one anonymous JSON day. This validates the format and local date without importing data. The live endpoint also checks authorisation, revision conflicts and reuse of identifiers across days.

Select **Save feeds privately** to check totals before sharing with agents. Open **Compare seven days with your records**, select the last closed day of the period and enter a source total for one measure. Use whole numbers for counts and up to two decimal places in the displayed currency for amounts. The difference is the feed total minus the source total. Neither check runs agents or stores the submitted sample or control total. Repeat the check after a correction.

### Example journey

Use the same case-sensitive anonymous `reference` across the enquiry, booking and provider order. Each website event needs a different `event_id`. Supply a machine-readable `source` and optional `campaign_id` when known. Keep them consistent across systems. Use `meta_ads` and the campaign ID as a string for the native Meta reader. Reports show these codes, so exclude customer identifiers and personal information. Never send contact details, raw click IDs, message text or URLs.

**Website events**

```json
{
  "day": "2026-12-20", "revision": 1,
  "rows": [
    {"reference": "B123", "event_id": "W1", "kind": "enquiry", "source": "meta_ads", "campaign_id": "9100"},
    {"reference": "B123", "event_id": "W2", "kind": "booking"}
  ]
}
```

**Sales provider**

```json
{
  "day": "2026-12-20", "revision": 2,
  "rows": [
    {"reference": "B123", "status": "confirmed", "amount_cents": 10000, "refunded_cents": 2500}
  ]
}
```

**Advertising costs** from a custom reader, only if the native reader does not already cover this account

```json
{
  "day": "2026-12-20", "revision": 1,
  "rows": [{
    "source": "meta_ads", "spend_cents": 3000, "clicks": 15, "impressions": 800, "conversions": 1,
    "campaigns": [
      {"campaign_id": "9100", "spend_cents": 2500, "clicks": 10, "impressions": 500, "conversions": 1},
      {"campaign_id": "9200", "spend_cents": 500, "clicks": 5, "impressions": 300, "conversions": 0}
    ]
  }]
}
```

With complete AUD data and no other activity in the window, the report shows one enquiry, one booking and one order. Gross sales of AUD 100 less AUD 25 refunded give AUD 75 in net sales. Campaign 9100 has AUD 25 of spend and AUD 75 of matched sales, for a 3.00× return. Across both campaigns the return is 2.50×. The platform conversion stays a separate estimate.

### Matching rules and limits

- `source` starts with a lowercase ASCII letter, permits lowercase letters, digits and underscores, and has a 32-character limit. Omit unknown tags. The code `unattributed` is reserved. A `campaign_id` requires a source, starts with an ASCII letter or digit, and permits letters, digits, underscores and hyphens up to 64 characters.
- Send one cost row per account-day. It can have one `campaign_id` or a breakdown of 1–500 distinct `campaigns`. Each measure must sum exactly to the account figure, including optional integer impressions. The reader counts a breakdown once and rejects overlapping source and campaign codes across cost feeds for the same day. It cannot detect overlaps between untagged exports. Use distinct codes for unrelated accounts. The report supports up to 5,000 groups and highlights the top five by spend, then net sales.
- Count one enquiry and one booking per anonymous reference across the window. A confirmed order uses its own tags first, otherwise the first tagged website event with the same reference on or before the sale day in that window. Within one day, send events in chronological order. All website events for that day are processed before sales. Preserve the original acquisition tags on later sales if the initial event may fall outside the window.
- Only confirmed provider orders contribute revenue. Record a refund by replacing the original day with a higher revision and the cumulative refunded amount. Full refunds remove positive-value orders from the count. An order without a tag or matching event remains unattributed.
- Matched return on ad spend divides net sales that match a positive cost by all selected ad costs. Matching requires the same source and campaign code, including both sides omitting the campaign for a source-level match. No spend, no usable cost tags, or a missing cost or provider feed makes return unknown. Net sales without matching costs prevent a claim of zero return. A match cannot establish that an ad caused the sale.
- Filling a gap, correcting a used day or revoking a feed flags affected rolling reports as outdated in the workspace and MCP. A report already running cannot publish the obsolete result. Run again or wait for the next authorised rolling report. Historical figures remain available.

## Import existing SiteToSpend data

Use an unused source for each native reader. Its first successful import binds it to that reader and disables the push token. The business UUID is in the workspace URL and the source UUID is in its feed URL. The following commands are examples for the deployment operator. Omit `--schedule` for a single import.

```sh
php artisan agents:sync-hubspot "$BUSINESS" "$PROVIDER" 2026-12-14 2026-12-20 --schedule
php artisan agents:sync-performance "$BUSINESS" "$ACCOUNT" google 2026-12-14 2026-12-20 \
  --campaign="$CAMPAIGN_A" --campaign="$CAMPAIGN_B" --schedule
```

- **HubSpot** uses the business's existing connected CRM credentials. The reader accepts up to 31 closed days and 5,000 deals per request window. It requires the `closedwon` stage, exact amounts, explicit matching deal currency and a UTC close time. Website events need the HubSpot deal ID as the reference. If an earlier deal disappears, verify access and the change before repeating that import with `--confirm-removals`. Scheduled jobs never confirm removals. Use a provider feed for explicit partial refunds, cancellations or custom stages.
- **Stored campaign performance** supports `google`, `facebook`, `microsoft` and `linkedin`. Supply all expected SiteToSpend campaign UUIDs for the platform, up to 500, and the business's ad reporting currency. Each campaign must have saved data for a day before the day is imported. A command can save complete days and still return failure for missing ones. Backfill missing days after restoring snapshots. The limit is 366 closed days per import. Native sources reject overlapping campaign lists for the same platform and business. External totals still depend on the feed owner to avoid overlap.
- **Scheduling** requires both `--schedule` on the successful import and an active scheduled assignment using that source. The reader checks the last seven closed days at 06:00 local time. Use the commands for earlier history, longer outages and older revisions. **Data sources** shows the latest day, next import and any import error. Incomplete imports retry hourly. Choose **Stop scheduled imports** to keep the data and stop further scheduled reads. Run the original command with `--schedule` to resume.

These reads do not set up ad accounts, upload conversions, change campaigns or write to the CRM. The website feed still requires a server-side sender. A browser conversion ID alone cannot establish which business transaction completed.

## How corrections work

For the example booking, resend the original day with revision 2 and `refunded_cents` set to `2500`. Both agents now count one sale at AUD 75.00. Replaying that revision has no effect. Revision 3 with status `cancelled` gives zero confirmed sales and zero net sales. A fully refunded sale also drops out of the count. A confirmed zero-value lead still counts. A provider confirmation can count even when there is no ad click or website event.

Scheduled assignments revisit affected publications on the five-minute dispatcher. Manual assignments flag changed inputs and require a new run for that date. The worker rechecks the exact input versions before publishing. If they change during review or execution, the old request is cancelled. A replacement in approval mode requires a fresh owner decision. A declined correction stays closed until staff request another run.

Updated reports identify the earlier version and explain changed metrics. The workspace and PDF read the same saved evidence. Historical downloads are labelled when superseded. Delivery is through the workspace. Staff can check missing feeds, failed work and approvals due within 24 hours at `/admin/agents`. A missing day retries for up to seven days without holding up later periods. After expiry, supply the missing data and request the period again. Pausing or changing an assignment cancels open requests. Review older periods manually after resuming or changing sources.
