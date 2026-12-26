# Invariants

Platform invariants live in the [Architecture Governance Registry](https://github.com/Starisian-Technologies/sparxstar-architecture-governance-registry/blob/main/standards/invariants.md). This file lists only what this repository must keep true.

1. No message is lost silently. Every `wp_mail()` call ends in a log entry or a diagnostic record, whatever `WP_DEBUG` is set to.
2. There is no fallback to PHP mail, even when the runtime cannot start.
3. A subsite sends only from its own Administration Email Address, unless a filter on the server changes it.
4. A message is retried only when it is known not to have been accepted.
5. Subjects, message text, full addresses, keys and text from SendGrid or a mail server never appear in the mail log or diagnostics.
6. Queued messages are encrypted and deleted when finished. Keys come only from `wp-config.php`, never the database.
7. Only reports with a valid SendGrid signature change a delivery status. Applying a report again changes nothing.
8. Account emails are never tracked by request of this runtime.
9. A logging failure never stops an email.
10. Each network sees, retries and prunes only its own messages. A deleted network's data is pruned by any network.
11. A retry runs as the subsite that sent the message, and a claimed message is never sent twice.
