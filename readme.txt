=== SMTP ===

Contributors:      wordpressdotorg
Tested up to:      7.2
Stable tag:        1.3.0
Requires at least: 6.6
Requires PHP:      7.4
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html
Tags:              smtp, email, mail, wp_mail, log

Send WordPress emails through an SMTP server, with an extensible provider API and a simple email log.

== Description ==

SMTP is a minimal, community-maintained plugin that sends the emails of your site through the SMTP server of your choice.

* **Simple settings:** host, port, encryption, authentication, From email and From name, Return-Path and Reply-To under _Tools > SMTP_.
* **Google (Gmail API):** send through a Google Workspace or Gmail account over the Gmail API with OAuth 2.0, without SMTP passwords.
* **Brevo:** send through the Brevo API with an API key, also where SMTP ports are blocked.
* **SendLayer:** send through the SendLayer API with an API key, also where SMTP ports are blocked.
* **Microsoft 365 / Outlook:** send through the Microsoft Graph API with OAuth 2.0, without SMTP passwords.
* **Constants support:** define `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_AUTH`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`, `SMTP_FORCE_FROM_EMAIL`, `SMTP_FORCE_FROM_NAME`, `SMTP_RETURN_PATH`, `SMTP_REPLY_TO`, `SMTP_FORCE_REPLY_TO` and `SMTP_REPLY_TO_SENDER` (and `SMTP_LOG_RETENTION_DAYS`, `SMTP_LOG_CONTENT` and `SMTP_LOG_CONTENT_RETENTION_DAYS` for the email log) in `wp-config.php` to override the saved values. Recommended for production, so credentials stay out of the database.
* **Email log:** every email sent with `wp_mail()` is logged with its recipients (including Cc, Bcc, Reply-To and From), subject, status, error, content type, Message-ID and how long sending took. The message body is stored only for failed emails, when you switch on Store email content, and for 30 days at most. Attachments are never stored. Entries are deleted after 30 days by default. Change it in the Settings tab, with `SMTP_LOG_RETENTION_DAYS` or `wp smtp settings set log_retention_days=90`. Use `0` to keep them forever.
* **Alerts:** get a Slack, WhatsApp, Twilio SMS, Discord, Telegram or Microsoft Teams message, or a webhook request, when an email fails to send, so a broken mailer does not go unnoticed. The Slack webhook URL, the WhatsApp access token, the Twilio secret, the Discord webhook URL, the Telegram bot token, the generic webhook URL and the Teams webhook URL can be defined with constants. Developers can add more channels.
* **Test email:** send a test message to yourself and see the connection log and a hint on what to check if something goes wrong, or test the connection without sending an email. Credentials are redacted.
* **Site Health:** checks the setup, recent failures and whether each SMTP server can be reached, on the Site Health screen.
* **WP-CLI:** configure the plugin, send a test email and check the status from the command line.
* **Extensible:** developers can add more providers. See the technical documentation on [GitHub](https://github.com/wordpress/smtp).

The plugin does nothing until a host is configured, so activating it never breaks your site's email.

== Installation ==

1. Upload the plugin to the `/wp-content/plugins/` directory, or install it from the Plugins screen.
2. Activate the plugin.
3. Go to _Tools > SMTP_ and enter your SMTP server details.
4. Use the _Test_ tab to send yourself an email.

== Frequently Asked Questions ==

= Where are my credentials stored? =

Passwords can be defined with the `SMTP_PASSWORD` constant in `wp-config.php`. Otherwise they are stored in the database, in an option that is not loaded on every request.

= I was using the previous SMTP plugin. Do I lose my settings? =

No. When this version loads for the first time it imports your host, port, encryption, username and password, and keeps sending email as the first user of the site, like before. You will see a notice with a link to review the settings. If your server can no longer decrypt the old password, the notice asks you to enter it again. Your old settings are left untouched.

= How do I send through Google (Gmail API)? =

1. In the Google Cloud console, create a project, enable the Gmail API and create an OAuth client ID of type _Web application_.
2. Get a refresh token for the account that sends the email, with the `https://www.googleapis.com/auth/gmail.send` scope. For example, with the [OAuth 2.0 Playground](https://developers.google.com/oauthplayground/): use your own OAuth credentials and add `https://developers.google.com/oauthplayground` as an authorized redirect URI of the client.
3. Under _Tools > SMTP_, pick _Google (Gmail API)_ and enter the client ID, client secret and refresh token, or define `SMTP_GOOGLE_CLIENT_ID`, `SMTP_GOOGLE_CLIENT_SECRET` and `SMTP_GOOGLE_REFRESH_TOKEN` in `wp-config.php`.

