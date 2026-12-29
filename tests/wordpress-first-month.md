# WordPress first-month checks

Run on a disposable local site with test accounts, a mock API and a non-forwarding SMTP capture server such as Mailpit. Use synthetic delivery, complaint and bounce events. Never route tests to real recipients. Keep addresses, message bodies and credentials out of the results.

## First send

Start timing when the plugin is activated with credentials and an allowed sender ready. Stop at a provider acknowledgement linked to the test in the log. Record domain verification time separately. Repeat with API and SMTP on fresh sites. Confirm the selected backend actually handled the message. Record fallback use separately. Target at most two minutes per path. Verify a password reset and a WooCommerce test notification separately.

## Delivery diagnosis

Give the tester a recipient and a subject. Start at the WordPress dashboard. Stop when they identify the last confirmed event and the safe next action for that recipient. Aim for under 30 seconds on each of ten cases. Include two recipients of the same API submission with different outcomes.

| Case | Expected answer |
| --- | --- |
| API sent | Provider acceptance only; refresh the recipient's status or check the provider log |
| SMTP sent | Relay acceptance only; check the relay log for receiving-server delivery |
| Sending | Check for a result before another attempt |
| Retry scheduled | Wait for WP-Cron; acceptance may be uncertain |
| Retry due | Check scheduled tasks and the provider log if it stays queued |
| Acceptance unknown | Check the provider before resending |
| Failed | Identify and fix the error |
| Delivered | Receiving server accepted; check spam, quarantine and mailbox rules |
| Bounced | Read the reason and verify the address |
| Complained | Stop sending and check suppression |

Record plugin version, transport, case, elapsed seconds, correct answer and point of confusion. A wrong answer fails even if fast. Report individual misses alongside the median. Automated tests verify the interface and logic. Only a timed human run measures these targets.
