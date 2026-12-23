# Read SiteToSpend reports in an AI app

A verified owner can connect one invite-only business at a time. The owner selects which agent assignments their MCP client can read. Each connection has its own approval, even when the same person owns two businesses.

## Connect a business

1. Open the business workspace in SiteToSpend. Select **Connections** and copy the server URL.
2. Add a remote MCP server called **SiteToSpend** in the app. Use OAuth and dynamic client registration (DCR).
   - In [ChatGPT Plugins](https://chatgpt.com/plugins), select **+ → Add custom MCP server** and enter the URL. Review the requested permissions and create the plugin for your own use. See [OpenAI’s instructions](https://developers.openai.com/plugins/deploy/connect-chatgpt).
   - On [Claude’s connectors page](https://claude.ai/customize/connectors), add a custom connector with that URL. Choose **OAuth** and **Automatic registration (DCR)**. On a team, an authorised organisation owner may need to add it first. See [Claude’s setup guide](https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp).
   - Other clients need remote Streamable HTTP, OAuth authorization code with PKCE (S256) and dynamic registration. A model on its own cannot open a connection.
3. Click **Connect** and sign in to SiteToSpend. Confirm that the return address matches your app. Other clients are identified only by the callback host. Decline unexpected requests. Select one business and the agents you want to share. Choose **Allow read-only access**. Choosing **Deny access** issues no grant.
4. Select SiteToSpend in a new chat. Ask “Which agents can you see? Summarise the latest completed conversion and performance reports, give their dates and flag missing or outdated data.”
5. To remove access, open **Connections**, select the approval and confirm **Revoke access**. Revocation prevents new reads and refreshes. The connected app can retain information it has already received.

An approval lasts up to 90 days. After 30 days without refreshing, your app may need you to reconnect. To change the selection, revoke and reconnect. A new hire needs new approval. Pausing an agent preserves its history. Cancelling it removes access to that assignment.

## What a connected app can read

| Tool | Result |
| --- | --- |
| `list_agents` | Business name and the currently shared agents with their UUIDs, roles and status |
| `get_agent_capabilities` | One selected agent’s role description and report types |
| `get_work_history` | Dates, periods, actions, status, revision flags and work UUIDs. Pass `next_before` as `before` for the next page. The default page size is 10 and the maximum is 50. |
| `get_latest_report` | Latest completed report or draft, even after a failed attempt. A null report means no completed report was found. |
| `get_report` | Completed report for the selected `agent_uuid` and `work_uuid` |

Each agent-specific tool takes the `agent_uuid` returned by `list_agents`. The server determines the business from the approved connection. The same tools serve SEO Auditor, Tag Manager, Conversion Manager, Reporting Analyst, Paid Media Manager, Competitor Analyst and Ad Creative Producer.

Reports include the title, summary, metrics and findings. These can contain connected tool totals and generated copy informed by business materials. Raw tool credentials, source documents, private recommendations, change plans, file downloads and operator notes stay out of the connector. There is no action to start work, change settings, approve, spend, generate or publish. Tool reads use the existing report records and do not call an ad network or AI service.

## Deployment

- Install dependencies from `composer.lock`, apply the migration and build the frontend. Enable the existing agent portal with `AGENT_WORK_ENABLED=true`. Use a canonical HTTPS `APP_URL`, for example `https://sitetospend.com`. Serve the public MCP URL, consent and discovery endpoints on that origin. Forward the Authorization header and the original HTTPS scheme.
- Generate a dedicated Laravel Passport key pair once in a secure environment with `php artisan passport:keys`. Keep the keys stable across replicas and deploys. Store the PEM contents in `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` using the deployment secret manager, or mount the corresponding `storage/oauth-private.key` and `storage/oauth-public.key` files. Keep the same application key on all instances. Refresh cached configuration. Without both keys the portal hides Connections and the server returns 404.
- The connector uses OAuth authorization code with S256 PKCE and returns the issuer in successful and denied callbacks. Public registration accepts up to eight callbacks for one host using HTTPS or HTTP on loopback. URLs with fragments, query parameters, credentials or wildcards are rejected. Passport verifies the registered redirect and permits a variable port for loopback IPs. The server never fetches client metadata URLs. ChatGPT and Claude have explicit callback paths. Other apps appear under their callback hostname.
- Server-to-server clients generally omit Origin. Requests with an Origin header are subject to Laravel MCP’s allowlist in `config/mcp.php`. Browser-only apps also need compatible CORS settings. Keep browser origins restricted.
- The only scope is `agents:read`. Passport tokens identify a connection UUID. No application API guard accepts them. The registered endpoints are in `routes/ai.php` and the signed-in pages are in `routes/web.php`. No new Google permissions are needed.
- A GET of `/.well-known/oauth-protected-resource/mcp` should identify the canonical `/mcp` resource. Check `/.well-known/oauth-authorization-server` for registration and token endpoints. A POST to `/mcp` without a bearer token should return 401 with a resource metadata challenge. The read tools use Streamable HTTP POST. GET and DELETE on the transport return 405.
- Access tokens last one hour. Refreshes rotate both tokens. The server checks the owner, business, assignment, expiry and revocation on use. The dashboard records the last access time. Read logs include the connection UUID, tool name, outcome and applicable role. Keep authentication headers, bodies and OAuth query strings out of infrastructure logs.
- Run `php artisan test --filter=AgentMcp` against a migrated test database and `npm test -- resources/js/tests/agentConnections.test.jsx`. Verify one real connection in a client after rollout, then revoke it and check that the next read fails.
