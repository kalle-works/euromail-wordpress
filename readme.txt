=== EuroMail – SMTP, Email Log & Delivery Tracking ===
Contributors: lamminpaa
Tags: smtp, email log, woocommerce, email delivery, transactional email
Requires at least: 5.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send via SMTP without a EuroMail account or via the EuroMail.dev API. Diagnose WooCommerce order emails; view API delivery events in the log.

== Description ==

Euromail sends WordPress email through the [euromail.dev](https://euromail.dev/) API or an SMTP server of your choice. It works with plugins that call `wp_mail()`, including WooCommerce order notifications, contact forms and password resets.

**API sending, with an SMTP fallback**

Select a primary method and optionally a backup. The plugin can switch before sending, for example when SMTP authentication fails. It will not switch to SMTP after an API timeout. Check the provider log before resending a message marked Acceptance unknown.

**Delivery log**

The log shows the recipient, subject, sending method and status. Sent means the sending service accepted the message. Delivered means the recipient's mail server accepted it. When a message bounces or fails, the log shows the reason that was given. Enable automatic retries to queue temporary failures. For messages sent through the API, each To recipient has an independent delivery record. Manual resend of a failed message requires a stored body and verified original attachments.

**Delivery status on WooCommerce orders**

Each order lists its recorded emails and what happened to them. When a message bounces, the order shows the reason and what to do next. Delivered and Bounced need API sending with delivery updates connected. With SMTP the order shows whether the sending server accepted the message. Only WooCommerce notifications using wp_mail() are linked. Emails sent before you installed this version are not linked to orders.

**Failure notices**

The Dashboard and the Euromail menu show how many recent emails failed, bounced or have an unknown outcome. Opening the log clears the count for you. Bounces from the API need delivery updates to be connected.

**Delivery tracking via webhooks**

For API sends, connect delivery updates with one button to see delivery, failure, open, click, bounce and complaint events. For SMTP, check the relay log for delivery information.

**Site Health integration**

Site Health checks the API connection or checks that SMTP settings are complete. Use Send Test to verify SMTP delivery to an address you control.

**Privacy-conscious by default**

Choose how long to keep log entries and whether to retain message bodies after sending. You can also remove the log and settings on uninstall.

= External services =

The optional [Euromail service](https://euromail.dev/) is operated by kalle.works Oy. When configured for API sending or fallback, it receives the sender and recipient addresses, subject, body, headers, attachments and delivery options when sending. The plugin also contacts the API for key verification, domain information and message status, and to create a webhook when you choose Connect delivery updates. API calls use your configured API key. If enabled, tracking can record opens and clicks. See the [terms of service](https://euromail.dev/legal/terms-of-service/) and [privacy policy](https://euromail.dev/legal/privacy-policy/).

With SMTP, the selected server receives the message and any configured authentication details. You can use another SMTP provider without a Euromail account. Check your provider's terms and privacy policy before enabling it.

= Requirements =

* An [euromail.dev](https://euromail.dev) account and API key for API sending, delivery tracking, and domain verification status, or just an SMTP host/username/password if you only want the SMTP backend.
* PHP 7.4 or newer.

== Installation ==

If you installed the earlier GitHub ZIP in the `euromail` folder, deactivate it before activating the directory version. Keep your settings and log by leaving data removal on uninstall disabled.

1. Install and activate the plugin through the WordPress admin, or upload the `euromail-smtp-email-api` folder to `/wp-content/plugins/` and activate it from the Plugins screen.
2. Go to **Euromail → Settings**.
3. Choose a sending backend:
   * **Euromail API**: paste your API key. Use the "Verify key" button to confirm it works before saving.
   * **SMTP**: enter your SMTP host, port, and credentials, or click "Use Euromail SMTP relay" to fill in Euromail's own relay settings automatically.
4. Optionally enable **Fallback** for connection or authentication failures before submission. Enable **Automatic retries** only if you want to store pending mail temporarily. This setting defaults to off, including on upgrade.
5. Send a test email from **Euromail → Send Test** to check that sending works.
6. For API delivery updates, save your API key and choose **Connect delivery updates**. The page shows when the first signed update has arrived. If your key cannot manage webhooks, add the displayed webhook URL in your EuroMail dashboard and copy the resulting secret into **Webhook secret**.

== Frequently Asked Questions ==

= Does this replace every plugin that sends email? =

The plugin handles outgoing messages that use the standard WordPress mail function. Your other plugins still create the messages. If a form or store sends through its own provider, check that integration separately.

= What happens if I don't configure anything? =

Nothing changes. An unconfigured site sends mail exactly as it did before the plugin was installed.

= Does this work with any SMTP server, or only Euromail's? =

Any SMTP server: host, port, encryption (STARTTLS, SSL/TLS, or none), and optional authentication are all configurable. The "Use Euromail SMTP relay" button is a shortcut that fills in Euromail's own relay settings for you. It isn't required. You can also configure both the Euromail API and an unrelated SMTP server as a fallback pair.

= Is my message content stored, and where? =

With both Automatic retries and Store message body off, new sends log metadata only. Automatic retries temporarily store message bodies and attachments in the WordPress database until the attempt finishes. Turning retries off does not cancel pending mail. Store message body keeps the body after sending for manual resend. Attachment contents are removed after processing. Log retention also covers opened and clicked messages.

= Can I see whether an email was actually delivered, opened, or clicked? =

You can see whether the recipient's mail server accepted it, if you're sending through the Euromail API and have connected delivery updates. No sender can see whether it reached the inbox or the spam folder. Delivery, open, click, bounce, and complaint events arrive as signed webhooks and update the log entry's status and timeline in real time. You can also click "Refresh status" on any API-sent log entry to pull the latest status on demand.

= What happens to a failed send? =

With Automatic retries enabled, transient failures can be retried by WP-Cron. Manual resend of a failed message makes a single attempt when automatic retries are off. API retries reuse the original idempotency key. After a lost response, retries stop before the seven-day limit or if the original API key and endpoint cannot be verified. Check the provider log for any message marked Acceptance unknown. SMTP does not provide equivalent protection. An uncertain SMTP outcome stops automatic retries. Check the relay log before resending.

= Can I resend an invoice if the file changed? =

No. The plugin checks the file contents against the original before resending. If the file changed, is missing or predates the verification feature, generate a fresh invoice from the original order. Check the provider log before sending again.

= Can I embed a logo in an email? =

For inline images passed through the WordPress embeds parameter, configure SMTP as the primary or fallback method. API-only setups report an error for these messages. Ordinary file attachments work with either method.

== Screenshots ==

1. Settings: choose your backend, configure fallback, and set up webhooks.
2. Delivery log: status filters, search and resend for eligible entries.
3. Log entry detail: the full event timeline for a single email.
4. Send Test: check that your configuration works before relying on it.
5. WooCommerce order: per-recipient delivery status, reason and next action.

== Changelog ==

= 1.5.2 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.5.2).

= 1.5.1 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.5.1).

= 1.5.0 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.5.0).

