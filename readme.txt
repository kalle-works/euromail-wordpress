=== Euromail – SMTP & Email API ===
Contributors: lamminpaa
Tags: smtp, email, transactional email, email log, email delivery
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Routes wp_mail() through the euromail.dev transactional email API, with an SMTP fallback, a delivery log, and webhook-driven delivery tracking.

== Description ==

Euromail sends WordPress email through the [euromail.dev](https://euromail.dev/) API or an SMTP server of your choice. It works with plugins that call `wp_mail()`, including WooCommerce order notifications, contact forms and password resets.

**API sending, with an SMTP fallback**

Choose a primary sending method. If you also configure a fallback, the plugin tries the other method when the first reports a failure.

**Delivery log**

The log shows the recipient, subject, sending method and status. Failed attempts can be retried automatically. Manual resend requires a stored message body and access to any original attachment files.

**Delivery tracking via webhooks**

Configure a webhook URL and shared secret to receive signed delivery, open, click, bounce and complaint events in the log.

**Site Health integration**

A dedicated Site Health check confirms Euromail is configured and able to send, so a broken API key or an incomplete SMTP configuration shows up where WordPress administrators already look for site problems.

**Privacy-conscious by default**

Choose how long to keep log entries and whether to retain message bodies after sending. You can also remove the log and settings on uninstall.

= External services =

The optional [Euromail service](https://euromail.dev/) is operated by kalle.works Oy. When configured for API sending or fallback, it receives the sender and recipient addresses, subject, body, headers, attachments and delivery options when sending. The plugin also contacts the API for key verification, domain information and message status. API calls use your configured API key. If enabled, tracking can record opens and clicks. See the [terms of service](https://euromail.dev/legal/terms-of-service/) and [privacy policy](https://euromail.dev/legal/privacy-policy/).

With SMTP, the selected server receives the message and any configured authentication details. You can use another SMTP provider without a Euromail account. Check your provider's terms and privacy policy before enabling it.

= Requirements =

* An [euromail.dev](https://euromail.dev) account and API key for API sending, delivery tracking, and domain verification status — or just an SMTP host/username/password if you only want the SMTP backend.
* PHP 7.4 or newer.

== Installation ==

If you installed the earlier GitHub ZIP in the `euromail` folder, deactivate it before activating the directory version. Keep your settings and log by leaving data removal on uninstall disabled.

1. Install and activate the plugin through the WordPress admin, or upload the `euromail-smtp-email-api` folder to `/wp-content/plugins/` and activate it from the Plugins screen.
2. Go to **Euromail → Settings**.
3. Choose a sending backend:
   * **Euromail API** — paste your API key. Use the "Verify key" button to confirm it works before saving.
   * **SMTP** — enter your SMTP host, port, and credentials, or click "Use Euromail SMTP relay" to fill in Euromail's own relay settings automatically.
4. Optionally enable **Fallback** so the other backend is tried automatically if the primary one fails.
5. Send a test email from **Euromail → Send Test** to confirm everything works end to end.
6. To receive real-time delivery/open/click/bounce events, set a **Webhook secret** in Settings and paste the webhook URL shown there (plus the same secret) into your Euromail dashboard.

== Frequently Asked Questions ==

= Does this replace every plugin that sends email? =

It replaces how those emails are *sent*, not how they're composed. Any plugin or theme that calls WordPress's standard `wp_mail()` function — which is nearly all of them — is automatically routed through Euromail. Nothing else needs to change.

= What happens if I don't configure anything? =

Euromail steps out of the way. An unconfigured site sends mail exactly as it did before the plugin was installed.

= Does this work with any SMTP server, or only Euromail's? =

Any SMTP server: host, port, encryption (STARTTLS, SSL/TLS, or none), and optional authentication are all configurable. The "Use Euromail SMTP relay" button is a shortcut that fills in Euromail's own relay settings for you — it isn't required. You can also configure both the Euromail API and an unrelated SMTP server as a fallback pair.

= Is my message content stored, and where? =

The WordPress database temporarily holds the message body and attachments while a send is pending, so it can be retried. After the send succeeds or permanently fails, the plugin removes attachment contents. It also removes the message body unless you enabled body storage. The log retains metadata such as recipients and subjects according to your retention settings.

= Can I see whether an email was actually delivered, opened, or clicked? =

Yes, if you're sending through the Euromail API and have configured a webhook secret. Delivery, open, click, bounce, and complaint events arrive as signed webhooks and update the log entry's status and timeline in real time. You can also click "Refresh status" on any API-sent log entry to pull the latest status on demand.

= What happens to a failed send? =

It's queued for an automatic retry, with backoff between attempts. You can follow attempts in the log. To resend a failed email manually, you must have enabled body storage before sending.

== Screenshots ==

1. Settings — choose your backend, configure fallback, and set up webhooks.
2. Delivery log — every send, its status, and one-click resend.
3. Log entry detail — the full event timeline for a single email.
4. Send Test — confirm your configuration works end to end before relying on it.

== Changelog ==

= 1.0.0 =
* Added API and SMTP sending, the delivery log and webhook updates.

= 0.1.0 =
* Initial release: API and SMTP sending with automatic fallback, a delivery log with retry and resend, webhook-driven delivery tracking, a Site Health check, and a domains status page.

== Upgrade Notice ==

= 0.1.0 =
Initial release.
