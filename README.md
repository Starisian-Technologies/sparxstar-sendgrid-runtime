<img width="1280" height="640" alt="sparxstar-sendgrid-runtime" src="https://github.com/user-attachments/assets/07ffd676-0cc0-4f8c-b807-4aefb7f5a350" />

# SPARXSTAR SendGrid Runtime

A must-use plugin that sends all email from a WordPress multisite network through the SendGrid Web API and records what happened to each one.

[![CodeQL](https://github.com/Starisian-Technologies/sparxstar-sendgrid-runtime/actions/workflows/github-code-scanning/codeql/badge.svg)](https://github.com/Starisian-Technologies/sparxstar-sendgrid-runtime/actions/workflows/github-code-scanning/codeql) [![Tests](https://github.com/Starisian-Technologies/sparxstar-sendgrid-runtime/actions/workflows/tests.yml/badge.svg)](https://github.com/Starisian-Technologies/sparxstar-sendgrid-runtime/actions/workflows/tests.yml)

- Installation and server setup: [DEPLOY.md](DEPLOY.md)
- Personal data held: [docs/data-inventory.md](docs/data-inventory.md)

## Sender

Each subsite sends from its own **Administration Email Address** (Settings → General), with its Site Title as the name. Plugins cannot choose a different From. If one sets a `From` header, that address becomes the Reply-To, unless the plugin also sets a Reply-To.

SendGrid only accepts mail from a [verified sender or authenticated domain](https://www.twilio.com/docs/sendgrid/for-developers/sending-email/sender-identity), so each subsite's address must be covered. Network Admin → Sparxstar Mail lists every sender.

## Checking whether an email was sent

Go to **Network Admin → Sparxstar Mail** and search for the recipient's exact address.

| Status | Meaning |
| --- | --- |
| Sending | The send started and has no result yet. If it stays here, the request was interrupted. |
| Accepted by SendGrid | SendGrid has it. Delivery is not confirmed. |
| Will retry | A temporary problem. Another attempt is scheduled. |
| Failed | It was not sent, or the outcome is unknown. The reason is shown. |
| Delayed by recipient server | SendGrid is still trying. |
| Delivered | The recipient's mail server accepted it. It can still be in a spam folder. |
| Bounced | The recipient's mail server refused it. |
| Dropped by SendGrid | SendGrid did not try, for example because the address bounced before. |

Delayed, Delivered, Bounced and Dropped need [delivery reports](DEPLOY.md#4-turn-on-delivery-reports).

Entries are kept for 30 days. The log shows masked addresses (`j***@example.com`) and never stores subjects, message text, or text written by SendGrid or a mail server. Reasons are fixed explanations. For the original server response, look up the message in SendGrid.

## Retries

| Problem | Retried? |
| --- | --- |
| Could not connect to SendGrid | Yes |
| HTTP 408, 429, 500, 502, 503, 504 | Yes. After a 429, not before the time SendGrid gives. If that is more than 24 hours after the email was first sent, it is marked Failed. |
| HTTP 400, 401, 403, 413 | No. The same message would be refused again. |
| Connection lost after the message was handed over | No. It may have been sent, and a retry could send it twice. |

There are up to five attempts, about 1, 5, 15 and 60 minutes apart. While a message waits, its full content is stored encrypted, then deleted once it is sent or given up on. `wp_mail()` returns `true` when a retry is scheduled.

A retry runs in the context of the subsite that sent the message. If that site has been deleted, archived, marked as spam or moved to another network, the message is marked Failed instead.

## Several networks

With more than one network in an installation, each has its own log, retries, warnings and Network Admin page. Administrators of one network cannot see or send from another. One webhook can serve all of them: each report is recorded on the network that sent the message.

## Tracking and unsubscribes

| Type | Open, click and Google Analytics tracking, unsubscribe footer | Global unsubscribes |
| --- | --- | --- |
| Account: password reset, activation, address or password change | Off | Skipped |
| Transactional: everything else | Off | Respected |
| Marketing | As set in SendGrid | Respected |

WordPress's own account emails are recognised automatically, by their recipient and their activation link, or for the welcome emails by the exact message WordPress builds. A type set in the header always wins. Other mail sent at the same moment is not affected. Other code sets the type with a header:

```php
wp_mail( $to, $subject, $message, [ 'X-Sparxstar-Mail-Type: marketing' ] );
```

SendGrid's documentation does not say whether these settings override the ones in the SendGrid account. If a delivery report shows that an account email was tracked, Network Admin shows a warning.

## Hooks

| Hook | Purpose |
| --- | --- |
| `sparxstar_sendgrid/api_key` | Supply the API key from somewhere other than `wp-config.php` |
| `sparxstar_sendgrid/from_email`, `sparxstar_sendgrid/from_name` | Change the sender of the current subsite |
| `sparxstar_sendgrid/mail_type` | Set the mail type |
| `sparxstar_sendgrid/client_options` | Options for the SendGrid client, for example `host` for a regional API |
| `sparxstar_sendgrid/before_send`, `sparxstar_sendgrid/after_send` | Before and after an attempt |
| `sparxstar_sendgrid/diagnostic` | Every diagnostic record |
| `wp_mail_succeeded`, `wp_mail_failed` | Core actions, fired as WordPress does |

Add filters from a must-use or network-active plugin. Retries do not load plugins that are active on one subsite only.

If a configuration filter throws, the email fails with `configuration_error`. If any other callback throws, that is recorded and the email is not affected.

`wp_mail_from`, `wp_mail_from_name` and `phpmailer_init` have no effect. Messages with a `multipart/*` content type fail with `content_type_unsupported`.

## WP-CLI

```bash
wp sparxstar sendgrid test you@example.com --url=<subsite>
wp sparxstar sendgrid log --email=person@example.com
wp sparxstar sendgrid log --status=failed
wp sparxstar sendgrid process-queue
```

## Development

```bash
composer install
composer lint
composer analyze
composer test            # needs MariaDB or MySQL and WordPress; see tests/wp-tests-config.php
scripts/build-release.sh # builds build/sparxstar-sendgrid-runtime.zip
```

## License

Proprietary. See [LICENSE.md](LICENSE.md). SendGrid is a trademark of Twilio Inc. SPARXSTAR is not affiliated with Twilio.
