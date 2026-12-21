# SMTP

![SMTP](.wordpress-org/banner-1544x500.png)

![Required PHP Version](https://img.shields.io/wordpress/plugin/required-php/smtp?label=Requires%20PHP) ![Required WordPress Version](https://img.shields.io/wordpress/plugin/wp-version/smtp?label=Requires%20WordPress) ![WordPress Tested Up To](https://img.shields.io/wordpress/plugin/tested/smtp?label=WordPress) [![GPL-2.0-or-later License](https://img.shields.io/github/license/wordpress/smtp.svg?label=License)](https://www.gnu.org/licenses/gpl-2.0.html)

![Plugin Version](https://img.shields.io/wordpress/plugin/v/smtp?label=Version) ![WordPress.org Rating](https://img.shields.io/wordpress/plugin/rating/smtp?label=WP.org%20Rating) ![WordPress Plugin Downloads](https://img.shields.io/wordpress/plugin/dt/smtp?label=WP.org%20Downloads) ![WordPress Plugin Active Installs](https://img.shields.io/wordpress/plugin/installs/smtp?label=WP.org%20Active%20Installs) [![WordPress Playground Demo](https://img.shields.io/wordpress/plugin/v/smtp?logo=wordpress&logoColor=FFFFFF&label=Live%20Demo&labelColor=3858E9&color=3858E9)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/WordPress/smtp/trunk/.wordpress-org/blueprints/blueprint.json)

[![PHP Unit Testing](https://github.com/WordPress/smtp/actions/workflows/php-test.yml/badge.svg)](https://github.com/WordPress/smtp/actions/workflows/php-test.yml) [![PHP Linting](https://github.com/WordPress/smtp/actions/workflows/php-lint.yml/badge.svg)](https://github.com/WordPress/smtp/actions/workflows/php-lint.yml) [![codecov](https://codecov.io/gh/WordPress/smtp/graph/badge.svg)](https://codecov.io/gh/WordPress/smtp)

> SMTP plugin for WordPress. [View on WordPress.org →](https://wordpress.org/plugins/smtp/)

Send WordPress emails through an SMTP server, with an extensible provider API and a simple email log.

This is the technical documentation for developers. The user-facing description lives in [`readme.txt`](readme.txt).

- Requires WordPress 6.3+ and PHP 7.4+.
- Namespace `WordPress\SMTP\`, slug and text domain `smtp`.
- Repository: [github.com/wordpress/smtp](https://github.com/wordpress/smtp)

## Constants

Constants defined in `wp-config.php` override the saved value and lock the field in the settings screen. They are the recommended way to provide credentials in production.

| Constant | Field |
|---|---|
| `SMTP_HOST` | Host |
| `SMTP_PORT` | Port |
| `SMTP_ENCRYPTION` | Encryption (`none`, `ssl` or `tls`) |
| `SMTP_USER` | Username |
| `SMTP_PASSWORD` | Password |
| `SMTP_FROM_EMAIL` | From email |
| `SMTP_SLACK_WEBHOOK_URL` | Slack webhook URL (Alerts tab) |
| `SMTP_WHATSAPP_ACCESS_TOKEN` | WhatsApp access token (Alerts tab) |
| `SMTP_TWILIO_SECRET` | Twilio API key secret or Auth Token (Alerts tab) |
| `SMTP_DISCORD_WEBHOOK_URL` | Discord webhook URL (Alerts tab) |
| `SMTP_WEBHOOK_URL` | Webhook URL (Alerts tab) |

## Adding a provider

Providers are added with the `smtp_providers` filter. A provider configures the `PHPMailer` instance used by `wp_mail()`, so it works with any service that offers SMTP. Providers that send through an HTTP API are supported too, see below. The built-in Generic SMTP, Google (Gmail API), Brevo, Werkmail, SendLayer and Microsoft (Graph API) providers are registered through the same filter.

```php
add_filter( 'smtp_providers', function ( $providers ) {
	$providers['my-provider'] = array(
		'label'     => 'My provider',
		'required'  => array( 'api_user' ),
		'fields'    => array(
			'api_user' => array(
				'label'    => 'API user',
				'type'     => 'text',
				'constant' => 'MY_PROVIDER_USER',
			),
			'api_key'  => array(
				'label'    => 'API key',
				'type'     => 'password',
				'constant' => 'MY_PROVIDER_KEY',
			),
		),
		'configure' => function ( $phpmailer, $values ) {
			$phpmailer->isSMTP();
			$phpmailer->Host     = 'smtp.my-provider.example';
			$phpmailer->Port     = 587;
			$phpmailer->SMTPAuth = true;
			$phpmailer->Username = $values['api_user'];
			$phpmailer->Password = $values['api_key'];
		},
	);

	return $providers;
} );
```

| Key | Description |
|---|---|
| `label` (string) | Name shown in the provider select. Required. |
| `configure` (callable) | Receives the `PHPMailer` instance and the resolved field values. Required unless `send` is set. |
| `send` (callable) | For providers that send through an HTTP API instead of SMTP. See below. |
| `fields` (array) | Settings fields, keyed by field key. |
| `required` (string[]) | Field keys that must have a value before the provider is used. Until then, mail is sent as usual. |
| `required_if` (array) | Field keys that must have a value when another field is enabled, as `field => condition field` pairs. For example `array( 'password' => 'auth' )`. |
| `rate_limits` (array) | Optional default sending limits, see [Sending limits](#sending-limits). |

Each field accepts:

| Key | Description |
|---|---|
| `label` | Field label. |
| `type` | `text` (default), `number`, `email`, `password`, `select` or `checkbox`. |
| `default` | Value used when nothing is saved. |
| `options` | Value => label pairs, for `select`. |
| `description` | Help text. |
| `constant` | Name of a constant that overrides the value and locks the field. |
| `max` | Highest accepted value of a `number` field. Higher values are rejected by `wp smtp settings set` and reset to the default on the settings screen, with a notice. |

Fields of type `password` are stored apart from the other settings, are never printed back into the page, and are redacted from the connection log of the test email.

Providers with an invalid definition (no label, no `configure` or `send`, or one that is not callable) are ignored.

### HTTP API providers

A provider that does not use SMTP sets a `send` callback. `wp_mail()` still builds the email as usual: it parses the headers, recipients and attachments, applies the From, content type and charset filters, and runs `phpmailer_init`. Then, instead of sending it, PHPMailer calls `send` with the ready `PHPMailer` instance and the resolved field values.

```php
'send' => function ( $phpmailer, $values ) {
	$response = wp_remote_post(
		'https://api.my-provider.example/send',
		array(
			'timeout' => $phpmailer->Timeout,
			'headers' => array( 'Authorization' => 'Bearer ' . $values['api_key'] ),
			'body'    => array(
				'from'    => $phpmailer->From,
				'to'      => wp_list_pluck( $phpmailer->getToAddresses(), 0 ),
				'subject' => $phpmailer->Subject,
				'html'    => $phpmailer->Body,
				'text'    => $phpmailer->AltBody,
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return new WP_Error( 'my_provider_error', wp_remote_retrieve_body( $response ) );
	}

	return true;
},
```

- Return `true` when the email was accepted, or a `WP_Error`. Its message becomes the `wp_mail_failed` error, so it shows up in the email log, the alerts and the test email result. Values of `password` fields are redacted from it, also when they are base64, URL or JSON encoded.
- The email is available through the usual PHPMailer accessors: `getToAddresses()`, `getCcAddresses()`, `getBccAddresses()`, `getReplyToAddresses()`, `getAttachments()`, `getCustomHeaders()`, `Body`, `AltBody`, `ContentType` and `CharSet`. APIs that accept a raw email can use `getSentMIMEMessage()`.
- Use `$phpmailer->Timeout` (see `smtp_timeout`) as the request timeout. There are no automatic retries.
- Never call `wp_mail()` from `send`. That email fails, so the one in progress is not changed.
- The plugin only uses its own PHPMailer when `wp_mail()` would create the default one. If another plugin already replaced it, the email is sent by that plugin, without the provider.

The built-in Google provider (`includes/Providers/Google.php`) is a complete example: it exchanges a refresh token for an OAuth access token, caches it in a transient, and posts the raw MIME message to the Gmail API.

### Bounce and spam events

An API accepts an email and can still fail to deliver it later, which the `send` callback cannot know. A provider that can report this adds a `webhook` callback. The plugin then listens on `POST /wp-json/smtp/v1/events/{provider}` (see `Bounce_Handler::get_url()`), calls it for every connection that uses the provider, and marks the matching log entry as `bounced`.

```php
'webhook' => function ( $request, $values ) {
	if ( ! hash_equals( $values['webhook_secret'], (string) $request->get_header( 'x-my-provider-secret' ) ) ) {
		return new WP_Error( 'my_provider_unauthorized', 'Wrong secret.' );
	}

	$events = array();
	foreach ( (array) $request->get_json_params() as $item ) {
		$events[] = array(
			'type'      => 'bounce', // Or `complaint` for a spam report.
			'recipient' => $item['email'],
			'reason'    => $item['reason'],
		);
	}

	return $events;
},
```

- The callback receives the `WP_REST_Request` and the resolved field values of one connection. It must check that the request comes from the provider and return a `WP_Error` when it does not. Return an array of events once it does, even an empty one. Compare secrets with `hash_equals()`.
- An event has `type` (`bounce` or `complaint`), `recipient` and an optional `reason`. At most 100 events are handled per request.
- An event is matched to the newest `sent` entry of the same provider and connection for that address, up to 7 days old (`smtp_bounce_window`). Events that match nothing are ignored, so they never raise an alert.
- A matched entry gets the status `bounced`, `smtp_email_bounced` fires and the alert channels are told, with the usual throttling.
- Only temporary or unrecoverable problems the provider reports itself are covered. Plain SMTP has no webhook: its bounces go to the Return-Path mailbox.

### Google (Gmail API)

Slug `google`. Fields and constants:

| Field | Constant | Type |
| --- | --- | --- |
| `google_client_id` | `SMTP_GOOGLE_CLIENT_ID` | text |
| `google_client_secret` | `SMTP_GOOGLE_CLIENT_SECRET` | password |
| `google_refresh_token` | `SMTP_GOOGLE_REFRESH_TOKEN` | password |

The refresh token needs the `https://www.googleapis.com/auth/gmail.send` scope. Access tokens are cached per client ID and refresh token in `smtp_google_token_*` transients, until a minute before they expire, and dropped when Gmail answers 401. Gmail sends from the account of the refresh token, or from one of its verified _Send mail as_ addresses.

### Brevo

Slug `brevo`. Fields and constants:

| Field | Constant | Type |
| --- | --- | --- |
| `brevo_api_key` | `SMTP_BREVO_API_KEY` | password |
| `brevo_webhook_secret` | `SMTP_BREVO_WEBHOOK_SECRET` | password |

Sends through the [Brevo transactional email API](https://developers.brevo.com/reference/sendtransacemail) (`POST /v3/smtp/email`), with the API key in the `api-key` header. The API does not take a raw MIME message, so the request is built from the PHPMailer recipients, Reply-To (only the first one, Brevo accepts one), custom headers, content and attachments. Inline (`cid:`) images are sent as regular attachments. The From email must be a sender or domain verified in Brevo.

The webhook secret is optional. Set it to hear about emails Brevo accepted and then bounced. In Brevo, add a transactional webhook for _Hard bounce_, _Blocked_, _Invalid email_ and _Spam_ that calls `https://example.com/wp-json/smtp/v1/events/brevo`, with the secret as a Bearer token (the `auth` object of the webhook API) or as the password of the URL (`https://user:secret@example.com/...`). A hard bounce, block or invalid address is a bounce and a spam report is a complaint. A soft bounce is temporary and is ignored.

### SendLayer

Slug `sendlayer`. Fields and constants:

| Field | Constant | Type |
| --- | --- | --- |
| `sendlayer_api_key` | `SMTP_SENDLAYER_API_KEY` | password |

Sends through the [SendLayer email API](https://developers.sendlayer.com/api-reference/endpoint/email) (`POST /api/v1/email`), with the API key as a Bearer token. The API does not take a raw MIME message, so the request is built from the PHPMailer recipients, Reply-To addresses, custom headers, content and attachments. SendLayer drops inline attachments, so inline (`cid:`) images are sent as regular attachments. The From email must use a domain verified in SendLayer.

### Microsoft

Slug `microsoft`. Fields and constants:

| Field | Constant | Type |
| --- | --- | --- |
| `microsoft_tenant` | `SMTP_MICROSOFT_TENANT` | text (default `common`) |
| `microsoft_client_id` | `SMTP_MICROSOFT_CLIENT_ID` | text |
| `microsoft_client_secret` | `SMTP_MICROSOFT_CLIENT_SECRET` | password |
| `microsoft_refresh_token` | `SMTP_MICROSOFT_REFRESH_TOKEN` | password |

Sends through the [Microsoft Graph `sendMail` API](https://learn.microsoft.com/graph/api/user-sendmail) (`POST /me/sendMail`) as a base64 encoded MIME message, for Microsoft 365 and Outlook.com accounts. It needs an app registered in Microsoft Entra ID with the delegated `Mail.Send` permission. The refresh token needs the `Mail.Send` and `offline_access` scopes. Access tokens are cached per tenant, client ID and refresh token in `smtp_microsoft_token_*` transients, until a minute before they expire, and dropped when Graph answers 401. Microsoft sends from the account of the refresh token, or from an alias it may send as. It replaces SMTP AUTH (basic authentication), which Exchange Online is retiring.

## Multiple connections

A connection is a provider with its own settings, credentials, From address and sending limits. The settings saved under _Tools > SMTP > Settings_ are the **default connection**, so existing sites keep working unchanged. Add the others from the same _Settings_ tab with **Add connection**: the ID used in code (such as `sponsors`) is generated from the name.

Emails use the default connection, unless the connection is picked for that email:

```php
// Send one email through a connection.
wp_smtp_mail( 'sponsors', 'recipient@example.com', 'Subject', 'Message' );

// Or route emails you do not send yourself, such as the ones of another plugin.
add_filter( 'smtp_connection_for_email', function ( $connection_id, $mail_data ) {
	if ( false !== strpos( (string) $mail_data['subject'], 'Sponsor' ) ) {
		return 'sponsors';
	}

	return $connection_id;
}, 10, 2 );
```

`wp_smtp_mail()` takes the connection ID first and then the arguments of `wp_mail()`. The filter receives the connection ID (`default` unless another callback changed it) and the email data (`to`, `subject`, `message`, `headers` and `attachments`). An unknown connection, or one that is not fully configured, falls back to the default connection, so the email is still sent. The `smtp_connection_fallback` action fires in that case, with the ID that was asked for and the reason (`unknown` or `incomplete`), so you can log it or alert someone.

Other plugins list the connections without any access to the credentials:

```php
foreach ( wp_smtp_get_connections() as $id => $connection ) {
	// $connection['label'], ['provider'], ['configured'] and ['rate_limits'].
}
```

PHP turns an ID made only of digits, like `2024`, into an integer array key. Cast it with `(string) $id` before you return it from the `smtp_connection_for_email` filter.

Notes:

- The mailbox used to authenticate (the username) and the From address are separate fields, so a connection can send from a different address than the one it logs in with. A provider can still reject From addresses it does not own.
- Constants such as `SMTP_HOST` only configure the default connection.
- Each connection has its own sending limits, see [Sending limits](#sending-limits). The `smtp_rate_limits` filter also receives the connection ID.
- The email log has a **Connection** column once there is more than one connection.
- Deleting a connection also deletes its saved credentials. `wp smtp` commands only handle the default connection for now.

## Sending limits

Email providers limit how much you can send. A provider can declare its limits with the optional `rate_limits` key, and every value is optional, since not every provider publishes a limit for every interval:

```php
$providers['my-provider'] = array(
	// ...
	'rate_limits' => array(
		'per_second'  => 2,
		'per_minute'  => 60,
		'per_hour'    => 500,
		'per_day'     => 2000,
		'concurrency' => 1,
		// For services that count recipients instead of messages.
		'recipients'  => array( 'per_day' => 5000 ),
	),
);
```

| Key | Description |
|---|---|
| `per_second`, `per_minute`, `per_hour`, `per_day` | Maximum number of messages in that interval. |
| `concurrency` | Maximum number of simultaneous connections or sending operations. |
| `recipients` | The same interval keys, for the maximum number of recipients. |

Limits resolve in this order:

1. The default declared by the provider.
2. The value saved under _Tools > SMTP > Sending limits_, for the active provider. It covers the message limits and `concurrency`, since the right values often depend on the account or plan.
3. The `smtp_rate_limits` filter, which receives `$limits` and the provider slug.

Other plugins read the result with `wp_smtp_get_rate_limits( $provider = '' )`, which defaults to the active provider of the default connection. For the limits of each connection use `wp_smtp_get_connections()`. Keys without a known limit are missing, so the result is an empty array when there are none:

```php
if ( function_exists( 'wp_smtp_get_rate_limits' ) ) {
	$limits = wp_smtp_get_rate_limits();
	$per_minute = $limits['per_minute'] ?? null;
}
```

The values are configured limits, not the remaining capacity: the same account may be shared with other applications. The plugin does not queue, delay or throttle email. It only reports the limits, so queue plugins can use them to schedule messages.

## WP-CLI

Set up and check a site without the admin screen:

```bash
wp smtp settings set host=smtp.example.com port=587 encryption=tls username=me@example.com
printf '%s' "$SMTP_PASSWORD" | wp smtp settings set password=-
wp smtp test someone@example.com
wp smtp status --format=json
```

To switch authentication off later and delete the saved password:

```bash
wp smtp settings set auth=no --remove-secret=password
```

| Command | Description |
|---|---|
| `wp smtp settings set [<setting>...] [--remove-secret=<keys>]` | Changes the given settings and keeps the others. Nothing is saved when a value is invalid. |
| `wp smtp test [<to>] [--connection-log]` | Sends a test email, to the admin email by default. Exits with a non-zero code on failure, with a hint on what to check when the problem is recognized. |
| `wp smtp status [--format=<format>]` | Shows the active provider, each setting and whether it comes from a constant, the database or the default. |

Like saving the admin form, `settings set` saves every field, so afterwards `status` reports `database` for all of them. The exceptions are fields set by a constant, which show `constant`, and passwords that were never set, which show `default`.

Passwords cannot be passed as arguments, since those end up in the shell history. Use `password=-` to read the value from STDIN, or to get a hidden prompt in a terminal. Passwords are never printed, and they are removed from the output of `--connection-log`.

Use `--remove-secret=password` to delete a saved password. It accepts the keys of password settings, separated by commas, and can be combined with other settings. It fails for a password set by a constant, and for a password that the same command sets.

## Other filters

| Filter | Description |
|---|---|
| `smtp_log_enabled` | Return `false` to skip logging an email. Receives `$enabled`, `$mail_data` and `$status` (`sent` or `failed`). |
| `smtp_log_retention_days` | Number of days log entries are kept. Default `30`. A value of `0` or less disables the purge. |
| `smtp_failure_notice_period` | Seconds the admin notice about failed emails looks back. Default one day. |
| `smtp_rate_limits` | Change the sending limits of a provider. Receives `$limits`, the provider slug and the connection ID. See [Sending limits](#sending-limits). |
| `smtp_connection_for_email` | Pick the connection an email is sent through. Receives `$connection_id` (`default`) and `$mail_data`. See [Multiple connections](#multiple-connections). |
| `smtp_connection_fallback` | Action. Fires when an email asked for a connection that does not exist or is not fully configured and goes through the default one. Receives `$connection_id`, `$reason` (`unknown` or `incomplete`) and `$mail_data`. It does not fire for emails sent while one of its listeners runs. |
| `smtp_timeout` | Seconds to wait for the SMTP server to connect and to answer each command. Default `15`. A value of `0` or less keeps the PHPMailer default of 300 seconds. |
| `smtp_email_bounced` | Action. Fires when a provider reports that an email it accepted bounced or was reported as spam. Receives the `$event` (`type`, `recipient`, `reason`, `error`) and the log `$entry`. See [Bounce and spam events](#bounce-and-spam-events). |
| `smtp_bounce_window` | Seconds after sending during which a bounce is matched to the email. Default 7 days. Receives `$seconds` and the provider slug. |
| `smtp_alert_channels` | Add alert channels. Receives an array of `WordPress\SMTP\Alerts\Alert_Channel` instances. |
| `smtp_alert_enabled` | Return `false` to skip the alert for a failed email. Receives `$enabled` and the `Alert`. |
| `smtp_alert_background` | Return `false` to send the alert right away instead of through WP-Cron. Receives `$background` and the channel ID. |
| `smtp_alert_throttle` | Minimum number of seconds between two alerts on the same channel. Default `900`. Receives `$seconds` and the channel ID. `0` sends an alert for every failure. |

## Migration from the legacy plugin

This plugin replaces the SMTP plugin by Sorin Iclanzan (1.x) that was published under the same slug, so sites upgrade in place and the activation hook does not run. `WordPress\SMTP\Migration` imports the legacy settings once, on `init` (and on activation).

| Legacy (`smtp_options`) | This plugin |
|---|---|
| `host` | Host, without a scheme |
| `port` | Port (`25` when invalid) |
| `smtp_secure` (`''`, `ssl`, `tls`) | Encryption (`none`, `ssl`, `tls`) |
| `username` | Username. Authentication is on when it is not empty, like before |
| `password` | Password, decrypted and stored as a secret |
| *(always the first user)* | From email and From name of user 1, with "Force From email" and "Force From name" on |

- Nothing is imported when `smtp_settings` already exists, or when the legacy plugin still has its activation placeholder (`http://localhost`, no username).
- The legacy option is never modified. It is deleted on uninstall, together with `smtp_legacy_migrated` and `smtp_migration_notice`.
- The legacy plugin encrypted the password with `mcrypt` (Rijndael-256, CBC) and a key hardcoded in its source. `mcrypt` was removed in PHP 7.2 and nothing else supports Rijndael-256, so the password is only imported on servers that still provide it. Otherwise an admin notice asks the user to enter it again.

## Email log

Every email sent with `wp_mail()` is logged in the `{prefix}smtp_logs` table with its recipient, subject, status, error and provider. The message body, headers and attachments are never stored. A daily cron event (`smtp_purge_logs`) deletes old entries.

## Alerts

The _Alerts_ tab sends a notification outside of email when `wp_mail()` fails, because a broken mailer cannot report itself. The built-in channels are Slack (Incoming Webhook), WhatsApp (Meta WhatsApp Cloud API), Twilio SMS, Discord (channel webhook), Telegram (bot message) and a generic webhook.

- Every channel has its own _Send failure alerts via_ switch (all off by default), and several can be on at once. Only the fields of the channels that are switched on are shown, and each one receives alerts once it is configured. The fields of the channels that are off are kept.
- The Slack webhook URL, the WhatsApp access token, the Twilio secret, the Discord webhook URL, the Telegram bot token and the generic webhook URL are stored as secrets through `Credentials` and never printed back.
- They can be defined with the `SMTP_SLACK_WEBHOOK_URL`, `SMTP_WHATSAPP_ACCESS_TOKEN`, `SMTP_TWILIO_SECRET`, `SMTP_DISCORD_WEBHOOK_URL`, `SMTP_TELEGRAM_BOT_TOKEN` and `SMTP_WEBHOOK_URL` constants in `wp-config.php` instead, which locks the field. Alerts still need the channel to be switched on in the tab.
- WhatsApp only accepts approved templates for messages a business starts, so the channel fills six numbered body variables of your template: site name, error, recipients, subject, number of failures and log link. It sends one message to each of up to 3 numbers. A success means the API accepted the message, not that it was delivered.
- Twilio SMS sends one plain text message of at most 306 characters to each of up to 3 numbers, without the log link. It signs in with an API key, or with the Account SID and Auth Token. A success means Twilio accepted the message, not that it was delivered.
- Discord messages cannot mention anyone: the text is escaped and `allowed_mentions` is empty. Webhooks of forum channels (with a thread) are not supported.
- Telegram sends the alert to one chat: a user, a group or a channel. The user must start the bot first, and a channel must have the bot as an administrator.
- The generic webhook posts a versioned JSON payload to an `https` URL. The URL must be public and answer without a redirect. See [Webhook payload](#webhook-payload).
- To avoid flooding a channel, at most one alert is sent every 15 minutes per channel. Failures in between are counted and reported with the next alert.
- Alerts are sent in the background through WP-Cron (the `smtp_send_alert` event), so a slow channel does not delay the request where the email failed. On a site with few visits an alert can arrive late. The test alert is sent right away.
- With `DISABLE_WP_CRON` set, a server cron job must run the due events, otherwise alerts are not sent. Return `false` from `smtp_alert_background` to send them right away instead.
- When an alert cannot be delivered, the error is shown in the tab. It never triggers another alert.
- The message contains the error, the recipients and the subject (the same metadata as the email log). Slack, WhatsApp, Discord, Telegram and the webhook also include a link to the failed entries of the log.

Add a channel by implementing `WordPress\SMTP\Alerts\Alert_Channel` and registering it:

```php
add_filter( 'smtp_alert_channels', function ( $channels ) {
	$channels[] = new My_Teams_Channel();

	return $channels;
} );
```

The IDs `slack`, `discord` and `webhook` are taken by the built-in channels.

A channel declares its fields (`text`, `url` or `password`), sanitizes them, says whether it is configured and delivers an `Alert`. It must never use `wp_mail()`.

A field can name a `constant`. When it is defined, it overrides the saved value and locks the field. The value of a constant is not passed to `sanitize_settings()`, so `is_configured()` has to validate it.

### Webhook payload

The _Webhook_ channel sends a `POST` request with a JSON body and the `User-Agent` `WordPress-SMTP/{version}`:

```json
{
	"version": 1,
	"event": "failure",
	"time": "2026-01-15T10:30:00+00:00",
	"site": {
		"name": "My Site",
		"url": "https://example.com/"
	},
	"email": {
		"error": "SMTP connect() failed.",
		"recipients": [ "jane@example.com" ],
		"subject": "Your order"
	},
	"failures": 1,
	"log_url": "https://example.com/wp-admin/tools.php?page=smtp&tab=log&status=failed"
}
```

| Key | Type | Value |
| --- | --- | --- |
| `version` | integer | Payload version, `1`. |
| `event` | string | `failure` for a failed email, `test` for a test alert. |
| `time` | string | Time of the event, ISO 8601 in UTC. |
| `site.name`, `site.url` | string | Name and home URL of the site. |
| `email.error` | string | Error message. |
| `email.recipients` | array of strings | Recipients of the failed email. |
| `email.subject` | string | Subject of the failed email. |
| `failures` | integer | Failed emails reported by this alert, counting the ones since the previous alert. |
| `log_url` | string | Failed entries of the email log. |

A test alert has the same keys. Its `email.error`, `email.subject` and `log_url` are empty strings, `email.recipients` is an empty array and `failures` is `1`, so check `event` before you count failures.

New keys can be added without changing `version`, so ignore the keys you do not know. Removing a key, renaming it or changing its type raises `version`.

- Any 2xx answer counts as delivered. Redirects are not followed, and the request times out after 5 seconds.
- The request is not signed. Keep the URL secret, as anyone who has it can post to it.
- The URL must use `https`. WordPress blocks local and private addresses and ports other than 443, 80 and 8080. To reach a service you host yourself on a private IPv4 address or another port, still over `https`, allow it with the core `http_request_host_is_external` and `http_allowed_safe_ports` filters.

## Development

```bash
composer install        # PHP dependencies and coding standards tooling
composer lint           # Run PHPCS
composer format         # Fix coding standards issues
npm ci                  # Node dependencies (@wordpress/env)
npm run wp-env:start:tests
npm run test-php        # Run PHPUnit in the test stack (requires Docker)
```

Run a single test class or method:

```bash
npm run test-php -- --filter Settings_Tests
```

See [`AGENTS.md`](AGENTS.md) for the project structure, coding standards and test requirements.

## Releasing

Build the distribution with production dependencies only:

```bash
composer install --no-dev -o
```

Files that are not part of the release are listed in `.distignore`.

## License

GPL-2.0-or-later.