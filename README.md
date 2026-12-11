<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Local administrator setup

Use the existing local MySQL database and application key. Apply migrations with `php artisan migrate --no-interaction`.

1. Temporarily set `ADMIN_SEED_NAME`, `ADMIN_SEED_EMAIL`, and `ADMIN_SEED_PASSWORD` in your private `.env`. Use a unique password with at least 16 characters, no more than 72 bytes, and uppercase and lowercase letters, a number, and a symbol.
2. If Laravel's configuration is cached, run `php artisan config:clear --no-interaction`. Leave configuration caching off while the provisioning password is present.
3. Run `php artisan db:seed --class=AdminSeeder --no-interaction`. Remove the three temporary values afterward.
4. Run `npm run build` and `php artisan serve --no-interaction`, then sign in at `/login`. The dashboard opens after a direct sign-in and links to the UI preview in the local environment.

An authorized operator can use the same protected CLI procedure with a different email address to provision an additional administrator. Each run provisions at most one administrator. Rerunning for an existing email preserves that account's password and active status. Existing accounts are disabled by default when the `is_active` migration is applied.

## Phase 1.2 private connector status

| Gate | Status and evidence |
| --- | --- |
| Passport schema and signing keys | Passed locally. `php -d extension=sodium artisan migrate --no-interaction` applied the Passport authorization code, access token, refresh token, client, and device code migrations to development MySQL. `php -d extension=sodium artisan passport:keys --no-interaction` generated keys in ignored local storage. |
| OAuth and MCP | Passed locally. `php -d extension=sodium artisan test --compact` passed 28 tests and 208 assertions. The MCP wire tests covered discovery, login and consent, S256 exchange, client and resource binding, scope challenges, refresh rotation, revocation, expiry, inactive accounts, independent administrator identities, tool calls, and the HTML resource. |
| Embedded proof of concept | Passed locally. `npm run typecheck` and `npm run build` passed. Headless Chrome displayed the built React widget in a sandboxed iframe and verified the button's MCP tool round-trip against a simulated host. |
| Manual deployment | Confirmed by the developer at `https://mailconnect.zaksys.com/mcp`. |
| Private ChatGPT Business connection | Passed per developer confirmation. The target workspace verified the Phase 1.2 OAuth and embedded-widget checkpoint. |

