# BlueFairy Forms — Features

## Lite (1.0.0)

### Core

- **F1 Form storage** — Custom `bffrm_forms` table with JSON config, slug, status, DATETIME(6) timestamps.
- **F2 Gutenberg block** — `bluefairy/forms` block with `apiVersion: 3`, server-side render, `editorScript` in block.json, style auto-loaded by block.json.
- **F3 Native validation** — HTML5 `required`, `pattern`, `minlength`, `maxlength`, `type` attributes generated server-side; no JavaScript validator.
- **F4 Submission handler** — `admin_post_bffrm_submit` / `admin_post_nopriv_bffrm_submit`. All errors redirect (no wp_die, no HTTP 4xx).
- **F5 Spam protection** — Delegates to BlueFairy Anti-Spam when active; falls back to self-contained honeypot + timetrap.
- **F6 GDPR-safe IP storage** — HMAC-SHA256 with own per-site key (not wp_salt). WP privacy export and erase hooks registered.
- **F7 Admin submissions list** — WP_List_Table, 50 rows/page, filterable by form, with detail view.
- **F8 Settings page** — Tools > BlueFairy Forms > Settings. Single `bffrm_settings` option (autoloaded).
- **Shortcode** — `[bluefairy_form id="N"]` with style enqueued inside callback.
- **WP-CLI** — `wp bluefairy-forms list-forms` and `wp bluefairy-forms doctor`.
- **Rate limiting** — DB-backed atomic `INSERT … ON DUPLICATE KEY UPDATE`. Default: 5/min/IP/form. Client IP (`ClientIp`, 1.1.9): REMOTE_ADDR; CF-Connecting-IP only from Cloudflare's published ranges (built in, `bffrm_cloudflare_ranges`); X-Forwarded-For (right-most untrusted hop) / X-Real-IP only from the Trusted Proxies setting (`bffrm_trusted_proxies`). A spoofed header from anywhere else is ignored.
- **Consent** — a form with `consent_text` refuses a submission without the box ticked (server-side, 1.1.9).
- **Enable Forms** — off: every submission is refused with a message.
- **Email notification** — `wp_mail()` to notification_email on each new submission, sent from WP-Cron (single event `bffrm_notify_admin`, arguments form ID and submission ID) rather than during the submit request, so a slow mail server does not delay the visitor.
- **Multisite** — Tables created per-site via `wp_initialize_site` hook.
- **Audit log** — `bffrm_audit_log` table for form create/update/delete events.
- **Default form** — "Contact" form (name, email, message) seeded on first activation only; a site that deletes it does not get it back on update.
- **CodeMirror editor** — WP bundled CodeMirror used for JSON form config editing (no extra assets).

### Critical fixes incorporated

- **C2** — All timestamp columns use `DATETIME(6)` for microsecond resolution.
- **C3** — Audit log table created.
- **C6** — `idx_form_status_submitted` covers `(form_id, status, submitted_at)`.
- **C7** — `wp_verify_nonce()` used directly; nonce fail redirects, never `wp_die()`.
- **C8** — `dbDelta()` SQL strings use exactly 2-space indentation per column/key line.
- **C9** — All form errors are redirects with query-string error codes.
- **C10** — Style declared in `block.json`; shortcode enqueues it manually in callback.
- **C11** — Own HMAC key `bffrm_ip_hmac_key` generated with `bin2hex(random_bytes(32))` on activation; never `wp_salt()`.
- **C15** — `uninstall.php` guard: `if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }`.
- **C16** — `payload_plaintext` is `MEDIUMTEXT`; submissions table uses `ROW_FORMAT=DYNAMIC`.
- **M1** — Form fetched from DB before nonce check; missing form redirects identically to nonce fail.
- **M2** — `sanitize_bffrm_settings()` implemented inline with per-field type enforcement.
- **M3** — Rate limiter uses `INSERT … ON DUPLICATE KEY UPDATE count = count + 1` (atomic, no TOCTOU).
- **M5** — Timetrap threshold is `min_time_seconds` setting (default 3, range 1–30).
- **M6** — `wp_mail()` called synchronously in submission handler.
- **M10** — `$wpdb->prefix` used throughout; `wp_initialize_site` hook for multisite.
- **M12** — `editorScript: "file:./index.js"` in block.json; no `enqueue_block_editor_assets`.

## Available in BlueFairy Forms Pro

Shipped in bluefairy-forms-pro 1.0.4. Pro is an add-on: it runs alongside this
plugin and needs it to stay active.

- **F1** — Streamed CSV export, protected against formula injection
- **F2** — HTML confirmation email with `{{fieldid}}` placeholders in the body
- **F3** — Webhooks with HMAC-SHA256 signature and exponential-backoff retry
- **F4** — Dashboard widget with submission stats
- **F5** — Form scheduling (open/close dates)
- **F6** — Submission limits per form
- **F7** — Custom From name and address, with header-injection protection
- **F8** — Multiple recipients, with conditional CC routing (`notify_if`)
- **F9** — Encryption at rest (libsodium XSalsa20-Poly1305), with key rotation
- **F10** — File uploads with MIME validation and a private upload directory
- **F12** — CAPTCHA: reCAPTCHA v3, hCaptcha, Cloudflare Turnstile
- **F13** — Conditional fields (Forms Pro 1.3.0, needs this plugin 1.2.0): a per-field `show_if` rule

## Hooks for add-ons (1.2.0)

- `bffrm_field_active` — return `false` to leave a field out of this submission: it is not required, it is not validated, and nothing posted for it is stored, e-mailed or passed to `bffrm_submission_payload` / `bffrm_submission_created`. An inactive `email` field is not the submission's address.
- `bffrm_field_wrapper_attributes` — attributes of each field's wrapper `div`; names are reduced to `[a-z0-9_:-]`, `on…` names and non-scalar values are dropped, values are escaped.
- `bffrm_validate_form_config` — a list of reasons refuses a save under Tools > BlueFairy Forms; the editor keeps what was typed.
- `schema/form.v1.json` describes `show_if`; this plugin does not evaluate it.
- `bffrm_loaded` — action fired once, with the plugin version, when the plugin has finished wiring itself; hook it instead of guessing when the plugin is ready.
- `bffrm_notify_admin` — the WP-Cron event that sends the admin notification (arguments: form ID, submission ID). The e-mail is rebuilt from the database when it runs, so `bffrm_notification_recipients` and related filters run at cron time, not during the submit request; nothing is sent if the form or submission no longer exists.
- `[bluefairy_form slug="…"]` and the block's `formSlug` attribute select a form by slug and win over `id` / `formId`.

## Pro (planned)

Genuinely unbuilt. Half of the previous list under this heading had already
shipped, which made the heading useless for telling the two apart — and three
of these were being advertised on the settings page as though they existed.

- Multi-step forms
- Email integrations (Mailchimp, etc.)
- REST API for forms and submissions (the only route today is the token refresh, `bffrm/v1/tokens/{id}`)
- Drag-and-drop React form builder
- Payment integration
