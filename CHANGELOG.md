# Changelog

## [1.2.0] — 2026-11-28

### Changed
- **The token endpoint's rate limit no longer writes a transient (WPMAP-453).**
  `bffrm/v1/tokens/{id}` runs on every anonymous page view that shows a form,
  and a transient is a `wp_options` write on any site without a persistent
  object cache — most shared hosting. It is now counted through the object
  cache instead; without a persistent cache behind it, the endpoint is
  simply not rate-limited, rather than costing every page view a database
  write to stay limited. `FormRepository::find()` is also now cached (a
  cache miss too), sparing the endpoint's own lookup a repeat query on a
  busy page, and `form-tokens.js` skips its fetch entirely for a page whose
  server-rendered timestamp shows it was not actually served from a stale
  cached copy.

### Added
- **`bffrm_field_active`** filter (`true`, `$field`, `$post`, `$config`), read
  through `Validator::field_active()`. Only an explicit `false` switches a
  field off for the submission. An inactive field is skipped by validation
  before the required check and before `bffrm_validate_field`, and is left out
  of the stored payload, so nothing posted for it is stored, passed to
  `bffrm_submission_payload` or `bffrm_submission_created`, or e-mailed. An
  inactive field with the id `email` is not the submission's address. With
  no callback on the filter every field takes part, as before.
- **`bffrm_field_wrapper_attributes`** filter (`$attributes`, `$field`,
  `$config`, `$form_id`) for each field's wrapper element. Attribute names are
  reduced to lower-case letters, digits, `-`, `_` and `:`; names starting with
  `on` and values that are not strings or numbers are dropped; every value is
  escaped. The filter adds nothing by itself.
- **`bffrm_validate_form_config`** filter (`[]`, `$config`) when a form is
  saved under Tools > BlueFairy Forms: a list of reasons refuses the save and
  is shown to the admin.
- **`show_if`** in `schema/form.v1.json`: one condition, or `match` (`all` or
  `any`) with a list of `conditions`; operators `equals`, `not_equals`, `in`,
  `filled` and `empty`. BlueFairy Forms itself ignores the rule.
- **`bffrm_loaded`** action (one argument, the installed version), fired once
  the plugin has finished wiring itself (WPMAP-466). An add-on hooks this
  instead of guessing when the plugin is ready.

### Changed
- When a form cannot be saved (invalid JSON or a refused config), the editor
  shows what was typed, with the title and slug, instead of the stored or
  starter config.

### Fixed
- **Two hot-path lookups pulled a form's config_json when nothing read it
  (WPMAP-462).** `TokenEndpoint` called `FormRepository::find()` only to
  check a form still exists, on every anonymous request it serves; it now
  calls the new `FormRepository::exists()`, cached separately so a hit here
  can never hand a `find()` caller a row missing the columns it expects.
  `find_by_slug()`'s one caller, `resolve_id()`, only ever read `$form['id']`,
  so it now selects just that column. `FormRepository::find()` itself and
  `SubmissionRepository::find()` keep `SELECT *`: every current caller of
  each (rendering a form, e-mailing or displaying a submission) genuinely
  reads the rest of the row, so narrowing them would save nothing and only
  add risk — the same "only once every caller is checked" rule `recent()`
  already documents for the submissions list.
- **The token endpoint's rate limit did not survive between requests without a
  persistent object cache (WPMAP-497).** WPMAP-453 (above) counted
  `bffrm/v1/tokens/{id}` hits through `wp_cache_*` instead of a transient.
  WordPress's own default object cache is in-memory and per-request, so on
  any site without Redis or Memcached the count reset on every request and
  the documented 30-a-minute limit never fired. It is now counted through
  the same DB-backed `RateLimiter` `SubmissionHandler` already uses for
  submissions (the `bffrm_rate_limits` table), with form ID 0 as a sentinel
  for "any form" rather than one in particular. `form-tokens.js`'s
  freshness check (also WPMAP-453) means this endpoint is now hit only on a
  genuinely stale cached page, not on every anonymous view, so the write
  this brings back is far rarer than the one WPMAP-453 originally removed.
