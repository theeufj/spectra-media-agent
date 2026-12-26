# Read SiteToSpend reports in an AI app

A verified owner can connect one invite-only business at a time. The owner selects which agent assignments their MCP client can read. Each connection has its own approval, even when the same person owns two businesses.

## Connect a business

1. Accept your invitation and sign in as a verified business owner. Open **Connect your AI** in the business workspace. Select the app you want to connect.
2. Use OAuth with automatic client registration (DCR) when available. Copy the server URL shown in the wizard. Your organisation may need to allow custom connections.
   - In [ChatGPT Plugins](https://chatgpt.com/plugins), select **+ → Add custom MCP server** and enter the URL. Create and install the plugin. If sign-in hasn’t started, select SiteToSpend in a new chat and ask it to list your agents. See [OpenAI’s instructions](https://developers.openai.com/plugins/deploy/connect-chatgpt).
   - On [Claude’s connectors page](https://claude.ai/customize/connectors), add a custom connector with that URL. Select **OAuth** and **Automatic registration (DCR)**. See [Claude’s setup guide](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).
   - In **VS Code** or **Other apps**, download JSON or use the URL directly. For [VS Code](https://code.visualstudio.com/docs/agents/reference/mcp-configuration), select the Copilot format for the user’s portable MCP configuration, or the editor-managed format for older installations. Merge the entry with existing servers. Other apps must support the selected JSON format and remote Streamable HTTP.
3. On the consent screen, confirm the return address matches your app. Select one business and its agents and choose **Allow read-only access**. Decline unexpected requests.
4. Return to the wizard and select **I’ve connected my app**. Choose the right approval if there is more than one. Select **Test connection**, then send the suggested prompt in your app.

### Personal tokens

Use **Personal token** only for apps that support a custom bearer credential. Select agents, name the connection and choose 7, 30 or 90 days. Each token is shown once. Keep it in the app’s credential store. Never put it in a chat, URL, repository or shared file. The portable JSON uses an environment variable named SITETOSPEND_MCP_TOKEN. The editor-managed template uses a masked input prompt. Neither download contains the token. For Claude’s API key mode, select the Bearer option and paste only the token.

Tokens have the same read-only access as the selected OAuth grants. They cannot authenticate to the rest of the portal or refresh themselves. To replace a token, revoke it and create a new one. The server stores a digest only.

### Test and revoke

The approving owner can use **Test** next to a connection at any time. The first status response sets a baseline. A new successful, nonempty agent list from that connection advances its counter. Discovery and activity from another connection do not count. If the test times out after 90 seconds, check the selected app, business, agent access and credentials before retrying.

An owner can use **Revoke** under **Approved connections**. Revocation prevents further reads and refreshes. The app may retain previous results. OAuth approvals last up to 90 days and may require reconnection after 30 days without a refresh. To change the selection, revoke and reconnect. A new hire needs new approval. Pausing an agent preserves its history. Cancelling it removes access to that assignment.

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

Reports can contain connected tool totals and generated copy informed by business materials. Raw tool credentials, source documents, private recommendations, change plans, file downloads and operator notes stay out of the connector. There is no action to start work, change settings, approve, spend, generate or publish. Tool reads use the existing report records and do not call an ad network or AI service.

### Marketing Manager briefs

A business owner can select **Share this brief with connected AI apps** when starting an investigation. Once at least one usable report is available, `list_agents` can include `marketing_manager` with progress, participating work UUIDs, findings and ranked priorities. The connection must already include every participating assignment. Missing specialists count toward coverage without revealing their identities. The private goal note and review controls stay in SiteToSpend.

Ask your AI app to “Read the Marketing Manager brief, check which reports are missing, then use the referenced work IDs to explain the top recommendation.” The app cannot start work or approve changes. **Stop sharing**, a new investigation, stale evidence or lost access removes the brief from future reads. No older brief takes its place. Agent reports remain subject to the connection’s own permissions.

## Deployment

- Install dependencies from `composer.lock`, apply the migration and build the frontend. Enable the existing agent portal with `AGENT_WORK_ENABLED=true`. Use a canonical HTTPS `APP_URL`, for example `https://sitetospend.com`. Serve the public MCP URL, consent and discovery endpoints on that origin. Forward the Authorization header and the original HTTPS scheme.
- Generate a dedicated Laravel Passport key pair once in a secure environment with `php artisan passport:keys`. Keep the keys stable across replicas and deploys. Store the PEM contents in `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` using the deployment secret manager, or mount the corresponding `storage/oauth-private.key` and `storage/oauth-public.key` files. Keep the same application key on all instances. Refresh cached configuration. Without both keys the portal hides Connect your AI and the server returns 404.
- The connector uses OAuth authorization code with S256 PKCE and returns the issuer in successful and denied callbacks. Public registration accepts up to eight callbacks for one host using HTTPS or HTTP on loopback. The only multi-host exception is the exact four-callback set registered by VS Code. The owner sees the actual return address. URLs with fragments, query parameters, credentials or wildcards are rejected. Passport verifies the registered redirect and permits a variable port for loopback IPs. The server never fetches client metadata URLs. ChatGPT and Claude have explicit callback paths. Other apps appear under their callback hostname.
- Server-to-server clients generally omit Origin. Requests with an Origin header are subject to Laravel MCP’s allowlist in `config/mcp.php`. Browser-only apps also need compatible CORS settings. Keep browser origins restricted.
- The only scope is `agents:read`. Passport tokens identify a connection UUID. No application API guard accepts them. The registered endpoints are in `routes/ai.php` and the signed-in pages are in `routes/web.php`. No new Google permissions are needed.
- A GET of `/.well-known/oauth-protected-resource/mcp` should identify the canonical `/mcp` resource. Check `/.well-known/oauth-authorization-server` for registration and token endpoints. A POST to `/mcp` without a bearer token should return 401 with a resource metadata challenge. The read tools use Streamable HTTP POST. GET and DELETE on the transport return 405.
- OAuth access tokens last one hour. Refreshes rotate both OAuth tokens. The server checks the owner, business, assignment, expiry and revocation on use. The dashboard records the last access time. Read logs include the connection UUID, tool name, outcome and applicable role. Keep authentication headers, bodies and OAuth query strings out of infrastructure logs.
- Run `php artisan test --filter=AgentMcp` against a migrated test database and `npm test -- resources/js/tests/agentConnect resources/js/tests/agentConfigurationDownload`. Verify one real connection in a client after rollout, then revoke it and check that the next read fails.
