# Running Reporting Analyst and Conversion Manager

A business can use either agent independently. Both can read the same confirmed sales. SiteToSpend staff configure the business and decide which work needs approval. The business receives results in its private workspace. Invoicing remains separate.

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
| Website | `{"reference":"B123","event_id":"W987","kind":"confirmation"}` | Match the case-sensitive provider reference and give each event its own ID. Mark a link click as `referral`. The default is `confirmation`. |
| Performance | `{"spend_cents":7500,"clicks":52,"conversions":3.5}` | Send one total per account per day. Attributed conversions can have up to six decimal places. Avoid counting the same spend across feeds. |

Send `"rows":[]` only after checking a genuine zero. Provider and website days allow up to 5,000 rows each. Payloads are limited to 2 MiB. Amounts are nonnegative integer cents. Record changes on the original day. A provider reference or website event ID cannot move between days in the same source.

A new revision returns HTTP 201. An identical replay of the latest revision returns 200. An older revision or conflicting reuse of the same revision returns 409. Fix invalid data on 422. Check the source URL, token and enabled business on 404. Back off on 429.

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