Gmail sends from the account of the refresh token. Another From address only works when it is one of the verified _Send mail as_ addresses of that account. Refresh tokens of OAuth clients in _Testing_ publishing status expire after 7 days.

= How do I send through Brevo? =

1. In Brevo, verify the sender or the domain of your From email.
2. Under _SMTP & API > API keys_, create an API key.
3. Under _Tools > SMTP_, pick _Brevo (API)_ and enter the API key, or define `SMTP_BREVO_API_KEY` in `wp-config.php`.

The plugin sends through the Brevo API, not over SMTP, so it also works on hosts that block SMTP ports. To use the Brevo SMTP relay instead, pick _Generic SMTP_ with `smtp-relay.brevo.com`, port 587, your SMTP login and SMTP key.

= How do I send through SendLayer? =

1. In SendLayer, verify the domain of your From email.
2. Under _Settings > API Keys_, copy an API key or create one.
3. Under _Tools > SMTP_, pick _SendLayer (API)_ and enter the API key, or define `SMTP_SENDLAYER_API_KEY` in `wp-config.php`.

The plugin sends through the SendLayer API, not over SMTP, so it also works on hosts that block SMTP ports.

= How do I send through Microsoft 365 or Outlook.com? =

1. In Microsoft Entra ID, register an app and add the delegated _Mail.Send_ permission of Microsoft Graph.
2. Create a client secret and get a refresh token for the account that sends the email, with the `Mail.Send` and `offline_access` scopes.
3. Under _Tools > SMTP_, pick _Microsoft 365 / Outlook_ and enter the tenant, client ID, client secret and refresh token, or define the `SMTP_MICROSOFT_*` constants in `wp-config.php`.

Microsoft sends from the account of the refresh token, or from an alias it may send as. Because it uses the Graph API, it does not depend on SMTP AUTH.

Microsoft replaces the refresh token every time it is used, and an unused one expires after about 90 days. The plugin stores the newest one in the database, also when the credentials are defined with constants, and renews it once a day, so the token you entered is only needed again if you change it. If the daily renewal fails, for example because the client secret expired, the alert channels report it. A stored token is deleted when its connection is deleted, switched to another provider or given a new token. Emails sent through Graph are saved in the Sent Items folder of the account, and Graph accepts messages of up to 4 MB, so attachments larger than about 3 MB are refused.

= How do I get alerts on WhatsApp? =

Alerts are sent through the Meta WhatsApp Cloud API, with no other service in between. Meta may charge for each message.

1. Create a Meta app with the WhatsApp product, and a system user access token that can send messages for your WhatsApp account.
2. In WhatsApp Manager, create a template of the _Utility_ category with numbered variables, and wait until it is approved. For example:
`An email failed to send on {{1}}. Please check the mail settings.
Error: {{2}}
Recipients: {{3}}
Subject: {{4}}
Failures since the previous alert: {{5}}
Open {{6}} to see the email log.`
3. Under _Tools > SMTP > Alerts_, switch on _Send failure alerts via WhatsApp_ and enter the access token (or define `SMTP_WHATSAPP_ACCESS_TOKEN` in `wp-config.php`), the phone number ID, up to 3 recipient numbers, the template name and its language code.
4. Save, then send a test alert.

The body of the template needs exactly these six variables: site name, error, recipients of the failed email, its subject, number of failures and link to the email log. Meta limits the length of the whole message, so keep your own text short. A successful test means WhatsApp accepted the message; delivery problems are shown in WhatsApp Manager.

