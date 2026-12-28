# Recurring marketing plans

A verified owner can give the Marketing Manager permission to run specific follow-ups after each weekly investigation. Each invited business has one plan for up to ten agents. **Automatic follow-ups and live campaign pauses are off by default.** Existing plans keep their current behaviour until the owner reviews and activates new permissions.

## Start a plan

1. Open **View reports → Marketing Manager → Create a marketing plan**. Set the objective, weekly focus, monthly or quarterly planning period, weekday and local time. Choose the overview to rotate topics.
2. Choose the team. If an agent is unavailable, check its data sources and assignment. Only agents set to run automatically can take on automatic follow-ups. An agent that needs approval still waits for it.
3. Optionally add an offer, promotions, monthly budget and margin. These help plan the work and estimate the sales needed to cover the budget. The monthly figure neither limits nor authorises ad spend.
4. Select any private social drafts and set brand rules. To delegate checks or drafts, turn on **Run selected follow-ups automatically**, expand the agent names and select the exact tasks. Choose a maximum of 1–20 automatic follow-ups per investigation. The default is five.
5. If a verified Google Ads campaign is available, decide separately whether to allow a [weekly campaign pause](#weekly-campaign-pause). Leave this off to keep all live changes subject to individual approval.
6. Choose **Save and preview**. No work starts yet. Check the schedule, tasks and limits. Confirm automatic follow-ups and the campaign pause separately if selected. Choose **Activate plan**. Weekly checks continue until paused or blocked. Normal generation costs can apply.

**Run next check now** uses the next weekly slot early. It includes the campaign check if enabled.

## What each agent can do automatically

Only the selected tasks can run. The agent needs a matching recommendation and current evidence. An instruction in a report, document or chat cannot add a task or grant access.

| Agent | Available follow-ups |
| --- | --- |
| SEO Auditor | Recheck indexing directives and canonical links. Inspect page markup, use available Search Console totals and draft a search snippet. |
| Tag Manager | Inspect tag installation, compare the connected container, check for duplicates and use configured browser tests to verify events and consent. |
| Conversion Manager | Recheck GA4 key events and the approved funnel. Match provider and website records and flag missing, unconfirmed or repeated events. |
| Reporting Analyst | Compare GA4 sessions and key events by channel and device over two weeks. Recheck ad totals and flag missing days. |
| Paid Media Manager | Verify delivery, compare recorded spend against the daily target, check coverage and flag missing Google Ads or Microsoft Advertising dates. These checks leave campaigns unchanged. |
| Competitor Analyst | Compare approved pages, verify messaging gaps and establish which offer and enquiry signals are comparable. |
| Ad Creative Producer | Check figures, terms, offer wording and calls to action against the approved brief and public page. Prepare a two-headline comparison with a success metric. |
| CRM & Lifecycle Manager | Recheck open deals with no owner or next activity in HubSpot. Keep the results in the workspace without contacting leads. |
| Social Media Manager | Check suggested dates for conflicts with approved Content Studio slots. Flag any blocked phrases or missing required wording. |
| Content Marketing Manager | Check title and excerpt length, required and blocked phrases, and whether the source page showed a contact path. |

For example, with a limit of two, the manager can assign an approved tag check and a funnel recheck after a drop in enquiries. A third eligible recommendation stays available for owner review. The limit counts automatic follow-ups only. It excludes the original reports, manual selections, private social drafts and the separate Google Ads check.

## What happens each week

The first investigation after activation and the first scheduled check of each calendar month or quarter cover the selected team. The calendar looks ahead one or three months. A recent decline can move a topic forward. A promotion in the following seven days can bring forward a creative review.

| Topic | Work assigned to eligible specialists |
| --- | --- |
| Conversion | Conversion Manager checks the funnel, Tag Manager checks measurement, Reporting Analyst and Paid Media Manager check traffic and delivery. |
| Acquisition | Reporting Analyst and Paid Media Manager compare channel evidence with Conversion Manager and SEO Auditor. |
| Visibility | SEO Auditor and Competitor Analyst compare search and positioning with Reporting Analyst’s traffic evidence. |
| Creative | Ad Creative Producer prepares variants from the approved brief. Competitor Analyst, Paid Media Manager and Conversion Manager check the surrounding evidence. |

The manager can reuse a matching recent check. Historical exports still describe the uploaded period. Once the reports are ready, the manager ranks the recommendations and assigns eligible tasks in priority order. It skips work already assigned manually. An automatic task needs a current report from the last 24 hours that observed the issue again. Incomplete imports, stale sources and older recommendations carried forward without new evidence cannot trigger it.

Open **Review queue** to see priorities, overdue work and measured outcomes. **Recent investigations** shows the last 13 investigations, usable reports, automatic assignments and items left for review. Open **Review follow-ups** for evidence, results and reasons why tasks need input or approval. You can select other eligible checks or drafts there. Running a follow-up never marks the underlying change approved or implemented. Later reports can measure an outcome when comparable data exists.

## Brand rules for private copy

Under **Brand rules for private copy**, enter one phrase per line in **Must include** or **Must avoid**. Each list accepts up to 20 phrases of up to 100 characters each. Matching ignores case and repeated whitespace. Required words must appear as whole words. Blocked phrases also match inside longer words. A required phrase cannot contain a blocked one.

The rules apply to both automatic and owner-assigned follow-ups in this plan. They cover draft reviews, each headline selected for a comparison, the combined search title and description, and each plan-generated social caption. If too few headlines pass, or a proposed snippet or draft fails review, the agent asks for input. These are literal wording checks. Review the facts, claims and brand voice yourself before publishing.

When the investigation includes Ad Creative Producer, each selected channel can receive one private text draft in [Content Studio](content-studio.md). Google Business Profile also needs SEO Auditor. The manager checks the current copy, approved figures, sources and brand rules before saving. A failing caption is flagged for review and no draft is saved for that channel. Drafts have no publication time. Choose any required image and approve publication separately.

## Weekly campaign pause

Only an automatic Paid Media Manager with a [verified Google Ads campaign under SiteToSpend’s manager account](execution-google.md) can use this control. Check the advertiser, campaign and currency before setting **Pause above**. Reporting access alone cannot change a campaign.

At each weekly investigation, the manager checks the campaign’s **average daily budget setting** directly in Google Ads. It may pause the selected enabled campaign only when the setting exceeds the approved threshold. An equal or lower setting leaves the campaign alone. This check is independent of the week’s topic and reporting totals. It cannot restart a campaign, change a budget or act on Microsoft Advertising.

**Actual charges can exceed the threshold.** This weekly check cannot enforce a daily spend cap or catch every change between investigations. Check the result in **Recent investigations** and the action history in **Live actions**. If the result is unconfirmed, verify it in Google Ads before taking further action.

## Stop or change permissions

- Choose **Pause plan** to stop recurring assignments. Saving edits also stops the active schedule and creates an inactive revision. Outstanding plan checks, follow-ups and unclaimed campaign pauses are cancelled. A provider write already sent can finish. Paused campaigns stay paused. Independently scheduled work and existing private drafts remain.
- To remove a permission, edit the plan, clear the task or campaign control and save. Review and confirm the remaining permissions before activating or resuming. A changed assignment, permission, campaign binding or business setting can block the plan. If the approving owner loses access, another verified owner must save and activate a replacement.
- The owner’s plan, investigations and automatic follow-ups remain private. Existing [MCP access](agent-mcp.md) to shared agent reports stays unchanged. Questions asked through MCP cannot use a plan’s standing permissions. A chat response cannot approve tasks or live actions.
- Publishing, sending email, editing websites and enabling campaigns still require [individual live approval](marketing-execution.md).

## Operations

The agent dispatcher checks every five minutes for due plans, pending drafts and follow-ups waiting for reports. It uses the business’s local weekday across daylight saving changes. After downtime it considers only the latest missed week. Each plan can create one investigation per local date. A retry cannot create a second draft or repeat the same follow-up for the same report.

The automatic assignment window closes 24 hours after the investigation starts. Follow-ups expire 15 minutes after assignment. The campaign check and any resulting pause share a 15-minute window from the start of the investigation. Workers recheck the owner, current permissions and source evidence before keeping results.

Follow the [release and rollback steps](marketing-execution.md#release-and-rollback) before enabling standing permissions or downgrading. Drain old workers before enabling the new controls and drain workers again before rollback.
