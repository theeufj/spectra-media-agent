# Check a customer’s data sources

This check belongs to the invited business owner. Connecting a service establishes access. Before signing off the first report, verify a known count or a relevant document change for the selected business. Keep the owner’s sign-off in the existing pilot workflow.

## HubSpot

1. For sign-in, configure the HubSpot app with the callback `/auth/hubspot/callback` on the portal’s HTTPS origin. The existing handler requests only `oauth` and `crm.objects.deals.read`. Configure `AGENT_HUBSPOT_CLIENT_ID` and `AGENT_HUBSPOT_CLIENT_SECRET` in the web and worker secret stores, reload configuration and restart workers. The portal offers sign-in when both values are present.
2. As the owner, open **Manage tool access**. Review the agents listed under **HubSpot** before connecting. Choose the correct HubSpot account when prompted. A dedicated private app token with only deal read access also works. Without OAuth credentials, **Connect** goes straight to token entry. Keep tokens out of tickets and reports.
3. Under **Check HubSpot deal count**, reproduce the displayed date range in HubSpot. Use all visible pipelines, closed won deals and close date. Include the seven completed days in the business time zone, excluding today. Enter the independent total, including zero where appropriate, then choose **Compare count**. The original connecting owner can run this check even before sharing with an agent.
4. A match confirms the totals for that read. A mismatch calls for checking the selected account, deal visibility, filters, time zone and late edits. The check reads a fresh count, discards deal details and does not save the expected value, change sharing, queue work or send messages. A connection replacement, withdrawal or new reporting day invalidates an open comparison.
5. For an authorised active agent, **Refresh now** requests a separate report. Compare **HubSpot won deals** over the same dates. Reports may reuse recent data for up to five minutes. The CRM & Lifecycle Manager’s open-deal groups are a separate snapshot and may overlap. Use **Remove** to stop future access. Revoke the app or token in HubSpot if appropriate.

## Business Knowledge

Follow [Cloud setup](knowledge-cloud.md) for the per-business Google Viewer identity, delegated OneDrive file read permission and Notion read-content registration. Repeat this test on each requested provider using one owner-approved document. Use an isolated test workspace for withdrawal tests.

1. Under **Business Knowledge**, connect the source. For Google Drive, share the individual file with the displayed Viewer address and allow downloads. For OneDrive, choose a file. For Notion, grant access to a page and then choose it in the workspace. Check page inheritance before granting access.
2. Select a relevant category and only the assignments the owner approves. Enable sharing and wait for **Ready**. Private drafts remain outside agent search.
3. For a reproducible example, use **Events and measurement** with a short rule about phone bookings and give only Conversion Manager access. Preview that task with the selected agent and a second, unshared agent. Run an authorised conversion report. Check the guidance and the document version cited in the report. The source card identifies current assignments whose latest completed report cited this version.
4. Amend the example to cover cancelled bookings and refunds. Choose **Sync now**, confirm the version increased and preview the change. Syncing does not run an agent. Request another authorised report and check for updated guidance. An unrelated task may omit the document. Verify the unshared agent still gets no citation.
5. Delete the test source to remove just this document or disconnect the provider to remove all linked documents for the business. Verify that derived guidance disappears on reopening previous reports and that subsequent reports omit the source. The original provider file stays unchanged. Remove any test sharing at the provider as well.

## Microsoft Clarity

Use a project API token from **Settings → Data Export**. Standard access shows the project’s session count for the 72 hours before collection. Optional expanded insights include signs of friction such as dead clicks. Several signals may describe the same session. These totals cannot reconstruct individual journeys or prove why a conversion changed. Recordings and heatmaps stay in Clarity.

Only agents you approve can reuse the same summary for up to six hours, with standard or expanded access. Reuse keeps your permissions unchanged. If Microsoft limits exports, the report may show only a historical session count from a summary collected within the last 24 hours. **Refresh now** respects that limit. The next eligible run will try to collect a new summary.

## Local regression checks

The tests use fake providers, queue workers invoked in-process and synthetic documents. They do not verify production credentials or customer data.

- `tests/Feature/AgentHubSpotAccessTest.php` covers sign-in, token fallback, comparisons, refresh, consent changes and revocation.
- `tests/Feature/AgentKnowledgeSyncTest.php` checks all three providers through selection, version change, report generation, access isolation and withdrawal.
- `tests/Feature/AgentClarityReportTest.php` checks the project summary and evidence limits.
