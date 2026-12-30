# SiteToSpend knowledge hub

Visitors can browse, filter and search at `/learn`. The hub and its sitemap are public. Signing in and using agents still require an invitation.

| Section | Address | Launch articles |
| --- | --- | ---: |
| FAQs | `/learn/faqs` | 100 |
| How-to guides | `/learn/how-to` | 15 |
| Glossary | `/learn/glossary` | 30 |
| Business use cases | `/learn/use-cases` | 10 |
| Service FAQs | `/learn/service-faqs` | 7 categories with 53 answers |

## Finding articles

From the homepage, open **Knowledge hub**, choose any numbered page and select an article. The Hub links directly to every results page, including in the HTML available before JavaScript loads. Search and topic filters carry over between pages. Page one uses the original list address.

**More on this subject** links to neighbouring articles in the same topic and format. Supporting guides and examples also link back to their service FAQs. **Related reading** suggests other formats using the topic, title and summary. Only published versions can appear. Withdrawing a page removes it from these links.

## Service FAQs

After the first category is published, use **Browse FAQs by service** on the main Hub or FAQs page. The service index covers MCP, paid advertising, bringing marketing in-house, analytics and tracking, SEO and AI search, agentic commerce and business profiles. Each category has one permanent address. Its questions are headings, so a visitor can jump to an answer and share the link. Each published category gets one sitemap entry and one row in article reports.

In **Manage knowledge hub**, search for “Service FAQs” to see these pages. Open a category to review the questions, answers, SEO checks and next review date. Use the same editor for corrections or a new category. Include six to eight distinct questions ending in question marks. The public FAQ schema comes from exactly the same approved answers as the page. Related reading links resolve only to live Hub articles.

The release stages seven private drafts without changing existing articles. After all web instances and workers have updated, use **Review for publication** and **Approve and publish** for each category. Publication enables automatic refresh. If reverting to a release without Service FAQs support, first withdraw the published categories. Rolling back the migration removes only untouched release drafts.

The daily job checks named agent descriptions and queues due reviews using the shared limit of three per day. The SEO Auditor assesses the current page. The Content Marketing Manager uses those findings and the approved copy to propose updated answers, preserving the questions and their order. A failed check leaves the published page in place. Edit the questions manually if they need to change.

An administrator must approve each revision. Check official guidance for regional availability, access, costs and privacy changes and distinguish supported functions from custom projects. The writing agent has no live provider research in this workflow. Give it verified changes in a new brief. Keep internal rates, margin assumptions and customer details out of public answers.

## Publish a new article

1. As a verified full administrator, open **Businesses → Manage knowledge hub** at `/admin/agents/learn`. Impersonation and support accounts cannot use the editor.
2. Choose the section and topic, enter a permanent address such as `check-funnel-results`, and give the Content Marketing Manager a brief. Include the intended reader, verified facts and any limitations. Only enter facts that can go public. Leave out client examples, private data, credentials and links.
3. Select **Generate first draft**. The agent uses the existing writing provider. Select **Refresh status** to check progress. If generation fails, retry with a revised brief or write the draft in the editor. The writer also flags exact copies and summaries that appear cut off at the length limit.
4. Check the answer against the current product. For a guide, test the steps with the permissions the reader is likely to have. For a business example, make it clear that it is illustrative. Open the SEO Auditor findings for local checks of the saved page. A score cannot verify a claim or predict a search position.
5. Save any edits, choose **Review for publication**, compare with the public version if present, then **Approve and publish**. Only the saved version reviewed can go live. A conflicting edit requires a reload. Changes affect the hub only.

## Keep the library current

The editor shows review dates, pending drafts and failures. Use **Review due** to find articles needing attention. After verifying an unchanged page, mark it reviewed for 90 days. Otherwise add updated facts and generate or write a new draft. The live copy remains readable while a revision is pending. To remove an article from the hub and sitemap, resolve any pending draft and select **Withdraw article**. Its last public text becomes a private draft.

Every day at 03:30 in the application scheduler time zone, the maintenance job checks public agent descriptions. The first pass records a baseline for the launch catalogue. When a named agent’s description changes, matching articles become due early. Changes to external software, account requirements and claims outside those descriptions still need editorial checks.

**Automatic refresh** turns on when a new or withdrawn article goes live. Use Maintenance to turn it off for an individual page. Approving a revision of an existing live page preserves that choice. The original launch catalogue keeps its stored settings until an administrator changes them. The job requests up to three private drafts per run, oldest due first. It skips pending and failed generations, existing drafts and withdrawn pages. The worker uses the approved article, relevant role descriptions and SEO suggestions. Each request can incur provider costs. No customer workspaces, Business Knowledge, reports or search queries are provided to the writer.

Cancellation prevents a late response from replacing work and turns off automatic refresh. A request already sent may still be billed. The daily sweep marks a request stuck longer than an hour as failed. Check the writing service and queue before manually retrying. Discarding a revision clears its brief and schedules the next review in 90 days. Nobody needs to approve an automatic change in order to keep an existing article online.

## Release and checks

The normal migration installs the launch content in `resources/learn` once, as published articles. Review those files before the first deployment. Later releases leave stored articles alone. Use the editor to make changes. Rolling back the migration drops the library, so preserve the table when rolling back the application.

The existing scheduler and supervised agents queue handle `MaintainKnowledgeHub` and `DraftLearnArticle`. No new provider credentials or customer permissions are required. The sitemap at `/sitemap.xml` includes public articles and section pages. Search and topic filters are excluded from indexing. With the current analytics consent, public article visits by guests can use canonical paths without queries or question anchors. Session replay stays off the hub. The connected SEO Auditor picks up published categories on its next daily scan. Open **View article results** to see indexing, impressions, clicks, average position and organic landing sessions.

Check `/learn` as a visitor, search for “How do I connect ChatGPT to Google Analytics?”, and open a guide with JavaScript disabled. In a test environment, save a revision, confirm that a guest still sees the earlier version, approve it and verify the updated article. Check withdrawal from the sitemap and confirm that guest access to the editor redirects to sign-in.
