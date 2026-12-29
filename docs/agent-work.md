# Invite-only agent workspaces

Site to Spend staff invite a business by email and choose its agents. The owner confirms the website, selects resources, shares inputs and can remove access. Staff control assignments and individual manual runs. Owners can start a team investigation and approve or decline requests. Team members can read workspace reports and respond to creative reviews assigned to them.

Staff handle invoicing separately. Assigning an agent stores operator-managed access. It creates no Stripe customer, subscription, paid period, ad account, credit or campaign. Ordinary checks produce reports or drafts. Tag changes, [live marketing actions](marketing-execution.md) and [publishing](content-studio.md) have separate approval steps.

Owners can [connect an MCP client](agent-mcp.md) to read selected reports and history. Investigations and private image drafts each require separate permission.

## Pilot delivery

Use the [delivery desk](agent-delivery-operations.md) for assignments, retries, weekly deadlines and the independent worker check. The [source setup guide](source-setup.md) and [CRM or booking feed](agent-sources.md#connect-a-crm-or-booking-system) cover evidence checks. Keep [delivery costs](delivery-costs.md) private. Follow the [approval and recovery guide](approved-changes.md) before updating workers or handling an uncertain provider result.

## Marketing Manager

For recurring work, open **Create a marketing plan**. The owner selects the team and reviews a monthly or quarterly calendar before activating weekly investigations. To let the manager act on recommendations, select **Run selected follow-ups automatically**, choose tasks for each agent and set a limit per investigation. Owners can also specify required and blocked phrases for drafts.

Automatic work is optional. The only live change a plan can make is a separately authorised pause of one verified Google Ads campaign when its configured average daily budget exceeds the owner’s threshold. This weekly check cannot cap actual charges. See [Recurring marketing plans](marketing-plans.md) for permissions, outcomes and scheduling.

After website setup, open **View reports → Marketing Manager** as a verified business owner. Select a question, review the participating agents and press **Start investigation**. A suggestion may come from an open priority or a worsening result. The five questions choose the team. The optional goal note is encrypted, visible to business owners and excluded from specialist inputs and connected AI apps.

| Question | Assignments the manager checks |
| --- | --- |
| What should we work on first? | All assigned specialists, up to ten |
| Why aren’t visitors converting? | Conversion Manager, Tag Manager, Reporting Analyst, Paid Media Manager, CRM & Lifecycle Manager |
| Which channels are bringing results? | Reporting Analyst, Paid Media Manager, Conversion Manager, SEO Auditor, CRM & Lifecycle Manager |
| How can customers find us? | SEO Auditor, Competitor Analyst, Reporting Analyst, Content Marketing Manager |
| Which message should we test? | Ad Creative Producer, Competitor Analyst, Paid Media Manager, Conversion Manager, Social Media Manager, Content Marketing Manager |

For a one-off question, the manager can request a report or draft only from an active assignment set up through the owner’s connected sources. A changed team or scope requires a new preview. Inactive or unavailable specialists can appear as gaps. The three additional roles appear only when assigned and within the connection’s scope. Older investigations retain their original team. Approvals still go through the individual agent. No assignment, permission, schedule, live tag or campaign changes as a result.

Matching work already in progress, awaiting approval or completed successfully in the last five minutes can serve multiple questions. The existing queue runs fresh work. The five most recent investigations show progress and link to the original checks. A failed, expired or incomplete result supplies no joint evidence. A report drops out when access changes, a newer check succeeds or fails, or the check is more than a week old.

The brief uses rules to compare evidence for matching page and date windows. It flags discrepancies and ranks current specialist steps using the owner’s priorities, measured declines and urgency. For example, a missing tag alongside GA4 visits with no key events prompts a tracking check. It does not establish why sales changed. Review a step on the original agent’s plan. The brief reflects the decision on its next refresh.

Brief sharing is optional and off by default. See [reading a brief through MCP](agent-mcp.md#marketing-manager-briefs).

Owners can also [allow an AI app to ask questions](agent-mcp.md#ask-the-marketing-manager). The Marketing Manager uses the same five teams and the same checks, limited to the assignments the owner selected. The workspace identifies these questions with **Asked via MCP** and keeps a shared portal brief accessible even if it falls outside the five most recent investigations.

## Next steps and follow-up

After a successful check, open an agent in the business workspace. **Next steps** appears when there is something to investigate or follow up. A clean report can have no steps. Reports from before this feature keep their original contents. The next successful check can compare against the previous report for the same assignment, scope and target.

- **Make priority** keeps one step at the top of the agent’s list until the owner changes it or closes the step. Each suggestion shows its evidence, confidence, expected benefit, estimated effort and a follow-up date. Low effort means a short review, medium involves investigation and high usually involves running an experiment. High priority suggestions are due in one day and others in a week.
- **Approve step** records the owner's decision. The team makes the change separately and selects **Mark done**. Existing controls for running work and approving a live tag change remain separate. A new creative draft always needs a fresh claim check.
- **Review the result** after another scheduled or manual run. The agent compares its baseline with a later eligible measurement. The owner can confirm an improvement, record no improvement, dismiss a step, or reopen a closed step. A decline takes priority over other routine checks. The agent list shows open and overdue work. Follow-ups happen in the workspace and on existing runs. No reminders are emailed.
- A paused assignment preserves commitments for its first fresh check after resuming. A change to tool access or assignment scope starts a new plan. A failed newer check, revoked access or outdated period blocks further decisions. An earlier period arriving late cannot replace the latest plan.

| Agent | Evidence used when shared | Follow-up |
|---|---|---|
| Conversion Manager | GA4 events and funnel steps, GTM inventory, Clarity friction, provider and website records | Check measurement and retest the affected step. Compare completion, friction or reconciliation counts. |
| Reporting Analyst | Traffic, key events, confirmed sales, channel coverage and attribution | Check discrepancies and compare confirmed outcomes. |
| Ad Creative Producer | Draft inventory and approved aggregate performance signals | Review claims on each draft. A person checks variant-level performance. |
| SEO Auditor | Indexing directives, HTML, search visibility and monitored issues | Recheck affected pages and issue counts. |
| Tag Manager | Public scripts, container inventory and consent checks | Verify event delivery and recheck duplicate installations. |
| Paid Media Manager | Per-account activity, budget pacing, attributed conversions and reporting gaps | Check delivery and attribution before changing spend. |
| Competitor Analyst | Headline, offer, call to action and description on the selected pages | Validate changes and assess a response with the owner. |

### Interpreting outcomes

Measured changes are observations. They do not establish the reason for a change. GA4 and CRM totals need seven complete business days following implementation. Clarity needs a summary collected at least 72 hours after implementation. Reusing a summary leaves its collection time unchanged. Calendar reports require a later period. A missing source, ambiguous metric, partial import or early rerun cannot prove improvement. A saved export, a draft count or an unmeasurable recommendation needs owner assessment.

Plan snapshots and reviews are append-only events on the existing work item. They contain fixed recommendations and aggregate observations. Business Knowledge guidance stays behind its existing owner and citation checks. The plan contains no private notes, raw provider errors or credentials. MCP exposes the report’s read-only `next_steps` when available. Check `report.next_steps_current` and `work.outdated` before acting. A historical result never receives a newer report’s decisions.

## Enable the portal

Apply migrations, build the frontend and configure mail for invitations. Keep the scheduler and a Horizon worker listening on the Redis `agents` queue. See [deployment](../DEPLOYMENT.md) for the queue transition.

The portal defaults to enabled. Each owner uses a valid invitation for the same verified Google address. The portal only lists agent businesses. Public registration and former ad accounts cannot be used to create a new workspace.

Set `AGENT_WORK_ENABLED=false` to pause invitations, assignments, approvals, dispatch and MCP access. Refresh cached configuration and restart workers after changing it. Existing members retain access to saved work. The change does not restore advertising or registration. Pause individual assignments to stop specific work.

## Invite a business

1. Open **Businesses** at `/admin/agents` as a full administrator. Choose **Invite a business**, enter the owner’s Google email and select one or more agents. **Send invitation** creates a separate workspace with advertising disabled. No work starts yet.
2. The owner follows the single-use link within seven days. They sign in with the matching verified Google account. Signing in only requests identity. A different Google account cannot accept the invitation.
3. The owner confirms their public website. The hostname and browser time zone supply defaults. Public site checks can start immediately.
4. The owner can connect read-only sources even with no agents or with all agents paused. They can approve several Google tools together, then select one resource per tool for the business. A provider account with access to that resource may differ from the sign-in account. They can skip tools and return via **Manage tool access**.
5. Ready agents run automatically. Owners review results and respond to any requests in the workspace. Use **Business access** to revoke or resend an outstanding invitation. Sending a new link to the same address in that workspace invalidates the old link. Additional owners can see all existing reports.

### Invite a team member

Once an owner has joined an invite-only business, a full administrator can open **Business access**, select **Team member** and invite a colleague by email. This grants access to **all workspace reports** and [creative reviews](#creative-review) assigned to that person. Team members cannot browse the private Studio library, manage connections or approve work.

### Track client onboarding

A full administrator can choose **Track client** beside an invited business under **Businesses**. Track one workspace per real client. Leave staff and test businesses out. This changes a tracking date only. It sends no invitation, starts no work and grants no access.

The five-client counter shows the current state. A tracked business needs a verified owner, a website and at least one active owner-configured agent with the correct sources, an allowed report action and a usable report under the current configuration. A website can be sufficient for the SEO Auditor or Tag Manager. A newer failure, a missing import, a pause or a withdrawn grant can move a client back into setup. The count relies on saved grants and results. Revocation at the provider becomes visible only when detected. It does not track invoices, payment, contracts or retention. **Stop tracking** removes the business from the counter without changing access.

Owners with pending work can use **For your review** to open agent approvals, available investigation follow-ups, live proposals or calendar drafts in the existing review screens. Opening a link has no approval effect. Counts refresh when opening the workspace.

### Measure time saved

**Weekly review** opens the most recently closed Monday–Sunday week in the business time zone. Owners can submit a review or update it. Full administrators can read the summary from **Businesses**. A current-week draft must be confirmed after the week closes. Corrections create a new revision. Changed report counts, staff minutes, other run counts or a new time zone require a fresh review. The review exposes counts and time by agent, without report bodies or customer documents.

1. Agree the recurring tasks and comparable baseline before the pilot. Keep a record of accepted outputs. Count an output only once, even when several agents worked on it.
2. Log staff minutes against work. Weekly review adds them to the week they were logged, including help with older or failed work. Enter only additional recurring delivery, owner review, corrections and support. Track setup separately.
3. Confirm every due output was accepted at the usual quality and on time, with no critical incident. Each closed week needs a usable report. Partial results, unavailable imports and superseded runs cannot qualify as usable reports.
4. Compare four consecutive eligible weeks. Divide total minutes saved by total baseline minutes. The 80% threshold uses exact totals. It applies only to the reviewed scope. Saving 80% of a full 40-hour job would require at least 32 hours saved per week with comparable responsibilities. Neither report volume nor the owner’s self-assessment alone proves that claim.

For deployment, apply both client tracking and weekly review migrations before enabling the new portal build. Recheck a tracked test invitation, owner setup, a completed report, a paused agent, an owner correction and the read-only administrator view. Stop tracking the test workspace. Keep live publishing, email sends and budget actions off during this verification.

### Connect sources before assigning agents

After confirming the website, open **Connect your data**. Google Analytics, Search Console, Tag Manager, Microsoft Clarity, HubSpot, Google Ads and Microsoft Advertising are available independently of assignments. Briefs, budgets and manual exports still appear only for the agents that use them.

For several Google sources, choose **Choose Google sources**. Select Analytics, Search Console, Tag Manager or Google Ads, review each source’s recipients and select **Continue with Google**. Google Ads appears only when the owner is eligible for direct reporting. Use a Google Ads Read-only user for provider-enforced read access. Choose the property, site, container or advertiser to use, then select **Save selected sources**. If a permission is declined or a list is empty, you can save the other sources. Cancel discards the pending selection.

When you add more sources, select only the new tools. Existing connections and their agents stay unchanged unless you select and save a replacement. You can still connect tools individually, including from different Google accounts. A shared permission at Google can cover skipped or removed tools. SiteToSpend uses only the saved selections.

For ads, choose **Sign in with Google** or **Sign in with Microsoft**. Sign in with an account that can see the advertiser, choose one ad account and review the recipients. Select **Share reports** or, if no agents are listed, **Save connection**. You can also use an existing managed account where available. A direct connection never falls back to the managed account if access expires.

When no eligible agent is listed, the connection is saved to the business with no agent access. Connecting does not resume paused agents or start work. If an agent already had access before being paused, its existing permission stays visible. Assigning or resuming an agent does not grant new access.

The owner who connected the source can review the listed recipients and choose **Share with agents** without entering credentials again. Replacing access removes any previously approved agents omitted from the new list. Removing the source revokes its use and keeps completed reports.

### Add an agent to a business

Open **Businesses**, choose the workspace and select **Assign agent**. Choose the agent to assign it immediately. The owner sees **Connect your data** when they open the workspace. An administrator who also owns that business can choose **Open owner workspace**.

Assignment sends no new invitation, starts no work and grants no access to existing connections. The owner approves the source for the listed agents. Conversion Manager can start with Google Analytics or Microsoft Clarity alone. For a later SEO Auditor or Tag Manager assignment the owner can choose **Use website** to start checks on the confirmed public site.

### What starts each agent

| Agent | First run | Other evidence |
| --- | --- | --- |
| SEO Auditor | Website | Search Console and GA4 totals |
| Tag Manager | Website | Selected live GTM container and GA4 totals |
| Reporting Analyst | GA4, HubSpot, ad performance or business feeds | Other connected totals |
| Conversion Manager | GA4, HubSpot, Microsoft Clarity, business feeds or anonymous event references | Live tag inventory. Sessions alone cannot confirm a conversion. |
| Paid Media Manager | A Google Ads or Microsoft Advertising account, an approved ad cost feed (including managed Meta Ads), or a manual performance export with a budget | Optional daily target for live account pacing, GA4 totals |
| Competitor Analyst | Choose a suggested website or enter a public competitor page | Public page comparison |
| Ad Creative Producer | Image prompt in Creative Studio or approved brief for ad copy | Brand kit, reference image and ad performance context |
| CRM & Lifecycle Manager | HubSpot, a sales feed or a website feed | Open deals without an owner or a recorded next activity. Anonymous feeds can match sales with earlier enquiries. |
| Social Media Manager | Confirm the public website | Approved publishing dates and counts in Content Studio. Drafts cover Facebook, Instagram and Google Business Profile. |
| Content Marketing Manager | Confirm the public website | Website topics, article brief, title, excerpt, opening, newsletter adaptation and image brief. |

### Source access and freshness

Use **Connect your data** to review the selected account, recipients and latest read. The shared reporting registry uses the existing provider logins and encrypted resource permissions. A business can save a connection privately. Assigning another specialist does not grant it the existing connection. Owners must approve changes. Existing MCP clients also require an explicit selection to read new agents.

The latest read can come from the short-lived reporting cache. Its timestamp describes the check, not the date of the underlying activity. A new grant waits for its first read. After eight days without a successful read it shows as overdue. Errors, incomplete data and deferred requests have separate states. Reconnect a failed source or request a new report as appropriate.

**Business feeds** appears when an administrator has provisioned a source. Owners select the exact feeds and agent assignments, or save a private selection. Each selected agent can read the whole selection. Use **Clear selection and access** to withdraw that permission. **Refresh reports** reads the latest saved days. It does not request new data from a custom system. Check how many of the seven closed business days are available. Multiple revisions of one day count once. See [Daily sources and revenue attribution](agent-sources.md#connect-business-feeds-and-attribute-revenue) and [Managed Meta Ads](agent-meta-ads.md).

### Working with the new specialists

- **CRM & Lifecycle Manager** uses the existing read-only HubSpot deal connection. It compares current open deals with the subset missing owners, missing next activities and older enquiries without a next activity. These counts overlap. The older group uses the deal creation date, which does not tell you when the last conversation took place. Only aggregate counts enter reports. The private follow-up template sends no email. An anonymous feed alone cannot identify open HubSpot deals.
- **Social Media Manager** checks the prior week’s publishing counts and proposes dates for the next seven days. These checks cover approved SiteToSpend calendar entries only. The owner can open a suggestion in Content Studio to prepare a private post. Check other calendars, account eligibility and the destination before separate approval.
- **Content Marketing Manager** prepares a brief and starter copy using the confirmed public website. The latest valid report can prefill a WordPress title or excerpt when a destination is already available, and can supply an image brief to Creative Studio when the business has access. The owner still chooses whether to generate an image, save a preview or approve a change. No post or website update occurs when an agent runs.

Existing publishing assignments still apply. Facebook, Instagram and Creative Studio images use Ad Creative Producer. Google Business Profile and WordPress require SEO Auditor. Adding a new planning specialist does not transfer an existing destination or its publishing rights.

### Find onboarding drop-offs with Conversion Manager

The owner who connected Google Analytics can open **Manage tool access → Google Analytics**, select **Include SiteToSpend onboarding for Conversion Manager**, review the recipients and choose **Share with agents**. Use the GA4 property that records the portal events and matches the workspace website. Standard read access is enough. If another funnel is selected, choose **No funnel analysis** before switching. Only the selected Conversion Manager receives this sequence. Uncheck and save to stop future reads. Reconnecting resets the option.

The funnel starts when someone accepts an invitation. It cannot measure unopened invitations.

| Step in order | GA4 event | What to check if fewer users reach it |
| --- | --- | --- |
| Accept invitation | `invitation_accepted` | Consent, event delivery and reporting dates |
| Finish business setup | `business_setup_complete` | Sign-in return, website validation and save errors |
| Connect a source | `source_connected` | Account selection, read permissions and matching properties |
| Open a report | `report_viewed` | Whether the report finished and the owner could find it in Recent activity |

Conversion Manager compares the last seven completed days with the preceding week when available. Each drop percentage uses the users who reached the preceding step. Overall completion uses accepted invitations as the starting step. The recommendation targets the largest gap by user count. GA4 counts consenting active users who completed the steps in order within the reporting window. Late completions, changes of device and consent gaps can look like losses. Fewer than ten users entering the highlighted step warrants extra caution. For counts of individual client workspaces, use [Track client onboarding](#track-client-onboarding).

Use this prompt with an [MCP connection](agent-mcp.md) that can read Conversion Manager reports.

> Use only the latest Conversion Manager report. Show the onboarding dates, users at each step, number and percentage lost at each step, and overall completion. What should we check first? Flag missing data, small samples and any newer failed run.

### Importing data

Connect a source once for the listed assignments. Live checks repeat weekly. **Refresh now** queues a new read for the active, eligible agents with existing permission. Pending, paused and busy agents stay untouched. Approval actions and changes to external systems are excluded. Saved exports alone and creative drafts are one-off.

- Microsoft Clarity uses the project's Data Export API token to read a rolling 72-hour summary. Approved agents can reuse that summary for up to six hours with standard or expanded access. Standard access shows only the session count. Reuse never grants access to another agent or enables expanded insights.
- If Microsoft limits exports, a report may show only the last Clarity session count as historical context, provided the summary is at most 24 hours old. Historical counts cannot establish an outcome. **Refresh now** respects the waiting period. The next eligible run requests fresh data.
- HubSpot imports the count of deals won over the previous seven completed days. GA4 key events and CRM deal counts are separate measures. Individual reconciliation requires anonymous references.
- For HubSpot sign-in, register the canonical HTTPS callback at `/auth/hubspot/callback` and configure `AGENT_HUBSPOT_CLIENT_ID` and `AGENT_HUBSPOT_CLIENT_SECRET` on the portal and workers. Request only `oauth` and `crm.objects.deals.read`. Owners can also connect with a deals-read private app token.
- Ad reporting uses the account selected by the owner. Standard access supports one ad provider. With expanded access on both, agents report Google Ads and Microsoft Advertising separately. They never add attributed sales or compare a single budget with two accounts, even during a partial outage. Live imports take precedence over a saved CSV. An unsuccessful import never silently substitutes an old export.
- On a saved **direct Google Ads** connection, its owner can open **Manage tool access**, select **Include campaign review for Paid Media Manager** and confirm **Share with agents**. The option starts off, is tied to that assignment and resets on reconnection. Uncheck and confirm to stop future reviews. Existing reports remain in work history. This requires no extra Google scope.
- After a successful account import, the review checks up to five currently enabled or paused campaigns ranked by cost over seven completed days in the advertiser’s time zone. It omits campaign names and IDs. Match rank and figures in Google Ads for those dates, allowing for ties and delayed conversions. The agent flags delivery problems and recommends an attribution check when clicks and spend produced no attributed conversions. Approving the check records a task. It cannot change a campaign. A missing or incomplete campaign response leaves the account totals available.
- A successful ad report with no daily rows shows **No recorded activity** for that provider over the last 14 completed days. Other connected totals stay visible. If every connected ad provider returns no rows, Paid Media Manager completes the report without estimating spend, pacing or cost per conversion. If no provider supplies figures and a read fails, the paid media run still fails.
- **Find competitors** reuses SiteToSpend’s rival discovery and website checks. An AI provider receives the public domain, offer and any market listed on the confirmed page. SiteToSpend checks suggested websites for shared offer terms. A match is a lead for the owner to review. The agent starts after the owner chooses a page. This lookup uses neither a search API nor the ads library. **Import from website** previews the public name and description. Edit and approve the brief before drafting. Neither preview changes permissions.

### Expanded read-only insights

In **Manage tool access**, the owner can opt in separately for Analytics, Search Console, Tag Manager, Clarity, HubSpot and each connected ad account. The confirmation lists the currently eligible agents. New or replacement hires require renewed approval. Existing grants keep their original scope. This option does not share briefs, budgets, private documents or files across roles. The role's core inputs still apply. Expanded Clarity or connected ad access can also start Conversion Manager and Reporting Analyst without a file.

- **Analytics** compares the last seven completed days with the previous seven. Optionally select a [GA4 ordered funnel](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1alpha/properties/runFunnelReport) for leads (session start → form start → submission), shopping (view item → add to cart → checkout → purchase) or registration (session start → sign up). Ensure the corresponding events are instrumented. A missing or inconsistent sequence yields a warning. Key events can repeat. Ordered funnels count active users and may span sessions.
- **Clarity** adds project-wide engagement, device mix, scroll depth, click friction and error metrics where available. Its rolling 72-hour window cannot be matched to individual GA4 users. Review heatmaps and recordings in Clarity to test a hypothesis about the step. Microsoft also offers a [separate Clarity MCP server](https://learn.microsoft.com/en-us/clarity/third-party-integrations/clarity-mcp-server) for authorised recording searches. SiteToSpend never imports replay links, recordings or heatmaps.
- Each run checks the grant and its assignment. Agents can reuse other expanded summaries for up to five minutes. Reconnecting creates a new grant. Reports contain totals and recommended tests. Tool credentials and raw responses stay out of reports and creative prompts.
- Existing AI connections can read new reports for already shared agents. Try “Use SiteToSpend’s latest Conversion Manager report. Which step lost the most users, how did it change from the previous week, what data is missing, and what should we test first? Separate evidence from hypotheses.” The report tools read stored results. Use **Refresh now** in the portal for a new run or ask the Marketing Manager through an investigation-enabled connection.

### Business Knowledge

An invited workspace owner can open **Business Knowledge** before connecting any tools. If every agent is paused or unassigned, the owner can still save a disabled source. Edit the source, select the intended agents and enable it when ready. Choose **Sync documents** for hourly, read-only updates from Google Drive, OneDrive or Notion. See [cloud document setup](knowledge-cloud.md) for provider access, supported formats and revocation. Manual uploads remain snapshots. Add a short note for context that should accompany every task, upload a longer guide for search, or add a dated rate. Review the suggested agents before saving. Each grant records the actual assignments. Replacing a hire requires a new grant. **Preview agent context** shows matches and source versions for all seven roles. All seven invited roles check their shared sources on new runs. Saving a source does not launch work or change an earlier report. A preview can include sources that are irrelevant to a particular check.

- Notes stay whole. The resolver prioritises policies and role-specific topics, with a limit of 12 notes and 3,600 characters total. A warning flags omitted notes.
- Upload selectable PDF, UTF-8 TXT, Markdown or CSV up to 5 MB and 500,000 extracted characters. The worker accepts up to 500 passages. A CSV row with its header must fit 1,200 characters. A failed file can be replaced from **Edit**.
- Keyword search uses PostgreSQL. **Search by meaning** is optional per document. It sends passages and task queries to the existing embedding provider. Results combine keywords with matching model and dimension vectors, with up to three 1,200-character excerpts. Text search continues during indexing or provider outages.
- Rates are checked locally. Use the exact offer name on the first line of a priced brief. If rates are shared, include the currency code and two decimal places (for example, `AUD 75.50`) and copy the terms. Conflicting, expired or ambiguous prices block the draft. Uploaded price lists can inform context but cannot approve a price. Always review the resulting claims.
- Only the owner can manage sources. New copy and images use the latest eligible versions. Creative Studio shows citations while those versions remain accessible. Measurement and targets stay outside creative prompts. Images skip structured rates. Keep credentials, personal records and private analytics out of creative sources.

#### How the six report agents use knowledge

Open the latest report in the business workspace. **Recommendations from Business Knowledge** shows the checks that used relevant material, including the source version and section. The agents perform these checks locally. When semantic search is enabled, only fixed role-specific search terms go to the embedding provider for these runs. Page wording, tool responses and observed metrics stay out of these queries. Keyword search can use page terms or tag IDs locally.

| Role | What the report checks |
| --- | --- |
| SEO Auditor | Compares the page title and first H1 with terms in the business profile, services, brand, positioning, audience and policies. The technical score stays independent. |
| Competitor Analyst | Compares terms in the supplied material with the sampled wording on both sites and identifies differences. |
| Tag Manager | Compares documented IDs with scripts in the HTML and recommends checks for consent and event delivery. Finding a script cannot verify that an event fired. |
| Conversion Manager | Uses booking, cancellation and measurement definitions to interpret mismatches. Checks explicit limits on missing and duplicate rows when an export is available. |
| Reporting Analyst | Compares eligible totals with their own targets. Keeps ad conversions, GA4 events and won deals separate. |
| Paid Media Manager | Checks spend against the specified percentage of the weekly budget and flags audience and placement reviews. The approved budget remains the source of truth. |
| CRM & Lifecycle Manager | Uses approved guidance on the offer, sales stages and contact permissions to flag checks for the owner. |
| Social Media Manager and Content Marketing Manager | Check draft wording against approved business references locally. The writer receives public topics. Private guidance stays out of shared reports. |

For numeric comparisons, write a **Goals and targets** note using just the applicable lines below. Replace the whole numbers and keep the percent sign for budget use. Put qualifications in a separate note and leave out any target that cannot be expressed unconditionally.

~~~text
Weekly conversions target: 20
Weekly GA4 key events target: 15
Weekly HubSpot won deals target: 5
Maximum weekly budget used: 90%
Maximum missing website events: 0
Maximum duplicate rows: 0
~~~

Checks require the corresponding metric and an unambiguous, complete note. A document passage cannot set a threshold. The weekly ad checks skip partial, open or historical weeks. Duplicate or missing event limits apply to each supplied export. The daily budget and ad export must use the same currency.

Only verified owners see the private recommendations. Work history keeps encrypted advice and version references without storing the original excerpts. If a source is edited, disabled, removed or no longer shared, the dependent recommendation disappears. Reports for other members, operator views and PDF downloads exclude private advice. Knowledge cannot grant access, publish tags or adjust spend.

Run the database migration with pgvector installed. Web and workers need the same private disk and application key as Creative Studio. `IndexAgentDocument` uses the `agents` queue. It publishes searchable text before embedding batches. Editing a document’s sharing settings preserves unchanged text. Disabling removes the searchable index and keeps the original for reactivation. Deleting removes both. Neither action removes completed work.

### Creative Studio

Invite the business with **Ad Creative Producer** selected. Once a verified owner confirms the website and time zone, **Open Creative Studio** appears in the business workspace. It works before the first copy brief. Pausing or cancelling the assignment closes studio access. No ad account, tool connection or payment setup is required.

- Owners can review suggestions from the confirmed website, save a brand kit and optionally include their logo. Image creation sends the prompt, brand details and selected references to Google. Uploads accept JPEG, PNG and WebP up to 10 MB and 20 megapixels. Each edit creates a separate image.
- **Ad copy** uses the existing brief and producer report. Sharing the brief starts a new draft. Live job status controls the drafting indicator. If a generated description ends prematurely, the producer checks access and can try once more within the original time budget. A second incomplete response fails the draft. Exports include the latest available copy. Favourite and approval flags only organise the private library. They never publish or change ads.
- Generation uses the existing Vertex credentials, the `AI_MODEL_STUDIO_IMAGE` setting in `config/ai.php`, the default Horizon queue and the shared private disk. Keep the same application key and private disk on web and workers. The model for campaign images is independent.
- Each workspace has 100 attempts per calendar month and up to three outstanding images. Each variation, edit or failed generation uses one attempt. Uploads and exports do not count. Workers claim each request once and recheck access before and after generation.
- Look for `Studio image started` and `Studio image ready` in the worker logs. Match on asset ID and inspect `studio_generate` or `studio_refine` in AI costs. After a timeout, check the provider and storage before requesting another generation. Opening the studio marks requests stalled for 15 minutes as failed.

### Creative Review

1. As the owner, select a finished image in **Creative Studio** or [open it from your AI app](agent-mcp.md#creative-studio). Choose **Share for review**, check the preview and optional caption, select verified members of this business and confirm **Share for review** in SiteToSpend.
2. Each selected reviewer opens **Creative Review** in their workspace and chooses **Recommend** or **Request changes**, then **Send feedback**. They can respond once per review. A change request needs a comment. The owner’s Studio-enabled AI connections can read the feedback.
3. After a change request, choose **Create a private revision**, describe the changes and select **Generate private revision**. This uses one image attempt. The original stays intact. Use **Review and share revision** to choose who sees the new version.
4. **Stop sharing this version** removes that review and feedback from both participants’ workspaces and future AI reads. It keeps the Studio image. No review decision publishes content.

### Website checks for connected properties

The owner can review website checks under **Manage tool access**. **Review sources** jumps to the affected connection. Choose **Change property**, select the correct source and run a fresh report. Admins can see the result under **Shared sources** in client onboarding. A matching address confirms the configuration only. It cannot tell you whether a tag fired or a sale occurred.

- **Google Analytics** uses the existing read-only permission to check the selected property’s [web streams](https://developers.google.com/analytics/devguides/config/admin/v1/rest/v1beta/properties.dataStreams/list). The check runs after selection and before agents read totals or funnels, including cached results. The workspace shows the last check without making a provider request on every page view.
- **Search Console** checks the saved [domain or URL prefix](https://support.google.com/webmasters/answer/34592?hl=en) against the workspace URL. Domain properties cover subdomains. URL prefixes also depend on protocol, host, port and path.
- **Mismatch** excludes that source from new reports. Other approved inputs remain usable. When no usable primary data remains, the run flags the problem instead of returning zero activity. A temporary metadata failure does not clear a known mismatch.
- **Multiple data streams** or **Website unconfirmed** means figures describe the property as a whole and could include other websites or app activity. Check the stream settings before attributing results to the workspace site. The Marketing Manager keeps those readings separate from website and CRM comparisons. Account names alone cannot verify the websites used by other providers.

Apply the agent source website checks migration before updating web and worker processes. Existing Analytics connections are checked on their next run. Historical reports retain their original evidence. MCP reports and investigations expose source warnings without disclosing connected hostnames, stream URLs or credentials.

### Provider setup and permissions

- Create [two separate web OAuth clients](https://support.google.com/cloud/answer/15549257?hl=en#agentic-client) in the dedicated agent portal project. Register `https://sitetospend.com/auth/google/callback` on both. Use `AGENT_GOOGLE_LOGIN_CLIENT_ID` and `AGENT_GOOGLE_LOGIN_CLIENT_SECRET` for sign-in and invitation acceptance. Use `AGENT_GOOGLE_CLIENT_ID` and `AGENT_GOOGLE_CLIENT_SECRET` for read-only tool consent and token refresh. Keep the existing platform credentials for advertising, managed Tag Manager and other brands.
- Set all four values together on web and workers. Refresh cached configuration and restart workers. Leaving all four blank preserves the existing OAuth client. Incomplete settings or reused credentials disable portal Google access. After switching clients, sign in with the same verified Google account. Owners must reconnect any previously shared Google tools under **Manage tool access**. Check that the selected resource is current before relying on scheduled reports.
- Enable the [Analytics Admin](https://developers.google.com/analytics/devguides/config/admin/v1/rest/v1beta/accountSummaries/list), [Analytics Data](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/properties/runReport), [Search Console](https://developers.google.com/webmaster-tools/v1/searchanalytics/query) and [Tag Manager](https://developers.google.com/tag-platform/tag-manager/api/reference/rest/v2/accounts.containers.versions/live) APIs. Configure the consent screen for `analytics.readonly`, `webmasters.readonly` and `tagmanager.readonly` under `https://www.googleapis.com/auth/`. Check publishing status, required verification and test-user eligibility before inviting external partners. The app requests only the scopes selected for this round. SiteToSpend accumulates access by workspace because [Google’s automatic incremental authorization](https://developers.google.com/identity/protocols/oauth2/web-server#incrementalAuth) can include other clients in the project. Each scope covers the authorising account. SiteToSpend limits subsequent reads to the selected resource.
- The web service and workers need the same application encryption key and shared persistent cache. Selection tickets expire after ten minutes. Removing a tool deletes its grant, cancels stale work and preserves completed reports. Removing or replacing the final grant for a Google authorization deletes its encrypted token. Owners can also revoke SiteToSpend through their Google account, which can affect multiple grants. Read-only credentials never authorise a write. The existing [managed GTM review](agent-monitoring.md) still requires separate owner approval for each exact change.
- [Microsoft Clarity](https://learn.microsoft.com/en-us/clarity/setup-and-installation/clarity-data-export-api) uses a project admin’s Data Export token. HubSpot uses a dedicated private app token with `crm.objects.deals.read`. The agent retrieves aggregate results only. Disconnect in the workspace to remove local credentials. Rotate or revoke the corresponding token at the provider to invalidate the token itself.

### Direct ad reporting setup

Apply the grouped Google permissions migration before enabling the new web and worker code. Groups with Ads use the Google Ads reporting client and its callback. Enable the other selected reporting APIs and declare their scopes in that same agent project. That client and its eligibility checks apply to all sources approved in that round, even if the owner skips the advertiser during review. If Ads access is disabled, reconnect remaining sources without selecting Ads. Groups without Ads use the dedicated Google tools client and the usual Google callback. Single-tool connections remain valid.

Ad sign-in is optional per provider. Register dedicated web OAuth clients for reporting, separate from SiteToSpend login, Google tools, OneDrive and campaign management. Configure the web service, scheduler and workers together, refresh cached configuration and restart workers. No business needs to join a SiteToSpend manager account.

Direct reporting follows the platform's campaign switch by default. Set `AGENT_GOOGLE_ADS_REPORTING_ENABLED` or `AGENT_MICROSOFT_ADS_REPORTING_ENABLED` to `true` to enable direct reporting even when campaigns are disabled. Set it to `false` to stop new connections and reads from existing direct grants, or leave it unset or `null` to follow the platform switch. These settings leave campaigns and managed accounts unchanged.

During Google verification, set `AGENT_GOOGLE_ADS_TEST_OWNER_ID` to the verified test owner's numeric SiteToSpend user ID on all three services. This limits the new Google Ads sign-in and reporting to that owner. Clear the setting after approval to make the connection available to other invited owners.

| Provider | Web callback | Settings |
| --- | --- | --- |
| Google Ads | `https://sitetospend.com/auth/agents/ads/google_ads/callback` | `AGENT_GOOGLE_ADS_CLIENT_ID`, `AGENT_GOOGLE_ADS_CLIENT_SECRET` |
| Microsoft Advertising | `https://sitetospend.com/auth/agents/ads/microsoft_ads/callback` | `AGENT_MICROSOFT_ADS_CLIENT_ID`, `AGENT_MICROSOFT_ADS_CLIENT_SECRET`, existing `MICROSOFT_ADS_DEVELOPER_TOKEN`, `MICROSOFT_ADS_ENVIRONMENT=production` |

- **Google** — Enable the Google Ads API in the reporting client's project. Check [production reporting access](https://developers.google.com/google-ads/api/docs/api-policy/access-levels) (Explorer or higher), add `https://www.googleapis.com/auth/adwords` to consent and check verification and test-user eligibility. The picker shows active advertisers the user can access directly. It skips manager and test accounts.
- **Microsoft** — Register a web app in Entra that accepts work, school and personal accounts. Use [delegated advertising access](https://learn.microsoft.com/en-us/advertising/guides/authentication-oauth-get-tokens?view=bingads-13) with `https://ads.microsoft.com/msads.manage` and `offline_access`. The provider developer token identifies the app. The owner's sign-in authorises the account reads.
- **Permissions** — Both providers can grant broader rights when the person signing in can edit ads. For provider-enforced read-only access use a [Google Ads Read-only user](https://developers.google.com/google-ads/api/docs/oauth/access-model) or a [Microsoft Advertising Viewer](https://learn.microsoft.com/en-us/advertising/guides/account-hierarchy-permissions?view=bingads-13). SiteToSpend uses the connection only to list accounts and request daily totals for the selected account. Agents never receive credentials.
- **Verify** — Sign in as the invited owner of a business without a linked ad account. Check the account and recipient list before saving. Run Paid Media Manager and compare daily spend, clicks and conversions against the same completed days in the provider. Remove the source and confirm it cannot supply another report. Completed reports remain available. Revoke access at the provider to invalidate the external grant.

### Existing and manually configured workspaces

With **Create a workspace without inviting**, enter the name, website and time zone, assign agents and invite the owner via **Business access**. Existing password invitations continue to work. Existing manual assignments retain their configured inputs, edit controls and schedule. See [connected sources](agent-sources.md) for recurring imports and [site monitoring](agent-monitoring.md) for multi-page checks.

## Existing manual assignments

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

Paste or select a UTF-8 CSV. Performance exports use one total per day across the portfolio, up to 366 rows. Use one currency, no currency symbols and at most two decimal places. The most recent day anchors the report. For a manual assignment, leave the export blank only if this business already has saved campaign data. In an invited workspace with a connected ad account, agents read performance directly from that account.

```csv
date,spend,clicks,conversions
2026-12-01,75.50,52,3
2026-12-02,88.00,63,5
```

Conversion exports contain one row per confirmed provider record or recorded website event, up to 5,000 rows. Use the same case-sensitive anonymous reference on each side. Exclude names, email addresses, phone numbers and other personal data. Staff-entered inputs are saved with the manual assignment and visible to operators. Owner-shared exports are encrypted separately. Reports contain findings and row numbers.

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
php artisan test --filter='Agent(Portal|Schedule|BusinessInvitation|GoogleInvitation|GoogleAccess|GoogleGroup|AdAccess|DirectGoogleAds|DirectMicrosoftAds|ToolOnboarding|SignIn|Operations|OnlyJobs|OnlyScheduledWork|OnboardingRegression|BillingRegression|SeoRegression|Hire|Work|PageReports|SiteMonitor|SeoMonitoring|ManagedTags|AnalysisReports|CreativeReport|SourceLedger|HubSpotImport|HubSpotAccess|Suggestions|AdPerformance)Test|MonitoredTagJourneyTest|ConnectedAgent|SyncAgentPerformance|ManagedAgentWorkTest|SeoAuditorOnboardingTest|AuthorizationCoverageTest'
php artisan test --filter='AgentKnowledgeWorkspaceTest|AgentDocumentTest|BusinessKnowledgeTest|PerformanceTargetsTest|AgentCreativeReportTest|CreativeStudioTest'
npm test -- agentOnboarding agentAssignment verificationContinuation businessKnowledge creativeStudio
```