- **The admin notification email no longer slows the visitor's form submit
  (WPMAP-496).** `Mailer::notify_admin()` called `wp_mail()` inside the
  `admin-post.php` request that handles the submit, so a slow or unreachable
  SMTP server added its whole connect and send time to every visitor's
  response, and the visitor waited on it before being redirected. The
  submission now books a WP-Cron event (`bffrm_notify_admin`, due
  immediately, carrying only the form and submission IDs) and returns; the
  new `Mailer::notify_admin_scheduled()` rebuilds the form and the payload
  from the database when the event runs, reading the payload through
  `PayloadValue::for_display()` so it is still right when Forms Pro has
  encrypted it, and then sends the same email as before. If the form is
  deleted or the submission erased before the event runs, nothing is sent.
  The email now leaves on the next WP-Cron run (the next page load, or the
  system cron on a site with `DISABLE_WP_CRON`) rather than during the submit.
- **A crafted POST could raise an "Array to string conversion" warning and store "Array" (WPMAP-483).**
  A normal browser never posts an array for a text field, but a hand-made
  request can (`field[]=x`). `SubmissionHandler` and `Validator` cast every
  posted value to a string, which raised a PHP warning and turned the array into
  the literal text `Array`, accepted as a real answer (a required field passed
  validation with it). A non-scalar value is now treated as not posted, for the
  form fields, the `email` address and the nonce, as Forms Pro already does.
