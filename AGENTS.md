# SMTP – AI Coding Agent Instructions

This file provides context for AI coding agents (Claude Code, OpenAI Codex, Gemini CLI, GitHub Copilot, etc.) working on the SMTP plugin repository.

## Project Overview

**SMTP** is a minimal, community-maintained WordPress plugin that sends the emails of a site through an SMTP server. It is designed to follow WordPress.org canonical plugin conventions (slug and text domain `smtp`, owned by `wordpressdotorg`).

- Settings under _Tools > SMTP_: provider, host, port, encryption, authentication, From email and name (each can be forced), Return-Path and Reply-To.
- Credentials can be defined as constants in `wp-config.php` (`SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_AUTH`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`, `SMTP_FORCE_FROM_EMAIL`, `SMTP_FORCE_FROM_NAME`, `SMTP_RETURN_PATH`, `SMTP_REPLY_TO`, `SMTP_FORCE_REPLY_TO`, `SMTP_REPLY_TO_SENDER`, `SMTP_LOG_RETENTION_DAYS`, `SMTP_LOG_CONTENT`, `SMTP_LOG_CONTENT_RETENTION_DAYS`). A constant overrides the saved value and locks the field.
- Extensible through the `smtp_providers` filter. Generic SMTP is registered through the same filter.
- Email log with automatic retention. It stores metadata only, plus the message body of failed emails, for a few days, when Store email content is switched on (off by default). Attachments are never stored.
- On multisite, a read-only network log (Settings > SMTP Log in the network admin, `manage_network_options`) lists the log of every site. It reads each site's table with one `UNION ALL` query (`Log_Repository::get_network_*`): each site returns only its newest entries to sort, and its own count (the counts still walk the index of every log). The text columns are converted to `utf8mb4`, so sites whose tables use different collations can be combined. It reads the sites that have a table with one `SHOW TABLES`, keeps the active sites of the current network, and `Network_Log_List_Table` shows the first 100 of them by ID (`Log_Repository::NETWORK_SITE_LIMIT`), with a notice when there are more. A `?site=` ID only narrows that list, so it can not reach another network or an archived, deleted or spam site. `Network_Log_List_Table` overrides every delete control of `Log_List_Table`: the delete handler only knows the current site.
- A test email tab that shows the connection log with credentials redacted, and tests a connection without sending an email.
- An Alerts tab that notifies external channels (Slack, WhatsApp, Twilio SMS, Discord, Telegram, a generic webhook and Microsoft Teams) when an email fails, extensible through the `smtp_alert_channels` filter.

Existing users of the legacy SMTP plugin keep their settings through an automatic import (see "Legacy plugin migration").

Out of scope for the first release: multisite network settings, encryption of stored credentials.

## Repository Structure

```
smtp/
├── smtp.php                  # Main plugin file: header, constants, requirements checks, bootstrap
├── uninstall.php             # Removes options, the log table and the cron events
├── readme.txt                # WordPress.org readme (Stable tag, changelog)
├── assets/js/alerts.js       # Shows the fields of the selected alert channel, enqueued by Alerts_Tab
├── assets/js/fields.js       # Disables settings fields that can not take effect (`enabled_by`, `disabled_by`), enqueued by Admin_Page
├── assets/build/             # Built email log app (npm run build), shipped with the plugin
├── src/                      # Source of the email log DataViews app
├── includes/                 # PSR-4 autoloaded under WordPress\SMTP\
│   ├── Plugin_Main.php       # Wires every component, activation/deactivation, purge schedule
│   ├── Provider_Registry.php # smtp_providers filter, provider validation, Generic SMTP provider
│   ├── Providers/            # API and preset providers; Api_Request_Helpers is the trait that Brevo and SendLayer share
│   ├── Rate_Limits.php       # Sending limits of a provider: declared, saved override, smtp_rate_limits filter
│   ├── Connections.php       # Stored connections (smtp_connections), smtp_connection_for_email, resolve()
│   ├── Settings.php          # Field resolution (constant > saved value > default) and sanitization
│   ├── Credentials.php       # The only place that reads/writes secrets
│   ├── Migration.php         # One-time import of the legacy SMTP plugin (smtp_options) settings
│   ├── Mailer.php            # phpmailer_init and wp_mail_from(_name) integration, Transport_PHPMailer swap
│   ├── Transport_PHPMailer.php # PHPMailer that hands the email to a provider send callback
│   ├── Delivery_Tracker.php  # Detects when another plugin delivers the email instead of this one, and keeps the email details the log stores
│   ├── Log_Repository.php    # Log table schema (dbDelta) and queries
│   ├── Log_Settings.php      # Days to keep log entries: constant > saved value (smtp_log_settings) > 30, then the smtp_log_retention_days filter. Store email content mode: constant > saved value > off
│   ├── Protected_Emails.php  # Detects emails with a login link, whose body is never stored
│   ├── Logger.php            # wp_mail_succeeded / wp_mail_failed listeners and retention purge
│   ├── Privacy.php           # Personal data exporter and eraser for the log, privacy policy text
│   ├── Alerts/               # Failure alerts sent outside of email
│   │   ├── Alert.php                  # Value object describing the event
│   │   ├── Alert_Channel.php          # Channel contract
│   │   ├── Alert_Channel_Registry.php # smtp_alert_channels filter
│   │   ├── Alert_Settings.php         # smtp_alert_settings option, channel secrets through Credentials
│   │   ├── Alert_Dispatcher.php       # wp_mail_failed listener, throttling, delivery state
│   │   ├── Alert_Message.php          # Format-neutral text of an alert, and a truncate helper
│   │   ├── Http_Channel.php           # Base class of channels that POST to an HTTP API
│   │   ├── Slack_Channel.php          # Slack Incoming Webhook channel
│   │   ├── WhatsApp_Channel.php       # Meta WhatsApp Cloud API channel, template messages only
│   │   ├── Twilio_Channel.php         # SMS through the Twilio Messaging API
│   │   ├── Discord_Channel.php        # Discord channel webhook, mentions turned off
│   │   ├── Telegram_Channel.php       # Message from a bot through the Telegram Bot API
│   │   ├── Webhook_Channel.php        # Versioned JSON payload posted to any https URL
│   │   └── Teams_Channel.php          # Microsoft Teams Workflows webhook channel, Adaptive Card
│   ├── Connection_Test.php   # Tests a connection without an email, and redacts connection logs
│   ├── Recording_SMTP.php    # PHPMailer SMTP client that remembers the result of each step
│   ├── Site_Health.php       # Site Health status tests, SMTP section of the Info tab, REST route of the server test
│   ├── Error_Hints.php       # Explains failed sends, from the connection log or a logged error message
│   ├── CLI/                  # WP-CLI commands, registered only when WP_CLI is defined
│   │   ├── Command.php       # wp smtp status, wp smtp test
│   │   └── Settings_Command.php # wp smtp settings set
│   ├── Admin/                # Tools > SMTP screen
│   │   ├── Admin_Page.php    # Tabs (the Email log tab comes first once configured), Settings API registration, field rendering
│   │   ├── Connections_Tab.php # Settings tab connections: switch, add, edit and delete connections
│   │   ├── Field_Renderer.php  # Renders a settings field, shared by the default and the extra connections
│   │   ├── Alerts_Tab.php    # Alerts tab (a switch per channel, fields shown for the channels that are switched on), admin-post handler for the test alert
│   │   ├── Log_List_Table.php # Base class of the network log table
│   │   ├── Network_Log_List_Table.php # Log of every site, network admin
│   │   ├── Network_Log_Page.php # Settings > SMTP Log in the network admin
│   │   ├── Failure_Notice.php # Admin notice about recently failed emails, dismissible per user
│   │   ├── Log_Actions.php   # Delete row action, bulk Delete and Clear log of the Email log tab
│   │   └── Test_Email.php    # admin-post handler for the test email
│   └── REST/
│       └── Log_Controller.php # GET smtp/v1/logs, read by the email log app
├── tests/
│   └── phpunit/
│       ├── bootstrap.php
│       ├── tests/            # PHPUnit test classes (mirror includes/)
│       └── utils/            # Shared test helpers (traits)
├── .github/workflows/        # php-lint.yml, php-test.yml, props-bot.yml
├── phpcs.xml.dist            # WordPress Coding Standards ruleset
├── phpunit.xml.dist
├── .wp-env.json              # Development site
└── .wp-env.tests.json        # Test stack (PHP 7.4, ports 8920/8921)
```

## Architecture

### Providers

A provider is an array registered through the `smtp_providers` filter:

- `label` (string): human readable name.
- `fields` (array): settings fields keyed by field key. Each field accepts `label`, `type` (`text`, `number`, `email`, `password`, `select`, `checkbox`), `default`, `options`, `description`, `constant`, `max` (highest accepted value of a `number` field, shared by the settings screen, the CLI and the HTML input) and `enabled_by` (key of a field that must be checked or filled in for this one to be editable on the settings screen).
- `required` (string[]): field keys that must have a value before the provider is used.
- `required_if` (array): `field => condition field` pairs. The field must have a value when the condition field is enabled. Generic SMTP uses it for `username` and `password` when `auth` is on.
- `configure` (callable): receives the `PHPMailer` instance and the resolved field values.
- `rate_limits` (array, optional): default sending limits. See "Sending limits".
- `send` (callable, optional): for HTTP API providers. Receives the `PHPMailer` instance, ready to send, and the resolved field values, delivers the email (with `wp_remote_request()`, using `$phpmailer->Timeout`) and returns `true` or a `WP_Error`. A provider needs `configure`, `send` or both.
- `check` (callable, optional): for providers with `send`. Receives the resolved field values and a timeout in seconds, checks the credentials without sending an email or using a cached token, and returns `true` or a `WP_Error`.

`Provider_Registry::get_all()` discards invalid providers. Providers without `send` only configure PHPMailer; they must not send mail themselves.

When a registered provider has `send`, `Mailer::use_transport()` (on the `wp_mail` filter) puts a `Transport_PHPMailer` in the global `$phpmailer`, only when it would be the default instance. It does not read which provider the email uses: `Mailer::configure()` decides that on `phpmailer_init`, after every `wp_mail` callback ran. Without a callback the instance sends like PHPMailer. `wp_mail()` then builds the email as usual, and `Transport_PHPMailer::send()` calls the provider instead of sending it. A `WP_Error` is thrown as a PHPMailer exception, so core fires `wp_mail_failed` and the log and alerts work unchanged. **A `send` callback must never call `wp_mail()`**: `Transport_PHPMailer` fails that email and `use_transport()` gives it a new instance, so the email in progress is not changed. Do not use `pre_wp_mail` for this: core skips its parsing and the success and failure actions.

### Connections

- A connection is a provider with its own settings, secrets, From address and limits. The settings of Tools > SMTP (`smtp_settings`) are the **default connection** (ID `default`), so nothing changes for single-connection sites. Other connections live in `smtp_connections` (`id => label + settings`, not autoloaded), and `Connections` is the only class that reads and writes them.
- `Settings` is scoped to a connection by its constructor (`new Settings( $registry, $credentials, $id )`). Constants only lock the default connection, and the secrets of the others go to `Credentials` under `connection:{id}:{field}`. The colon can not be in an ID, so one ID prefix never matches another (`a` and `a_b`). **Never build a secret key by hand: use `Connections::get_secret_prefix()`.**
- `Mailer` picks the connection in the `wp_mail` filter (last priority, so it sees the final email data) with `Connections::resolve()`, which applies `smtp_connection_for_email`. `phpmailer_init` and the From filters then read the settings of that connection, and `Delivery_Tracker` credits its provider. An unknown or incomplete connection falls back to the default one so email is never dropped, and `smtp_connection_fallback` fires so the mismatch can be logged.
- `wp_smtp_mail()` adds a one-shot `smtp_connection_for_email` callback at `PHP_INT_MAX` around `wp_mail()`. `wp_smtp_get_connections()` describes the connections without credentials. Both live in `smtp.php`.
- The log table has a `connection_id` column (schema version 2). It is empty for the default connection, so entries logged before connections existed stay correct, and for emails that were not delivered by a connection.
- `Admin\Connections_Tab` adds the connection links and forms to the Settings tab (add, edit, delete; the ID comes from the name) (admin-post handlers with nonce and capability checks), and `Admin\Field_Renderer` renders a field for the default and the extra connections.
- `wp smtp` commands only handle the default connection, except `wp smtp test`, which accepts `--connection=<id>`.

### Connection test

- `Connection_Test::run()` tests one connection for the Test tab and `wp smtp test --no-send`. It lets the provider configure its own PHPMailer and calls `smtpConnect()`, so the steps are the ones an email goes through. `Recording_SMTP` remembers the result of each step.
- It never calls `wp_mail()`, so nothing is logged and no alert is sent. `phpmailer_init` does not run either: changes other plugins make there are not tested.
- Providers with `send` are tested with `check`. Without it the status is `unsupported`, never `passed`.
- `Connection_Test::redact()` removes the credentials from logs, replies and errors. `Test_Email` uses it too.

### Sending limits

- `Rate_Limits` only **reports** limits (`per_second`, `per_minute`, `per_hour`, `per_day`, `concurrency` for messages, and `recipients` with the interval keys). It never queues, delays or throttles email. They are configured values, not remaining capacity.
- A limit resolves as: provider default (`rate_limits`), saved override of the active provider (`rate_limit_*` fields, shown in the Sending limits section of the Settings tab), then the `smtp_rate_limits` filter. `Rate_Limits::normalize()` keeps only known keys with positive whole numbers, so a missing key means no known limit.
- Other plugins read them with `wp_smtp_get_rate_limits( $provider = '' )` (defined in `smtp.php`).

### Settings and credentials

- A field value resolves in this order: constant, secret (for `password` fields) or saved option, field default. See `Settings::resolve()`. The constant of a `select` field is matched to an option ignoring case, and an unknown value gives the default of the field.
- Options: `smtp_settings` (everything except secrets) and `smtp_credentials` (secrets, not autoloaded).
- **Never read or write secrets outside `Credentials`.** WordPress 7.2 is expected to add a credentials encryption API, and `Credentials` is the single place that will change.
- **Never print a saved secret into HTML.** Password fields render with an empty value: a background of dots (hidden from screen readers) and the description say when one is saved, and an empty submission keeps the current secret.
- The plugin must do nothing until the active provider has its `required` and `required_if` fields (`Settings::is_configured()`), so activating it never breaks a site's email.

### Sender

- `force_from_email` and `force_from_name` force each part of the From separately. `Settings::maybe_upgrade()` turns the `force_from` setting of 1.2 into both, once.
- `return_path` sets `$phpmailer->Sender` to the From address of each email. On by default for new sites; sites upgraded from 1.2 or imported from the legacy plugin keep it off.
- Reply-To order, highest first: forced Reply-To (`force_reply_to` with `reply_to`), the Reply-To of the email, the original sender (`reply_to_sender`, only when Force From email replaced it), the default Reply-To (`reply_to`). See `Mailer::apply_sender()`.
- On the settings screen the fields are grouped by their `section` (`Field_Renderer::get_sections()`), and a checkbox with a `parent` is rendered in the row of that field. `enabled_by` and `disabled_by` make `assets/js/fields.js` disable a field that can not take effect.

### Legacy plugin migration

This plugin replaces the SMTP plugin 1.x published under the same slug, so sites upgrade in place and the activation hook does not run. `Migration::maybe_migrate()` runs on `init` (priority 0) and on activation, once, guarded by the `smtp_legacy_migrated` option.

- Never overwrite existing `smtp_settings`, never modify or delete the legacy `smtp_options` option (it is removed on uninstall only).
- The legacy password is decrypted with mcrypt when available. When it can not be, the user is asked to enter it again through an admin notice. Never block or fail the import because of the password.
- Any change to the mapping needs a matching test in `Migration_Tests`.

### WP-CLI

- Commands live in `includes/CLI/` and stay thin: the logic belongs in `Settings` and `Test_Email`, so the admin screen and the commands share it.
- `Settings::sanitize()` expects a complete form and resets whatever is missing. To change some values, use `Settings::update()`.
- Commands validate their input and fail, since `Settings::sanitize()` silently replaces invalid values.
- **Never accept a secret as an argument, and never print one.**
- `--debug` is a global WP-CLI flag, so commands cannot use it as their own.

### Email log

- Table `{prefix}smtp_logs`, created with `dbDelta()` by `Log_Repository::maybe_upgrade()` (schema version in the `smtp_db_version` option).
- Only metadata is stored: recipient, Cc, Bcc, Reply-To, From, subject, status, error, provider, connection, content type, Message-ID and how long sending took. **Never store headers or attachments.** The message body is stored only when the Store email content setting asks for it (see below).
- Schema version 3 adds `cc`, `bcc`, `reply_to`, `from_address`, `content_type`, `message_id` and `duration_ms`, which `Logger` fills (`Log_Repository::DETAIL_COLUMNS`), and `headers` and `initiator`, which nothing fills yet. Schema version 4 adds `message` and `content_status` (`stored`, `protected` or NULL), which `Logger` fills when Store email content asks for it. The repository keeps the two together: when the table lacks one, it saves neither. Every new column is nullable and has no default, so older entries, and emails that never reached PHPMailer, stay empty. `maybe_upgrade()` saves the version only when every new column exists, because `dbDelta()` runs one `ALTER TABLE` per column and does not report a failed one; until then it retries every hour. The privacy lookup reads the address columns the table has, not the saved version, so an upgrade that is half done never skips a column that exists. `Log_Repository::insert()` falls back to the columns the table has, then to the basic columns, so a request that runs during the upgrade, or after a half done one, does not lose the entry.
- `Delivery_Tracker::inspect()` (the last `phpmailer_init` callback) reads the Cc, Bcc, Reply-To and From addresses and the content type from PHPMailer, because `wp_mail_succeeded` and `wp_mail_failed` do not carry them, and starts a timer. `keep()` reads the Cc, Bcc and Reply-To again (PHPMailer queues addresses with an internationalized domain until it builds the email, and an email that failed earlier keeps what `inspect()` read), adds the Message-ID only when PHPMailer built a new one for this email (WordPress reuses one PHPMailer, so an email that fails before it is built would otherwise get the previous ID; it is PHPMailer's ID and not the one an API provider returns) and the milliseconds since `inspect()`. `get_mail_details()` returns them for `Logger`, and nested emails keep their own.
- The `provider` column holds the slug of the provider that delivered the email, `default` for the WordPress mailer, or `other` when another plugin delivered it (it replaced `wp_mail()`, short-circuited it with `pre_wp_mail`, or changed PHPMailer after the provider configured it). `Delivery_Tracker` decides which; the Settings, Test and Email log tabs warn when another plugin controls outgoing email.
- Microsoft rotates refresh tokens: every exchange returns a new one and the old one expires after about 90 days. `Providers\Microsoft` stores the newest in `Credentials` under `microsoft_rotated_refresh_token_{md5 of client ID and configured token}` (not the tenant, so editing it keeps the token), so a new configured token (field or `SMTP_MICROSOFT_REFRESH_TOKEN`) starts over. The daily `smtp_microsoft_refresh_tokens` cron event renews the token of every Microsoft connection, fires `smtp_microsoft_token_refresh_failed` (which sends a failure alert) when Microsoft refuses one, and prunes stored tokens no connection uses; changes to `smtp_settings` and `smtp_connections` prune them too. `Credentials` writes re-read the option from the database, so a cached copy never puts back an old secret.
- Entries older than the retention are deleted daily by the `smtp_purge_logs` cron event. `Log_Settings` is the only class that knows the retention: `SMTP_LOG_RETENTION_DAYS` constant (locks the field), then the value saved in the `smtp_log_settings` option from the Settings tab or `wp smtp settings set log_retention_days=N`, then 30. `0` keeps entries forever. The `smtp_log_retention_days` filter runs last. `Logger` and `Privacy` both read it from `Log_Settings`, so the privacy policy text stays in sync.
- The View action of the log shows the row it already has (`src/log/log-details.jsx`), so a new stored field needs a DataViews field in `src/log/fields.js`. The REST list adds `hint` to failed entries with `Error_Hints::get_for_error()`. Connect failures store the same message for an unknown host and a closed port, and a rejected login stores no SMTP code.
- Store email content (`Log_Settings`): `off` (default) or `failed`. Sent emails never have their body stored. `SMTP_LOG_CONTENT` constant (locks the field), then the `content` key of `smtp_log_settings` from the Settings tab or `wp smtp settings set log_content=failed`, then `off`. A value that is not a mode means `off`. The body goes to the `message` column and `content_status` is `stored`. `Protected_Emails` finds emails with a login link (password reset, new user, multisite welcome, email change and privacy request confirmation) by the links in their body, and any link to `wp-login.php` counts. The multisite welcome emails can send a password without such a link, so it also remembers the password core passes to `update_welcome_email` and `update_welcome_user_email` and protects a body that contains it. Their body is never stored: when the setting would store it, `content_status` is `protected`. No screen shows it yet. `SMTP_LOG_CONTENT_RETENTION_DAYS` constant, then the saved `content_retention_days` (`wp smtp settings set log_content_retention_days=N`), then 7, always 1 to 30. The daily purge then sets `message` and `content_status` to NULL and keeps the entry (`Log_Repository::purge_content()`), also when storing is off or entries are kept forever. The `smtp_log_store_content` filter can refuse other emails. The body is not returned by the REST API yet, and `get_items()` does not select it. Code that returns it must check `manage_options` for each item, because `smtp_log_capability` can let other roles read the log. The privacy export includes it, the eraser and the retention purge delete it with the entry, and the policy text says when it is stored.
- `Log_Actions` handles the delete requests of the Email log tab (row, bulk and Clear log) on `load-tools_page_smtp`. The DataViews delete action, bulk Delete and Clear log submit POST forms. Each request checks its nonce and `manage_options`, deletes with `Log_Repository::delete()` or `clear()` (batched, like the purge), and redirects with a `smtp_log_deleted` result that `Log_Actions::get_notice()` turns into a notice.
- `Failure_Notice` shows users with `manage_options` how many emails failed in the last 24 hours, on every admin screen except Tools > SMTP. Dismissing it stores the time in the `smtp_failures_dismissed` user option, per site on a network, and it comes back when a newer email fails.
- `Privacy` registers a personal data exporter and eraser (key `smtp`) that find entries by address (recipient, Cc, Bcc, Reply-To or From, see `Log_Repository::ADDRESS_COLUMNS`), and adds suggested text to the privacy policy guide. The export only shows the address of the requester in each field, never the other people on the email. For the administration email, and the From or Reply-To of a connection, only the recipient, Cc and Bcc are searched, as those are on most entries. Keep that text in sync with what the log stores.

### Site Health

- `Site_Health` adds four direct tests (default connection not configured, failed emails in the last 24 hours, another plugin controls outgoing email, Generic SMTP with a Microsoft 365 server) and one asynchronous test per configured SMTP connection, which only opens the port of the server. It is registered outside `is_admin()`, since Site Health also runs the tests on a cron event.
- The host, port, encryption and authentication are read from a PHPMailer instance configured by the provider, because some providers set the host in code. A `configure` callback therefore also runs without an email, so it must not send, count or print anything. Providers with `send` have no server to test.
- The REST route `smtp/v1/site-health/connection` needs `view_site_health_checks` and takes a connection ID. **Never let it take a host**: it would allow scanning other servers.
- The Info section picks its values one by one. **Never add usernames, passwords, tokens or webhook URLs to it.**

### Alerts

- A channel implements `Alerts\Alert_Channel` and is registered through the `smtp_alert_channels` filter. Channels only format and deliver an `Alert`; the dispatcher decides when.
- Alerts are delivered in the background, one `smtp_send_alert` cron event per channel. The filter, throttle and failure count run in the request where the email failed; `Alert_Dispatcher::deliver()` sends and records the delivery error. The event stores alert metadata only, never channel secrets. The test alert is sent right away. Pending events are removed on deactivation and uninstall.
- A channel that POSTs to an HTTP API extends `Alerts\Http_Channel` and sends with `post_json()` or `post_form()`. They use a safe request without redirects, accept any 2xx answer and remove the URL and header values from error messages. Pass extra secrets, such as a value a header only holds encoded or a token in the URL, as the last argument of either method. **Never send a channel request any other way.**
- The JSON of `Webhook_Channel::build_payload()` is a public contract, documented in `readme.md`. Adding a key keeps `PAYLOAD_VERSION`; removing or changing one raises it.
- Channels read the texts of an alert from `Alerts\Alert_Message` and only add their own markup and escaping. The title has a `%s` placeholder for the site.
- `Privacy::get_policy_text()` names the enabled and configured channel with its `get_label()`.
- **A channel must never use `wp_mail()`**: alerts exist because email may be broken. A static guard in `Alert_Dispatcher` stops a failure raised while dispatching from triggering another alert.
- Options: `smtp_alert_settings` (`channels`: the non-secret fields of every channel, with its `enabled` switch, `'1'` or `'0'`; each channel that is switched on and configured receives the alert. The `channel` key of 1.2.0, a single selected channel ID, still counts as that channel's switch until the settings are saved again) and `smtp_alert_state` (per channel: last sent, throttled count, last delivery error), both removed on uninstall. Values of `password` channel fields go to `Credentials` under `alert:{channel}:{field}`; secrets saved under the old `alert_{channel}_{field}` key are moved when first used.
- A channel field can name a `constant` (Slack: `SMTP_SLACK_WEBHOOK_URL`, WhatsApp: `SMTP_WHATSAPP_ACCESS_TOKEN`, Twilio: `SMTP_TWILIO_SECRET`, Discord: `SMTP_DISCORD_WEBHOOK_URL`, Telegram: `SMTP_TELEGRAM_BOT_TOKEN`, Webhook: `SMTP_WEBHOOK_URL`, Microsoft Teams: `SMTP_TEAMS_WEBHOOK_URL`). `Alert_Settings::is_locked()` and `get_channel_values()` handle it: a defined constant wins, the field is disabled and never saved. Constants skip `sanitize_settings()`, so `is_configured()` must validate the value. A constant does not switch the channel on.
- Alerts are throttled per channel (15 minutes by default); failures in between are reported in the next alert, and so are the failures of an alert that could not be delivered. A channel with several recipients sets `partial` to true in the data of its `WP_Error` when some of them received the alert, so those are not counted twice.
- Alert messages contain the same metadata as the log (error, recipients, subject), never the body.

### Hooks provided

- `smtp_providers` (filter): add or modify providers.
- `smtp_error_hints` (filter): add, replace or remove the rules (`id`, `regex`, `hint`) that explain a failed email. They are checked in order on the connection log and the first match wins, so specific rules go before general ones.
- `smtp_log_enabled` (filter): return `false` to skip logging an email. Receives the mail data and the status.
- `smtp_log_store_content` (filter): return `false` to keep the message body of an email out of the log. Only runs when the setting would store it. Receives the default `true`, the mail data and the status. It cannot allow the body of an email with a login link.
- `smtp_log_retention_days` (filter): days to keep log entries. Receives the days from the constant, the saved setting or the default `30`, and runs last; `0` or less disables the purge.
- `smtp_failure_notice_period` (filter): seconds the recent failures admin notice looks back. Default one day.
- `smtp_rate_limits` (filter): change the sending limits of a provider. Receives the limits, the provider slug and the connection ID.
- `smtp_connection_for_email` (filter): pick the connection an email is sent through. Receives the connection ID (`default`) and the mail data.
- `smtp_connection_fallback` (action): an email asked for an unknown or incomplete connection and goes through the default one. Receives the ID asked for, the reason (`unknown` or `incomplete`) and the mail data. It does not fire for emails sent while one of its listeners runs.
- `smtp_timeout` (filter): seconds PHPMailer waits for the SMTP server to connect and to answer each command. Default `15`; `0` or less keeps the PHPMailer default (300). Receives the provider slug.
- `smtp_alert_channels` (filter): add alert channels (`Alert_Channel` instances).
- `smtp_alert_enabled` (filter): return `false` to skip the alert for a failed email. Receives the `Alert`.
- `smtp_alert_throttle` (filter): seconds between two alerts on the same channel. Default `900`; `0` disables throttling.
- `smtp_alert_background` (filter): return `false` to send the alert in the request where the email failed, for sites where WP-Cron does not run. Receives the channel ID.
- `smtp_teams_webhook_hosts` (filter): domains a Microsoft Teams Workflows webhook URL can be on. Default `logic.azure.com` and `api.powerplatform.com`.

## Coding Standards

Enforced by `phpcs.xml.dist` (WordPress, WordPress-Extra, WordPress-Docs and PHPCompatibilityWP):

- **PHP minimum version**: 7.4. **WordPress minimum version**: 6.6.
- **Node version**: 24 (see `.nvmrc`). The email log app uses DataViews.
- **Namespace**: `WordPress\SMTP\` (PSR-4, mapped to `includes/`). Test helpers use `WordPress\SMTP\Test_Utils\` (mapped to `tests/phpunit/utils/`).
- Use tabs for indentation, and Yoda conditions.
- Text domain: `smtp`.
- Global prefixes: `wp_smtp`, `WP_SMTP`, `smtp`, `WordPress\SMTP`.
- All public methods and classes in `includes/` must have PHPDoc blocks with `@since`.
- Do **not** add docblocks to unit test classes or methods (excluded in `phpcs.xml.dist` for `tests/*`).
- Sanitize input, escape output, and use `$wpdb->prepare()` for every query with dynamic values.
- PHPMailer exposes camelCase properties (`$phpmailer->SMTPSecure`); wrap those lines with the `UsedPropertyNotSnakeCase` `phpcs:disable`/`phpcs:enable` comments, as in `Provider_Registry::configure_generic()`.
- All user-facing text must be in English and translatable.
- Ensure `composer lint` and `composer phpstan` pass before considering a change complete.
- Don't add new entries to `phpstan-baseline.neon`; fix the error instead.

## Development Commands

All commands run from the plugin root.

| Command | Purpose |
|---|---|
| `composer install` | Install PHP dependencies, including the PHPCS tooling and PHPUnit |
| `composer lint` | Run PHPCS with `phpcs.xml.dist` |
| `composer phpstan` | Run PHPStan (level 5) with `phpstan.neon.dist` |
| `composer format` | Fix coding standards issues with PHPCBF |
| `npm ci` | Install Node dependencies (`@wordpress/env`, `@wordpress/scripts`, `@wordpress/dataviews`) |
| `npm run build` | Build the email log app into `assets/build/` |
| `npm run start` | Build the email log app in watch mode |
| `npm run lint:js` | Lint the JavaScript of the email log app |
| `npm run lint:css` | Lint the CSS of the email log app |
| `npm run test:js` | Run the JavaScript unit tests (Vitest) |
| `npm run wp-env:start:tests` | Start the Docker based test stack (requires Docker) |
| `npm run wp-env:stop:tests` | Stop the test stack |
| `npm run test-php` | Run PHPUnit inside the test stack |
| `npm run test-php-coverage` | Run PHPUnit with a Clover coverage report in `build/logs/` |
| `npm run wp-env start` | Start the development site |

**Run a single test class or method:**

```bash
npm run test-php -- --filter Settings_Tests
npm run test-php -- --filter Settings_Tests::test_sanitize_is_idempotent
```

## Tests

- `tests/phpunit/tests/` — all PHPUnit test classes, one per class in `includes/` and named `<Class>_Tests` (for example `Settings_Tests`, `Admin/Admin_Page_Tests`). Files end in `_Tests.php`, which is what `phpunit.xml.dist` picks up.
- `tests/phpunit/utils/` — shared helpers, as traits (`With_Log_Table`, `With_PHPMailer`), `Alerts\Fake_Channel`, an alert channel that records what it receives, and `Alerts\Fake_Http_Channel`, which exposes the request helpers of `Http_Channel`.
- `tests/phpunit/utils/` — shared helpers, as traits (`With_Log_Table`, `With_PHPMailer`, `With_SMTP_Server`, which starts `smtp-server.php` as a local SMTP server), and `wp-cli-stub.php`, a stand-in for WP-CLI, which is not loaded in the test stack.
- `tests/phpunit/bootstrap.php` — loads the Composer autoloader and the WordPress test suite, and forces the plugin to be active.
- Test classes extend `WP_UnitTestCase` and use `set_up()` / `tear_down()`.
- The log table is created with `dbDelta()`, which the WordPress test suite turns into a temporary table. Call `create_log_table()` (from `With_Log_Table`) in `set_up()` for any test that sends mail or touches the log.
- Constants can not be undefined in PHP. Tests that need a constant use a unique name (for example `SMTP_TESTS_LOCKED_TOKEN`) and attach it to a provider through the `smtp_providers` filter.

### Test Enforcement

- Every new class, method or behavior change in `includes/` **must** come with tests in the matching file under `tests/phpunit/tests/`. A bug fix needs a test that fails without the fix.
- Run `npm run test-php` and `composer lint` locally before pushing. Do not mark a task as done while either fails.
- Security-sensitive behavior must always be covered: secrets are never printed or logged, output is escaped, capability and nonce checks reject unauthorized requests, and credentials are redacted from the test email connection log.
- CI runs on every pull request to `trunk` and `feature/**`:
  - `php-test.yml` runs the PHPUnit suite across the PHP and WordPress matrix, including the oldest supported PHP and WordPress versions. The minimum WordPress version is 6.6.
  - `php-lint.yml` runs `composer lint` and `composer phpstan`.
  - `js-test.yml` runs the JavaScript lint, style lint and unit tests, and builds the email log app.
  - `build-plugin-zip.yml`, `plugin-check.yml` and `deploy.yml` run `npm run build`, because `assets/build/` ships with the plugin.
- All of these workflows must be green before merging. Configure them as required status checks in the branch protection rules of `trunk`.
- Never skip, delete or weaken a test to make a change pass. Fix the code or discuss the test change in the pull request.

## Key Files

- `smtp.php` — plugin header, `WP_SMTP_*` constants, PHP/autoloader requirement notices, activation and deactivation hooks.
- `includes/Plugin_Main.php` — the composition root. Add new components here.
- `includes/Settings.php` — the only class that knows how a field value is resolved and sanitized.
- `includes/Credentials.php` — the only class that touches secrets.
- `includes/Provider_Registry.php` — the provider contract and the Generic SMTP provider.

## Release Process

Current version: `1.3.0` (declared in the `smtp.php` header and the `WP_SMTP_VERSION` constant).

1. Bump the version in the `smtp.php` header (`Version:`), and the `WP_SMTP_VERSION` constant in `smtp.php`. Keep both locations in sync.
2. Check every `@since` tag against the version actually being released. The version a contributor wrote when opening a PR can be wrong by release time (for example `@since 1.2.1` in a PR, but the release ships as `1.3.0`). Search with `grep -rnE "@since" --include=*.php smtp.php uninstall.php includes/` (also search `n.e.x.t`, `NEXT`, `x.x.x`, `TBD`) and:
   - Replace any placeholder (`n.e.x.t`, `NEXT`, `x.x.x`, `TBD`) with the release version.
   - Replace any `@since` that is higher than the release version, or that points to a version that is not this release, for code added in this release, with the release version.
   - Confirm that no code added in this release carries an older version, and that `@since` of existing code was not changed. Use `git diff <previous-tag>...HEAD` to see what was added.
   - Do the same for `@deprecated` and for versions mentioned in `_deprecated_*()` calls and in docblocks of hooks (`apply_filters`/`do_action`).
   The release must not be tagged while any `@since` is a placeholder or a version that will never be published.
3. Update the `readme.txt` **Changelog** section with a summary of notable changes.
4. Update the `readme.txt` **Stable tag** to match the new version, and **Tested up to** when needed.
5. Build the distribution with production dependencies only: `composer install --no-dev -o`. Files excluded from the release are listed in `.distignore`.
6. Open a pull request, get it merged into `trunk` and tag the release.

There is no deploy workflow in this repository yet: publishing to WordPress.org is done by the Plugins Team, not from CI. Do not add or describe an automated deploy until a workflow exists.

## CI/CD

- `.github/workflows/php-lint.yml` — runs `composer lint` and `composer phpstan` on pushes to `trunk` and on pull requests when PHP, PHPCS or PHPStan files change.
- `.github/workflows/php-test.yml` — starts the `wp-env` test stack and runs `npm run test-php` across the PHP and WordPress matrix, when PHP, test or tooling files change.
- `.github/workflows/props-bot.yml` — runs [Props Bot](https://github.com/WordPress/props-bot-action) on pull requests to comment the list of contributors to credit. Add the `props-bot` label to refresh it.
- Documentation goes in `/docs/` (if added) and must be listed in `.distignore`.

## Contribution Guidelines

- All code is licensed under **GPL-2.0-or-later**.
- Open issues and pull requests on [GitHub](https://github.com/WordPress/smtp).
- Keep the plugin minimal: prefer extension points (filters) over built-in features.
