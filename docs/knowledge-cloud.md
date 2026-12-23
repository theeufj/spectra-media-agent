# Read-only cloud documents

An invited owner opens **Business Knowledge → Sync documents**, selects a service and chooses an individual file or page. Search results are private to the connecting owner. A selected document starts as a private draft. Under **Enable for new work**, select the exact agent assignments that may read future edits. **Search by meaning** is a separate choice that sends passages to the configured embedding provider. **Preview agent context** lets the owner check retrieval.

Each business has its own connection per provider. The owner who connected a service can pick, edit and manually sync documents from it. Another owner can remove a source or disconnect the service. Removing a source deletes its local passages and stops future syncs. Disconnecting removes the encrypted credentials and all the service’s linked sources for that business. Neither action changes the upstream file or previous reports. Revoke access in the provider as well to end its permission.

## Configuration

Set the same secrets on the web and worker services in the deployment secret store. Keep the same canonical HTTPS APP_URL, application encryption key, database, queues and shared lock cache. Apply the migration before enabling traffic and restart queue workers on rollout. The existing five-minute agent dispatcher picks up due syncs. No new scheduler process is needed. The UI shows **Setup needed** for providers missing configuration.

### Google Drive

Use a unique service account per business. Never map multiple businesses to the same identity, use domain-wide delegation or give the Viewer project roles or a downloadable key. Enable the Drive, IAM and IAM Credentials APIs. The application uses its runtime Google Application Default Credentials only to mint a [short-lived Viewer access token](https://docs.cloud.google.com/iam/docs/reference/credentials/rest/v1/projects.serviceAccounts/generateAccessToken) scoped to Drive read-only. Grant the runtime principal only the access-token permission on that Viewer. The following commands assume an existing custom role containing only IAM permission (iam.serviceAccounts.getAccessToken).

~~~sh
gcloud iam service-accounts create "$VIEWER_NAME" --project="$PROJECT"
gcloud iam service-accounts add-iam-policy-binding "$VIEWER_NAME@$PROJECT.iam.gserviceaccount.com" \
  --project="$PROJECT" --member="serviceAccount:$RUNTIME_EMAIL" \
  --role="projects/$PROJECT/roles/SiteToSpendDriveViewerToken"
~~~

Merge the business UUID and email into KNOWLEDGE_DRIVE_VIEWERS as a JSON object. Keep all other entries intact. For example,

~~~json
{"019b9ef8-3a01-7256-9189-aba421fc420b":"drive-example@sample-project.iam.gserviceaccount.com"}
~~~

The owner copies the displayed email, shares one document directly as [Viewer](https://developers.google.com/workspace/drive/api/guides/ref-roles), allows downloads and selects **Refresh list**. Folders, shortcuts, editable files and comment access are excluded. The picker lists directly shared documents using the Drive API. Google Docs, Slides and Sheets are exported as PDF. PDF, UTF-8 TXT, Markdown and CSV are read directly. Check exported spreadsheets for print layout and missing columns.

### Microsoft OneDrive

Register a confidential web application separate from the advertising manager. Set the production redirect URI to https://sitetospend.com/auth/knowledge/onedrive/callback and use the exact matching host in each environment. Configure only delegated Microsoft Graph [Files.Read](https://learn.microsoft.com/en-us/graph/api/driveitem-get-content?view=graph-rest-1.0). The authorisation flow uses PKCE and requests offline_access to renew credentials. This covers the user’s drive, so show the disclosure before connecting. No app-only or tenant-wide consent is needed by the code. Tenant policies may require administrator approval.

Set KNOWLEDGE_ONEDRIVE_CLIENT_ID and KNOWLEDGE_ONEDRIVE_CLIENT_SECRET. Rotate the secret before its expiry. Browse files in the signed-in user’s own drive. Microsoft [converts supported Office files](https://learn.microsoft.com/en-us/graph/api/driveitem-get-content-format?view=graph-rest-1.0) to PDF for reading. The connector also accepts PDF, TXT, Markdown and CSV. A pre-authorised download receives no Graph bearer token.

### Notion

In the [developer portal](https://app.notion.com/developers/connections), use a development workspace you own. Create an [OAuth connection](https://developers.notion.com/guides/authorization/overview) named SiteToSpend Business Knowledge. Set only **Read content**. Leave insert, update, comments and user information off. Notion controls these capabilities on the registration itself. The callback is https://sitetospend.com/auth/knowledge/notion/callback. Set KNOWLEDGE_NOTION_CLIENT_ID and KNOWLEDGE_NOTION_CLIENT_SECRET. Each business chooses pages at consent. A parent can grant access to child pages. Choose each page to sync individually. The [Markdown export](https://developers.notion.com/reference/retrieve-page-markdown) must be complete. A truncated export or missing blocks triggers a warning.

## Operation and verification

- Use text documents up to 5 MB with selectable text, up to 500,000 extracted characters and 500 passages. CSV rows and headers must fit within the existing passage limit.
- The queue stores only local identifiers. Sources keep a fingerprint of the extracted text. Private drafts keep metadata without searchable passages. A changed document replaces the old passages transactionally. Unchanged content retains its version. Edits to access require a fresh provider read. An agent replacement requires new consent.
- The worker rechecks owner, business, selection and source version. A confirmed denial removes affected passages. A denied connection refresh suspends all linked sources. A temporary read failure retries in 15 minutes. Search excludes any source that has gone two hours without a successful check.
- Use **Sync now** to verify a changed phrase in the owner’s preview. Confirm an unassigned agent has no match. Remove upstream access and sync again. Verify the source is marked unavailable and the old phrase has disappeared. Restore sharing and choose **Sync now** to retry, or disconnect and reconnect for a fresh account grant.
- The document connectors do not start agent work, authorise publishing or expose raw documents through MCP. Use the existing agent workflows to produce new reports.
