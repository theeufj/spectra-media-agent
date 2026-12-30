<?php

return [
    [
        'what-does-a-marketing-agent-do',
        'agents',
        'What does a marketing agent actually do?',
        'An agent takes on a defined job, such as checking a conversion funnel or drafting a week of social posts. It works from the sources you share and reports back with evidence or a draft.',
        [
            ['A practical example', 'Give the Conversion Manager a lead funnel. Ask which step lost the most visitors, then ask a colleague to test that step on a phone before changing the page.'],
        ],
    ],
    [
        'can-ai-replace-a-marketer',
        'agents',
        'Can AI replace a marketing employee?',
        'Agents can take on repeatable checks, comparisons and drafting. A person still needs to set priorities, approve sensitive changes and judge whether the work helps the business.',
        [
            ['How to assess the workload', 'List the tasks your marketer does each week. Compare the time needed for the same quality of work, including the time someone spends reviewing and correcting drafts.'],
        ],
    ],
    [
        'which-agent-first',
        'agents',
        'Which agent should I start with?',
        'Choose the agent that can help with your most frequent decision. For a drop in search traffic, start with the SEO Auditor. For a fall in enquiries despite steady visits, try the Conversion Manager.',
        [
            ['Where evidence is thin', 'If you cannot tell whether the enquiry form records a submission, ask the Tag Manager to check the setup before treating a data gap as a sales problem.'],
        ],
    ],
    [
        'how-marketing-manager-delegates',
        'agents',
        'How does the Marketing Manager decide who investigates?',
        'The question determines which specialists can help. The Marketing Manager checks their assignments, access and recent work, then brings the available findings together in one brief.',
        [
            ['If a source is missing', 'A conversion investigation can use website, ad and CRM reports. If nobody has connected the CRM, the brief should identify that gap before anyone draws conclusions about lead quality.'],
        ],
    ],
    [
        'work-without-advertising',
        'agents',
        'Can I use SiteToSpend if I don’t run ads?',
        'Yes. A business can start with a website check, content planning or an analysis of enquiries. Assigning an agent does not create an ad account or start a campaign.',
        [
            ['For a service business', 'Start with the public booking page and a count of confirmed appointments. Compare changes in website interest with the appointments your team actually handled.'],
        ],
    ],
    [
        'repeat-investigations',
        'agents',
        'Can the agents run the same investigation every week?',
        'Yes. A verified owner can set a weekly focus, choose a team and preview a monthly or quarterly plan before activating it.',
        [
            ['Choosing a useful time', 'Schedule the investigation after the previous week’s results are available. If the sales team closes its records on Monday afternoon, consider a Tuesday review.'],
        ],
    ],
    [
        'approve-a-recommendation',
        'agents',
        'Does approving a recommendation put it into effect?',
        'Approving a suggested step records your decision. A change to an external account has its own controls, including the destination and the exact action you authorise.',
        [
            ['How to check progress', 'If you agree to fix a duplicate tag, identify who will make the change. Mark the task done after the fix and look for a fresh check confirming the duplicate has gone.'],
        ],
    ],
    [
        'agent-not-running',
        'agents',
        'Why is my assigned agent still waiting to start?',
        'Assignment adds the agent to your workspace. It may still need a confirmed website, a shared source or an approved brief before it can run.',
        [
            ['Where to look', 'Open Connect your data and review the recipients for the source. An account can be connected to the business while remaining private from the agent you just added.'],
        ],
    ],
    [
        'agent-report-fails',
        'agents',
        'What happens if a scheduled report fails?',
        'With recovery enabled, certain temporary read failures can receive one automatic retry. Unresolved issues can go to a nominated administrator for follow-up.',
        [
            ['When a person needs to act', 'An expired connection or a rate limit requires a different response from a brief network outage. Check the reason and the last successful reporting dates before relying on older figures.'],
        ],
    ],
    [
        'two-agents-disagree',
        'agents',
        'What if two agents give me different recommendations?',
        'Compare the question, time period and source behind each recommendation. Two agents can be measuring different stages of the same customer journey.',
        [
            ['A common disagreement', 'Paid Media Manager might see cheaper enquiries while the CRM shows fewer qualified leads. Compare the same set of enquiries with their later outcomes before increasing spend.'],
        ],
    ],

    [
        'what-is-mcp',
        'mcp',
        'What is MCP and why would my business use it?',
        'Model Context Protocol, or MCP, gives a compatible AI app a standard way to ask SiteToSpend for work you’ve chosen to share. You can discuss a report without copying it into a chat.',
        [
            ['A first question to try', 'Ask your AI app to list the agents it can see, open the latest report for one agent and tell you which dates the figures cover.'],
        ],
    ],
    [
        'connect-chatgpt',
        'mcp',
        'Can I ask ChatGPT about my SiteToSpend reports?',
        'Yes, if your ChatGPT workspace allows a compatible MCP connection. Open Connect your AI in SiteToSpend, choose ChatGPT and follow the sign-in instructions.',
        [
            ['Check the connection', 'Select the intended business and agents. Ask ChatGPT to summarise a report, then compare its date and main finding with the original in your workspace.'],
        ],
    ],
    [
        'connect-claude',
        'mcp',
        'Can I use Claude with SiteToSpend?',
        'Yes. Use Connect your AI to find the server address for Claude. Add it as a remote connector, sign in and review the business and agents before granting access.',
        [
            ['If the connector is unavailable', 'Your organisation may limit custom connectors. Ask the workspace administrator whether remote MCP connections and automatic client registration are allowed.'],
        ],
    ],
    [
        'other-ai-apps',
        'mcp',
        'Will any AI app work with the same MCP configuration?',
        'The app needs to support a remote MCP server over Streamable HTTP and a compatible sign-in method. The format for adding a server varies by app.',
        [
            ['What to ask your IT team', 'Check whether the app accepts OAuth or a bearer token, and which configuration format it reads. A desktop app that only launches local programs needs a different setup.'],
        ],
    ],
    [
        'json-config',
        'mcp',
        'Does the downloadable MCP configuration contain my personal token?',
        'No. The portable configuration refers to an environment variable. The editor-managed version asks for the token through a masked prompt.',
        [
            ['What to share with a colleague', 'Share the setup instructions and let each authorised owner create their own connection. Keep the token out of messages, screenshots and shared configuration files.'],
        ],
    ],
    [
        'connection-test-timeout',
        'mcp',
        'Why does Test connection time out even though my AI app found the tools?',
        'The test waits up to 90 seconds for a new request that returns at least one shared agent. Discovering the names of the tools alone does not complete the test.',
        [
            ['How to retry', 'Start the test, then ask the app to list your SiteToSpend agents. If you have several connections, check that the app is using the one you selected in the wizard.'],
        ],
    ],
    [
        'mcp-fresh-data',
        'mcp',
        'Does asking an AI app for my latest report refresh the data?',
        'Reading a report retrieves the latest completed work. It does not fetch fresh figures from the connected advertising, analytics or CRM services.',
        [
            ['When you need an update', 'Check the reporting window and any outdated warning. Use Refresh now for an eligible source or request a new investigation if the owner enabled that option.'],
        ],
    ],
    [
        'investigate-through-chat',
        'mcp',
        'Can I ask the Marketing Manager to investigate from chat?',
        'Yes, if the owner has enabled Marketing Manager investigations for that connection. It can ask the selected agents for relevant checks and return recommendations.',
        [
            ['Try a focused question', 'Ask why website enquiries fell, which funnel step changed and which sources were missing. Request the underlying report dates so your team can verify the answer.'],
        ],
    ],
    [
        'mcp-action-limits',
        'mcp',
        'Can an MCP connection spend money on ads or publish content?',
        'SiteToSpend’s MCP tools cannot approve campaigns, send marketing emails or publish posts. An owner can separately allow investigations and private creative generation.',
        [
            ['One cost to consider', 'Generating images can consume credits even when the drafts stay private. If the only task is reading performance reports, keep the connection read-only.'],
        ],
    ],
    [
        'mcp-creative-preview',
        'mcp',
        'Why do I get a Creative Studio link when I ask for an inline preview?',
        'Inline previews depend on whether your AI app supports MCP Apps. A client without that display capability can still return text and a link to SiteToSpend.',
        [
            ['How to view the work', 'Check that the owner selected the Ad Creative Producer and enabled Creative Studio. Open the private link while signed in to review the image and choose reviewers.'],
        ],
    ],

    [
        'keep-existing-ad-account',
        'advertising',
        'Can I keep my existing ad accounts when I start using SiteToSpend?',
        'Yes. Billing stays with your advertiser. SiteToSpend uses this connection for reports. To limit access at the provider, use a Google Ads Read-only user or a Microsoft Advertising Viewer.',
        [
            ['Before you connect', 'Choose the advertiser that owns the campaigns you want to review. If you can see several accounts, compare the account number and currency with a recent platform report.'],
        ],
    ],
    [
        'google-ads-management',
        'advertising',
        'Can an agent manage my Google Ads campaigns?',
        'Paid Media Manager can review spend and performance. Live changes require a separate verified manager connection, a selected campaign and the relevant permissions.',
        [
            ['What you can authorise', 'For an eligible campaign, review a pause or activation, an average daily budget change or a manual cost-per-click bid. Confirm the account and amount before approving each action.'],
        ],
    ],
    [
        'new-search-campaign',
        'advertising',
        'Will a new Google Search campaign start spending straight away?',
        'No. SiteToSpend creates an approved new Search campaign in a paused state. Activation needs a separate review and approval.',
        [
            ['Before activation', 'Check the location, keywords, ad copy, landing page, billing and schedule in Google Ads. A creation receipt confirms that the campaign exists. Ad review and delivery are separate.'],
        ],
    ],
    [
        'daily-ad-spend',
        'advertising',
        'Can I set a hard daily spending cap on Google Ads?',
        'SiteToSpend checks the configured average daily budget against approved limits. That setting alone cannot guarantee the amount Google will charge on a particular day.',
        [
            ['If a strict limit matters', 'Keep the campaign paused until you have checked the billing controls available for the account. A weekly budget check cannot stop charges in real time.'],
        ],
    ],
    [
        'automatic-campaign-pause',
        'advertising',
        'Can the Marketing Manager pause a campaign automatically?',
        'An owner can allow a weekly check to pause one verified Google Ads campaign if its configured average daily budget exceeds the agreed threshold.',
        [
            ['Which number triggers the check', 'For example, a campaign set to AUD 60 per day would exceed an agreed AUD 50 threshold. If the setting is unchanged but the bill has risen, check actual costs, dates and delivery.'],
        ],
    ],
    [
        'manual-cpc-bids',
        'advertising',
        'Can I change what I bid for a click?',
        'An eligible Google Search ad group using manual cost-per-click bidding can have its default bid changed after approval. The operator must first set a bid limit and identify the ad group.',
        [
            ['Before changing the bid', 'Check which keywords have individual bids and whether any adjustments apply. A change to the default bid alone may have little effect on those keywords.'],
        ],
    ],
    [
        'google-campaign-review',
        'advertising',
        'Why can I see total Google Ads spend but no individual campaigns?',
        'Campaign review is an extra choice for Paid Media Manager on a direct Google Ads connection. Account totals alone do not include that review.',
        [
            ['What the review covers', 'Enable campaign review under Manage tool access. It checks up to five enabled or paused campaigns ranked by cost over seven completed days. Match the figures by rank in Google Ads.'],
        ],
    ],
    [
        'ad-account-no-activity',
        'advertising',
        'Why does my ad report say there was no recorded activity?',
        'The provider returned no daily activity for the dates shown in the report. Check the advertiser and date range. Microsoft may still be processing the most recent day.',
        [
            ['What to check next', 'Look for a future start date, a paused campaign or an outstanding billing issue in the ad platform. A failed import needs a connection check instead.'],
        ],
    ],
    [
        'more-clicks-fewer-sales',
        'advertising',
        'Why are my ads getting more clicks but fewer sales?',
        'A change in traffic quality, a broken form or a delay between enquiry and sale can all produce this pattern. Start by finding the first stage where performance changed.',
        [
            ['A simple comparison', 'Compare clicks, landing page visits, completed forms and confirmed sales over matching periods. If forms held steady but sales fell, investigate lead quality and follow-up time.'],
        ],
    ],
    [
        'compare-ad-networks',
        'advertising',
        'Can I combine the sales reported by Google Ads and Microsoft Advertising?',
        'Keep each platform’s attributed sales separate. Both platforms can claim credit for the same purchase when a buyer has interacted with ads on each network.',
        [
            ['How to compare channels', 'Share expanded reporting for both networks and compare their costs with confirmed orders in the same period. Use a single order record to count each sale once.'],
        ],
    ],

    [
        'find-funnel-drop-off',
        'analytics',
        'How do I find where people leave my website funnel?',
        'Choose an ordered funnel in the expanded Google Analytics settings and review it with Conversion Manager. The report shows how many users progressed through each recorded step.',
        [
            ['For an enquiry form', 'Compare session starts, form starts and submissions. A sudden loss between starts and submissions is a reason to test the form and its tracking on several devices.'],
        ],
    ],
    [
        'choose-ga4-funnel',
        'analytics',
        'Which Google Analytics funnel should I use?',
        'Choose the sequence that reflects your customer journey. SiteToSpend offers lead, shopping and registration funnels for businesses recording the corresponding events.',
        [
            ['When your flow is different', 'If a visitor books directly through an external calendar, a form funnel may miss the booking entirely. Check what the booking tool records before interpreting the results.'],
        ],
    ],
    [
        'key-events-versus-users',
        'analytics',
        'Why are there more key events than people completing my funnel?',
        'A visitor can trigger a key event more than once. The ordered funnel counts active users who completed the steps in sequence within its reporting period.',
        [
            ['A quick diagnostic', 'Submit a test form once and check how often the event fires. A confirmation page reload or two tags listening for the same submission can inflate the count.'],
        ],
    ],
    [
        'crm-versus-analytics',
        'analytics',
        'Why don’t Google Analytics conversions match my CRM figures?',
        'Analytics records website events. A CRM may count unique opportunities or only count sales when a deal closes. These measures can legitimately differ.',
        [
            ['Reconcile one week', 'Compare the event definition, time zone and date used by each system. Check whether one person submitted twice or a deal closed in the following week.'],
        ],
    ],
    [
        'clarity-recordings',
        'analytics',
        'Can the agents watch Microsoft Clarity recordings or read heatmaps?',
        'SiteToSpend reads project summaries from Clarity. Recordings, replay links and heatmaps stay in Clarity for your team to review directly.',
        [
            ['Use the tools together', 'If the report flags repeated clicks, open the relevant page in Clarity and look for a button that appears clickable but gives visitors no feedback.'],
        ],
    ],
    [
        'clarity-freshness',
        'analytics',
        'Why are several agents showing the same Clarity figures?',
        'Agents with permission can reuse a Clarity summary for up to six hours. It covers a rolling 72-hour window and helps reduce repeated calls to the export service.',
        [
            ['If you see a historical count', 'A provider limit can delay a new export. Check when the last summary ended and wait for fresh data before judging whether a recent fix made a difference.'],
        ],
    ],
    [
        'wrong-analytics-property',
        'analytics',
        'Why did my agent flag a website mismatch?',
        'The connected property may cover a different site from the one in your workspace. A mismatch can cause the agent to leave that source out of its analysis.',
        [
            ['How to resolve it', 'Compare the confirmed website with the Analytics web stream or Search Console property. Select the correct resource and rerun the check before using the figures.'],
        ],
    ],
    [
        'traffic-by-channel',
        'analytics',
        'How can I tell which channel is bringing useful traffic?',
        'Compare channel visits and key events with confirmed business outcomes. A channel that brings fewer visitors can still produce more qualified enquiries.',
        [
            ['What to compare', 'Ask Reporting Analyst to compare channel and device trends across two complete weeks. Check your sales records before assuming the highest traffic source is the best investment.'],
        ],
    ],
    [
        'small-sample-funnels',
        'analytics',
        'Is a large percentage change in conversion rate always meaningful?',
        'No. A handful of visitors can produce a dramatic percentage change. Check how many people entered the step and how many completed it.',
        [
            ['Look at the underlying counts', 'One extra submission from ten visitors changes the rate by ten percentage points. Check another comparable period before redesigning the form around that result.'],
        ],
    ],
    [
        'measure-website-change',
        'analytics',
        'How can I tell whether a website edit improved conversions?',
        'For an eligible WordPress landing section, SiteToSpend can compare complete seven-day GA4 funnel reports before and after the change, excluding the launch day.',
        [
            ['What the comparison means', 'The measure covers the site and can also reflect changes in traffic or promotions. A controlled experiment would give stronger evidence about the effect of the edit itself.'],
        ],
    ],

    [
        'who-can-see-my-reports',
        'privacy',
        'Who can see my business reports?',
        'Owners and members of the business can view workspace reports. SiteToSpend administrators can oversee delivery. An AI app can read reports for the agents its connection allows.',
        [
            ['Before sharing a source', 'Consider what a reader could learn from the resulting report. For example, a brief can influence an ad draft even if readers cannot open the original document.'],
        ],
    ],
    [
        'google-login-access',
        'privacy',
        'Does signing in with Google give agents access to all my accounts?',
        'No. Signing in confirms your identity. To share a source, choose the tool, review the requested permissions and save the specific resource and recipients.',
        [
            ['An example selection', 'You might sign in with a Google account that manages several websites. Confirm the Analytics property for this business before selecting the agents that can use it.'],
        ],
    ],
    [
        'read-only-google-ads',
        'privacy',
        'Why does Google ask for broad Ads permissions for reporting?',
        'Google’s Ads permission can cover changes as well as reads. SiteToSpend uses its direct reporting connection to read reports. Live changes use a separate setup.',
        [
            ['How to limit the underlying account', 'Use a Google Ads user with a read-only role on the intended advertiser if you need the provider to restrict what that account can do.'],
        ],
    ],
    [
        'choose-agent-access',
        'privacy',
        'Can I share a source with just one agent?',
        'It depends on the source. Some connections share data with a group of eligible agents. Check the names shown before confirming, especially if you select expanded insights.',
        [
            ['Check the full list', 'If a source lists more recipients than you intend, leave it unshared and ask the team to review the assignments before you proceed.'],
        ],
    ],
    [
        'disconnect-a-source',
        'privacy',
        'What happens when I remove a reporting connection?',
        'Removing a source stops future use of that connection. Completed reports may still contain results collected when the source was available.',
        [
            ['Check both ends', 'Review access in the original service too. If a separate AI app could read an agent’s reports, check its connection and any copies it has retained.'],
        ],
    ],
    [
        'mcp-private-documents',
        'privacy',
        'Can a connected AI app download my internal documents?',
        'The report tools do not provide the original files or tool credentials. They can return summaries, figures and drafts influenced by documents you shared with an agent.',
        [
            ['Before granting report access', 'Read a sample report from that agent. If a rate or internal policy should stay within your team, review the source selection and what appears in existing reports.'],
        ],
    ],
    [
        'anonymous-sales-data',
        'privacy',
        'Do I need to share customer names or emails to match bookings?',
        'No. The daily booking and website feeds use anonymous references to match records. Leave names, emails, phone numbers and advertising click identifiers out of those feeds.',
        [
            ['A useful matching rule', 'Give one booking the same anonymous reference in both systems. Preserve the original letter case so the two entries can be recognised as the same booking.'],
        ],
    ],
    [
        'private-goal-note',
        'privacy',
        'Can my AI app see the private goal note in a Marketing Manager investigation?',
        'No. The private goal note is visible to business owners in SiteToSpend. It stays out of specialist inputs and connected AI apps.',
        [
            ['Where to put context', 'Use the note for an owner’s decision criteria. If an agent needs a specific instruction for a draft, supply it through the approved brief or brand rules.'],
        ],
    ],
    [
        'revoke-ai-access',
        'privacy',
        'How do I stop an AI app reading my reports?',
        'Open Connect your AI, find the app under Approved connections and choose Revoke. This blocks future requests using that approval.',
        [
            ['After revocation', 'An investigation already requested can still finish. Review what the app has kept from earlier conversations and revoke any other connections you no longer use.'],
        ],
    ],
    [
        'semantic-search-privacy',
        'privacy',
        'What changes when I enable Search by meaning for a document?',
        'That option sends passages to the configured embedding provider so agents can find related material even when the wording differs. Keyword search remains an alternative.',
        [
            ['A decision for the document owner', 'Check whether the document is suitable for that provider. If it contains restricted material, leave the option off or prepare a version containing only suitable passages.'],
        ],
    ],

    [
        'hosted-workspace',
        'hosting',
        'Do we need a server to start using SiteToSpend?',
        'No. An invited business can use the hosted workspace in a browser. The owner signs in, confirms the website and chooses which sources to share.',
        [
            ['What your team needs', 'Nominate someone with access to the relevant tools and someone who can check the first report against your records. They can be the same person.'],
        ],
    ],
    [
        'client-hosted-deployment',
        'hosting',
        'Can SiteToSpend run on our own infrastructure?',
        'A deployment in your environment needs a technical assessment and a separate scope of work. The standard invitation opens a hosted workspace.',
        [
            ['What to bring to the discussion', 'Identify your cloud environment, data restrictions, preferred sign-in method and the team responsible for operations. Decide who should retain access after handover.'],
        ],
    ],
    [
        'infrastructure-components',
        'hosting',
        'What infrastructure would our IT team need to run the platform?',
        'The application uses a web service, a background worker and a scheduler. It also needs PostgreSQL, Redis and private storage for files.',
        [
            ['Why the separate services matter', 'The website can load while report processing is offline. Include a queued report and a scheduled check in acceptance testing, alongside the usual sign-in test.'],
        ],
    ],
    [
        'private-network',
        'hosting',
        'Can a privately hosted instance work without internet access?',
        'Cloud integrations still require access to their providers. A network that blocks all external traffic cannot refresh live cloud reports or use external generation services.',
        [
            ['Map the dependencies', 'List each required connection, including sign-in, reporting and content generation. Ask IT to check the permitted destinations and return addresses for your chosen configuration.'],
        ],
    ],
    [
        'client-hosted-updates',
        'hosting',
        'Who handles updates on a client-hosted deployment?',
        'Agree on release ownership before deployment. Your team or a contracted operator needs to test updates, apply database changes and keep the web app and workers on compatible versions.',
        [
            ['A release checklist', 'Test sign-in, permissions and a sample report in a separate environment. Name the person who can pause scheduled work or restore the previous release if a check fails.'],
        ],
    ],
    [
        'backup-and-restore',
        'hosting',
        'What should a recovery plan cover for a client-hosted workspace?',
        'Plan for the database, private files and the keys needed to read protected records. Decide how much recent work the business can afford to lose.',
        [
            ['How to test recovery', 'Restore a copy in an isolated environment with outbound actions disabled. Verify a previous report and its supporting files before allowing any scheduled work.'],
        ],
    ],
    [
        'where-data-lives',
        'hosting',
        'Will hosting the app ourselves keep all data inside our network?',
        'Hosting determines where the application runs. The reporting tools, AI providers and connected chat apps you choose can still process data outside your environment.',
        [
            ['A practical review', 'Trace one draft from its source to the writing service and back to the review screen. Record which systems receive text, attachments or report summaries.'],
        ],
    ],
    [
        'host-our-own-mcp',
        'hosting',
        'Do we need to build our own MCP server to connect our team’s AI app?',
        'For supported SiteToSpend reports, an owner can use the hosted MCP connection. A dedicated server may make sense for access to other internal systems.',
        [
            ['When to discuss a custom build', 'If your team needs a finance database query or a private inventory lookup, define the exact information and allowed actions before estimating the integration.'],
        ],
    ],
    [
        'client-handover',
        'hosting',
        'What should be included in a technical handover?',
        'Agree on the environments, access inventory, deployment instructions, monitoring, data export and training your team needs. Include a plan for removing temporary access.',
        [
            ['A useful acceptance test', 'Have the receiving team deploy a test release, replace a test credential and recover a failed report using the handover notes. Record any steps that still need outside help.'],
        ],
    ],
    [
        'background-monitoring',
        'hosting',
        'How can we tell whether scheduled work is still running?',
        'Check the latest completed work and the expected reporting dates. Operators can also check the dispatcher heartbeat and look for queued or running jobs that have stalled.',
        [
            ['When to investigate', 'If several reports stop arriving together, ask the operator to check the scheduler and worker. If just one source is stale, start with its connection status.'],
        ],
    ],

    [
        'how-to-start-a-pilot',
        'commercial',
        'How do I get started with a SiteToSpend pilot?',
        'Agree on one recurring job, a business owner and a useful result. The SiteToSpend team can then invite the owner and assign the agents needed for that job.',
        [
            ['A practical first job', 'A good starting point is a weekly review of website enquiries. Choose who checks the figures, how soon the review is due and what decision it should help them make.'],
        ],
    ],
    [
        'what-to-prepare-for-onboarding',
        'commercial',
        'What should I have ready for onboarding?',
        'Have the business website, an owner’s Google sign-in and access to the accounts that hold the figures you want to review.',
        [
            ['Before accepting the invitation', 'Check the property names and account numbers with your team. If an outside agency manages your reporting, find out who can authorise access before the first session.'],
        ],
    ],
    [
        'invitation-email',
        'commercial',
        'Why can’t I accept an invitation with another email address?',
        'Each invitation belongs to one verified Google email address. The link works once and expires after seven days.',
        [
            ['When the wrong person received it', 'Ask the SiteToSpend team to reissue the invitation to the person who will own setup. Forwarding the original link to another email address won’t transfer it.'],
        ],
    ],
    [
        'cost-of-pilot',
        'commercial',
        'What does a SiteToSpend pilot cost?',
        'Ask for a quote based on the work you want covered, the systems involved and the amount of setup and support your business needs.',
        [
            ['What to include in a quote', 'List the expected reports, review frequency and any custom data imports. Ask for one-off work, ongoing support and third-party costs to be shown separately so you can compare proposals.'],
        ],
    ],
    [
        'pay-for-advertising',
        'commercial',
        'Do I have to pay for advertising during the pilot?',
        'No. A pilot can use website checks, existing performance data or private drafts. You can assess the work without starting a campaign.',
        [
            ['Budgeting for a later campaign', 'If you want to test paid media later, agree on the advertising budget separately. Confirm who pays the ad platform, who can authorise changes and who checks actual spend.'],
        ],
    ],
    [
        'pilot-baseline',
        'commercial',
        'How do we set a fair baseline for a pilot?',
        'Measure how long your team currently takes to deliver the same work to the same standard, including preparation, checking and corrections.',
        [
            ['Keep the workload comparable', 'If the team normally reviews three channels every Monday, use the same three channels and deadline in the trial. Record unusual one-off tasks separately.'],
        ],
    ],
    [
        'measure-marketing-time-saved',
        'commercial',
        'How do we measure the time agents save?',
        'Weekly review compares the time your team used to spend on agreed work with the time people still spend delivering it. Compare four consecutive eligible weeks.',
        [
            ['Count the time people still spend', 'A weekly report that used to take three hours and now needs 45 minutes of checking saves two hours and 15 minutes. Include any corrections and support before claiming the saving.'],
        ],
    ],
    [
        'pilot-delivery-quality',
        'commercial',
        'Does every report count as work delivered during a pilot?',
        'No. Count each accepted output once. Check that the work was complete, on time and up to your usual standard before confirming the week.',
        [
            ['An example of double counting', 'If three agents help investigate a drop in orders and the team receives one agreed weekly review, count that review once. Include time spent sorting out any failed runs.'],
        ],
    ],
    [
        'pilot-time-and-results',
        'commercial',
        'How do I know if saving time is improving our marketing?',
        'Track delivery time and a business outcome separately. A faster report is useful, but you still need evidence that decisions based on it helped.',
        [
            ['Choose a second measure', 'For a follow-up pilot, compare weekly review time with the share of open deals missing a next activity. Check whether more deals progress before drawing conclusions about sales.'],
        ],
    ],
    [
        'expand-pilot',
        'commercial',
        'When should we expand a pilot to another team?',
        'Expand when the first team can repeat the work, explain the figures and show a worthwhile saving at an acceptable level of quality.',
        [
            ['What to carry into the next trial', 'Agree on the next team’s task, source owner and review process. Establish a fresh baseline for that task so a saving on reporting doesn’t become a blanket claim about all marketing work.'],
        ],
    ],

    [
        'connect-google-tools-together',
        'integrations',
        'Can I connect several Google tools in one sign-in?',
        'Yes. Select the Google tools you want to connect together, sign in and review which property, container or advertiser should supply each set of figures.',
        [
            ['Check each selection', 'Use the account that can access the chosen tools. An agency login may list several clients, so check the website and account identifiers before sharing data with agents.'],
        ],
    ],
    [
        'connect-before-assigning-agents',
        'integrations',
        'Can I connect data before I have an active agent?',
        'Yes. Once you have confirmed the website, you can save reporting connections while agents are paused or before an agent has been assigned.',
        [
            ['When an agent is added', 'Return to Manage tool access and check the agents listed for each source. An assignment by itself doesn’t give the new agent permission to read your saved data.'],
        ],
    ],
    [
        'connect-clarity',
        'integrations',
        'Why does Microsoft Clarity ask for a token?',
        'SiteToSpend reads a project’s summary through the Clarity Data Export API. That connection uses a token issued for the specific project.',
        [
            ['Choosing a project', 'Ask your Clarity project administrator to check the domain and arrange the token. Enter it in the dedicated connection form. Keep it out of shared documents and chat messages.'],
        ],
    ],
    [
        'hubspot-deal-access',
        'integrations',
        'What can an agent read from HubSpot?',
        'A deals-read connection supports reporting on won deals and open pipeline gaps, such as missing owners or next activities. Reports show totals.',
        [
            ['Read the groups carefully', 'A single open deal can be missing both an owner and a next activity. Adding those groups together could overstate how many deals need attention.'],
        ],
    ],
    [
        'hubspot-follow-up',
        'integrations',
        'Can SiteToSpend assign a HubSpot deal or create a follow-up task?',
        'Yes, with a separately configured HubSpot action and owner approval. You can review one open deal and approve an eligible assignment or internal task.',
        [
            ['Check existing automations first', 'A change in HubSpot can trigger your own workflows or notifications. Check those rules before approving. Creating a task in SiteToSpend does not itself send an email to the prospect.'],
        ],
    ],
    [
        'custom-booking-system',
        'integrations',
        'Can I use a booking system that has no built-in connector?',
        'Yes, if your system can send a complete daily feed in the agreed format. Your technical team can share anonymous booking references and totals with SiteToSpend.',
        [
            ['Test one closed day', 'Send a sample day through the authenticated feed and compare its totals with the booking system. Check the business time zone and how cancellations or refunds should appear before automating delivery.'],
        ],
    ],
    [
        'missing-feed-day',
        'integrations',
        'Why is a report incomplete when we had no sales that day?',
        'The daily feed needs an explicit empty record for a day with no activity. A missing day leaves the total unknown.',
        [
            ['Correcting a day', 'Send the complete day again if a late transaction changes it. The latest revision replaces that day’s earlier figures, so sending just the extra sale can remove the rest from the total.'],
        ],
    ],
    [
        'google-drive-file-missing',
        'integrations',
        'Why isn’t a Google Drive file appearing in Business Knowledge?',
        'Share the individual document directly with the Viewer address shown for your business. Allow downloads, then refresh the file list.',
        [
            ['Common reasons a file is missing', 'Folder access and shortcuts don’t qualify. Check the exact Viewer email and role. Files shared with edit or comment access are excluded from the picker.'],
        ],
    ],
    [
        'onedrive-file-selection',
        'integrations',
        'Can I import an Office document from OneDrive?',
        'Yes. Connect the account that holds the document, choose a supported file from your own drive and select the agents that should use it.',
        [
            ['Review the imported copy', 'Supported Office documents are converted to PDF for reading. Check the imported text, especially wide tables and spreadsheets where print settings may leave columns out.'],
        ],
    ],
    [
        'notion-page-selection',
        'integrations',
        'Can we sync just the pages we need from Notion?',
        'Yes. Choose which pages SiteToSpend can read in Notion, then select each page you want to sync into Business Knowledge.',
        [
            ['Check nested pages', 'Granting access to a parent can also grant access to its children. Choose the narrowest suitable page and review any import warning about missing blocks before relying on the text.'],
        ],
    ],

    [
        'article-brief',
        'content',
        'Can SiteToSpend help us write a website article?',
        'Content Marketing Manager uses your confirmed public website to suggest a topic, brief, title, excerpt and opening. You also get a newsletter adaptation and an image brief.',
        [
            ['Before you publish', 'Have someone familiar with the service complete the article, verify any claims and add a real example. Agree on what readers should be able to do after reading it.'],
        ],
    ],
    [
        'share-brand-guidelines',
        'content',
        'How do I give an agent our brand guidelines?',
        'In Business Knowledge, add short instructions as notes and longer guides as searchable documents. Select the agents that may use each source.',
        [
            ['Check what the agent can find', 'Use Preview agent context with a typical task. If a key rule about customer claims is buried in a long document, put it in a short note as well and check for any omitted notes.'],
        ],
    ],
    [
        'supported-knowledge-files',
        'content',
        'What file types can I upload to Business Knowledge?',
        'Upload a PDF with selectable text, a UTF-8 text file, Markdown or CSV. Each upload can be up to 5 MB and contain up to 500,000 extracted characters.',
        [
            ['If a document won’t import', 'Try selecting a sentence in the PDF. A scanned booklet may need text recognition before upload. For a large guide, split the topics into shorter documents that are useful on their own.'],
        ],
    ],
    [
        'keep-brand-documents-current',
        'content',
        'Will the agent pick up changes to our brand guide?',
        'Choose Sync documents for hourly, read-only updates from a connected cloud source. A manual upload keeps the version you supplied until you replace it.',
        [
            ['Check the next draft', 'Confirm the source version in Business Knowledge and run the task again. An updated document can influence new work, while an earlier draft keeps its original wording.'],
        ],
    ],
    [
        'approved-offer-price',
        'content',
        'How do I stop an ad draft using the wrong price?',
        'Add a dated rate in Business Knowledge and share it with Ad Creative Producer. An uploaded price list can provide background, but a price in a draft needs an approved source.',
        [
            ['Preparing a priced brief', 'Put the exact offer name on the first line. Copy the currency, amount to two decimal places and terms from the rate. Resolve any expired or conflicting rates before trying again.'],
        ],
    ],
    [
        'share-creative-for-feedback',
        'content',
        'Can my team review images before they go live?',
        'Yes. The owner can share a finished image and optional caption with selected verified business members in Creative Review. Reviewers can recommend it or request changes.',
        [
            ['How revisions work', 'Describe the requested changes and generate a private revision. The original remains available. Share the new version with the chosen reviewers when it’s ready. Feedback alone never publishes an image.'],
        ],
    ],
    [
        'weekly-social-plan',
        'content',
        'Can I prepare a week of social posts at once?',
        'Yes. Social Media Manager suggests dates and captions. In Content Studio, choose the channels and local time, then save the selected ideas as private drafts.',
        [
            ['Check the calendar', 'Look for clashes with posts planned outside SiteToSpend. Open each calendar entry to tailor the caption and check the image before submitting that version for approval.'],
        ],
    ],
    [
        'supported-social-channels',
        'content',
        'Can I reuse the same post on Instagram, Facebook and Google Business Profile?',
        'Yes. Content Studio prepares a separate draft for each selected destination. You can tailor the wording and approve each version individually.',
        [
            ['Channel requirements', 'Instagram needs a linked professional account and an approved photo. A Facebook Page or Google Business Profile update can use text alone. Check the destination before approval.'],
        ],
    ],
    [
        'scheduled-post-approval',
        'content',
        'Will saving a date in Content Studio publish my post?',
        'No. A dated draft stays private until you preview and approve that individual post for a connected publishing destination.',
        [
            ['At the approval step', 'Check the local time, time zone, account, image and caption. A preview expires after 15 minutes or at the planned publication time, whichever comes first. Review a fresh preview if needed.'],
        ],
    ],
    [
        'mailchimp-email-series',
        'content',
        'Can I send a series of emails through Mailchimp?',
        'A configured Mailchimp series uses existing drafts for a verified audience. The owner reviews and approves each email separately, with at least 24 hours between steps.',
        [
            ['What to check between sends', 'Review bounces, complaints and unsubscribes from the previous send. Keep the audience stable and check the next email in Mailchimp. No timer sends the rest of the series automatically.'],
        ],
    ],

    [
        'seo-audit-checks',
        'seo',
        'What does the SEO Auditor check on my website?',
        'It inspects public pages for issues such as indexing restrictions, missing titles, unclear headings, image descriptions, mobile settings and internal navigation.',
        [
            ['Where to begin', 'Choose a page that helps customers make a decision, such as a service or booking page. Check the findings against what you expect that specific page to do.'],
        ],
    ],
    [
        'seo-audit-without-search-console',
        'seo',
        'Do I need Google Search Console to run an SEO audit?',
        'No. The auditor can check a public website directly. Connecting the matching Search Console property can add evidence about search visibility.',
        [
            ['What each source answers', 'A page check can show that a title is missing today. Search Console can help you see whether the page has received search clicks during the reporting period.'],
        ],
    ],
    [
        'seo-monitor-coverage',
        'seo',
        'Does a homepage audit cover my entire website?',
        'No. A single-page audit describes the page it inspected. For broader monitoring, agree on the website paths to include and check which pages the report reached.',
        [
            ['Choose representative pages', 'Include an important page from each layout, such as a product, a service and an article. A good homepage result can hide a problem shared by every product page.'],
        ],
    ],
    [
        'indexing-restriction',
        'seo',
        'What does an indexing restriction mean in my SEO report?',
        'The auditor found an instruction in the page or its response headers asking search engines to exclude it. Check whether that was intentional.',
        [
            ['When to make a change', 'A thank-you page might deliberately stay out of search. If a public service page has the same restriction, ask the website team to review its settings and recheck the live page.'],
        ],
    ],
    [
        'wrong-canonical-page',
        'seo',
        'Why does the SEO Auditor flag a canonical URL?',
        'A canonical URL indicates the preferred address for a page. A missing or conflicting choice can leave visitors and search engines with competing versions of a page.',
        [
            ['Check the destination', 'If two service pages have different offers but both point to the homepage, check the template. Confirm the intended address for each page before changing the setting.'],
        ],
    ],
    [
        'title-and-heading',
        'seo',
        'Why does the report flag a missing title when my page has a big heading?',
        'The page title and the visible heading are separate. An image or large headline in the page body can leave the document title empty.',
        [
            ['What to ask your website team', 'Check the title field in the page settings. Use a distinctive description of the service and business, then check the main heading is useful to someone reading the page.'],
        ],
    ],
    [
        'structured-data-warning',
        'seo',
        'Do I need to fix every structured data warning?',
        'The auditor flags when it cannot find a recognised JSON-LD type in the page source. Treat this as a prompt to check how the page describes the business to software.',
        [
            ['When it is useful', 'If a page describes a service, ask your website team whether structured details can accurately reflect what visitors see. Avoid adding claims or ratings that the page cannot support.'],
        ],
    ],
    [
        'seo-ticket-priority',
        'seo',
        'How should we prioritise SEO issues across many pages?',
        'For monitored pages, the auditor groups similar issues by website path and considers severity, available search clicks over 28 days and the number of affected pages.',
        [
            ['Add business context', 'Check whether the pages share a template before changing it. A booking page with few clicks can still be commercially important, so review its role alongside the suggested priority.'],
        ],
    ],
    [
        'seo-recheck-still-open',
        'seo',
        'Why is an SEO issue still open after we fixed it?',
        'A grouped issue closes once every affected page passes the relevant check. If a page could not be read, the auditor cannot confirm the fix there.',
        [
            ['What to do next', 'Choose Recheck pages after publishing the change. Look at the remaining addresses and check whether any still use an older template or are temporarily unavailable.'],
        ],
    ],
    [
        'seo-score-and-rankings',
        'seo',
        'Does a higher SEO score mean my rankings will improve?',
        'A higher score means the page met more of the auditor’s technical checks. It cannot guarantee a search position, traffic increase or new enquiries.',
        [
            ['Measure what happened', 'Record when the change went live. Compare later Search Console clicks and relevant website enquiries with a comparable earlier period, allowing for other campaigns or seasonal demand.'],
        ],
    ],
];
