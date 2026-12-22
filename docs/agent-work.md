# Invite-only agent workspaces

Site to Spend staff create workspaces, configure and run agents, and invite businesses. An invited owner can read their business’s reports and approve or decline requests. Members can read reports. Neither can assign agents, edit the inputs, run checks on demand or invite others.

Staff handle invoicing separately. Assigning an agent stores operator-managed access. It creates no Stripe customer, subscription, paid period, ad account, credit or campaign. Ordinary checks produce reports or drafts. The only live change available is a separately approved pause or restoration of an identical GA4 tag in a bound GTM container. These agents do not publish ads, edit website content or change budgets.

## Enable the portal

Apply migrations, build the frontend, set `AGENT_WORK_ENABLED=true`, refresh cached configuration and reload queue workers. The Laravel scheduler and the normal default queue must be running. Configure application mail for invitations. The switch defaults to off. The previous `AGENT_WORK_SIGNUP_ENABLED` setting no longer has any effect.

When enabled, the SiteToSpend homepage is a private sign-in page. Direct registration is closed and Google sign-in is limited to existing verified accounts. The old public SEO hiring routes are gone. Other advertising brands keep their advertising onboarding. The operator portal admits existing advertising businesses only if their IDs appear in `AGENT_WORK_CUSTOMER_IDS`. Use their existing members for access. The new invitation flow is for independent workspaces only.

Turning the switch off stops invitations, assignments, approvals, dispatch and publishing results. Existing members can still review saved work. The legacy advertising homepage and registration return on SiteToSpend when the switch is off. Pause individual assignments to stop work without changing the site.

## Onboard a business

1. Sign in as a full administrator. Open **Agent workspaces** in the admin menu or go to `/admin/agents`. The normal admin two-factor and audit controls apply.
2. Choose **New business** and enter the name, public website and local time zone. Creating a workspace sends no email. It starts with advertising disabled and no business members.
3. Select an agent and supply the approved URL and any role-specific inputs. Set each action to **Run on request**, **Business approval** or **Off**. Saving never runs the agent immediately. Choose a run action or enable a supported schedule. For Reporting Analyst or Conversion Manager, follow the [connected sources guide](agent-sources.md) to set up recurring imports. For SEO Auditor or Tag Manager, use the [site monitoring guide](agent-monitoring.md) for multi-page checks and optional integrations.
4. Open **Business access** and send an invitation to the intended owner. An invitation grants access to all reports for that business, including past reports. Links are single-use and expire after seven days. Resending to the same address invalidates the previous link. Revoke an outstanding invitation here if needed.
5. A new contact sets a name and password through the emailed link. The link determines the verified address. Existing accounts must sign in with that address and accept the invitation. The workspace opens from the dashboard or at `/businesses/{customer}/agents`.
6. Owners review pending requests in the workspace. Approval permits one run of the exact saved action. Track results under **Recent activity**. A failed check leaves the last successful report available.

## Available work

| Agent | Operator input | Result |
| --- | --- | --- |
| SEO Auditor | Single page or approved website paths | Source checks, optional rendered HTML and Search Console evidence, grouped issues, verified fixes and PDF reports. |
| Tag Manager | Public pages, optional event specification and managed container | Installation checks, isolated event tests, recurring issues, PDF reports and owner-reviewed changes to duplicate tags. Destination receipt requires separate verification. |
| Conversion Manager | Provider and website feeds or an anonymous CSV | Daily confirmed sales, net value, refunds and reconciliation exceptions from connected sources. CSV checks compare references only. |
| Reporting Analyst | Sales and performance feeds, a daily export or stored campaign snapshots | Connected weekly or monthly reports with confirmed and attributed figures, corrections and PDFs. Standalone exports and saved campaigns support the weekly comparison. |
| Paid Media Manager | Same performance data and a daily budget in the same currency | Spend pacing, efficiency and recommendations for review. |
| Competitor Analyst | Business and competitor page URLs | Public headlines, offers, calls to action and changes since the prior comparison. |
| Ad Creative Producer | Offer name on the first line, then audience, verified benefits and call to action | Draft search ad headlines, descriptions and visual concepts. Uses the configured text provider when available, otherwise labelled local templates. |

All roles require a public page URL. Only the page-checking roles fetch pages. They read fresh public HTML with DNS pinning, limited redirects, a 2 MB cap and a 15-second per-page budget. The default mode reads source HTML. Monitored pages can also use a dedicated isolated browser. For a page that redirects outside the approved scope, enter its final public address.

### One-off CSV imports

Paste or select a UTF-8 CSV. Performance exports use one total per day across the portfolio, up to 366 rows. Use one currency, no currency symbols and at most two decimal places. The most recent day anchors the report. Leave the export blank only if this business already has saved campaign data.

```csv
date,spend,clicks,conversions
2026-12-01,75.50,52,3
2026-12-02,88.00,63,5
```

Conversion exports contain one row per confirmed provider record or recorded website event, up to 5,000 rows. Use the same case-sensitive anonymous reference on each side. Exclude names, email addresses, phone numbers and other personal data. Source inputs are saved with the assignment and visible to operators. Reports contain findings and row numbers.

```csv
source,reference
provider,A123
website,A123
provider,A124
```

## Execution and recovery

- Manual work uses a per-request key. Connected assignments can have one open request per period. Other assignments can have one open check at a time. A separate GTM approval request can wait alongside a check. Finish or decline that check before approving publication. Editable settings, permissions and the chosen target are bound to the assignment version. Saving changes, pausing or ending an assignment cancels open work. Resuming starts a fresh schedule. Use manual backfills for periods missed during a pause.
- Connected reports run at 08:00 local time after the day, week or month closes. A gap in the current period holds back publication. Scheduled assignments revisit changed periods. [See the examples](agent-sources.md#how-corrections-work).
- Scheduled site inspections run daily or weekly. They and other weekly runs use the first action and start one interval after saving or resuming, at the same local time. The scheduler checks every five minutes and skips missed intervals. Page checks and performance analysis from stored campaign snapshots support weekly runs. Replace saved exports and briefs manually.
- The worker rechecks business, assignment, permissions, approval and deadline before work and again before publishing. Requests expire after seven days. Only one worker may claim a given request. Results are stored on the completed event in the same transaction as the status change.
- The scheduled dispatcher recovers missed queue deliveries after five minutes and marks interrupted work as failed. Check failed runs and request a fresh run when appropriate. A provider call that was already underway when work was paused may still incur provider costs.
- A new role implements [RunnableAgent](../app/Services/AgentWork/RunnableAgent.php). Register it in [the configuration](../config/agent_work.php), add the description and operator fields, and provide role tests. Keep all provider calls outside the result transaction.

## Focused checks

Run against a migrated PostgreSQL test database with external integrations disabled.

```sh
php artisan test --filter='Agent(SignIn|Operations|OnlyJobs|OnlyScheduledWork|OnboardingRegression|BillingRegression|SeoRegression|Hire|Work|PageReports|SiteMonitor|SeoMonitoring|ManagedTags|AnalysisReports|CreativeReport|SourceLedger|HubSpotImport)Test|MonitoredTagJourneyTest|ConnectedAgent|SyncAgentPerformance|ManagedAgentWorkTest|SeoAuditorOnboardingTest|AuthorizationCoverageTest'
npm test -- agentOnboarding agentAssignment verificationContinuation
```
