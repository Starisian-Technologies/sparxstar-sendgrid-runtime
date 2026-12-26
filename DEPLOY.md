# Deployment

For WordPress multisite on a DigitalOcean Droplet. Deploy only a release the owner has authorised.

## Requirements

- WordPress 6.8 or later, multisite.
- PHP 8.3 or later with `curl`, `json`, `mbstring`, `openssl` and `sodium`. PHP 8.3 security support ends on 31 December 2027 ([PHP supported versions](https://www.php.net/supported-versions.php)).
- Proper [keys and salts](#wordpress-keys) in `wp-config.php`.
- Outbound HTTPS (port 443) to `api.sendgrid.com`. SMTP is not used; DigitalOcean [blocks SMTP ports](https://docs.digitalocean.com/support/why-is-smtp-blocked/) on Droplets by default.

## 1. Prepare SendGrid

1. Authenticate every domain used by a subsite's Administration Email Address (Settings → Sender Authentication). Addresses at public providers such as Gmail usually fail or go to spam; use an address on the subsite's domain.
2. Use an API key with only the **Mail Send** permission.

## 2. Install

1. Unzip `sparxstar-sendgrid-runtime.zip` into `wp-content/mu-plugins/`. This gives:

   ```text
   mu-plugins/sparxstar-sendgrid-runtime-loader.php
   mu-plugins/sparxstar-sendgrid-runtime/
   ```

2. Add the key to `wp-config.php`, above the "stop editing" line:

   ```php
   define( 'SPARXSTAR_SENDGRID_API_KEY', '...' );
   ```

The first page load creates two tables, `sparx_sendgrid_log` and `sparx_sendgrid_queue`, with the installation's table prefix.

If the runtime's files are missing, PHP is too old, or the runtime cannot start, `wp_mail()` returns `false` and each blocked email is recorded in the PHP error log. WordPress does not fall back to PHP mail.

## 3. Run WordPress cron every minute

Retries and log clean-up use WordPress cron on the **main site of each network**. Without a system cron they wait for a visitor. Add to the crontab of the web server user:

```cron
* * * * * wp --path=<WordPress directory> --url=<main site URL> cron event run --due-now --quiet
```

If the installation has several networks, add one line for the main site of each. Network Admin shows a warning if retries run more than 15 minutes late.

## 4. Turn on delivery reports

1. In SendGrid, open Settings → Mail Settings → Event Webhook and add a webhook. Copy its address from Network Admin → Sparxstar Mail → Setup.
2. Select Processed, Deferred, Delivered, Bounced and Dropped. Also select Opened and Clicked so the runtime can warn if account emails are still tracked.
3. Enable **Signed Event Webhook** and copy the verification key to `wp-config.php`:

   ```php
   define( 'SPARXSTAR_SENDGRID_WEBHOOK_PUBLIC_KEY', '...' );
   ```

Unsigned or altered reports are refused. If this webhook address is already used by another system, add a second webhook instead of replacing it.

## 5. Verify

1. Network Admin → Sparxstar Mail: API key is "Set", and every site's sender is verified in SendGrid.
2. Send a test email from each subsite. It should show "Accepted by SendGrid", then "Delivered".
3. Request a password reset for a test account. Check that the link starts with your site's address, not a SendGrid tracking address.

## Roll back

Remove `sparxstar-sendgrid-runtime-loader.php` to stop the runtime, or restore the previous loader and directory. WordPress then uses PHP mail, which DigitalOcean usually blocks. The tables can stay.

## WordPress keys

The log and the retry queue use four values from `wp-config.php`: `AUTH_KEY` and `AUTH_SALT` for searching by address, `SECURE_AUTH_KEY` and `SECURE_AUTH_SALT` for encrypting messages that wait for a retry. Each must be at least 32 characters, random, and different from the other keys. [WordPress can generate them](https://api.wordpress.org/secret-key/1.1/salt/).

WordPress normally replaces missing or placeholder keys with ones stored in the database. The runtime does not use those, because they would sit next to the data they protect. Without proper keys, email is still sent and logged, but it cannot be retried, searched by address or matched to delivery reports. Network Admin shows a warning.

Changing `AUTH_KEY` or `AUTH_SALT` makes older log entries unsearchable by address, and delivery reports for them no longer match. Changing `SECURE_AUTH_KEY` or `SECURE_AUTH_SALT` makes waiting retries unreadable; they are marked Failed. Before changing them, check that no email has the status "Will retry".
