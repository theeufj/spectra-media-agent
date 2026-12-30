# Operating SEO Auditor and Tag Manager

Start in [Agent workspaces](agent-work.md#enable-the-portal). Either agent can be assigned independently to an invited business. SiteToSpend staff manage the assignment. The business owner decides whether to approve a proposed live GTM change. These assignments use the existing queue, activity history, staff time log and private report downloads. No campaign, credit balance or subscription is needed.

## First inspection

1. Apply migrations including [site monitoring](../database/migrations/2026_12_22_000008_monitor_agent_sites.php), build the frontend, refresh cached configuration and reload the queue workers. Keep the scheduler, `agents` queue and a shared lock-capable cache running. The existing `AGENT_WORK_ENABLED` switch controls both agents.
2. In `/admin/agents`, open the business, choose the agent and set **Inspection scope** to **Monitored pages**. Existing single-page assignments stay source-only until edited. Use the final public URL on the exact host registered for the business.
3. Enter approved paths, one per line. For example, start at `https://www.example.com/services` and add `/contact` and `/services/*`. Exact paths are seeds. A wildcard permits following links discovered under that prefix. Use `/*` only if all public paths are authorised. A blank list checks just the starting page.
4. Set a page limit of 1–20, including the starting page. It defaults to 10. The exact seeds must fit. The agent prioritises previously affected pages before following new links. Query strings, encoded paths, private addresses, custom ports, common account actions and redirects to other pages are excluded. Check the report for any limit reached. Split a large site into targeted checks as appropriate.
5. Choose the action permissions and optionally enable the daily or weekly schedule. Scheduled checks begin one local day or week after saving or resuming. An approval setting asks the owner about each run. Saving alone makes no immediate requests. Use **Run audit** or **Check tags** for the first report.
6. Open **Page evidence** and review the grouped issues. Use **Download PDF** for a copy of the saved findings. The next check reopens regressions, retains unverified issues and records partial fixes. An assignment edit invalidates pending work. Changes to the target, paths or test criteria start a separate issue history. Changing frequency or page cap keeps the same history.

Each queue delivery checks one page and saves observations. A final delivery groups the results and publishes the report. A missing delivery is recoverable from the saved queue state. If a worker dies mid-check the dispatcher marks that run failed. Request a new check after investigating. Reports keep page URLs and evidence. Choose public pages without personal data in paths or content.

## SEO Auditor

The source check uses the existing protected fetcher and SEO checks. It examines actual in-scope destinations, title, description, headings, viewport, canonical and indexing restrictions. A ticket groups one check within a URL family, such as `/services/*`. This grouping is a path heuristic. Confirm the underlying template with the developer before changing it.

Fix the affected pages in the CMS and choose **Recheck pages**. A ticket closes only after every affected URL passes the relevant check. If a page becomes unreadable, the previous finding remains open. Priority follows the most serious outstanding page, available Search Console clicks over 28 days and affected page count. Conversion value, automatic CMS edits and deployment comparisons are outside this workflow.

### Optional Google Search Console evidence

Independently verify the business's authority over the property. The existing platform Google credentials must have read access to that exact property. Bind one HTTPS root property, including the trailing slash, or a matching domain property.

```sh
php artisan agents:bind-search-console "$BUSINESS_UUID" 'https://www.example.com/' --confirm-ownership
```

For a domain property, substitute `sc-domain:example.com`. Enable **Include Search Console evidence** on the assignment. URL inspection and search traffic use the approved host and page. Missing permissions or unavailable data leave Google evidence unknown. Live robots directives and Google's last indexed copy can differ. No property, tag or campaign is provisioned by this command.

### Optional rendered checks

Deploy the updated [isolated renderer](audit/rollout.md) on its dedicated host with `server.cjs`, `agent.cjs`, `proxy.py` and `compose.yaml` together. Keep Chromium sandboxing enabled and expose the authenticated endpoint only to workers. Use the same random `CRAWLER_RENDERER_TOKEN` of at least 32 characters on both sides. Point `CRAWLER_RENDERER_URL` at the service base URL. Recreate the containers to pick up the new mount.

```sh
docker compose -f infrastructure/crawler/compose.yaml up -d --force-recreate
```

Enable **Inspect rendered HTML** for JavaScript pages. The agent browser permits the approved document and selected declared same-origin script files. Pages requiring additional scripts, API calls or authentication may be incomplete. A failed render is labelled as a source-only fallback and cannot verify a previous rendered fix.

## Tag Manager

Enter the expected public tag ID to check installation, repeated loaders, unexpected IDs and fallback mismatches on the approved pages. There are two additional, independent checks.

### Test a GA4 event in an isolated browser

Configure the renderer above. Enter one case-sensitive event such as `generate_lead`, its permitted GA4 destination, optional comma-separated data-layer keys such as `transaction_id,ecommerce.currency`, and an optional expected value in integer cents. Enter the container ID when using GTM.

The starting page must expose `window.siteToSpendTagTest({ scenario, consent })` by the load event. Ask the site's developer to exercise the real consent and measurement code using synthetic inputs. Resolve the hook's promise after the attempted sends. The hook must never submit an order, book an appointment or make a real enquiry. Keep any test adapter safe for public access. A minimal integration with a site's own test adapter could look like this.

```js
window.siteToSpendTagTest = async ({ scenario, consent }) => {
    const enquiry = { reference: 'synthetic-001', value: 12.50, currency: 'AUD' }
    await testAdapter.setConsent(consent)
    await testAdapter.startEnquiry(enquiry)
    if (scenario === 'abandon') return testAdapter.leaveEnquiry()
    await testAdapter.notifyConfirmed(enquiry)
    if (scenario === 'repeat') await testAdapter.notifyConfirmed(enquiry)
    await testAdapter.waitForMeasurement()
}
```

The site supplies `testAdapter`. Each scenario starts in a fresh browser context.

| Scenario | Expected result |
| --- | --- |
| Complete | One data-layer event and one GA4 request to the permitted destination |
| Repeat the same completion | One event and one request in total |
| Abandon before success | No conversion event or conversion request |
| Deny consent before completion | No matching conversion request |

The renderer intercepts GA4 `/g/collect` attempts, checks event counts, data-layer fields, configured values and destinations, and returns aggregate observations. It blocks delivery. Confirm actual receipt separately with the destination owner. Missing hooks, unsupported senders, failed scripts and renderer failures need investigation. A silent broken sender cannot establish that an earlier consent problem is fixed.

### Review a managed GTM container

Verify independently that this business controls the existing web container. A public script ID or access from the platform account is insufficient evidence of ownership. Check the numeric ID and the public ID in Google Tag Manager. Use the existing platform credentials in `config/services.php`, including `GTM_PLATFORM_ACCOUNT_ID` and `GTM_PLATFORM_REFRESH_TOKEN`. Grant only the Google API permissions required for the intended work.

```sh
php artisan agents:bind-gtm "$BUSINESS_UUID" "$NUMERIC_CONTAINER_ID" "$PUBLIC_GTM_ID" --confirm-ownership
```

1. Enter that same public ID and enable **Review the managed GTM container**. Set the event name and GA4 destination for event-specific checks. Run **Check tags**. Inspection reads published configuration and makes no draft. Advertising-enabled businesses are read-only.
2. When the starting page uses the assigned container and two active static GA4 tags have identical settings, review the proposed pause of one tag. Only the most recent inspection can propose a pause. If a subsequent inspection no longer supports it, the pending pause request is withdrawn. Compare the runtime evidence and check the effects across the entire container. A duplicate configuration alone does not prove duplicate delivery. Conflicting versions, different triggers or ambiguous tags require manual review.
3. Coordinate a publication window with other editors. Choose **Request owner approval**. The owner sees the tag IDs, live version, before and after state, risk and recovery. Only **Approve live change** permits a single publication. An outstanding inspection must finish or be declined first.
4. The worker checks ownership and the approved configuration again, isolates the change in a dedicated workspace, checks the candidate diff and rechecks the live version before publishing. [Google’s publish API](https://developers.google.com/tag-platform/tag-manager/api/reference/rest/v2/accounts.containers.versions/publish) protects the candidate fingerprint. Another publisher could still change the live version between the final read and publication. Verify the recorded live version and follow-up inspection. If inspections require approval, the follow-up waits for the owner.
5. To propose undoing a verified pause, open its completed change under **Recent activity** and request separate approval. Restoration is limited to that agent change on the same version. Each proposal is single-use. If recovery expires, is declined, or becomes stale after an assignment or container change, review the live container manually.

If publication is interrupted or uncertain, inspect the live version, history and any remaining draft in GTM before taking further action. The worker does not automatically repeat a live write. A pause prevents subsequent work but cannot undo a request already sent to Google.

## Local verification

Use a migrated disposable PostgreSQL test database. The tests use fixtures and intercepted browser requests.

```sh
php artisan test --filter='AgentSiteMonitorTest|AgentSeoMonitoringTest|MonitoredTagJourneyTest|AgentManagedTagsTest'
npm test -- agentAssignment agentOnboarding
node --test infrastructure/crawler/agent.test.cjs
(cd infrastructure/crawler && python3 -m unittest test_proxy)
```

## Daily monitoring of SiteToSpend’s own Knowledge Hub

The portal operator can enable article reporting for one active, automatically authorised SEO Auditor. The same verified workspace owner must be a full SiteToSpend admin and share both the Search Console domain property for sitetospend.com and a matching GA4 property with this hire. Confirm the owner's approval for daily article metrics and run the following once in the deployed environment.

```sh
php artisan learn:monitor <hire-uuid> <owner-email> properties/<number> --confirm
```

This queues the first check. The scheduler starts a new snapshot at 07:00 Australia/Sydney. A half-hourly check resumes missed work, and the default worker inspects up to eight URLs per job. Completed snapshots are idempotent for that day. The monitor retries failed checks once. Inspect the “Knowledge Hub SEO Auditor” log entries and the failed jobs list if checks stall. No Google write scope is involved. Submit the sitemap separately as a Search Console owner.

Open **Knowledge Hub → Search performance → View article results** in the admin editor. The roster comes from live articles each day. The index result is Google's most recent known state. A page can pass the HTML audit before Google discovers it. The performance window spans seven calendar days ending three days before the snapshot, using each provider's own reporting dates. A dash means a missing measurement. Position is the impression-weighted average of reported page positions. Organic sessions count GA4 Organic Search landings on the public article paths. Article paths and recognised search origins require the updated visitor opt-in. Older generic visits cannot be reassigned. Weekly comparisons need a snapshot from seven days earlier. The assigned SEO Auditor includes dated totals in its ordinary reports.

Pausing the hire or removing automatic audit permission stops further collection. Disconnecting or replacing either grant clears this opt-in and its encrypted snapshots. Confirm the new grants and re-enable monitoring after a reconnect. During normal operation snapshots older than 90 days are pruned when a new snapshot starts.