- **Rendering and list-table nitpicks (WPMAP-484: L1, L2, L6).** A form that
  Pro's scheduler or submission limit replaced with a "closed" message
  returned before `PageCache::bypass()` ran, so a page cache could keep serving
  that message after the form opened; the bypass now runs first, on every
  render path. The two admin list tables declared sortable columns that did
  nothing; the Forms table (ID, Title, Status, Created) and the Submissions
  table (ID, Submitted At) now sort, with `orderby` checked against the
  table's own sortable columns and `order` against ASC/DESC, falling back to
  the old default order (new `$orderby`/`$order` arguments on
  `FormRepository::all()` and `SubmissionRepository::recent()`, defaulting to
  the old order). `Renderer::render_field()` no longer escapes a label and
  placeholder a second time or computes two unused textarea variables; the
  output is unchanged. (Pro's L9 and L13 are a separate change in Forms Pro.)
- **The honeypot field's name could be worked out from the public form id (WPMAP-488).**
  `SpamChecker::honeypot_field_name()` picked one of eight fixed names from
  `crc32( form_type )` alone, so a bot that knew the form id knew which hidden
  input to leave out, on every site. The name is now chosen with an HMAC of the
  form type keyed by the site's own secret (`Settings::get_ip_hmac_key()`), so
  the same form id maps to a different name on different sites and the mapping
  cannot be derived from the plugin source. The name stays stable per site and
  form, so a rendered form and its later submission still agree. A bot that
  fetches the form HTML can still see the one name in use there; this removes
  the predictable, site-independent formula, not the field's visibility.
- **Add-ons had to read the submission from an undocumented global (WPMAP-482).**
  `bffrm_notification_recipients` passed only the recipients, the form id and
  the form, so Forms Pro read the payload from `$GLOBALS['bffrmp_current_payload']`,
  a Pro-prefixed global `Mailer::notify_admin_scheduled()` set around
  `notify_admin()`. The filter now passes the submission payload as a fourth
  argument, and the global is no longer set. A callback registered with three
  accepted arguments is unaffected; an add-on still reading the old global
  must move to the fourth argument (Forms Pro 1.3.0 does).
- **Cosmetic: the form schema and two docblocks/types now match the code (WPMAP-485).**
  `schema/form.v1.json` now lists the `config_json` keys Forms Pro adds
  (`captcha_provider`, `open_date`/`close_date` and their messages,
  `max_submissions`/`limit_message`, `confirmation_*`, `notification_*`,
  `webhook_*`) and the `file` field type, so a Pro form's config is no longer
  "invalid" against its own schema. Documentation only: nothing validates
  against the schema at runtime. `TokenEndpoint::tokens()` now types its
  `$request` as `\WP_REST_Request`, and `SubmissionRepository::recent()`'s
  explanatory paragraph moved above its `@param`/`@return` tags.
- **Uninstall left the legacy `bffrm_tok_*` transient rows behind (WPMAP-479).**
  Before this release the token endpoint's rate limit wrote one transient per
  client per minute (WPMAP-453 moved it to the object cache). Those names are
  never read again, so an expired row is never purged and stayed in
  `wp_options` on an upgraded site. `uninstall.php` now deletes the
  `_transient_bffrm_tok_*` and `_transient_timeout_bffrm_tok_*` rows, under the
  same Remove Data on Uninstall check as the rest of its cleanup. The
  opt-in default itself was reviewed and confirmed as an intentional,
  approved exception to the uninstall rule (not changed, not a bug); a comment
  in `uninstall.php` now says so.
- **A deleted default Contact form came back after a schema bump (WPMAP-480).**
  `Installer::activate()` re-runs from `admin_init` whenever `bffrm_db_version`
  differs from the code's revision, and it re-ran the Contact-form seed each
  time, so a site that had hard-deleted the form got it recreated on the next
  update. The seed now runs only on a first activation, when no
  `bffrm_db_version` option exists at all; any stored revision, however old,
  skips it.
- **A spam flood wrote one audit row per rejected post (WPMAP-465).**
  The rate limiter stopped a flooding address from being processed, but
  `SubmissionHandler::reject()` still inserted a `submission.rejected` row
  for every blocked attempt. The `rate_limit`, `spam` and `expired`
  rejections are now audited at most 20 times per (address, form) per
  10-minute window, counted in the object cache; the visitor is still
  refused every time, and every other rejection code is audited as before.
  Without a persistent object cache the counter does not outlive the
  request, so nothing is capped there.
- **A submission is validated and processed by several independent
  classes across this plugin and Forms Pro, each reading the same form's
  config_json — 4-6 times a request (WPMAP-464).** Added
  `FormConfig::decode()`, a per-request cache by form id; `SubmissionHandler`
  and Forms Pro's `FormScheduler`, `SubmissionLimiter`, `CaptchaVerifier`,
  `ConditionalLogic`, `WebhookDispatcher`, `ConfirmationMailer` and
  `NotificationRouter` now share one decode instead of six.
- **The audit-log prune never drained a backlog past 1,000 rows a day
  (WPMAP-457).** Every rejected submission inserts an audit row, so a bot
  flood can put a form well past that volume in a day; the daily cron
  event only ran one `LIMIT 1000` `DELETE`, so retention was not actually
  enforced once a form's audit rows grew faster than that. `prune()` now
  loops batches within one run, up to a 20-second/100-batch budget, and
  books a follow-up run soon (rather than waiting for tomorrow's tick)
  when the budget is hit while rows are still being deleted.
- **The submissions admin list could filesort its entire row set on every
  page load, and always ran a full `COUNT(*)` to show the page count
  (WPMAP-460).** The per-form list's `WHERE form_id = ? ORDER BY
  submitted_at DESC` didn't filter on `status`, so it couldn't use the
  existing `(form_id, status, submitted_at)` index to avoid a filesort; a
  new `(form_id, submitted_at)` index fixes that. `SubmissionRepository::count()`
  now also takes an optional cap — the admin list passes 10,000, so a form
  holding hundreds of thousands of rows no longer re-scans all of them just
  to report how many pages exist.
- **The refused-submissions panel on the submissions screen could scan a
  large part of the audit log on every page load (WPMAP-461).** None of
  `bffrm_audit_log`'s indexes lead with `action`, so `WHERE action =
  'submission.rejected' [AND subject_id = ?] ORDER BY id DESC LIMIT 50`
  was a backward scan of the primary key until 50 matches turned up — a
  large part of the table whenever refusals are rare next to every other
  logged action. Added `idx_action_subject (action, subject_id, id)`, and
  the panel's result is now cached in a 60-second transient so reloading
  the screen, or paging through the submissions list above it, doesn't
  repeat the query within that window.
- **Saving a form under Tools > BlueFairy Forms could report success when
  nothing was saved (WPMAP-492).** A duplicate slug makes `insert()` write
  nothing and return `0`; a write failure makes `update()` return `false`.
  Both were previously ignored — the admin still saw "Form created."/"Form
  updated." and an audit-log entry was still written. Also moved the save
  itself (like WPMAP-469 did for delete) onto `admin_init`, before any admin
  chrome is printed, so a successful save's redirect can't race a host's
  already-sent headers; the page callback now only shows the outcome
  `admin_init` already recorded for this request, rather than attempting
  the save a second time.
- **The shortcode and block addressed a form only by its numeric ID**
  (`[bluefairy_form id="N"]`, block attribute `formId`), which differs across
  dev/staging/production — content migrated between environments, or
  restored from a backup, could end up showing the wrong form or none
  (WPMAP-477). Both now also accept, and prefer, `slug="contact"` /
  `formSlug`, which stays correct wherever the content goes. `id`/`formId`
  still work on their own.
- **Removed a defensive "no HMAC key yet" fallback** (SpamChecker's time
  token, GdprHandler's and the rate limiter's IP/email hashing, the token
  endpoint's rate limit) that hashed with plain, unkeyed SHA-256, or skipped
  entirely, when no key was stored. WPMAP-471 made the key always generated
  and persisted on first need, making that fallback unreachable; keeping
  it risked a future change re-introducing unkeyed hashing by accident
  (WPMAP-494).
- **An answer with an apostrophe or a backslash failed validation.** A select
  or radio option such as "Don't know" was refused, and such characters
  counted twice against a field's maximum length, because the answer was
  checked as WordPress hands it over (with added slashes) rather than as the
  visitor typed it and as it is stored.
- **Deleted forms stayed in the forms list** (and in `wp bluefairy-forms
  list-forms` and the form count), marked "deleted", with Edit and Delete
  links that no longer worked. A deleted form is still kept for its
  submissions, but it is no longer listed.
- **A validation error named the field by its id** ("reason_other") instead
  of the label the visitor sees; it now uses the label, escaped once.
- **Screen readers**: a radio group had no name (its label pointed at no
  control), so each option was read without its question; the group is now
  a `radiogroup` named by the label. A checkbox's label was read twice; the
  visible heading above the box is now hidden from assistive technology
  (and no longer ticks the box when clicked), and the box keeps its own
  label, which does.
- **Saving a form under Tools > BlueFairy Forms**: an empty title was reported
  as "Invalid JSON in config."; it now says "Enter a title." (or "Enter a
  title and a slug." on Add New), and what was typed stays in the editor. On
  Edit, a renamed title is kept after a refused save. These notices are
  announced to screen readers (`role="alert"`).
- **The block editor script had no declared dependencies (WPMAP-470).**
  `block.json` names `index.js` as the editor script but shipped no matching
  `index.asset.php`, so WordPress registered it with an empty dependency
  list; it only worked because `wp.blocks`, `wp.element`, `wp.blockEditor`,
  `wp.components`, `wp.serverSideRender` and `wp.i18n` happened to already be
  loaded and attached to `window` by the standard block editor screen. Added
  the missing `index.asset.php`. The editor preview also now calls
  `useBlockProps()`, so the block's Align and Spacing settings actually apply
  in the editor canvas, not just in the attributes that get saved.
- **A new multisite sub-site's IP-hashing key was empty until an admin
  visited that site's wp-admin (WPMAP-471).** `wp_initialize_site` only
  creates the plugin's tables for a new sub-site; the HMAC key used to
  hash a visitor's IP and user agent was generated only at full
  activation, which runs from an `admin_init` check. Until that first
  admin visit, every submission on the new sub-site was hashed with an
  unkeyed SHA-256 instead, silently weakening the rate-limit and
  duplicate-submission checks. The key is now generated the first time it
  is actually needed, not only at activation.
- **WordPress.org submission readiness (WPMAP-473).** `ClientIp::in_range()`
  silenced `inet_pton()` errors with `@`, which review guidelines flag on
  sight; it now validates with `filter_var()` first, so invalid input is
  refused before `inet_pton()` is ever called and no suppression is
  needed. The anti-spam cross-promo notice's dismiss-click handler and the
  form editor's CodeMirror initialiser were both printed as bare
  `<script>` tags from PHP; both are now a registered script's inline
  body (`wp_add_inline_script()`). `.distignore` now also excludes
  `.github/`, `.gitignore`, `tests/`, `composer.json`, `composer.lock`,
  `phpstan.neon`, `CHANGELOG.md` and `SECURITY.md` — none of them shipped
  in the plugin a buyer or a WordPress.org reviewer actually installs.
- **A form delete could fail with "headers already sent" on a host with
  small or no output buffering (WPMAP-469).** The delete link's redirect
  ran from inside the Tools screen's own page-render callback, which
  WordPress invokes only after it has already sent the admin header.
  Deleting now also runs on `admin_init`, before any output, so the
  redirect happens before anything could have been sent; the existing
  call stays in place too, as a harmless no-op for every other request.
  (Saving a form was moved onto `admin_init` as well, in WPMAP-492 below.)
- **The admin notification email HTML-escaped plain text and dropped
  line breaks (WPMAP-475).** The form title and site name were run
  through `esc_html()` before going into a plain-text mail, so "A & B"
  arrived as "A &amp; B"; a multi-line answer was flattened to one line
  by the sanitizer used on every payload value. The title and site name
  are no longer HTML-escaped, and multi-line answers keep their line
  breaks.

## [1.1.10] — 2026-10-04

### Fixed
- **Settings saved beside Forms Pro 1.0.6 and earlier (WPMAP-153).** That Pro's
  sanitiser for the shared `bffrm_settings` option starts from the stored
  value and copies back a fixed list of 1.1.8 keys, so a newer key (Trusted
  Proxies) was dropped on every save while it was active.
  `Settings::keep_own_keys()` runs last on `sanitize_option_bffrm_settings`
  and puts this plugin's own keys back from the value being saved, each
  sanitised (`Settings::sanitize_own()`).
- **Audit-log pruning cutoff** compared `UTC_TIMESTAMP()` with rows stamped by
  the database's `CURRENT_TIMESTAMP` (its own time zone): hours out on a
  database not set to UTC. The cutoff uses `NOW()` (WPMAP-154).

### Tests
- `SettingsLateSanitiserTest` (each guard seen red). E2E, in the Forms Pro
  suite: Trusted Proxies saves with Forms Pro 1.0.6 active and with 1.1.0.

## [1.1.9] — 2026-10-03

### Fixed: enquiries lost to a page cache (WPMAP-152)
- **A cached form page lost every enquiry after a day, silently.** A page
  cache (W3 Total Cache measured on wordpress.bluefairydevelopment.com; WP
  Super Cache, LiteSpeed and CDNs do the same) served the form with the nonce
  and time token it was cached with. After 12-24 h the nonce was refused;
  after 24 h `SpamChecker::check_timetrap()` called the token expired and the
  submission was refused AS SPAM. Nothing recorded either. Now:
  - a page showing a form is not cacheable: `PageCache` defines
    `DONOTCACHEPAGE` and sends `nocache_headers()` on `template_redirect` for
    a post with the shortcode or block, and again whenever a form renders;
  - the form's script (`assets/js/form-tokens.js`, no inline JS) fetches a
    fresh nonce and time token on load from `GET /wp-json/bffrm/v1/tokens/{id}`
    (`TokenEndpoint`: never cached, 30 a minute per address), so a cache that
    ignores the constant still serves a form that works; logged-in pages are
    left alone;
  - a time token over a day old is not spam: the visitor sees "This page was
    open for too long, so your message was not sent. The form is ready again:
    please send it once more." (`bffrm_error=expired`), and a refused nonce now
    says the same instead of "Security check failed";
  - every refused submission is recorded (audit-log action
    `submission.rejected`: form id and reason code, no field values, no
    address; kept for the audit retention, 90 days) and listed under
    **Refused submissions** on Tools → BF Forms — Submissions. Reasons:
    `timetrap_expired`, `nonce`, `nonce_missing`, `timetrap_fast`,
    `timetrap_missing`, `timetrap_tampered`, `honeypot`, `antispam`,
    `rate_limit`, `validation` (with the field id), `consent`, `closed`,
    `form_missing`, `config`, `addon:{code}`.

### Security
- **Rate limit bypass.** `get_client_ip()` believed the first of
  CF-Connecting-IP, X-Forwarded-For, X-Real-IP that held an address. `ClientIp`
  uses REMOTE_ADDR; CF-Connecting-IP only when REMOTE_ADDR is in Cloudflare's
  published ranges (shipped, filter `bffrm_cloudflare_ranges`); X-Forwarded-For
  (right-most untrusted hop) or X-Real-IP only from the new Trusted Proxies
  setting (one IP/CIDR per line, filter `bffrm_trusted_proxies`).

### Fixed
- **A form whose config has no `fields` list** rendered with two PHP warnings
  per page view ("Undefined array key", "foreach() argument must be of type
  array"). `Renderer::fields()` reads it as a list of field definitions or none.
- **Forms never handed spam checking to BlueFairy Anti-Spam.** It detected
  Anti-Spam with `function_exists('bfas_plugin')`, a function Anti-Spam has
  never defined, so with Anti-Spam active the form still carried Forms' own
  honeypot and time trap, and the settings page, admin notice and
  `wp bluefairy-forms doctor` said Anti-Spam was not active.
  `SpamChecker::antispam_active()` reads `BFAS_VERSION`; delegation also needs
  both hooks registered (`SpamChecker::delegates()`), so a form is never left
  with no protection.
- **"Array" for structured values (WPMAP-147).** The admin notification
  (`Mailer::notify_admin()`), the submission screen and the personal-data
  export all printed each payload value with `(string)`. A value an add-on
  stores through `bffrm_submission_payload` as an array — BlueFairy Forms Pro
  stores each upload as `{ original_name, disk_name, mime_type, size }` —
  became the word "Array" and logged "Array to string conversion" on every
  upload submission. The new `PayloadValue::format()` renders any value as one
  line: an upload as its original file name (never the random name on disk), a
  list as its items, any other array as `key: value` pairs, nested no deeper
  than four levels.
- Consent: refused server-side (`bffrm_error=consent`) when the form has
  `consent_text` and `bffrm_consent` is absent.
- "Enable Forms" off now refuses submissions (`bffrm_error=closed`); "Debug
  Logging" removed (it was read by nothing).
- `Settings::save()` merges over the stored option instead of replacing it, so
  an inactive add-on's keys survive a save of this page.
- uninstall.php runs per site on multisite.

### Added
- **Reply-To on the admin notification (WPMAP-151).** It carried only a
  Content-Type header, so replying to it wrote to the site, not the visitor.
  `Reply-To: Name <address>` now comes from the submission's `email` field and
  its `name` (or `first_name` + `last_name`). `Mailer::reply_to()`: the address
  must pass `is_email()`, or there is no Reply-To; the name loses control
  characters (CR/LF: no header injection) and `, ; < > "`, and is capped at
  100 characters.
- Filter `bffrm_notification_headers` (`string[] $headers`, `array $form`,
  `array $submission` = `['id', 'payload']`) for the admin notification.
- Filter `bffrm_submission_display_payload` (`array $payload`, `array
  $submission`): the fields the submission screen and the personal-data export
  show for one stored row, through `PayloadValue::for_display()`. Both read
  `payload_plaintext` directly before, which BlueFairy Forms Pro empties when it
  encrypts a submission, so an encrypted submission showed no fields at all
  (WPMAP-148); Forms Pro 1.1.0 hooks this filter to decrypt it. A filter that
  returns something other than an array is ignored.
- `bffrm_settings_fields` (action, inside the settings form) and
  `bffrm_settings_input` (filter on the saved array) for add-on settings;
  `bffrm_before_erase_submissions` (action, with the email hash, before the
  rows are anonymised); `bffrm_submission_detail_after` (action, after the
  fields on the submission screen, with the row and the payload).

### Changed
- Plugin header: the blank line after `Version:` is gone (WPMAP-102).

### Tests
- `PayloadValueTest` and `PayloadDisplayTest` (the three call sites, with PHP
  warnings turned into failures, and the display filter on the submission
  screen and the export); each seen red against a deliberate break. The test
  bootstrap's `apply_filters()` stub now runs callbacks a test registers.
- `ClientIpTest` (a spoofed CF-Connecting-IP from outside Cloudflare is
  ignored; Cloudflare IPv4/IPv6; trusted proxies' right-most untrusted hop;
  CIDR matching), `SubmissionGatesTest` (closed, consent, and the control that
  a consenting submission goes on), `SettingsSaveTest`, and
  `EraseAndUninstallTest` (the erase hook runs before the rows lose their hash;
  multisite uninstall per site).

## [1.1.8] — 2026-08-30

### Added
- `bffrm_submissions_page_actions` action, fired above the submissions table so
  add-ons can render controls on that screen. Forms Pro's CSV export had a
  working `admin_post` handler and documentation telling the customer to click
  "Export CSV", but no way to put a button anywhere in the admin. The feature
  was reachable only from WP-CLI or a hand-built URL.

## [1.1.7] — 2026-08-30

### Fixed
- "Remove Data on Uninstall" left `bffrm_db_version` in the options table. The
  plugin creates three options and `uninstall.php` deleted two, while its own
  docblock promised it removed all plugin data. Caught by T-14-7 the first time
  that test was ever allowed to run — all seven uninstall tests had been skipped
  as "not reversible in an automated run", which stopped being true once the rig
  began restoring from a baseline dump.
- The Forms Pro notice on the settings page advertised "multi-step forms, file
  uploads, conditional logic, payment integration". Only file uploads exists;
  the other three appear nowhere in bluefairy-forms-pro. It now names only
  shipped features and states that Pro runs alongside this plugin.

### Changed
- The Pro notice and the plugins-list link are hidden when Forms Pro is already
  active, rather than offering it to people who have it.
- `docs/FEATURES.md` separates shipped Pro features from planned ones. Five
  items under "planned" had already shipped, which is where the false settings
  page claims came from.

## [1.1.6] — 2026-08-30

### Changed
- Renamed from BlueFairy Forms Lite to BlueFairy Forms (slug `bluefairy-forms`).
  The paid add-on is now BlueFairy Forms Pro. Nothing is called "Lite" any more.
- Compatibility: tested against WordPress 7.1.

### Fixed
- Database schema changes now run on plugin UPDATE, not only on activation.
  WordPress does not fire `register_activation_hook` on update, so new indexes
  and columns reached fresh installs and silently skipped every existing site.
  Guarded by `BFFRM_DB_VERSION` plus an `admin_init` check.
- Personal-data erasure could fail because `ip_hash` was not nullable. The
  column now accepts NULL, with a migration for existing installs.
- File-field validation, and a nonce-checked admin AJAX endpoint.

### Added
- `bffrm_submission_payload` filter, so add-ons can extend a submission payload
  before it is stored.
- Audit log retention: `idx_created_at`, an `audit_retention_days` setting and a
  daily prune. The callback is bound outside `is_admin()` — WP-Cron requests are
  not admin requests.
- An upgrade notice for BlueFairy Forms Pro on the settings page and in the
  plugins list row.

### Performance
- Indexes on the rate-limit expiry and audit-log timestamp columns.
- The submissions-by-date query rewritten from `DATE(submitted_at)` to a range,
  so it can use its index instead of scanning the table.

All notable changes to BlueFairy Forms are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows Semantic Versioning (Major.Minor.Patch).

## [1.1.5] - 2026-08-19

### Added
- Upgrade to Forms Pro banner on the Settings page.
- "Upgrade to Pro" action link in the Plugins screen plugin row.

## [1.1.4] - 2026-08-19

### Fixed
- `Validator`: `file` type fields were silently skipped during validation because `$_POST` values for file inputs are always empty. The validator now checks `$_FILES` directly, enforces `required` for file fields, and delegates MIME/size checks to the `bffrm_validate_field` filter used by Pro's `FileUploadHandler`.

### Added
- `Plugin`: `wp_ajax_bffrm_nonce` endpoint allows admin-authenticated callers to generate arbitrary WP nonces via AJAX.

## [1.1.2] - 2026-08-18

### Fixed
- `FormsListTable` and `SubmissionsListTable`: `namespace` declaration appeared after the `ABSPATH` guard, violating PHP's rule that namespace must be the first statement (or after `declare`). Both files now declare namespace immediately after `declare(strict_types=1)`, with the ABSPATH guard moved below the `use` imports.

## [1.1.1] - 2026-08-18

### Fixed
- `bffrm_plugin()` helper moved to global scope (was accidentally placed in `BlueFairy\Forms` namespace, causing BlueFairy Forms Pro to always display the "Lite not found" admin notice even when Lite was active).
- Plugin Check (PCP) compliance: output escaping in `Renderer`, `SpamChecker`, `CliCommands`, and block render template; `wp_rand()` replaces `mt_rand()` in `RateLimiter`; nonce verification comments and `wp_unslash()` added throughout; text domain corrected in `SpamChecker`; removed deprecated `load_plugin_textdomain()` call; added ABSPATH guard to `SubmissionsListTable` and `FormsListTable`; translators comments corrected in `Mailer`.
- `readme.txt` Tested up to updated to 7.0; plugin name corrected in readme header.

## [1.1.0] - 2026-08-17

### Added
- Extension API for BlueFairy Forms Pro: `bffrm_submission_created` action, `bffrm_pre_submit` filter, `bffrm_notification_recipients` filter, `bffrm_before_render_form` filter, `bffrm_field_types` filter, `bffrm_validate_field` filter, `bffrm_error_message` filter.
- `Renderer::get_supported_types()` static method exposing filterable list of supported field types.
- Native `file` field type rendering (`<input type="file">`) with automatic `enctype="multipart/form-data"` on the form tag.

## [1.0.0] — 2026-08-17

### Added

- Form definition storage (`bffrm_forms` table, JSON config schema v1.0).
- Gutenberg block `bluefairy/forms` with apiVersion 3, server-side render, editorScript in block.json.
- Native browser validation (no JS validator) — HTML5 required, pattern, minlength, maxlength, type attributes.
- Server-side submission handler via `admin_post_bffrm_submit` / `admin_post_nopriv_bffrm_submit`.
- All errors redirect (never `wp_die`, never HTTP 4xx): nonce_fail, rate_limit, spam, validation, success.
- Built-in honeypot + timetrap spam protection.
- Automatic delegation to BlueFairy Anti-Spam when active (via `bluefairy_antispam_render_fields` action and `bluefairy_antispam_check` filter).
- GDPR-safe IP hashing via HMAC-SHA256 with a site-specific key (`bffrm_ip_hmac_key`).
- WP privacy export and erase hooks (GDPR).
- `bffrm_submissions` table with `ROW_FORMAT=DYNAMIC`, `MEDIUMTEXT` payload, `DATETIME(6)` timestamps.
- `bffrm_rate_limits` table with atomic `INSERT … ON DUPLICATE KEY UPDATE` rate limiter.
- `bffrm_audit_log` table for admin action audit trail.
- Admin submissions list (WP_List_Table, 50 rows/page, detail view).
- Admin forms list with inline create/edit/delete and CodeMirror JSON editor (WP bundled).
- Settings page at Tools > BlueFairy Forms > Settings.
- Shortcode `[bluefairy_form id="N"]` with on-demand style enqueue.
- WP-CLI: `wp bluefairy-forms list-forms` and `wp bluefairy-forms doctor`.
- Synchronous `wp_mail()` notification to admin on each new submission.
- Multisite support via `wp_initialize_site` hook.
- Default "Contact" form (name, email, message) seeded on activation.
- Dismissible admin notice when BlueFairy Anti-Spam is not active.
- `uninstall.php` with `WP_UNINSTALL_PLUGIN` guard and optional table/option cleanup.
- `schema/form.v1.json` — JSON Schema (draft-07) for `config_json` validation.
