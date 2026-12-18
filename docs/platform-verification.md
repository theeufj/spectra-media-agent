# Reading platform evidence

A provider accepting an API request proves submission. To verify an agent change, open its campaign in the Agent Observatory, then compare the expected and observed state. For changes involving several resources, check every receipt. Some providers expose only a confirmation flag and the matched resource, so the amount of detail varies.

| Evidence | Interpretation |
| --- | --- |
| `platform_decision / blocked` | A guard stopped the operation before submission. Check the reason and active spending limits. |
| `platform_write / rejected` | The writer returned a negative result. Check provider and exception records before trying again. |
| `platform_write / unverified` | The change could not be confirmed. A timeout or stale read can occur after the request has landed. |
| `platform_write / verified` | A provider read matched the requested state for the target resource. This confirms configuration only. |
| `platform_readback` | A separate check of a recommendation. Use its recommendation ID to follow an earlier submission. The check never submits a second write. |
| `creative_comparison` | Test state, including reaching significance, waiting for more data and stopping. A significant result is a suggestion for review. |
| `competitive_outcome` | Seven days before and after a verified competitor recommendation. Both windows require at least 30 clicks and seven days of data. Other changes may also explain the difference. |

## What is covered

- Campaign budget reconciliation compares Google daily budget resources, Meta campaign or ad-set shares, Microsoft campaign budgets and LinkedIn amounts and currency. A matching amount with no submitted change earns no new change receipt. Microsoft budget confirmations do not feed the customer-facing change digest because that integration lacks an independent currency read.
- The recommendation system checks remote amounts, criteria, settings, assets and audiences for its supported actions. It keeps uncertain submissions pending. It also verifies Microsoft ad-group membership, keyword ID, active state, text and match type. A missing network flag is unknown.
- The hourly recommendation verifier inspects pending changes for up to 30 days. During that time, resolve unknown ownership, missing receipts and persistent mismatches by reviewing the exact provider resource. The optimiser blocks another pending recommendation of the same category for that target. A failed analysis remains due at the next scheduled opportunity.
- Competitor recommendations use a separate approval and observation workflow. Its historical `applied` state can mean accepted. Check `verified_at` and the readback before treating a change as confirmed.
- Budget and status repairs on Microsoft and LinkedIn check the target before and after the write. Google Performance Max asset repairs confirm the enabled link for each requested asset and field. Bid adjustments use the platform's confirmed modifier. Policy alerts and requests for human review are excluded from repair counts.
- Google Search term mining reads back each new ad group keyword and campaign exclusion by its returned criterion ID. The account, campaign, parent group where applicable, active state, direction, text and match type must agree. An unconfirmed write stops the batch for review.
- Daily totals count the instrumented write receipts observed that day. A later readback stays visible as a separate event. Sandbox activity, advisory ideas and skipped actions do not earn verified live writes.

## Limits

These receipts cover instrumented paths. Historical jobs, external edits made in advertising consoles and adapters that emit only activity summaries cannot be reconstructed from the new events. A missing receipt means verification is unknown. Check the relevant provider state before replaying a request. User-visible impacts such as impressions, clicks, leads and payments require separate delivery or funnel measurements.
