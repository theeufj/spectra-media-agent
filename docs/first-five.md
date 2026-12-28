# SiteToSpend · first five customers

Use this guide for one invited business at a time. The delivery goal is five distinct businesses with an accepted baseline and a named first follow-up. Technical onboarding and acceptance have separate counts.

## Operator and owner handover

| Step | Who | Where and what to do | Evidence to look for |
| --- | --- | --- | --- |
| Invite | Operator | In Businesses, enter the email and select the agents. Choose **Track client** on the business. | A pending invitation has no sign-off. Tracking sends no additional email. |
| Share sources | Owner | Sign in, finish the website and time zone, then use **Manage tool access**. Choose the account and recipients. A live connection can stay private until an agent needs it. | The selected account, recipients, check time and reporting dates match the intended business. |
| Check coverage | Operator | Open **Client onboarding → Shared sources**. Open the affected agent and ask the named owner to fix missing days or renew access. | A successful connection alone cannot show that a report has all of its inputs. Private connections are excluded from the shared list. |
| Agree the brief | Operator | Open the tracked business and **Pilot brief**. Choose an active agent and primary source. Enter the agreed outcome, window, reviewer and review date. | Check the currency and time zone before saving. Daily sources use seven dates. For a website check, choose the dates on which the inspection should occur. |
| Accept | Named owner | Review the exact report, give the first follow-up a person and date, then choose **Accept baseline**. | The accepted version is retained. A second click does not create a second client. This is a delivery decision only. |
| Follow up | Owner | Review the Marketing Manager investigation. Accept one next step, defer it until a date or decline it. | The next comparable investigation shows the previous decision and any measured change. If the evidence is incomplete, fix that first. A completed task alone does not demonstrate improvement. |

When a grant changes, review the selection again. If a period is corrected, rerun the report and save a new brief version with the intended dates. Check the new amount before signing again. Historical decisions remain visible. A later week does not replace the accepted result for a different period.

For a report created before coverage was recorded, run it again with the intended source. Use the same window as the report. A rolling report may have advanced to a new week. Use the comparison below to inspect a historical week and agree a new window explicitly if necessary. An aggregate provider response confirms the requested window only. It cannot prove which individual days had data.

## Reconcile a daily feed

1. Provision the existing [daily feed](agent-sources.md) in the business. The owner can open **Business feeds → Test a daily feed sample** to check the anonymous daily format. The sample is validated without importing rows or triggering agent work.
2. Select and save the feeds for the business. Use the same currency across the selection. The owner can compare saved feeds before sharing them with an agent.
3. Choose **Compare seven days with your records**. Pick the last closed day in local time and enter the matching total from the original system. Counts use whole units. Money uses the displayed currency. Controls and sample contents are transient.
4. Check the difference and the counts of unmatched orders or events. A missing day is unknown. An explicitly supplied empty day confirms zero. Correct a day with a higher revision. Keep the same revision and payload for a retry.
5. For a sales example, 100 in confirmed sales less 25 in refunds gives 75 net. With 25 of matching ad costs the matched return is 3×. Lead counts alone cannot establish return. Matching does not establish causation.

The latest check and the current availability of feed days are separate. If new days arrive after the check, use **Refresh reports**. For an export that includes today, replace it with closed dates.

## Check the customer's AI app

Run the two-business release fixture on an isolated, migrated PostgreSQL test database. It uses fake providers, independent owners and expiring tokens.

```sh
vendor/bin/phpunit tests/Feature/CreativeStudioMcpTest.php --filter test_first_five_mcp
```

For a customer test, use **Connect your AI → Approved connections → Check access in your AI app**. The connection records its label and the last successful non-empty agent list. A timestamp alone does not prove the rest of this checklist. Record the result in a private customer handover. Never store credentials, raw report data or other customers' identifiers in the record.

- [ ] Choose **Test** on a connection you created. Request the list in the app and compare it with the selected agents. A later specialist needs new consent.
- [ ] Read one permitted report. Compare the reference, dates and warnings with the workspace. Use the isolated fixture to check corrected evidence and a failed later run.
- [ ] Request an unshared agent. It must be unavailable. The fixture also checks a second business receives the same response for foreign and absent work.
- [ ] If Creative Studio was explicitly granted, preview a private draft and confirm only intended reviewers can see it. Leave it unpublished. Run approval and publishing denial tests only in the fixture.
- [ ] Revoke a disposable test connection and repeat the read. It must fail. Never revoke the customer's normal connection for this drill.

| AI app and connection label | Test date and zone | Tester | Permitted and denied reads | Stale warning | Private draft | Revocation | Next action |
| --- | --- | --- | --- | --- | --- | --- | --- |
| | | | | | | | |

## Retest SEO and tracking issues

In SEO Auditor or Tag Manager, choose **Track issues and retest fixes**. Scope monitoring to 1–20 pages. A passing result for another URL cannot close the original SEO issue.

For a tag journey, the site needs the existing `siteToSpendTagTest` hook. The browser check intercepts sends. Only an owner who has separately confirmed receipt in the correct GA4 destination should use **Record a GA4 receipt**. Enter only the final four letters or digits of the reference. SiteToSpend records the owner's confirmation. It does not query GA4 to verify delivery. Retest after the fix and check the result in the workspace or report PDF. Missing or duplicate events stay open. A failed retest requires a fresh receipt.

## Release notes

Apply the three additive migrations before running the new code and restart queue workers with the same release. Existing invitations and grants are unchanged. Track a business to enable its brief. Untracking removes it from the onboarding count while retaining its records. Avoid rolling back the schema after sign-offs because the down migrations remove the audit data. Revert the application first if necessary.
