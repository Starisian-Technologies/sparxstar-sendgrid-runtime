# Data inventory

Required by the [Definition of Completeness](https://github.com/Starisian-Technologies/sparxstar-architecture-governance-registry/blob/main/standards/definition-of-completeness.md).

## Personal data held

| Where | Data |
| --- | --- |
| Mail log (`sparx_sendgrid_log`) | Masked recipient address, keyed hash of the address, masked sender address, network, subsite, time, delivery status and a fixed explanation |
| Retry queue (`sparx_sendgrid_queue`) | The full message, including recipients, subject, text and attachments, encrypted. Only while a retry is waiting |
| PHP error log | None. Records hold codes and a random message ID |

## Purpose

To send the network's email, retry temporary failures, and let a network administrator confirm whether an email to a given address was sent.

## Lawful basis

**Not yet confirmed.** The owner or counsel must decide this. No basis is assumed here.

## Retention

- Mail log: 30 days, then deleted daily.
- Retry queue: deleted when the message is sent or given up on, normally within about 90 minutes. A message more than 24 hours late is deleted unsent. If the deletion fails, it is reported and tried again after 10 minutes, without sending. All of this needs WordPress cron to be running on the main site of each network.

## Storage location

The WordPress database of the network. The hash and encryption keys come from `wp-config.php` and are not in the database. If they are not set properly there, nothing is queued and log entries hold a random value instead of a hash.

## Recipients

- Twilio SendGrid receives every message in full in order to deliver it. Its own retention is set in the SendGrid account.
- Network administrators (`manage_network_options`) can see the mail log of their own network, and the full sender address of each of its sites.
