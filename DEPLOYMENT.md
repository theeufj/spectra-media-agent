# Deploying SiteToSpend

The Railway production environment runs the web app, a Horizon worker and a scheduler from the same Dockerfile. Keep all three on the same release. The web service runs `sh infrastructure/railway/pre-deploy` before the health check at `/up`. The worker and scheduler use the `worker` and `scheduler` startup arguments.

## Transition from advertising

- Review queued and delayed work before the cutover. Let outstanding agent reports, Studio jobs and knowledge indexing finish. Stop the previous scheduler and retire its workers before resuming agent work. Do not flush shared Redis or replay the old queue on the new workers.
- Horizon supervises the Redis `agents` queue. The retired `default`, `notifications` and `spend-safety` queues are left intact. External producers of agent work must use the new queue.
- Removing the former campaign and billing workflows leaves external advertising campaigns, subscriptions, invoices and webhook configurations unchanged. Review outstanding obligations separately.
- The admin console requires verified full administrator access. The portal no longer enrols or challenges admins for its own second factor. Existing second-factor records are preserved. Check the intended administrator accounts before releasing this change. End any active impersonation sessions by signing out. A stale session cannot approve work or authorise MCP.

## Release checks

1. Review the updated terms and privacy policy, including the switch from subscriptions to manual invoices. Run the checks in the [README](README.md). Deploy the tested commit to all three services. Confirm the release on each service and verify that the database migrations completed.
2. Use a common application key, private file disk, database, Redis cache and queue configuration. Configure mail for invitations. Keep the existing Google clients, Passport key pair and canonical HTTPS app URL to preserve current connections. See [agent setup](docs/agent-work.md) and [MCP](docs/agent-mcp.md).
3. Check `php artisan route:list`, `php artisan schedule:list` and `php artisan horizon:status`. Confirm that `/up` responds, signed-out workspace requests go to sign-in, and public registration, billing and old admin pages return 404.
4. Check a test invitation, owner sign-in, a report and **Connect your AI**. Verify that an unauthenticated MCP call returns 401. Review application and worker logs for exceptions, unexpected job types and failed work.

If a rollback is necessary, coordinate the web app, scheduler and worker together. Restoring the previous image can restart advertising and billing schedules and drain old queues. Inspect those queues before starting previous workers. No database rollback or deletion is needed for this pivot.
