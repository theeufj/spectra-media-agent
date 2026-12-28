# Meta Ads reporting for an invited business

The operator verifies one managed ad account. The business owner chooses which agents can read that feed. This integration only sends GET requests to Meta. It uses the platform’s Facebook Ads system user, independent of the Facebook Page and Instagram publishing connection. It never creates a campaign, changes spend, uploads events or publishes content.

## Link an account

1. Check that Facebook Ads is enabled and the existing `FACEBOOK_BUSINESS_MANAGER_ID`, `FACEBOOK_SYSTEM_USER_TOKEN` and `FACEBOOK_GRAPH_VERSION` are configured on the web and worker services. The system user must be able to read the ad account’s owning business, currency, time zone and campaign insights. Keep the token in the server secret store. The underlying platform credential can have wider privileges than this reader uses.
2. Confirm the intended business has authorised reporting for that account. Use the exact account ID in the platform’s Business Manager. The reader requires ownership by that manager. For a client-owned account outside that portfolio, use the [anonymous performance feed](agent-sources.md#send-complete-days-from-a-business-system).
3. As a full SiteToSpend administrator, go to **Agent workspaces → business → Data sources → Meta Ads reporting**. Enter the numeric account ID, optionally prefixed with `act_`. Choose the website pixel event for a lead, completed registration or purchase. Confirm the account mapping and select **Verify and import Meta Ads**.
4. Check the latest day on the new source. The account currency and time zone must exactly match the business. A different existing account binding, another business using this account or overlapping native Facebook performance feeds will prevent the import. Exclude any duplicate ad costs sent in custom feeds.
5. As the business owner, open **Connect your data → Business feeds**, select the Meta Ads feed and relevant sales or website feeds in the same currency, then choose the agents and save. The initial operator import alone gives no agent access.

## Match ad spend to outcomes

Keep the anonymous reference stable from enquiry through booking or sale. Pass `source` as `meta_ads` and `campaign_id` as the numeric Meta campaign ID **as a string**. Include them on the original sale or, if absent there, on the first tagged website event for that reference within the period. Do not send names, email addresses, click IDs, ad names or URLs.

A sale of AUD 100 with an AUD 25 refund could appear in a provider day like this.

```json
{"day":"2026-01-02","revision":1,"rows":[
  {"reference":"B-123","status":"confirmed","amount_cents":10000,"refunded_cents":2500,"source":"meta_ads","campaign_id":"123456789"}
]}
```

Matched return uses confirmed net revenue and positive spend with the same source and campaign. Meta’s attributed website pixel counts are reported separately. A missing exact pixel action counts as zero for that action, even if Meta reports a broader category such as all leads. It cannot prove there were no actual sales.

## Refresh and stop

- Every successful read imports the last 28 complete local days. The scheduled reader is due at 06:00 local time while an active recurring assignment has current permission. A changed snapshot creates a revision. Replaying unchanged figures does nothing.
- The reader paginates daily account and campaign insights and checks that the campaign spend, clicks and impressions match each account day. Days absent from both complete responses count as zero delivery. Incomplete pages, mismatched totals, invalid rows or more than 500 campaigns on a day abort the entire import. The reader bounds each level to 25 pages and the network requests to about 35 seconds. If the account exceeds these limits, use a validated daily feed.
- On scheduled failure the previous snapshots stay intact. Check **Data sources** for the issue and next attempt. The reader retries in an hour if still authorised. Check access, currency, time zone, pagination and delayed provider data before trying a manual refresh.
- **Stop scheduled imports** keeps the snapshots. **Refresh and enable daily imports** verifies the same account and goal again. **Revoke source** retires that feed. Historical reports remain available. Revocation leaves the workspace account mapping in place. Changing the goal requires a new source and fresh owner selection.