When an alert is sent, the site name, the error, the recipients and subject of the failed email and the log link are sent to Meta. See the [WhatsApp Business Terms](https://www.whatsapp.com/legal/business-terms) and the [WhatsApp Privacy Policy](https://www.whatsapp.com/legal/privacy-policy).

= How do I get alerts by SMS? =

Alerts are sent through the Twilio Messaging API, with no other service in between. You need a Twilio account, and Twilio charges for the messages.

1. In the Twilio Console, copy the Account SID, then create an API key. The Auth Token of the account also works.
2. Buy a phone number that can send SMS. To use a Messaging Service instead, create it and add such a number to its sender pool. Some countries require a registered sender before messages are delivered.
3. Under _Tools > SMTP > Alerts_, switch on _Send failure alerts via Twilio SMS_ and enter the Account SID, the API key SID and secret (or define `SMTP_TWILIO_SECRET` in `wp-config.php`), the sender and up to 3 recipient numbers.
4. Save, then send a test alert.

A message has at most 306 characters, usually two SMS parts. It can take more parts with characters such as brackets, emoji or non-Latin letters, or with some senders such as US toll-free numbers. Twilio charges for each part. A successful test means Twilio accepted the message; delivery problems are shown in the Twilio Console. Trial accounts can only send to verified numbers, and current trials cannot send custom message bodies, so upgrade the account before testing delivery.

When an alert is sent, the site name, the error, the recipients and subject of the failed email and the recipient numbers of the alert are sent to Twilio. See the [Twilio Terms of Service](https://www.twilio.com/en-us/legal/tos) and the [Twilio Privacy Notice](https://www.twilio.com/en-us/legal/privacy).

= How do I get alerts on Discord? =

1. In Discord, open the settings of the channel, go to _Integrations_ > _Webhooks_ and create a webhook.
2. Copy the webhook URL. It starts with `https://discord.com/api/webhooks/`.
3. Under _Tools > SMTP > Alerts_, switch on _Send failure alerts via Discord_ and paste the URL, or define `SMTP_DISCORD_WEBHOOK_URL` in `wp-config.php`.
4. Save, then send a test alert.

Anyone who has the URL can post in the channel, so keep it private. The alert never mentions people or roles. Webhooks of forum channels are not supported.

When an alert is sent, the site name and URL, the error, the recipients and subject of the failed email and the link to the email log are sent to Discord. See the [Discord Privacy Policy](https://discord.com/privacy).

= How do I get alerts on Telegram? =

Alerts are sent through the Telegram Bot API, with no other service in between.

1. In Telegram, open [@BotFather](https://t.me/BotFather), create a bot with `/newbot` and copy its token.
2. Open a chat with the bot and press _Start_, or add the bot to your group. For a channel, add the bot as an administrator that can post messages.
3. Find the chat ID. A public channel or group can use its `@name`. For other chats, send a message in the chat (in a group, send `/start@your_bot_name`, as a bot does not see every group message), then open `https://api.telegram.org/bot<token>/getUpdates` (put your token in place of `<token>`) and copy the `id` of the `chat`. Do not share this address, as it contains the token.
4. Under _Tools > SMTP > Alerts_, switch on _Send failure alerts via Telegram_ and enter the bot token and the chat ID. The token can also be defined with `SMTP_TELEGRAM_BOT_TOKEN` in `wp-config.php`.
5. Save, then send a test alert.

A bot can not write to a person who has not started it. When a group is upgraded to a supergroup, its chat ID changes and must be updated.

When an alert is sent, the site name and URL, the error, the recipients and subject of the failed email and the link to the email log are sent to Telegram. See the [Telegram Bot Platform terms](https://telegram.org/tos/bot-developers) and the [Telegram Privacy Policy](https://telegram.org/privacy).

= Can alerts go to Zapier, n8n, Make or my own service? =

Yes, through the _Webhook_ channel. It sends each alert as a JSON `POST` request to the URL you give it.

1. Create a webhook trigger in your tool and copy its URL.
2. Under _Tools > SMTP > Alerts_, switch on _Send failure alerts via Webhook_ and enter the URL, or define `SMTP_WEBHOOK_URL` in `wp-config.php`.
3. Save, then send a test alert. It has the same keys as a real alert, with `event` set to `test` and empty email values.

The URL must start with `https://`, point to a public address on port 443, 80 or 8080, and answer without a redirect.

When an alert is sent, the site name and URL, the error, the recipients and subject of the failed email and the link to the email log are sent to the service behind your URL. Read its terms and privacy policy. The payload is described on [GitHub](https://github.com/wordpress/smtp).

= How do I get alerts in Microsoft Teams? =

1. In Teams, open the channel, choose _More options_ > _Workflows_ and add the template _Send webhook alerts to a channel_.
2. Copy the webhook URL of the workflow. It is on `logic.azure.com` or `api.powerplatform.com`. The URLs of the retired Office 365 connectors (`webhook.office.com`) do not work.
3. Under _Tools > SMTP > Alerts_, switch on _Send failure alerts via Microsoft Teams_ and paste the URL, or define `SMTP_TEAMS_WEBHOOK_URL` in `wp-config.php`.
4. Save, then send a test alert.

Messages are posted by the Workflows bot, and Teams does not let you change its name or icon. Anyone who has the URL can post in the channel, so keep it private.

When an alert is sent, the site name and URL, the error, the recipients and subject of the failed email and the link to the email log are sent to Microsoft. See the [Microsoft Privacy Statement](https://www.microsoft.com/en-us/privacy/privacystatement).

= Does it support providers that use an HTTP API instead of SMTP? =

Yes, for developers. A provider can send the email through an API instead of SMTP, while the email log, the alerts and the test email keep working. The plugin ships with Generic SMTP, Google (Gmail API), Brevo, SendLayer and Microsoft (Graph API). See the technical documentation on [GitHub](https://github.com/wordpress/smtp).

== Contributing ==

SMTP is developed in the open. Bug reports, ideas and pull requests are welcome at [github.com/wordpress/smtp](https://github.com/wordpress/smtp).

== Changelog ==

= 1.4.0 =

* Multisite: super admins see the email log of every site in one place, under Settings > SMTP Log in the network admin. The plugin must be active in the network admin: network activated, or activated on the main site. The first 100 active sites with a log (by ID) are listed, and a notice tells when there are more.
* Email log: the table is built with DataViews.
* Email log: search the log by recipient, subject or error.
* Email log: sort entries by date or status.
* Email log: the View action shows the metadata of an email, with a hint for common failures.
* Email log: new entries also keep the Cc, Bcc, Reply-To and From addresses, the content type, the Message-ID and how long sending took. The View action shows them, and the privacy export and eraser find an address in them.
* Email log: new Store email content setting (off or failed emails only) with its own retention of 7 days by default and 30 at most, also set with the `SMTP_LOG_CONTENT` constant or `wp smtp settings set log_content=failed`. It is off by default. Emails with a login link, like a password reset, never have their message stored, and the `smtp_log_store_content` filter can keep other emails out. The privacy export includes the message.
* Email log: the tab now warns when another plugin delivers your email, like the Settings and Test tabs.
* The number of days email log entries are kept is now set in the Settings tab. The Email log tab shows the current value.
* WordPress 6.6 is now required.
* Brevo and SendLayer: an email with only CC or BCC recipients is no longer refused. The From address is used as the To recipient.
* Brevo: an error message from the API is now cleaned of HTML and cut to 200 characters, like SendLayer errors.
* Microsoft 365: error hints for login errors, and a settings notice when Generic SMTP uses a Microsoft 365 host.
* Developers: `Log_Repository::get_items()` and `count()` now take an `$args` array. The `GET smtp/v1/logs` endpoint takes `search`, `orderby` and `order`.
* Test connection button in the Test tab, and `wp smtp test --no-send`: check a connection without sending an email. SMTP connections show each step and which one fails. Google and Microsoft connections check that an access token is issued.
* WP-CLI: test another connection with `wp smtp test --connection=<id>`.
* From email and Reply-To: an address that is not valid is no longer saved as a different address. The saved address is kept and an error is shown. A domain with special characters, such as an umlaut, is saved in its `xn--` form when the server has the PHP extension intl.
* Developers can add a `check` callback to a provider that sends through an API, so its connection can be tested without an email.
* Site Health: new tests for a missing setup, emails that failed in the last 24 hours, another plugin that controls outgoing email, Microsoft 365 used with Generic SMTP, and SMTP servers that can not be reached. The Info tab has an SMTP section without credentials.

= 1.3.0 =

* Choose how many days email log entries are kept in the Email log tab, with the `SMTP_LOG_RETENTION_DAYS` constant or with `wp smtp settings set log_retention_days=90`. Use `0` to keep them forever.
* Multiple connections: add mailboxes with their own provider, credentials, From address and sending limits, and pick one per email with `wp_smtp_mail()` or the `smtp_connection_for_email` filter. The existing settings become the default connection.
* Developers can react when an email falls back to the default connection with the `smtp_connection_fallback` action.
* Developers can add providers that send through an HTTP API instead of SMTP, with the new `send` callback. The email log, alerts and test email work with them too.
* New Google provider: send through a Google account with OAuth 2.0 and the Gmail API.
* The provider select shows plain service names, and a short description below it explains how the selected provider sends and what it needs.
* Administrators can delete email log entries from the Email log tab: a Delete row action, a bulk Delete action and a Clear log button.
* A saved password or alert channel secret can now be removed from the settings screen with the new Remove checkbox.
* Password and alert secret fields show a row of dots inside the box when a value is stored, so they no longer look empty. The saved value is still never printed.
* WP-CLI: delete a saved password with `wp smtp settings set --remove-secret=password`.
* Every configured alert channel has its own test button, so you can test a channel before you switch it on.
* Failure alerts are now sent in the background through WP-Cron, so a slow channel no longer delays the page where the email failed. Sites where WP-Cron does not run can use the `smtp_alert_background` filter.
* Alerts tab: get notified on WhatsApp through the Meta WhatsApp Cloud API when an email fails to send.
* The suggested privacy policy text names the service that alerts are sent to.
* Developers can build alert channels for HTTP APIs on the new `Http_Channel` and `Alert_Message` classes.
* Alerts tab: get a text message through Twilio when an email fails to send.
* Alerts tab: send failure alerts as JSON to any webhook, for tools like Zapier, n8n and Make. The channel ID `webhook` is now built in, so a custom channel must use another ID.
* New Brevo provider: send through the Brevo API with an API key.
* The Slack webhook URL, the WhatsApp access token, the Twilio secret, the Discord webhook URL and the generic webhook URL can be defined with the `SMTP_SLACK_WEBHOOK_URL`, `SMTP_WHATSAPP_ACCESS_TOKEN`, `SMTP_TWILIO_SECRET`, `SMTP_DISCORD_WEBHOOK_URL` and `SMTP_WEBHOOK_URL` constants in `wp-config.php`. Developers can offer constants for the fields of their own alert channels.
* Alerts tab: get a Discord message when an email fails to send.
* New Werkmail provider: send over SMTP through Werkmail, an email service in the European Union.
* New SendLayer provider: send through the SendLayer API with an API key.
* Alerts can go to several channels at once: every channel has its own on/off switch, and each one that is switched on and configured receives the alert.
* Alerts tab: get a Telegram message from your own bot when an email fails to send. The bot token can be defined with `SMTP_TELEGRAM_BOT_TOKEN`.
* New Microsoft provider: send through Microsoft 365 or Outlook.com with the Graph API and OAuth 2.0.
* Alerts tab: get a Microsoft Teams message when an email fails to send, through a Workflows webhook. The URL can be defined with `SMTP_TEAMS_WEBHOOK_URL`.
* Providers can declare their sending limits (per second, minute, hour and day, and concurrency). Administrators can override them, and other plugins read them with `wp_smtp_get_rate_limits()` or the `smtp_rate_limits` filter.

= 1.2.0 =

* Initial release, maintained by the WordPress Plugins Team and the community.
* Settings of the previous SMTP plugin are imported automatically.
* Alerts tab: get notified on Slack when an email fails to send.
* With authentication on, mail goes through SMTP only once a username and password are saved. Until then, the default mailer and From address are kept.
