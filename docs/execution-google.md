# Managing Google Ads with owner approval

Paid Media Manager can stage a Google Search campaign and manage one separately verified campaign per business. A signed-in owner previews the exact campaign and approves one change. Connecting an advertiser for reporting gives no permission to execute this action. The execution client uses SiteToSpend’s existing Google Ads manager account (MCC) exclusively.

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

## Creating a Search campaign

The creation permission is a separate destination. Bind the advertiser, an approved Google location ID, currency, maximum average daily budget and maximum default CPC bid. Check the region with the owner. Only an active advertiser-funded account is eligible.

~~~sh
printf '%s\n' '{"customer_id":"1234567890","currency":"AUD","location_id":"2036","budget_limit":"50.00","bid_limit":"2.00"}' \
  | php artisan agents:execution-bind "$BUSINESS_UUID" google_search --confirm-ownership
~~~

In **Live actions → New Google Search campaign**, set a unique campaign name, an HTTPS landing page on the business website, up to 31 days in the advertiser time zone, a daily average and a manual bid. Enter one to twenty exact match keywords, three to fifteen headlines and two to four descriptions. A current draft from Ad Creative Producer can supply editable copy. Check the claims, required phrases and first pinned headline. Only non-EU-political campaigns are supported.

Review the advertiser, location, dates, copy and amounts before approving. Google validates the batch before any write. A single request creates an unshared budget, a **paused** campaign on Google Search, location targeting by presence, one ad group, its keywords and one responsive ad. The service checks the returned identifiers and reads the campaign back. A receipt confirms creation, not delivery or Google's ad review decision.

Before activation, independently review the created ad, keywords, location, account-level assets, any existing modifiers and billing. Bind the new campaign and ad group IDs using the existing-campaign destination below. Changing that destination replaces the campaign under management. Review any standing pause permission again. Activation requires a new owner preview and approval.

## Optional budget and bid permissions

The original three-field binding still only permits pause and enable. To allow campaign analysis and budget edits, add a positive budget limit. To allow manual CPC edits, also include both the ad group and bid limit.

~~~sh
printf '%s\n' '{"customer_id":"1234567890","campaign_id":"97531","currency":"AUD","budget_limit":"50.00","ad_group_id":"99","bid_limit":"2.00"}' \
  | php artisan agents:execution-bind "$BUSINESS_UUID" google_ads --confirm-ownership
~~~

Select **Review the last two weeks** for campaign spend, clicks and Google Ads conversions. On an active campaign with at least 30 clicks, positive cost and no conversions, a suggested reduction is available for review. Verify tracking and delayed conversions first. Selecting the suggestion only fills the form. The owner must set their own ceiling and approve.

Each action changes one field. The resulting average daily setting must fit the owner ceiling, operator limit and any active pause threshold. A manual bid change requires an enabled ad group on the selected manual CPC Search campaign. Activation also checks that group's default bid when bound. A bid limit applies to the default CPC setting. Individual keyword overrides and modifiers may differ. A safety pause remains available above the limits. A planning target does not authorise spend.

Enter an expected result for a bid or budget change to compare seven complete advertiser days on either side. The change day is excluded. Check the result from **Your reviews and results** after the window closes. Overlapping changes and conversion lag can affect this comparison. It is observational and cannot prove causality.

## Optional weekly pause

The verified owner can also give a [recurring marketing plan](marketing-plans.md) standing permission to pause the bound campaign. Select an automatic Paid Media Manager, enable the pause, check the displayed advertiser, campaign and currency, and enter a positive **Pause above** amount. Confirm the permission separately when activating or resuming. Changing the destination requires a new review, even when rebinding the same campaign.

Each weekly investigation checks the **configured average daily budget** directly through the MCC, including a weekly check brought forward by the owner. An enabled campaign set to AUD 50.000001 is paused at an approved threshold of AUD 50.00. Exactly AUD 50.00 stays unchanged. This is a weekly check of the setting. Actual charges can exceed the threshold and budget changes between checks can go undetected. No reporting total, missing metric, monthly planning figure or recommendation can authorise a pause. The plan cannot enable delivery, change a budget, or alter Microsoft Advertising.

The plan history shows within-limit, already-paused, blocked or execution status. **Live actions** shows the campaign snapshot for a queued pause and the provider result. Conflicting actions and uncertain outcomes require review. A check or queued pause expires 15 minutes after its investigation starts. Pausing or editing the plan cancels unclaimed work. The worker rechecks permission after the last Google read. A write already sent can still finish.

Deploy the migration, web app, scheduler and workers together before enabling any live pause. Before downgrading, pause these plans and allow in-flight actions to settle. The rollback migration cancels unclaimed automatic pauses before dropping their plan references. The log events “Marketing plan budget checked” and “Marketing plan budget check blocked” contain identifiers and status only.

## One-off owner approval

For a pause the only input is `{"status":"PAUSED"}`. For activation provide a positive ceiling in account currency, for example `{"status":"ENABLED","max_daily_budget":"50.00"}`. The service checks the Google Ads budget in integer micros without rounding. A budget of AUD 50.000001 fails a ceiling of AUD 50.00. A lower existing budget stays at that amount.

**Enabling can start paid delivery immediately.** The ceiling limits the existing average daily budget setting at approval and execution. It does not cap actual daily charges or prevent later edits. [Google explains that an individual day's spend can exceed the average daily budget](https://support.google.com/google-ads/answer/2375423?hl=en). If a hard daily limit is required, leave the campaign paused.

## Verification and recovery

The adapter reads the advertiser, campaign and budget again immediately before an update to a single approved field. A changed snapshot blocks the write. It checks the returned resource ID and reads the campaign again to verify the approved change and unchanged settings. A confirmed status does not prove impressions or delivery.

Google Ads reads and writes are separate operations. Avoid parallel edits. A timeout, unexpected response or conflicting readback leaves the result unconfirmed. Inspect the campaign and change history in Google Ads before reconciling the attempt. The adapter never retries the mutation or applies an automatic rollback.

Run `vendor/bin/phpunit tests/Feature/GoogleCampaignExecutionTest.php tests/Feature/GoogleAdjustmentTest.php tests/Feature/GoogleSearchLaunchTest.php tests/Feature/PlanBudgetGuardTest.php` using a migrated local portal test database. Tests simulate the Google Ads SDK and cannot start live spending.
