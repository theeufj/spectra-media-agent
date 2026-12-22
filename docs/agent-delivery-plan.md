# From seven agent reports to seven completed jobs

**Start with Reporting Analyst.** Give it responsibility for getting the right numbers to the right people by an agreed deadline, correcting them when a sale changes and answering the follow-up. Track whether the service actually takes recurring work off a person’s desk.

Keep [the current operating model](agent-work.md). SiteToSpend staff invite the business, select the work, configure permissions and handle invoices separately. The business reviews results and decisions. Each role must work on its own. A business can supply its own transaction feed, for example, without taking Conversion Manager.

## What 80% means

Compare one agent with one specialist doing the same volume and mix of work. For a 40-hour week, recover **32 hours** while preserving quality and deadlines. Count the remaining hours across the business, SiteToSpend operators, reviewers, developers and support. If an owner spends three hours reviewing and SiteToSpend spends seven preparing the work, coverage is 75%.

These are **design budgets**, carried forward from the [dedicated-role comparison](https://chatgpt.com/space/page_96d928b3a0288191908f5d87403d67b3) and [80% plan](https://chatgpt.com/space/page_cbe9e1500ca08191838062bbd74a0e13). The earlier estimates included tools in the wider advertising product. Today's invitation-only agents have no measured coverage. The middle column assumes the core builds below have shipped. The final column is the further weekly saving needed to reach eight hours.

| Role | Staff hours after core build | Further hours to recover |
| --- | ---: | ---: |
| Reporting Analyst | 10 | 2 |
| SEO Auditor | 12 | 4 |
| Tag Manager | 12 | 4 |
| Paid Media Manager | 12 | 4 |
| Conversion Manager | 14 | 6 |
| Ad Creative Producer | 14 | 6 |
| Competitor Analyst | 16 | 8 |

## Build once, with the first role that needs it

1. **Record the work owed.** Keep the existing business, assignment, action rules and work history. Add a list of expected deliverables with a responsible person, source accounts, business goal, due time, success test and exception owner. Record missing work even when no job starts. Store approved definitions, offers and source versions per business. A new data row should not require editing an assignment or invalidating every job.
2. **Collect fresh inputs.** Add an operator screen to bind each authorised source, check access and show the last complete period. Store dated inputs by business, resource and period. Support scheduled imports, provider events and backfills. Distinguish a confirmed zero from an unavailable feed. Reuse one transaction record across reporting, conversion and media. Reuse one page capture service across SEO, tags and competitor monitoring.
3. **Run work in stages.** [RunAgentWork](../app/Jobs/RunAgentWork.php) and [AgentWork](../app/Services/AgentWork/AgentWork.php) now checkpoint site inspections, run scheduled reports and handle live GTM decisions separately from monitoring. Extend these steps to the remaining roles. Give each a durable key, time limit and retry policy. A decision waiting on one resource must not stop monitoring the others. Keep the simple path for read-only reports.
4. **Approve the actual change.** Use the [GTM proposal](../app/Services/AgentWork/Pages/ManagedTags.php) as a starting point. Show the exact resource, previous state, proposed change, expected effect, limits and recovery plan. Bind approval to that version. Recheck permissions, live state and limits immediately before writing. Lock the resource across agents and legacy automation. Read the result back. After an uncertain timeout, reconcile first. Undo only a change the agent still owns. Reuse the [reviewed change pattern](../app/Services/Competition/CompetitiveRecommendationService.php#L146) without inheriting its campaign requirement.
5. **Manage exceptions and measure time.** Add a staff queue across businesses for missing access, failed checks, overdue decisions and reversals. Alert the named owner, group duplicates and follow up to closure. A client sees only their business. Extend [work events](../app/Models/AgentWorkItem.php#L44) with accepted, rejected, reopened and missed outcomes. Capture review, rework, escalation and maintenance minutes against the original task. A completed queue job alone earns no staffing credit.

## 1. Reporting Analyst

**Own the weekly and monthly close.** [Today's agent](../app/Services/AgentWork/ReportingAnalyst.php) compares daily totals from an export or stored campaign figures. Staff still assemble the inputs, resolve gaps and distribute the result.

**Core build**

- Register the expected accounts, sales source, reporting calendar, currency and metric definitions. Pull each source on schedule, reconcile spend to individual account totals and revenue to confirmed sales, and retry late data. Preserve the difference between attributed and confirmed sales.
- Extend [four-platform analytics](../app/Services/Reporting/CrossPlatformAnalyticsService.php#L91) before it collapses data into totals. A missing channel can otherwise disappear inside a valid-looking day. Reuse [executive reporting](../app/Services/Reporting/ExecutiveReportService.php#L34) and [PDF delivery](../app/Services/Reporting/ReportPdfService.php) against one versioned dataset. Produce an exception list and a sourced explanation of the largest changes. Deliver to approved recipients and record receipt or failure.

**Recover the last 2h.** Answer repeat questions from the published figures. When a late sale changes a period, update affected views, replace the PDF and tell recipients what changed. Send disputed causes to a person.

**Prove it.** Withhold one channel at month-end, then restore it and reverse a sale. Require a visible gap, matching source totals and one corrected version across the dashboard, PDF and answers.

**Human budget** — 2h reconciliation exceptions, 1h release review, 1h unusual questions, 4h metric and commercial decisions.

## 2. Conversion Manager

**Own the daily count and value of confirmed outcomes.** [Today's agent](../app/Services/AgentWork/ConversionManager.php) compares anonymous CSV rows. The operator still exports data, investigates discrepancies and corrects them.

**Core build**

- Start with one booking provider and one website. Capture a stable business transaction reference alongside the event ID. Ingest confirmations, cancellations and value changes by source and revision. Reconcile daily and backfill missing periods. A click on a booking link is a referral. A provider confirmation counts even without an ad click.
- Extract [CRM readers](../app/Services/Crm/CrmConnectorFactory.php) separately from [the ad upload job](../app/Jobs/SyncCrmConversions.php). Classify discrepancies, correct approved mappings and track eligible, sent, processed and attributed records separately. Replace the [assumed consent values](../app/Services/GoogleAds/DataManagerService.php#L131) with recorded destination-specific decisions before enabling uploads. Block missing or denied permission.

**Recover the last 6h.** Automate partial refunds, revised lead stages, duplicates, delayed callbacks and replay after outages. Resolve deterministic cases automatically. Route ambiguous matches to sales operations with the conflicting records and a recommended disposition.

**Prove it.** Replay a $100 booking twice, then a $25 refund twice. Require one booking and $75 net. A later full cancellation must reconcile to zero. A missing feed stays unknown. Test a booking with no click and a denied upload separately.

**Human budget** — 3h outcome definitions, 2h matching exceptions, 1h monitoring, 2h disputes.

## 3. SEO Auditor

**Own technical issues through verified resolution.** [Monitored audits](agent-monitoring.md#seo-auditor) check approved pages, optionally render them, group issues by URL family, rank by severity and available search clicks, and track partial fixes and regressions. Conversion-value ranking and CMS changes remain open.

**Core build**

- Authorise a domain and specific paths, then discover URLs, group templates and schedule bounded page checks. Reuse the [protected fetcher](../app/Services/Crawling/PublicWebsiteFetcher.php), [renderer](../app/Services/Crawling/WebsiteRenderer.php) and [SEO engine](../app/Services/SEO/SeoAuditService.php). Keep individual redirects constrained. Run rendering separately from the 80-second report worker and identify source-only results.
- Check actual link destinations, redirects, canonicals and indexability. Bind an existing verified [Search Console property](../app/Services/SEO/SearchConsoleService.php) independently of tag provisioning. Rank recurring faults by affected traffic and conversion value. Open one ticket per root cause with URL evidence, a proposed fix and a retest. Follow up after release.

**Recover the last 4h.** Compare staging and production with the approved migration map. Support one reversible CMS change, such as an approved title correction, with revision checks. Re-fetch the live pages, reopen regressions and track search engine recrawling separately.

**Prove it.** Break three titles on one template. Expect one ticket. Fix two and verify immediately. Keep the third open. Flag an unexpected redirect and leave indexing unknown when access is missing.

**Human budget** — 1h inspection, 1h prioritisation, 3h repair reviews, 3h migrations and developer exceptions. Content production and link building are separate work.

## 4. Tag Manager

**Own reliable event delivery after every release.** [Monitored tag checks](agent-monitoring.md#tag-manager) inspect installation, run four synthetic scenarios on an instrumented page and can pause or restore a verified duplicate with owner approval. The isolated browser intercepts GA4 send attempts. Destination receipts and general-purpose journey adapters remain open.

**Core build**

- Define each journey, trigger, required fields, value, consent conditions and permitted destinations. Add isolated browser tests that inspect data-layer events, network transmissions and destination receipts. Use authorised test paths that cannot create real orders or pollute live conversion counts.
- Read the authorised existing GTM container through managed access. Create an isolated workspace and show the proposed diff. Extract [exact-version publishing and readback](../app/Services/GTM/GTMContainerService.php#L313) from the campaign setup path. Compare the live version before publishing, block conflicting edits and test the live result. Restore only the agent's changes when safe.

**Recover the last 4h.** Build reusable form, checkout and booking definitions with regression tests. Run them on release and after incidents. Route custom application defects to the developer with a reproducible case and automatically retest their fix.

**Prove it.** Repair a duplicate enquiry event. Test completion, abandonment, double submission, denied consent and a concurrent edit. Require exactly one permitted completion, no prohibited sends and no overwritten human changes.

**Human budget** — 2h event design, 1h publishing decisions, 2h test review, 3h developer exceptions.

## 5. Ad Creative Producer

**Own a placement-ready delivery pack.** [Today's agent](../app/Services/AgentWork/AdCreativeProducer.php) drafts Search copy and two written visual directions. People still produce and deliver the files.

**Core build**

- Accept a brief with audience, placements, approved offer, expiry, supported claims, reference assets, rights and production allowance. Extract campaign-independent production from [CollateralPlan](../app/Services/Campaigns/CollateralPlan.php#L38). Generate distinct concepts, images, copy and requested video. Track costs including rejected attempts.
- Create placement-specific crops, sizes, captions and exports. Check legibility, brand rules, claims, landing-page consistency and file specifications. Reuse [creative release checks](../app/Services/Creative/CreativeRelease.php#L134). Bind feedback and sign-off to exact rendered files. Deliver an approved pack with a manifest and withdraw superseded versions.

**Recover the last 6h.** Propagate an approved change across affected variants, preserve unaffected work, invalidate stale approvals and create one consolidated proof. Use performance evidence to propose the next refresh. Paid Media owns launch decisions.

**Prove it.** Change an offer midway through review. No superseded claim can ship. Require three distinct concepts and any requested video to pass the [existing creative benchmark](../app/Services/Testing/CreativeBenchmark.php), with a human score of at least 4/5 on every criterion. Count revision rounds and cost per accepted set.

**Human budget** — 2h direction, 2h production review, 2h revision decisions, 2h rights and delivery. Original shoots and brand strategy are outside this production role.

## 6. Paid Media Manager

**Own campaign delivery within the agreed budget.** [Today's agent](../app/Services/AgentWork/PaidMediaManager.php) checks total spend against a daily budget. Seeing a portfolio problem does not identify which campaign to change.

**Core build**

- Inventory authorised existing campaigns through SiteToSpend's management accounts. Import live settings, budgets, performance and change history per account and campaign without starting ad setup. Track which resources can be observed, edited or launched. Start in observation mode on one eligible Google Search campaign.
- Detect stalled delivery, overspend, wasted queries and fatigued assets. Propose one bounded response per cause. Pilot an approved pause or capped adjustment, verify the exact live setting and currency, then reassess cost per qualified outcome and volume after the agreed observation window. Reuse [spend safety](../app/Services/Campaigns/GoogleCampaignSpendSafety.php), [budget reconciliation](../app/Services/Campaigns/CampaignBudgetService.php) and [the execution pipeline](../app/Services/Agents/PlatformExecutionAgent.php#L57). Keep ad spend controls independent of invoicing.

**Recover the last 4h.** Turn repeat incidents into pre-authorised responses with caps, stop rules and reversal checks. Automate approved refreshes, launches and experiments. Track support independently for Google, Meta, Microsoft and LinkedIn by campaign type. Keep unverified operations blocked. For example, the existing Microsoft budget path lacks verified currency readback.

**Prove it.** Simulate a timeout after success, an intervening human edit and stale sales data. Require no duplicate write, no budget breach and no overwritten edit. Reject a higher-click variant if it produces fewer profitable outcomes at comparable spend. Test every supported destination before expanding scope.

**Human budget** — 1h monitoring, 1h launches, 2h experiments, 4h strategy and budget decisions. Count unsupported campaigns as manual work.

## 7. Competitor Analyst

**Own a sourced market brief and follow-up.** [Today's agent](../app/Services/AgentWork/CompetitorAnalyst.php) compares two public pages. People still choose sources, verify whether a change matters and advise sales.

**Core build**

- Maintain an operator-approved watchlist by business, competitor, product and region. Extract [candidate discovery](../app/Services/Agents/CompetitorDiscoveryAgent.php) and [gap analysis](../app/Services/CompetitorGapAnalysisService.php) without starting campaign review. Use business-scoped watch records because the [legacy URL key](../database/migrations/2025_11_16_011857_create_competitors_table.php#L17) is globally unique.
- Store dated before-and-after evidence. Compare equivalent units, tiers, currency, term, inclusions and promotional expiry. Suppress cosmetic edits, distinguish blocked sources from stable ones and deliver a concise weekly brief with commercial implications, a proposed response, owner and follow-up date.

**Recover the last 8h.** Ingest permitted, redacted sales notes, deal outcomes and interview transcripts. Identify contradictions, prepare questions, update sales responses and track which recommendations helped. Verify access to this material before committing to the target.

**Prove it.** Monitor one changed price, one unchanged offer and one blocked page. Require one sourced change, an explicit gap, a flagged conflict with sales evidence and no ad edits. Two businesses monitoring the same URL must keep separate histories.

**Human budget** — 1h source checks, 1h validation, 1h brief review, 5h interviews and advice. If interviews alone still take eight hours, those three additional review hours leave 11h of work and a 72.5% ceiling. Keep this role below target until the workload supports a stronger claim.

## Delivery order and staffing decision

1. **First pilot.** Take one business, one authorised performance source, one sales source and a prior month-end report. Build Reporting's scheduled close, missing-source alert, approval, delivery and correction. Test a late reversal. Start the staff time log immediately. This is a functional pilot. Add representative channels and volume before claiming staffing coverage.
2. **Extend the two shared tools.** Build Conversion's daily reconciliation on the sales feed. In parallel, build SEO's grouped repair ticket on the page capture service and reuse it for Competitor's watchlist. Check access to sales notes, brand assets, GTM and a CMS early.
3. **Move into production work.** Deliver the Creative pack. Prove one Tag repair and one CMS repair using the same change approvals and independent verification. Run Paid Media in observation mode while collecting reliable outcome data.
4. **Enable controlled spend changes last.** Allow one approved action on one eligible campaign, reconcile it, then expand by proven action and platform. Only one system can write to a given resource at a time. Existing emergency spend protections remain active.

For each role, log four representative baseline weeks and four matched pilot weeks, including a busy period and exceptions. Compare equivalent volume, complexity, deadlines and accepted quality. Allocate shared work once. If Tag fixes a duplicate and Conversion confirms the corrected count, record one repair and one reconciliation. Record one-off onboarding separately and include recurring maintenance. Do not credit inaccessible, missed or rejected work. Any critical control failure blocks release.

Use **1 − total remaining human hours ÷ matched baseline hours**. Check each role separately. A business with ten weekly hours of reporting that saves eight recovers 0.2 of a 40-hour FTE. Before avoiding a hire, name who absorbs the remaining work, test peak-week availability and compare the avoided labour cost with operating, provider and review costs.
