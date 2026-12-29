# WordPress.org discovery baseline

Observed on 2026-12-29. This is a development reference, not a change to the live listing or evidence of SEO lift. See [TODOS.md](../TODOS.md) for priorities and [VISION.md](https://github.com/kalle-works/euromail.dev/blob/main/VISION.md) for the goal: a WordPress owner can configure mail in two minutes with credentials ready and diagnose each recipient's outcome in 30 seconds. Those are targets, not measured marketing claims.

## Release follow-up on 2026-12-29

The [WordPress.org listing](https://en-gb.wordpress.org/plugins/euromail-smtp-email-api/) subsequently showed [v1.4.0](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.4.0). The [verified deployment](https://github.com/kalle-works/euromail-wordpress/actions/runs/52467430320) included the EuroMail SVG and both PNG icons in SVN revision 3899554. The new setup guidance, test form and log explanations shipped together. Refresh the four screenshots with synthetic data before using them to illustrate this version. Record the icon and UI changes when interpreting later acquisition signals. The proposed short description below is still a draft.

## Public listing before v1.4.0

- [EuroMail – SMTP, Email Log & Delivery Tracking](https://en-gb.wordpress.org/plugins/euromail-smtp-email-api/), by `lamminpaa`; slug `euromail-smtp-email-api`. Directory version **1.3.0**, matching the [2026-12-28 GitHub release](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.3.0) and its [tagged readme](https://github.com/kalle-works/euromail-wordpress/blob/v1.3.0/readme.txt). The directory showed a recent update (15 hours ago at observation, not an exact publication timestamp).
- Active installations: **fewer than 10**, a rounded directory bucket, not a count of installs, activations or customers. Zero public reviews; the [plugin's own support forum](https://wordpress.org/support/plugin/euromail-smtp-email-api/) displayed no topics. This does not rule out feedback through other channels.
- WordPress 5.7+, tested up to 7.2; PHP 7.4+. The listed language was English (US). The five tags were SMTP, email log, WooCommerce, email delivery and transactional email. [The email delivery tag archive](https://wordpress.org/plugins/tags/email-delivery/) includes the plugin; this is not a search ranking.
- The title already communicates SMTP, logging and tracking. The short description advertises SMTP/API sending and logs, delivery and bounce events, but not account-free independent SMTP or order-level diagnostics. The longer description explains WooCommerce orders; the fact that independent SMTP does not require an account comes much later. Four screenshot captions cover settings, the log, one log entry and test sending; none describes the order panel.

### Claims verified for v1.3.0

Ground claims in the tagged readme and release above, not unreleased main or open PRs.

- WordPress mail through a chosen SMTP server (no EuroMail account needed), or the optional EuroMail.dev API. Includes WooCommerce notifications using `wp_mail()`, but cannot observe mail sent outside that path or link historical notifications sent before installing the order diagnostics version.
- Searchable log, test send and order-level diagnostics. For API sends, per-To-recipient records and connected delivery updates can report receiving-server acceptance or bounce events. SMTP handoff only proves the configured sending server accepted the message; check that relay's logs for onward delivery.
- A sending-service acceptance, a receiving-server acceptance and an uncertain outcome are distinct. Do not promise inbox placement. Check the provider before resending an uncertain attempt. Never claim a guaranteed fix, a proven setup/diagnosis duration, or compatibility with every sending plugin.
- There is [another public plugin with a similar name](https://wordpress.org/plugins/euromail-mailer/) whose listing describes endpoints on `api.euromail.net`. Do not conflate listings or their metrics; identify our service as EuroMail.dev, our slug and author. No ownership or relationship is inferred from this comparison.

## Discovery intent and listing comparisons

These are examples from actual directory listings and public support discussions, not keyword volume, market-share data, a ranking or evidence of our own users' demand.

| Intent to serve | Evidence | Relevant EuroMail benefit |
| --- | --- | --- |
| WordPress mail not sending / configure SMTP | [WP Mail SMTP](https://wordpress.org/plugins/wp-mail-smtp/) emphasizes resolving sending problems and guides users through provider-specific setup; [FluentSMTP](https://wordpress.org/plugins/fluent-smtp/) lists broad SMTP and API provider support. | Existing SMTP credentials work without an account; test send and actionable setup failures. |
| Email log / what happened to a message | [WP Mail Logging](https://wordpress.org/plugins/wp-mail-logging/) foregrounds troubleshooting with a log and resending; a [WooCommerce support request](https://wordpress.org/support/topic/purchase-emails-and-logs/) asks about intermittent order confirmations. | One searchable record, honest acceptance vs delivery vs uncertain status; no unsafe retry advice. |
| WooCommerce order email missing | Another [public thread](https://wordpress.org/support/topic/order-fulfiled-emails-not-appearing-in-log/) reports a received confirmation absent from the log; there are multiple sending paths. | Diagnose logged order notifications directly on the order; explain the `wp_mail()` boundary and when provider logs are needed. |

Comparison snapshot (directory-reported installation buckets, not an exhaustive feature audit):

| Plugin | Version | Active installations shown | Listing emphasis |
| --- | --- | --- | --- |
| [WP Mail SMTP](https://wordpress.org/plugins/wp-mail-smtp/) | 4.11.0 | 4+ million | Guided sending-provider configuration; advanced logging, reports and alerts are advertised in its Pro section. |
| [FluentSMTP](https://wordpress.org/plugins/fluent-smtp/) | 2.6.0 | 800,000+ | Free, broad provider options; logs, alerts and multiple connections. |
| [WP Mail Logging](https://wordpress.org/plugins/wp-mail-logging/) | 1.17.1 | 300,000+ | Diagnosing missing mail via logged messages, errors and resend. |

These products are context, not a reason to copy their claims, switch tags or assert unique superiority. WordPress's [readme handbook](https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/) specifies one to five descriptive tags (not competitor names) and a plaintext short description of at most 150 characters before truncation.

## Next small listing improvement (not yet implemented)

For the next appropriate listing update, change only the short description in `readme.txt` to make the two use cases and service identity immediately visible:

> Send via SMTP without a EuroMail account or via the EuroMail.dev API. Diagnose WooCommerce order emails; view API delivery events in the log.

Acceptance:
- 141 characters, no markup; keep the existing slug, title and five descriptive tags for this first change.
- Recheck the live version and tagged readme before submitting. Retain the detailed limits above in the description: only linked `wp_mail()` order notifications, SMTP handoff, API events with connected delivery updates, no assured inbox placement or safe resend after uncertain acceptance. Address overlapping onboarding changes in open PRs first.
- Validate `readme.txt` using the [official readme validator](https://wordpress.org/plugins/developers/readme-validator/), review a rendered preview and record when the new copy is actually public. The proposed copy is not part of this baseline's release or a claim that the live listing has changed.

Then, separately: add a fifth screenshot of the **released** WooCommerce order diagnostics with synthetic order, mail and recipient data; add a short explanatory caption. Assess localized metadata and strings using measured demand, starting with English and Finnish. Do not duplicate landing pages already maintained in the main repository or advertise unreleased automation.

## Measurement and coordination

| Signal | Baseline / limitation | Next check |
| --- | --- | --- |
| Directory active installations | Fewer than 10 (all acquisition sources; rounded, not new installs) | 2027-01-26 |
| Directory downloads and active versions | [Advanced view](https://en-gb.wordpress.org/plugins/euromail-smtp-email-api/advanced/) exposes chart headings, but numerical series were not available in this review. Downloads can include updates and repeat downloads. | Try the same public source on 2027-01-26; record available values, otherwise unknown. |
| Reviews and public support | No reviews or support topics visible at observation. No private feedback accessed. | Review weekly; prioritize reproducible blockers, not solicited ratings. |
| Plugin-directory query impressions, clicks, conversion and ranking | Not available from reviewed public sources; no keyword volumes or reliable position measured. | Record only if an authorized source becomes available. |
| Website acquisition | The main [Google growth plan](https://github.com/kalle-works/euromail.dev/blob/main/docs/google-growth.md) records 4 clicks on 337 impressions for the **site-wide exact euromail query**, 2026-11-28 through 2026-12-25, not WordPress acquisition. It has a prepared WordPress/ecommerce EN/FI update with a 2027-02-28 check and no plugin-specific baseline. | Coordinate with that check; use equal 28-day periods after changes are public. |
| Directory-to-install-to-activation/hosted signup and retention | The existing [funnel](https://github.com/kalle-works/euromail.dev/blob/main/docs/funnel.md) tracks overall website and signup/cohort signals; the 2026-12-27 WordPress page-to-install change is due for review 2027-01-26 using the all-source install bucket, without a page-specific baseline. No reliable attribution or plugin activation/retention signal was identified in this review. | Report unknown unless available via existing authorized, privacy-conscious measurements. No plugin tracking added without explicit approval. |

Record the observed date, actual public listing version/copy, comparable period, source, values and any changes/confounders on subsequent checks. If a listing change becomes public later, take a fresh pre-change snapshot and compare a like-length period after publication. An install-bucket increase, if observed, cannot establish that listing copy caused it.
