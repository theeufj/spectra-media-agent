# Approving a Google Ads campaign status change

Paid Media Manager can pause or enable **one existing Google Ads campaign** for a business. A signed-in owner previews the exact campaign and approves one change. Connecting an advertiser for reporting gives no permission to execute this action. The execution client uses SiteToSpend’s existing Google Ads manager account (MCC) exclusively.

## Operator setup

1. Confirm ownership independently. Check the advertiser ID, campaign ID, manager account, billing responsibility and currency in Google Ads. The invited workspace must have an active Paid Media Manager assignment and a matching Google Ads account under the platform MCC.
2. Confirm that the workspace's stored Google Ads link is active or managed, the account is an advertiser and the workspace billing currency matches the advertiser. Enabling requires an active, advertiser-funded link. A managed account can pause only. Campaigns already governed by SiteToSpend’s legacy spend controls stay in their existing approval process.
3. Choose a base campaign with a standard, enabled, unshared daily budget used by that campaign alone. Experiments and total-period budgets are excluded. Review the ads, targeting, bids, schedule and billing in Google Ads before enabling.
4. Bind the verified IDs as strings and the three-letter account currency. Replace the example IDs with the approved values. The command accepts no Google credentials.

```sh
printf '%s\n' '{"customer_id":"1234567890","campaign_id":"97531","currency":"AUD"}' \
  | php artisan agents:execution-bind "$BUSINESS_UUID" google_ads --confirm-ownership
```

To revoke the destination, run `php artisan agents:execution-bind "$BUSINESS_UUID" google_ads --revoke`. Check any in-flight action in Google Ads. Revocation leaves the live campaign status unchanged.

## Owner approval

For a pause the only input is `{"status":"PAUSED"}`. For activation provide a positive ceiling in account currency, for example `{"status":"ENABLED","max_daily_budget":"50.00"}`. The service checks the Google Ads budget in integer micros without rounding. A budget of AUD 50.000001 fails a ceiling of AUD 50.00. A lower existing budget stays at that amount.

**Enabling can start paid delivery immediately.** The ceiling limits the existing average daily budget setting at approval and execution. It does not cap actual daily charges or prevent later edits. [Google explains that an individual day's spend can exceed the average daily budget](https://support.google.com/google-ads/answer/2375423?hl=en). If a hard daily limit is required, leave the campaign paused.

## Verification and recovery

The adapter reads the advertiser, campaign and budget again immediately before a single status-only update. A changed snapshot blocks the write. It checks the returned resource ID and reads the campaign again to verify the status and unchanged budget. A confirmed status does not prove impressions or delivery.

Google Ads reads and writes are separate operations. Avoid parallel edits. A timeout, unexpected response or conflicting readback leaves the result unconfirmed. Inspect the campaign and change history in Google Ads before reconciling the attempt. The adapter never retries the mutation or applies an automatic rollback.

Run `vendor/bin/phpunit tests/Feature/GoogleCampaignExecutionTest.php` using a migrated local portal test database. Tests simulate the Google Ads SDK and cannot start live spending.
