# EuroMail for WordPress — TODOs

Updated: 2026-12-29. This is the working backlog for the plugin. Product direction comes from [EuroMail's VISION.md](https://github.com/kalle-works/euromail.dev/blob/main/VISION.md). GitHub issues and PRs track implementation; this file records priority, scope and acceptance criteria.

## How to work

- Recheck current main, open PRs, issues, CI, the published plugin version and relevant [WordPress.org feedback](https://wordpress.org/support/plugin/euromail-smtp-email-api/) before choosing one focused improvement. Coordinate with contributors; do not duplicate open work.
- P0: protect delivery correctness and remove setup blockers before adding features. P1: acquisition, onboarding and the next proven product capabilities. P2: larger, dependent capabilities.
- Keep the plugin free and useful with any SMTP provider, without requiring a EuroMail account. Hosted delivery, automation, analytics and multi-site management are optional services.
- Aim for **setup in two minutes** with credentials ready and **a correct per-recipient diagnosis in under 30 seconds**. Treat these as targets until measured.
- For completed work, record the PR, relevant tests and whether it is merged or published. Mark an item done only after its acceptance criteria are met. Do not equate provider acceptance with receiving-server delivery or inbox placement.
- Use isolated checkouts and mock mail; run relevant PHP checks and browser tests. No real email, credentials in code or logs, production setting changes, or manual release publication. Merge only after critical review and applicable checks pass. Respect the automatic release workflow.
- Keep this backlog current in the same PR as meaningful work. If evidence changes the order, explain why. Do not turn routine checks into duplicate PRs.

## P0 — Reliable sending, setup and diagnosis

- [ ] **Finish guided onboarding and delivery log explanations.** Review [PR #13](https://github.com/kalle-works/euromail-wordpress/pull/13) against current main and the already merged #18/#17/#21. Reuse non-overlapping work; handle regressions first. Acceptance: a site owner can choose API or independent SMTP, identify an incomplete connection or sender, distinguish fallback from the primary transport, send a mock test, and find the last confirmed outcome and actionable next step for the recorded transport. Verify relevant PHP and browser tests.
- [ ] **Measure the two-minute setup target.** Test fresh installs with credentials ready, both API and independent SMTP. Use representative participants unfamiliar with the plugin, a documented timed protocol and mock mail. Record completion times, failure points and sample size; fix the highest-impact blockers. Do not claim the target is met until measured.
- [ ] **Measure the 30-second per-recipient diagnosis target.** Provide representative accepted, delivered, bounced, failed, scheduled retry, uncertain and multi-recipient cases. From the log or order screen, participants identify the last confirmed event, recipient and safe next action without guessing. Record times and correctness; improve unclear states.
- [ ] **Continue delivery reliability checks.** Investigate evidence of lost or duplicate mail, retry/idempotency problems, partial acceptance, misleading states, attachment failures and upgrade failures. Add a focused regression case for each verified defect; simulate uncertain acceptance and ensure no unsafe fallback or duplicate resend. Preserve ordinary WordPress and SMTP-only use.
- [ ] **Review delivery-log data lifecycle and compatibility.** Check schema upgrades, retention, sensitive data exposure and order association on supported installations; keep WordPress/PHP compatibility claims tied to tests. Prioritize observed regressions over speculative expansion.
- [ ] **Triage WordPress debug notices.** Investigate early translation-loading notices observed during #17 browser tests, determine whether pre-existing and fix if attributable to the plugin. Acceptance: relevant debug-mode tests without the identified notice, without changing mail behavior.

## P1 — WordPress SEO and discovery

The aim is organic discovery of EuroMail, not adding general-purpose SEO functionality to the plugin. Existing directory metadata and screenshots provide a starting point, not verified search performance. Website changes belong in `kalle-works/euromail.dev`; coordinate cross-repository work.

- [ ] **Establish a discoverability baseline.** Review the live WordPress.org listing, supported search terms, relevant competing plugin listings, support questions, available install/download trends and site search performance. Record date, source and limitations; do not invent keyword volumes, rankings or attribution.
- [ ] **Optimize the WordPress.org listing.** Improve `readme.txt` title, short description, relevant tags, feature explanations, FAQ and documentation links around genuine intent: WordPress SMTP, email logs, WooCommerce email delivery, bounce diagnostics and European email delivery. Keep tags relevant and within directory limits; verify every claim against the released version (including independent SMTP). Keep release-dependent copy clearly identified.
- [ ] **Improve listing conversion.** Audit plugin icon/banner and screenshots, captions and onboarding examples. Show real, current setup and delivery screens with synthetic data; make the value, free SMTP option, requirements and limitations unmistakable. Compare available listing metrics over time; do not imply causal lift without evidence.
- [ ] **Create useful search-intent landing pages and guides.** Coordinate with the main EuroMail repository on WordPress SMTP setup, WooCommerce missing order emails, delivery troubleshooting, and migration from another SMTP provider. Use truthful, tested examples and canonical URLs, descriptive titles/meta descriptions, structured data where appropriate, internal links and accessible assets. Verify indexability, links and mobile presentation. Avoid thin/duplicate pages and unsupported competitor claims.
- [ ] **Localize high-value discovery content.** Prioritize languages from actual demand, initially assess English and Finnish. Keep translations accurate and in sync with released features; check localized metadata, canonical/hreflang where applicable, and translated setup instructions.
- [ ] **Track organic acquisition and feedback.** Use existing authorized data sources where available: directory stats, Search Console, and privacy-conscious website analytics. Track discoverability, listing engagement, installs and activation/retention only when measurable; label unknowns. Review support themes and fix real blockers. Never manufacture reviews, manipulate rankings, or add tracking to the plugin without an explicit decision.

## P1 — WordPress admin design

- [ ] **Make test sends easier to configure.** Show which methods are available before submitting. Keep independent SMTP, require an explicit choice if the default is unavailable, and preserve the log link and delivery caveats. Verify keyboard interaction, narrow screens and mock mail. [PR #27](https://github.com/kalle-works/euromail-wordpress/pull/27) passed [250 PHP tests and 21 mock-mail browser scenarios](https://github.com/kalle-works/euromail-wordpress/actions/runs/52461539731), including keyboard selection at 360px. Awaiting final checks and release verification.
- [ ] **Improve one screen at a time.** Build on the setup and diagnosis guidance in #13. Prioritize a clear next action on the overview and settings screens, then make the log, recipient timeline and WooCommerce panel easier to scan. Keep native WordPress navigation and accessible controls. Refresh directory screenshots after release. [PR #13](https://github.com/kalle-works/euromail-wordpress/pull/13) passed [253 PHP tests and 20 mock-mail scenarios](https://github.com/kalle-works/euromail-wordpress/actions/runs/52453966156). The two-minute setup and 30-second diagnosis goals still need timed participant sessions using its protocol.

## P1 — WooCommerce automation

These depend on reliable delivery and the hosted automation service. Do not make independent SMTP dependent on a EuroMail account.

- [ ] **First-purchase email.** Design a versioned order event contract and a hosted opt-in automation for a confirmed first purchase. Acceptance: duplicate events, retries, status changes, cancellations/refunds and identity changes cannot trigger duplicate or inappropriate mail; suppression and consent rules are enforced; outcome appears in the delivery ledger.
- [ ] **Delayed follow-ups.** Hosted scheduling, cancellation, idempotency, consent/suppression checks at send time, and safe handling of edits/refunds. The site owner can understand, disable and diagnose a sequence.
- [ ] **Abandoned-cart recovery.** Define eligibility, consent/privacy, cart identity and recovery/cancellation rules before implementation. Stop follow-ups after purchase or opt-out; simulate retries, duplicate events and stale carts using mock mail.

## P2 — Marketing and agency management

- [ ] **Newsletter segmentation and automated sequences.** Define audience and consent controls, unsubscribe/suppression handling, transactional versus bulk separation, and per-recipient ledger outcomes. Depend on the main service's approved bulk delivery capabilities; verify separation and failure behavior before enabling.
- [ ] **Agency and multisite management.** Design safe site identity, authorization, credentials, tenant isolation, fleet status and per-site diagnostic workflows. Begin with a scoped pilot; avoid exposing other sites' data and retain local SMTP usefulness.

## Completed milestones

- [x] **Clear stale API-key verification results.** [PR #21](https://github.com/kalle-works/euromail-wordpress/pull/21). Editing the key invalidates previous results and late responses cannot validate the replacement.
- [x] **Limited-permission API keys and Site Health.** [PR #18](https://github.com/kalle-works/euromail-wordpress/pull/18). Scoped keys are not incorrectly treated as invalid; sending permission is verified separately. Released as [v1.2.2](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.2.2).
- [x] **WooCommerce order delivery diagnostics.** [PR #17](https://github.com/kalle-works/euromail-wordpress/pull/17). Correct order attribution, independent API recipient outcomes, safe queued/uncertain advice and receiving-server acceptance wording. Pre-merge CI: 248 PHP tests and 20 mock-mail browser scenarios including classic and HPOS. Released on GitHub as [v1.3.0](https://github.com/kalle-works/euromail-wordpress/releases/tag/v1.3.0). Only new notifications using `wp_mail()` are linked; check the directory's live version separately.
