# WordPress page edits

The SEO Auditor can update the title, excerpt or both on **one published WordPress page** after the business owner reviews and approves the exact change. The update is live immediately. It leaves the body, slug, template and publication status untouched. WordPress themes and plugins control whether those fields appear on the website and how search metadata is generated. These edits cannot set a separate SEO plugin’s metadata.

## Operator setup

1. Verify the business owns the exact HTTPS host and confirm the page ID and public permalink in the WordPress editor. Check that the SEO Auditor is active in this business. The connector uses the [WordPress Pages REST endpoint](https://developer.wordpress.org/rest-api/reference/pages/) at the host root. It requires a published page without password protection and a direct connection without redirects. The site must expose an editable excerpt for excerpt changes.
2. Create a dedicated WordPress user with access limited to this page where possible. Issue a unique [WordPress application password](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/) for SiteToSpend. The user’s WordPress permissions determine what this credential can access. The SiteToSpend binding limits the adapter to the selected page.
3. Supply one JSON object on standard input from your private secret store to `php artisan agents:execution-bind <business-uuid> wordpress --confirm-ownership`. Keep credentials out of command arguments, chat, shell history and tracked files. The binding is stored encrypted.

| Key | Required value |
| --- | --- |
| `host` | Exact business hostname, such as `www.example.com`, without scheme, port, path or credentials |
| `page_id` | Positive JSON integer identifying the page |
| `username` | Dedicated WordPress login name |
| `application_password` | Application password created for this integration |

A change to the business host requires a new binding. To disable further updates, run `php artisan agents:execution-bind <business-uuid> wordpress --revoke` and revoke the application password in WordPress. Check the page for any update already in progress.

## Review, verification and recovery

- Enter only the fields to change. The title allows up to 160 characters and the excerpt up to 500. Both require nonempty plain text without HTML, shortcodes or line breaks. Existing rich text or long fields require manual editing to avoid losing formatting.
- Review the page ID, permalink, last modification time and exact before and after values. Approving a recommendation alone does not publish a page edit.
- The worker checks the page again and stops if its identity, visibility, modification time or field values changed. It sends a conditional update with only the approved fields and reads the page back independently. A WordPress server may ignore conditional headers. Avoid concurrent editing between the final check and the update.
- A verified receipt confirms the saved WordPress fields. Check the public page separately, including any cached version. For an unconfirmed result, compare the page and its revision history with the preview before considering another update. The worker will not retry an ambiguous write.
- To undo, open the same page in WordPress, check for later edits and restore only the previous field values shown in the approved preview. An empty excerpt may have been generated automatically by the theme. Save and check the public result.
