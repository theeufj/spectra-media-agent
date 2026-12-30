# SiteToSpend

SiteToSpend is an invite-only workspace for businesses that use AI agents. Staff invite an owner by email and choose the agents to assign. The owner signs in with Google, confirms the business details and shares the tools or documents the agents need.

## Getting started

1. Sign in as a verified full administrator and open **Businesses** at `/admin/agents`.
2. Choose **Invite a business**, enter the owner's Google email and select one or more agents. **Select all** includes all available roles.
3. The owner follows the emailed link using the same verified Google address. Tool access is requested separately from sign-in.
4. Review the assignment and its inputs. Owners can view work, respond to requests, manage shared knowledge and revoke access. Staff can run or pause individual assignments.

Invoicing is handled separately. The portal has no checkout, public registration or campaign launch flow. Owners can grant read-only access to selected agents, work history and reports through **Connect your AI**. Owners can separately allow an app to ask the Marketing Manager to coordinate reports and drafts. Approvals stay in the workspace.

## Product guide

| Area | Documentation |
| --- | --- |
| Public FAQs, guides, glossary, business examples and agent-assisted reviews | [Knowledge hub](docs/knowledge-hub.md) |
| Agent roles, business knowledge, Creative Studio and invitations | [Agent workspaces](docs/agent-work.md) |
| SEO Auditor and Tag Manager | [Site monitoring and approvals](docs/agent-monitoring.md) |
| Reporting Analyst, Conversion Manager, Paid Media Manager and connected data | [Data sources](docs/agent-sources.md) |
| Claude, ChatGPT and other MCP clients | [MCP reports and optional investigations](docs/agent-mcp.md) |
| Release, queue transition and verification | [Deployment](DEPLOYMENT.md) |

## Development

Use PHP 8.5.12 or later in the 8.5 series, Composer, Node 22, PostgreSQL with pgvector and Redis. Start with `.env.example` and configure a local database, storage, mail and Google clients. Use a local mail transport for test invitations.

```sh
composer install
npm ci
php artisan key:generate
php artisan migrate
npm run build
php artisan serve
```

Run `php artisan horizon` and `php artisan schedule:work` separately. The five-minute dispatcher, imports, knowledge indexing and Studio share the `agents` queue. Configure persistent Passport keys for MCP. See the product guide for optional provider settings.

## Verification

Run tests against a separate test database with pgvector. The historical regression tests still exercise reused services. They use `Tests\LegacyTestCase` and a separate frontend fixture outside the public directory. The running product has no environment switch to reopen the old site.

```sh
npm run build
npm run build:fixtures
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=2G
php artisan test
npm run lint
npm test
```

The [former advertising platform](docs/archive/advertising-platform.md) is documented for maintainers working on shared code or historic data. Its user journeys and schedules are retired.
