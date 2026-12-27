# Use SiteToSpend in an AI app

A verified owner can connect one invite-only business at a time. The owner selects which agent assignments their MCP client can read. Each connection has its own approval, even when the same person owns two businesses.

## Connect a business

1. Accept your invitation and sign in as a verified business owner. Open **Connect your AI** in the business workspace. Select the app you want to connect.
2. Use OAuth with automatic client registration (DCR) when available. Copy the server URL shown in the wizard. Your organisation may need to allow custom connections.
   - In [ChatGPT Plugins](https://chatgpt.com/plugins), select **+ → Add custom MCP server** and enter the URL. Create and install the plugin. If sign-in hasn’t started, select SiteToSpend in a new chat and ask it to list your agents. See [OpenAI’s instructions](https://developers.openai.com/plugins/deploy/connect-chatgpt).
   - On [Claude’s connectors page](https://claude.ai/customize/connectors), add a custom connector with that URL. Select **OAuth** and **Automatic registration (DCR)**. See [Claude’s setup guide](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).
   - In **VS Code** or **Other apps**, download JSON or use the URL directly. For [VS Code](https://code.visualstudio.com/docs/agents/reference/mcp-configuration), select the Copilot format for the user’s portable MCP configuration, or the editor-managed format for older installations. Merge the entry with existing servers. Other apps must support the selected JSON format and remote Streamable HTTP.
3. On the consent screen, confirm the return address matches your app. Select one business and its agents. Choose **Allow read-only access** for saved reports. You can also enable [Marketing Manager investigations](#ask-the-marketing-manager) and [Creative Studio](#creative-studio) independently. Decline unexpected requests.
4. Return to the wizard and select **I’ve connected my app**. Choose the right approval if there is more than one. Select **Test connection**, then send the suggested prompt in your app.

### Personal tokens

Use **Personal token** only for apps that support a custom bearer credential. Select agents, name the connection and choose 7, 30 or 90 days. Each token is shown once. Keep it in the app’s credential store. Never put it in a chat, URL, repository or shared file. The portable JSON uses an environment variable named SITETOSPEND_MCP_TOKEN. The editor-managed template uses a masked input prompt. Neither download contains the token. For Claude’s API key mode, select the Bearer option and paste only the token.

Tokens default to read-only. Before creating a token, select **Allow Marketing Manager investigations** or **Allow Creative Studio** only if needed. You can select both. Tokens cannot authenticate to the rest of the portal or refresh themselves. To replace a token, revoke it and create a new one. The server stores a digest only.

### Test and revoke

The approving owner can use **Test** next to a connection at any time. The first status response sets a baseline. A new successful, nonempty agent list from that connection advances its counter. Discovery and activity from another connection do not count. If the test times out after 90 seconds, check the selected app, business, agent access and credentials before retrying.

An owner can use **Revoke** under **Approved connections**. Revocation prevents further reads, questions, image requests and refreshes. Ordinary investigation reports already requested can finish. Follow-up workers check for revocation before starting and before saving any results. The app may retain previous results. OAuth approvals last up to 90 days and may require reconnection after 30 days without a refresh. To change the selection, revoke and reconnect. A new hire needs new approval. Pausing an agent preserves its history. Cancelling it removes access to that assignment.

## What a connected app can read

| Tool | Result |
| --- | --- |
| `list_agents` | Business name, shared agents with UUIDs, roles and status, and an optional Marketing Manager brief |
| `get_agent_capabilities` | One selected agent’s role description and report types |
| `get_work_history` | Dates, periods, actions, status, revision flags and work UUIDs. Pass `next_before` as `before` for the next page. The default page size is 10 and the maximum is 50. |
| `get_latest_report` | Latest completed report or draft, even after a failed attempt. A null report means no completed report was found. |
| `get_report` | Completed report for the selected `agent_uuid` and `work_uuid` |

Each agent-specific tool takes the `agent_uuid` returned by `list_agents`. The server determines the business from the approved connection. The same tools serve SEO Auditor, Tag Manager, Conversion Manager, Reporting Analyst, Paid Media Manager, Competitor Analyst and Ad Creative Producer.

Check `work.outdated` before using a report. If a newer report run failed for that assignment, the earlier report keeps its original dates and completed status. Its metadata includes `outdated: true`, `outdated_reason: "newer_run_failed"`, the most recent failed attempt’s `failed_work_uuid` and its UTC `failed_at` time when available. Both report tools and the corresponding history item show the same warning. A successful retry becomes the latest report and the warning stays on older reports. Replaced revisions and reports that need a refresh can also be outdated.

Reports include the title, summary, metrics and findings. New checks can also include `report.next_steps`, with priority, evidence, action, expected benefit, confidence, estimated effort, review status, follow-up date and measured or owner-reported outcomes. Check `report.next_steps_current` before treating a plan as current. The owner manages these steps in SiteToSpend. A change in a metric does not establish causation.

Reports can contain connected tool totals and generated copy informed by business materials. Raw tool credentials, source documents, private recommendations, change plans, file downloads and operator notes stay out of the connector. These five tools cannot start work. No MCP tool can change settings, approve requests, buy ads or publish. Tool reads use the existing report records and do not call an ad network or AI service.

### Marketing Manager briefs

A business owner can select **Share this brief with connected AI apps** when starting an investigation. Once at least one usable report is available, `list_agents` can include `marketing_manager` with progress, participating work UUIDs, findings and ranked priorities. The connection must already include every participating assignment. Missing specialists count toward coverage without revealing their identities. The private goal note and review controls stay in SiteToSpend.

Ask your AI app to “Read the Marketing Manager brief, check which reports are missing, then use the referenced work IDs to explain the top recommendation.” **Stop sharing**, a new portal investigation, stale evidence or lost access removes the brief from future reads. No older brief takes its place. Agent reports remain subject to the connection’s own permissions.

## Creative Studio

1. Once the business website is confirmed and [Creative Studio](agent-work.md#creative-studio) is available, reconnect your OAuth app with `agents:read agents:creative` or create a new personal token. Select **Ad Creative Producer**, tick **Allow Creative Studio** and confirm. Earlier connections keep their permissions. Pausing the producer closes Studio access.
2. Refresh the tool list. Ask “Open Creative Studio and show my latest drafts and feedback without generating anything.” `open_creative_studio` reads up to three assets at a time. Clients that support MCP Apps (MCP-UI) can show interactive previews. Other clients receive text and links to SiteToSpend.
3. Ask for one to three private images or select **Create revision** on a ready image. Each generation attempt uses credits. `create_creative_drafts` takes a prompt, format, count and new `request_id` UUID. Set `parent_uuid` for a revision. Reuse the request ID only to retry the same request. Follow `next_call` with `open_creative_studio` to check progress.
4. **Share for review** or the draft’s `review_url` opens [Creative Review](agent-work.md#creative-review). Sign in as the owner to choose reviewers and confirm. Reopen the draft to read feedback, or pass its UUID in `asset_uuids` to `open_creative_studio`. Each revision stays private until you share it separately.

The app can read private previews and captions across the producer’s Studio library. It receives feedback only for reviews the connecting owner shared. The image provider receives generation instructions and selected references. Stored prompts and reviewer identities are excluded from tool results. The app cannot assign reviewers, approve work or publish.

## Ask the Marketing Manager

Try “Ask the Marketing Manager why conversions are flat despite more traffic. Investigate, cite the supporting reports and tell me what to test first.”

1. Open **Connect your AI**. Connect again if the existing connection is read-only. The OAuth app must request both `agents:read agents:investigate`. If the app only requests read access, use a new personal token with a client that supports bearer credentials.
2. Select the agents the app may use. Tick **Allow Marketing Manager investigations** and approve. This lets the app request work using the agents’ existing permissions. Checks may use provider credits and create creative drafts. Approval decisions stay with the owner in SiteToSpend.
3. Refresh the app’s tool list. In addition to the five reads, it should show `ask_marketing_manager` and `get_marketing_investigation`. The connection test itself only lists agents.

Call `ask_marketing_manager` once with a plain English `question` of up to 500 characters. The server matches it locally to [one of five teams](agent-work.md#marketing-manager). Questions outside these topics may need clarification. The question selects the team. It does not override the agents’ sources, reporting windows, targets or creative brief. For example, the conversion question above checks Conversion Manager, Tag Manager, Reporting Analyst and Paid Media Manager when available.

The response contains an `investigation_uuid`, the focus, status, participating checks, coverage, findings and ranked recommendations. Each current result includes the report identifiers, dates and metrics. Use `get_report` for detail. Separate possible explanations from proven results.

- For `running`, follow `next_call` with `get_marketing_investigation` and the same `investigation_uuid`. The read waits up to three seconds. After six pending reads, give the user the ID so they can resume later.
- For `waiting`, stop polling. The owner can review requests or supply missing data in the workspace. Retrieve the same investigation after approval.
- For `completed`, `partial` or `unavailable`, stop unless `next_call` indicates a pending follow-up. Explain missing evidence and avoid conclusions from failed or stale work. A successful report can have no outstanding actions.

The optional `request_id` is a UUID for reliable retries. Without one, an identical question on this connection reuses its investigation for five minutes. The existing worker also reuses matching open requests or successful checks from the past five minutes. A business can start up to 12 new MCP investigations per rolling hour across its connections. Reads and retries do not count.

The question is encrypted in the workspace and visible to business owners. Avoid including secrets. Only the originating connection can retrieve its investigation by ID. It does not change the owner’s portal brief sharing setting. Other apps can still read individual reports for agents already shared with them.

## Delegate recommendations

Ask your AI app to “Show me the tasks the agents can do from that investigation and give me the owner review link.” Use `get_marketing_investigation` with the same ID. Keep using the app and connection that asked the original question. Existing investigation permissions are sufficient.

1. Open the `owner_review_url` in the response. The owner who authorised the connection signs in to SiteToSpend. The same review is available from Marketing Manager in the business workspace. A link or a chat reply alone cannot authorise work.
2. Read the task descriptions. Choose individual checks and drafts, then select **Approve and assign selected tasks**. The owner approves the plan steps and authorises those specific follow-ups together. An earlier **Approve step** decision alone does not queue a task.
3. Return to the chat and ask “Check the same investigation. What did each agent finish, what evidence did they find and what still needs me?” The app reads the same investigation ID. It can also show the owner review link again. The web review page updates automatically while tasks are queued or running. You can also select **Refresh status**.

The original report status and the follow-up status are separate. For each supported recommendation, `follow_up` describes the proposed work. A submitted task has a `task_uuid`. Follow `next_call` for queued or running tasks. Stop polling when there is no next call. A result may include evidence and a next step even when its status is `needs_input`. For example, an agent can compare tag installation with the published container while still needing a test journey to verify consent. Only the original investigation connection can read these results over MCP.

| Agent | Examples of work available for approval |
| --- | --- |
| Tag Manager | Compare source and rendered scripts, check the connected container and run an existing isolated test journey when configured |
| Conversion Manager | Recheck the approved GA4 funnel and isolate unmatched and repeated confirmations by export row |
| Reporting Analyst | Compare channel and device segments with expanded GA4 access and check advertising coverage |
| Paid Media Manager | Check recent activity by approved advertising account and flag missing days |
| SEO Auditor | Check indexing directives, read page-specific Search Console totals and draft a snippet |
| Competitor Analyst | Compare offer and enquiry signals on the two approved rendered pages |
| Ad Creative Producer | Screen claims against the assigned brief and page, then prepare a controlled headline comparison |

The review only offers tasks with a defined handler. The agents cannot change a site, submit a live enquiry, publish tags, launch ads or change budgets through this flow. Completing a task does not mark the underlying recommendation implemented. Use the existing plan controls to record actual implementation and measure outcomes.

A change to the report, assignment, approval or connection can invalidate the request. The same step on the same report cannot be dispatched twice, including when two questions reused that report. Lost queue deliveries are retried by the scheduled dispatcher. A worker never repeats a running task. Pending tasks expire after 15 minutes. Review access and obtain a fresh report before retrying failed, expired or cancelled work.

## Deployment

- Install dependencies from `composer.lock`, apply the migrations and build the frontend. For creative requests, also check the [Studio worker and storage setup](agent-work.md#creative-studio). Enable the existing agent portal with `AGENT_WORK_ENABLED=true`. Use a canonical HTTPS `APP_URL`, for example `https://sitetospend.com`. Serve the public MCP URL, consent and discovery endpoints on that origin. Forward the Authorization header and the original HTTPS scheme.
- Generate a dedicated Laravel Passport key pair once in a secure environment with `php artisan passport:keys`. Keep the keys stable across replicas and deploys. Store the PEM contents in `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` using the deployment secret manager, or mount the corresponding `storage/oauth-private.key` and `storage/oauth-public.key` files. Keep the same application key on all instances. Refresh cached configuration. Without both keys the portal hides Connect your AI and the server returns 404.
- The connector uses OAuth authorization code with S256 PKCE and returns the issuer in successful and denied callbacks. Public registration accepts up to eight callbacks for one host using HTTPS or HTTP on loopback. The only multi-host exception is the exact four-callback set registered by VS Code. The owner sees the actual return address. URLs with fragments, query parameters, credentials or wildcards are rejected. Passport verifies the registered redirect and permits a variable port for loopback IPs. The server never fetches client metadata URLs. ChatGPT and Claude have explicit callback paths. Other apps appear under their callback hostname.
- Server-to-server clients generally omit Origin. Requests with an Origin header are subject to Laravel MCP’s allowlist in `config/mcp.php`. Browser-only apps also need compatible CORS settings. Keep browser origins restricted.
- The default scope is `agents:read`. The optional `agents:investigate` and `agents:creative` scopes each require a client request and separate owner approval. Existing credentials keep their original permissions. Passport tokens identify a connection UUID. No application API guard accepts them. The registered endpoints are in `routes/ai.php` and the signed-in pages are in `routes/web.php`. No new Google permissions are needed.
- A GET of `/.well-known/oauth-protected-resource/mcp` should identify the canonical `/mcp` resource. Check `/.well-known/oauth-authorization-server` for registration and token endpoints. A POST to `/mcp` without a bearer token should return 401 with a resource metadata challenge. The read tools use Streamable HTTP POST. GET and DELETE on the transport return 405.
- OAuth access tokens last one hour. Refreshes rotate both OAuth tokens. The server checks the owner, business, assignment, expiry and revocation on use. The dashboard records the last access time. Read logs include the connection UUID, tool name, outcome and applicable role. Keep authentication headers, bodies and OAuth query strings out of infrastructure logs.
- Run `php artisan test --filter='AgentMcp|MarketingManager|AgentExpandedAccess|InvestigationQuestion'` against a migrated test database and `npm test -- resources/js/tests/agentConnect resources/js/tests/agentConfigurationDownload`. Verify one real connection in a client after rollout, then revoke it and check that the next read fails.