= 1.4.2 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.4.2).

= 1.4.1 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.4.1).

= 1.4.0 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.4.0).

= 1.3.0 =
* New: WooCommerce orders show what happened to each order email, such as Delivered or Bounced, and what to do next.

= 1.2.2 =
* Fixed: "Verify key" and Site Health accept an API key with limited permissions. They reported such a key as broken even when it could send. Use Send Test to check sending separately.

= 1.2.1 =
* See the [release notes](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.2.1).

= 1.2.0 =
* New: the Dashboard and the Euromail menu show how many recent emails failed, bounced or have an unknown outcome.

= 1.1.0 =
* New: connect delivery updates with one button.
* New: the log shows why an email failed or bounced.
* Fixed: emails accepted by the recipient's mail server now show as Delivered.
* Fixed: a bounce for a CC or BCC recipient no longer marks the main recipient's email as failed.

= 1.0.1 =
* Each To recipient has a separate delivery record for emails sent through the API.
* Manual resends check that the original attachments are unchanged.
* The backup method is no longer used after an API timeout, to avoid sending the same email twice.

= 1.0.0 =
* Added API and SMTP sending, the delivery log and webhook updates.

= 0.1.0 =
* Initial release: API and SMTP sending with automatic fallback, a delivery log with retry and resend, webhook-driven delivery tracking, a Site Health check, and a domains status page.

== Upgrade Notice ==

= 0.1.0 =
Initial release.