The connector uses Laravel MCP 1.3 and Passport 13.13. Set `APP_URL` to the canonical origin and use a provisioned Passport client ID in `MCP_OAUTH_CLIENT_ID`. Register the exact callback URI provided by ChatGPT for the private connection. Passport reads keys from local storage or from `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. PHP needs OpenSSL and Sodium. Access tokens expire after 15 minutes. Rotating refresh tokens expire after 30 days. An authorized operator can revoke one administrator's grants with `php artisan mcp:revoke <admin-id> --no-interaction`.

## Phase 1.4 administration UI status

The dashboard's local preview and the MCP resource use the same React interface. Both use the Phase 1.3 inventory and settings tables. Phase 1.4 adds no migrations, dependencies, or environment variables. From the project root, `npm run build` builds the web assets and the dedicated MCP bundle.

| Gate | Status and evidence |
| --- | --- |
| Backend and OAuth wire tests | Passed. `php -d extension=sodium artisan test --compact` ran 55 tests with 488 assertions, including active-admin, local-only and CSRF restrictions, shared settings, audit attribution, mocked discovery, and protected resource delivery. |
| Build and style checks | Passed. `npm run typecheck`, `npm run build`, and `vendor/bin/pint --dirty --format agent` completed successfully. |
| Local browser preview | Passed in headless Chrome at 375 px in light and dark mode with labeled fixtures and isolated MySQL. Checked sorting, combined search and filtering, empty states, refresh and outage, approval impact and cancellation, rollback on a rejected save, notification address validation/save/clear, and persistence after reload. Two independent sessions saw the shared settings, and the MySQL audit log identified each writer. |
| Sandboxed widget | Passed in headless Chrome with a simulated MCP host. The built resource initialized, applied host dark mode, loaded inventory, handled a simulated host cancellation, and saved an approval after confirmation from the server stub. |
| Manual deployment and actual ChatGPT Business host | Pending developer update. Real-host rendering, OAuth, confirmations, persistence across chats, and live Mailcow GET discovery remain to be verified. |

## Phase 2.1 mailbox authorization status

Existing mailbox selections carry forward as pending authorization. In administration settings, authorize each mailbox under an enabled domain and confirm that its Mailcow **App Passwords** permission is enabled. A mailbox connects after Mailcow reports an active IMAP-only credential and TLS authentication succeeds on port 993. Domain disable blocks access immediately, preserves individual selections, and attempts to revoke owned credentials within a bounded request. Retry any pending revocations from the domain or mailbox. Domain re-enable can reconnect up to two explicitly selected retained approvals per request.

Apply the new migration with `php artisan migrate --no-interaction` and build the embedded UI with `npm run build`. Continue using the existing `APP_KEY`, HTTPS `MAILCOW_API_URL`, and server-side read-write `MAILCOW_API_KEY`. The IMAP hostname comes from the API URL. The credential lock uses the existing database cache lock table. Refresh the Mailcow inventory before approving access. The Phase 2.1 widget shows **Connected mailboxes**. If ChatGPT still shows **Effective approvals**, refresh the connector's tools and open administration settings in a new chat. Reconnect the connector if it still serves the old widget.

| Gate | Status and evidence |
| --- | --- |
| Deployed Mailcow contract | Passed read-only. The authenticated version endpoint reported `2026-07b` and the password policy reported a 16-character minimum. The deployed Swagger spec and release source confirm create, mailbox-scoped lookup and delete. The connector uses 48-character generated passwords. [Instance API specification](https://mail.zaksys.com/api/openapi.yaml) · [Mailcow 2026-07b app-password code](https://github.com/mailcow/mailcow-dockerized/blob/2026-07b/data/web/inc/functions.app_passwd.inc.php) |
| Mailcow mailbox permissions | Pending for the designated live test inboxes. This release's admin API exposes no read endpoint for the mailbox user's `app_passwds` ACL, so the authenticated operator confirms it in the settings dialog before authorizing access. The connector leaves Mailcow ACLs untouched. |
| Credential lifecycle and regressions | `php artisan test --compact` passed 69 tests and 838 assertions after the widget update. The focused mailbox credential suite passed 14 tests and 328 assertions using isolated SQLite, fake Mailcow HTTP and fake IMAP. Coverage includes permission gates, stale requests, overlapping operations, TLS, ownership, timeouts, encryption, redaction and recovery after a database write failure. |
| Embedded app build | Passed locally with `npm run typecheck` and `npm run build`. The developer confirmed mailbox access changes also work in the ChatGPT workspace. |
| Local preview against live Mailcow | Developer confirmed mailbox authorization, enable, disable and clearing the stored credential on disable. |
| ChatGPT live acceptance | Developer confirmed mailbox authorization and disable in the workspace chat. The app-password entry appeared in live Mailcow after authorization and disappeared automatically after disable. Cross-domain isolation and selective reconnection remain pending. |
| Phase 2.5 feasibility | Deferred at the developer's direction. |

Confirm permission for live app-password writes before testing with two designated mailboxes A and B in separate domains and an unapproved mailbox C.

- Authorize A and B independently in ChatGPT. Confirm each has one active connector IMAP-only record in Mailcow using its name or ID. Retry A and confirm the record count stays the same. Confirm C remains off.
- Disable A and check that only its connector credential is removed while B remains connected. Disable B's domain and confirm immediate denial, retained individual approval and connector credential removal. Re-enable the domain with B selected and confirm C stays off.
- Confirm that a failed operation gives a blocked or pending status and a safe retry. An ambiguous create stays blocked when Mailcow cannot identify the original attempt. A retry checks the existing ownership marker before making any further change. Use Mailcow to investigate missing, renamed, or unverifiable records.
- Reopen settings in a new chat and verify state and host confirmation prompts. Verify ordinary mailbox login and mail delivery.

## Phase 2.2 interactive sending status

Authorize SMTP separately in the mailbox’s administration settings. The connector provisions a second app password restricted to SMTP and verifies authentication over required STARTTLS on port 587 by default. Disabling SMTP revokes that credential. Disabling the mailbox or its domain revokes both connector credentials. The Mailcow API URL supplies the hostname for SMTP certificate verification. [Mailcow client configuration](https://docs.mailcow.email/client/client-manual/#email)

Run `php artisan migrate --no-interaction` and `npm run build` for the manual update. Refresh the MCP connector’s tools and action permissions. `MAILCOW_SENDING_PAUSED` defaults to `true`. Set it to `false` when ready for controlled manual tests. `MAILCOW_SMTP_PORT` defaults to `587` and accepts a STARTTLS submission port. The hourly caps default to 10 submissions per mailbox and 40 across the application, configurable with `MAILCOW_MAILBOX_HOURLY_SEND_LIMIT` and `MAILCOW_GLOBAL_HOURLY_SEND_LIMIT`. Each message can have up to five explicit recipients.

ChatGPT prepares the exact sender, recipients, subject, and plain-text body. The user selects **Confirm and send** in the preview and completes any ChatGPT write prompt. The app receives a short-lived confirmation value in widget-only metadata. The server checks that value, the authenticated administrator, the saved payload, and current mailbox authorization before submitting. ChatGPT does not provide the backend with an independently verifiable signature for the click or approval. Keep host write prompts enabled. [MCP tool result metadata](https://developers.openai.com/plugins/build/mcp-server#return-useful-results-without-ui)

Drafts expire after ten minutes. A new preview supersedes the administrator’s previous unsent preview. Claimed, superseded, and expired drafts have their encrypted payload removed. Canceling in the widget sends nothing, and its unclaimed draft expires normally. Subsequent preparation and confirmation requests clear expired drafts and activity older than 30 days. Use `php artisan mailcow:purge-email-drafts --no-interaction` for cleanup on demand.

Mailcow’s acceptance means it queued the message for delivery. Verify arrival in the controlled recipient inbox. An uncertain result keeps its correlation ID and cannot be submitted again. Check delivery before preparing a replacement. The connector uses SMTP submission and creates no IMAP Sent copy.

| Gate | Status and evidence |
| --- | --- |
| Automated coverage | `php artisan test --compact` passed 87 tests and 1,098 assertions. Tests use isolated SQLite, fake Mailcow responses, and scripted SMTP exchanges. Typecheck, production build, Pint, and a MySQL migration dry run passed. A headless browser test with a simulated MCP host verified cancellation, missing confirmation metadata, and a single submission from the reviewed preview. |
| Manual ChatGPT and live SMTP | Pending developer update and controlled test addresses. Verify host prompts, exact previews, and delivery from the two test domains. |

For live acceptance, use designated mailboxes A and B on different domains, a disabled mailbox C, and a controlled recipient R. Verify a confirmed email from each authorized mailbox and inspect its received From header. Confirm that C and a spoofed address are rejected. Prepare from A, disable A, and check that confirmation is rejected. Cancel a preview and verify nothing arrives. Change the draft and confirm that the old preview is unusable. Reuse an action reference and verify at most one delivery. Check failed and uncertain attempts in a controlled test setup.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
