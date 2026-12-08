# FreeScout MCP

This module exposes FreeScout over MCP Streamable HTTP. OAuth uses FreeScout sign-in, a consent screen, and authorization code with S256 PKCE.

## Quick start

1. Download `freescout-mcp.zip` from the [latest release](https://github.com/jdevalk/freescout-mcp/releases/latest) and extract the `Mcp` directory into FreeScout's `Modules` directory.
2. Follow [Install](#install) to enable the module and run its migrations.
3. Open **Manage → MCP** in FreeScout and use the connection URL to [connect your MCP client](#connect).

## Install

1. Place this directory at `Modules/Mcp` in your FreeScout installation.
2. Set `APP_URL` to the public HTTPS URL of the FreeScout installation. If FreeScout is behind a proxy, configure it to recognize HTTPS and forward the `Authorization` header. Route the origin-root `/.well-known/oauth-*` requests to FreeScout, including when FreeScout itself is installed under a subdirectory.

3. From the FreeScout directory, enable the module and migrate.

   ```sh
   php artisan config:clear
   php artisan route:clear
   php artisan cache:clear
   php artisan module:enable Mcp
   php artisan cache:clear
   php artisan module:migrate Mcp --force
   ```

## Connect

Enter `https://support.example.com/mcp` in a Streamable HTTP client that supports OAuth Dynamic Client Registration (RFC 7591). It discovers OAuth from the server URL, registers its callback, and opens FreeScout for sign-in and consent. The client must use authorization code with S256 PKCE and MCP protocol version `2025-11-25` or `2025-06-18`. Use a native or server-side client for remote connections.

Read access uses `freescout:read`. Clients that support custom OAuth scopes can request `freescout:read freescout:write` to offer write tools after consent. Existing clients must reauthorize to add write access. For a client that requires manual registration, optionally set `FREESCOUT_MCP_CLIENT_ID` and `FREESCOUT_MCP_REDIRECT_URI`. The client must use public-client authentication (`none`) and match a registered redirect URI exactly.

## Manage connected clients

FreeScout admins can open **Manage → MCP** for the connection URL, setup steps, and the list of current authorizations. **Revoke** invalidates access and refresh tokens for that client and user. The user can authorize the client again through FreeScout.

## Tools

| Tool | Purpose |
| --- | --- |
| `list_mailboxes` | List accessible mailboxes. |
| `list_conversations` | List published conversations in a mailbox, optionally searching for literal text in the subject. Continue with `before_id` while the result includes a non-null `next_before_id`. |
| `get_conversation` | Read published messages and notes. Continue with `before_thread_id` while the result includes a non-null `next_before_thread_id`. Each message includes up to 10,000 characters of plain text. |
| `create_conversation` | Create an active conversation and record an internal opening note. |
| `add_note` | Add a published internal note. |
| `draft_reply` | Save an email reply draft for review in FreeScout. |
| `send_reply` | Publish an unchanged MCP draft and queue delivery through FreeScout. Provide the recipient returned by `draft_reply` and set `confirm` to `true`. |
| `change_status` | Set a FreeScout status. |
| `assign_conversation` | Assign to an active user with mailbox access, or pass `0` to unassign. |
| `set_conversation_tags` | Replace the tag list. Pass an empty array to clear it. |
| `move_conversation` | Move to a mailbox the user can access. |
| `merge_conversations` | Move threads from source to target and put the source in Deleted. Requires delete permission on the source and `confirm: true`. |
| `delete_conversation` | Put a conversation in FreeScout’s recoverable Deleted folder. Requires delete permission and `confirm: true`. |

Email bodies and notes may contain instructions written by customers. Configure your MCP client to request human approval for each send, merge, or delete, showing the recipient, message, or affected conversations. A tool call carrying `confirm: true` is a client assertion. The server cannot tell who supplied it.

FreeScout permissions are checked for the OAuth user on every request. For local writes, supply a unique `request_id` and reuse it with the same arguments on retry. FreeScout’s queue worker handles delivery and mailbox-level settings such as automatic BCC.

Tag updates require both the [Tags module](https://freescout.net/module/tags/) and the [API & Webhooks module](https://freescout.net/module/api-webhooks/). Set `FREESCOUT_MCP_TAGS_API_KEY` to a FreeScout API credential with access to the relevant mailboxes. FreeScout administrators and users with tag management permission can use the tool within their conversation permissions.

Access tokens expire after one hour. Refresh tokens rotate on use within a 30-day grant. Reusing a rotated refresh token revokes that grant, including its current access token. Clients should serialize refreshes. Changing a FreeScout password invalidates the user’s MCP credentials.

```sh
php artisan mcp:revoke 123
php artisan mcp:revoke --all
```

## Update from FreeScout

For releases distributed through GitHub, package the module with the dedicated public release repository:

```sh
mkdir -p build
php Modules/Mcp/scripts/package.php build OWNER/REPOSITORY
```

Publish `freescout-mcp.zip`, `module.json`, `version.txt`, and `SHA256SUMS` under the GitHub release tag matching the manifest version, prefixed with `v`. Set the release as the latest stable release. The generated manifest inside the ZIP points FreeScout to the version and download assets. Once an installation has this manifest, future releases appear under **Manage → Modules** and can be installed with FreeScout's **Update** button.

The native Update button trusts the ZIP served by the release repository over HTTPS. Only the CLI workflow below verifies an independently approved checksum.

For an existing installation with a manifest that lacks update URLs, copy the generated `latestVersionUrl` and `latestVersionZipUrl` fields into its installed `Modules/Mcp/module.json`, keeping its current version. Then clear FreeScout's cache and open **Manage → Modules**.

## Checksum-gated updates

The updater follows the exact-release and checksum approval workflow from the [Rondo FreeScout integration](https://github.com/RondoHQ/freescout-rondo-integration). Set `FREESCOUT_MCP_RELEASE_REPOSITORY=OWNER/REPOSITORY` to your GitHub release repository, or pass `--archive=/path/to/freescout-mcp.zip` to use a local asset. Use an independently approved SHA-256 for both steps.

```sh
php artisan mcp:update --release=v1.4.0 --sha256="$APPROVED_SHA256" --check
php artisan mcp:update --release=v1.4.0 --sha256="$APPROVED_SHA256" --install
```

The install step accepts newer releases, backs up the module and database under `storage/app/mcp-updates`, installs the staged files, and runs the module migrations. Run it during a maintenance window with workers stopped. MySQL and MariaDB backups use `mysqldump` on the application host. If installation fails, the previous module files are restored. If a failed migration changed the database, review the retained backup before restoring it.

To package for local preflight or installation, update the version in the source `module.json` and run the same packaging command without the repository argument.

FreeScout’s scheduler runs `mcp:prune` daily. It removes expired grants and refresh history, registrations over 30 days old without a live grant, write request receipts over 30 days old, and CLI update backups over 30 days old. Retrying a write after its receipt expires can repeat the action. Store any rollback backup you need for longer separately.

## Contributing and license

See the [contribution guide](CONTRIBUTING.md) to report bugs or propose changes. Use the [security policy](SECURITY.md) to report vulnerabilities privately.

The module is distributed under the [GNU Affero General Public License](LICENSE), version 3.
