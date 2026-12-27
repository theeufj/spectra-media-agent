# Creative Studio images in approved posts

A business owner first approves a ready image in Creative Studio. That approval lets the owner choose the image for a post. Publishing still requires approval of the exact live action, including the destination, copy and selected image.

The preview records the image identifier, dimensions and a digest covering the workspace, assignment, original bytes, approver, approval time and approval version. No provider download link is created at preview time. Removing approval and approving again invalidates an older preview, even within the same second. Changing a favourite does not affect approval.

## Provider delivery

At execution, SiteToSpend verifies the approved image again and creates a signed HTTPS link that expires in ten minutes. The link contains an encrypted claim. A provider can fetch the image more than once within that window. Anyone with the complete link can do the same, so keep it out of public copy, reports, MCP responses and logs.

Each fetch checks the signature, expiry, owner access, Creative Studio assignment, current approval and the original image digest. The endpoint serves only the matching private JPEG, up to 8 MB. It never redirects to storage. A missing original, changed bytes, revoked approval, paused assignment, invalid link or expired link returns an empty 404. There is no fallback to a thumbnail. Revoking approval prevents subsequent downloads through the old link. It cannot recall bytes already obtained by a provider or delete a published post.

## Deployment checks

- Set `APP_URL` to the canonical public HTTPS origin, without a path. The worker and web server must use the same application key, clock, database and private storage.
- Route `GET` and `HEAD` requests for `/agent-post-image.jpg` to Laravel. Forward the full signed query unchanged and exclude the path from static image caching and resizing. Omit its query string from access logs and monitoring.
- Run the migration adding `studio_assets.approval_version` before enabling publishing. If an image changes after preview, obtain a fresh preview and review it before approval. For an unconfirmed provider result, check the destination before considering another post.
