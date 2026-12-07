# Monitoring

What the plugin provides for monitoring. It sends no alerts by itself: `wplc/health_alert` is an extension point without a subscriber. Connecting an alert receiver is open (see [TODO.md](TODO.md), T-91). Implemented, not yet verified in a shop.

## Diagnostics page

WooCommerce → License diagnostics (capability `wplc_view_diagnostics`, by default everyone with `manage_woocommerce`), `src/Admin/Diagnostics.php`. Read only; shows no keys, secrets, tokens, payloads or customer data. Rows with a problem carry a warning sign and one sentence on what to do.

| Row | Shows | Warning when |
| --- | --- | --- |
| Plugin version, WordPress, WooCommerce | Versions | – |
| PHP, Database | Version and minimum (PHP 8.5; MySQL 9.7 or MariaDB 12.3, recognised by the server version string) | PHP is older than 8.5 (only possible in a test setup: the plugin does not load there), or the database server is older than its minimum. Nothing is blocked; Site Health shows the same as the test "WP License Captain: PHP and database versions" (status *recommended*, MINVER-1) |
| License schema (installed / expected) | Schema version in the database and the one the code needs | The installed version is lower: a migration did not finish |
| License tables | Missing plugin tables | Any table is missing |
| Server time / database time | UTC and site time, database clock | Web server and database differ by more than two minutes |
| HTTPS, OpenSSL | Availability | Missing |
| Last daily run / Next daily run | Heartbeat of `wplc_daily_lifecycle` (see below) | Not finished for more than 26 hours, broken off, or not scheduled |
| Last run: *job* | One row per job that reports a heartbeat. All daily jobs do (option `wplc_last_run`, written by the job wrapper `DailyRunner`) | – |
| Action Scheduler | Availability | Missing (WP-Cron fallback) |
| Failed scheduled actions (group wplc) | Failed Action Scheduler actions of the plugin | One or more |
| Automatic renewal (Stripe), Stripe gateway version | Whether the renewal adapter can be used and why not | Gateway missing, too old, disabled, or saved cards switched off |
| Stripe webhook secret | Whether `WPLC_STRIPE_WEBHOOK_SECRET` is set | Not set |
| Last valid Stripe event | Time of the last event that passed the signature check | – (compare with the Stripe dashboard) |
| Pending Stripe events, events needing review, overdue renewal attempts | Counters, see table below | Above zero |
| Renewals stuck in processing (over 1 hour) | Charge attempts that never reported back | Above zero |
| Licenses with automatic renewal but no open renewal | Licenses that would not be charged at the end of the term | Above zero |
| Paid renewals without extension | Latest renewal is paid, but the license ends before the paid period does | Above zero |
| License products without a plan | Products ticked as license product without product key and plan; they sell without issuing a license | Above zero |
| License keys verifiable with the current secret | "n of the m most recent keys" (up to 50) | Fewer than all: secret or salts were changed |
| Secrets in wp-config.php | Whether the key constants are defined | WordPress salts are used |
| Database locks (GET_LOCK) | Self-test: take and release a named lock on this connection | Fails (database proxy with connection multiplexing, multi-writer cluster) |
| Client address of this request, Proxy constants | Address used for rate limits, direct peer, `WPLC_TRUSTED_PROXY_HEADER` / `WPLC_TRUSTED_PROXIES` | The direct peer is a private address and the proxy constants are not both set: all customers share one rate limit |

Below the table: the latest 50 Stripe events with outcome `manual_review` or `pending_reconciliation` (event ID, type, times; no payload). Look the event up in the Stripe dashboard and compare it with the renewal order. There is no retry button.

Counters (`Diagnostics::metrics()`):

| Metric key | Counts | Default alert threshold |
| --- | --- | --- |
| `pending_webhooks` | Stripe events stored but not reconciled yet | 1 |
| `manual_review_webhooks` | Stripe events that ended as `manual_review` in the last 24 hours | 1 |
| `rejected_webhook_minutes` | Minutes in the last 24 hours with at least one Stripe webhook request without a valid signature (option `wplc_webhook_rejected`, counted at most once a minute so that forged requests cannot cause a database write each). A few can be scans of the URL; more mean the signing secret does not match the endpoint (A-72) | 5 |
| `overdue_renewals` | Stuck renewals (rules below): a queued attempt or check that did not run, or a grace period that ended without the renewal being closed | 1 |
| `review_required_renewals` | Renewals in `review_required`: the payment result stayed unknown, a payment went through while the license changed, or a paid manual renewal (e.g. a late bank transfer) could not be applied. An administrator resolves them under WooCommerce → Renewals to review (see [SUPPORT-ACTIONS.md](SUPPORT-ACTIONS.md#renewals-to-review)). `payment_review_renewals` is the same count under its former name | 1 |
| `stuck_processing_renewals` | Renewals in `processing` for more than one hour | 1 |
| `renewing_without_renewal` | Licenses with automatic renewal, not cancelled, without a scheduled, processing, failed, reconciling or review renewal | none |
| `paid_without_extension` | Licenses whose latest paid renewal ends after the license does | 1 |
| `failed_scheduled_actions` | Failed Action Scheduler actions in group `wplc` (at most 500 counted; `-1` without Action Scheduler) | 1 |
| `unmapped_license_products` | Products ticked as license product without an active plan | 1 |
| `plans_with_held_back_entitlements` | Active plans that grant an entitlement their catalog file holds back (`planned`); allowed, the plans are listed under License catalog files (PROD-14) | 1 |
| `orders_with_issuance_problem` | Paid orders the issuer could not turn into licenses (at most 200 counted) | 1 |
| `failed_jobs` | Background jobs that threw in the last 24 hours (option `wplc_job_failures`) | 1 |
| `release_problems` | Published releases that cannot be delivered (missing package, untrusted host, exposed directory) | 1 |
| `expired_download_grants` | Unused update download grants past their expiry | none |
| `renewal_notice_disabled` | Licenses in force with automatic renewal (not cancelled) while the email "Upcoming automatic renewal" is switched off: an automatic charge needs that advance notice (B-41), so none of them is charged and each expires after its grace period. The plugin does not send the notice anyway; license managers see an admin notice on the plugin's and the shop's screens and the diagnostics page shows the row "Automatic renewals blocked" (P2-I2). The alert URL opens the email settings. No setting of its own; remove it with `wplc_health_alert_thresholds` | 1 |

`paid_without_extension` also counts a license whose term an administrator shortened after a paid renewal; check the audit log of the license before acting.

WooCommerce → License settings additionally shows whether the Stripe webhook secret and the key constants are set, how many recent keys verify, why automatic renewal is unavailable, the schema version, the checkout type and the grace period.

## Heartbeat

Option `wplc_last_run`: an array job name → Unix timestamp (UTC) of the last run, at most 60 entries. It is autoloaded (P-52): the admin notice below reads it on every shop screen, so it costs no extra query; an option stored by an older version as not autoloaded switches over on its next write. Written with

```php
\WPLC\Admin\Diagnostics::mark_run( 'renewals' ); // lowercase letters, digits, underscores
```

The plugin itself records `daily_lifecycle_started` (first callback of `wplc_daily_lifecycle`) and `daily_lifecycle` (last callback). A start without a matching end means a task in between ended the request (fatal error, timeout).

- **Admin notice:** when the daily run has not finished for more than 26 hours, or started and did not finish, users with `wplc_view_diagnostics` see an error notice on the dashboard, the plugin list, WooCommerce and license screens. On a new installation the notice appears at the earliest 26 hours after such a screen was opened for the first time.
- **External monitoring:** read the option, for example `wp option get wplc_last_run --format=json`, and alert when `daily_lifecycle` is older than 26 hours. This check does not depend on WP-Cron running, which the alert hook below does.

## Key configuration notice

While the key constants are missing, or while recent license keys cannot be reproduced with the configured secret, an error notice is shown on WooCommerce, license, plugin and dashboard screens. Administrators (`manage_options`) get the `wp-config.php` instructions; other users are told to pass the message on. Defining the constants does not hide the notice as long as issued keys do not verify. The same problem is added as a note to the WooCommerce inbox, because the WooCommerce Home and Analytics pages do not display classic admin notices; the note is removed when the problem is gone.

## Alert hook

Once a day (with `wplc_daily_lifecycle`) each metric is compared with its threshold. `review_required_renewals` is also checked right away when a renewal goes to review. When the value is at or above it:

```php
do_action( 'wplc/health_alert', string $metric_key, int $value, int $threshold, string $admin_url );
```

`$admin_url` is the admin screen where the cause is handled: "Renewals to review" for `review_required_renewals`, the diagnostics page for the other metrics (`Diagnostics::screen_url()`). Every call passes all four arguments, also the events passed on from other packages (`renewal_blocked`, `renewal_needs_review`, `license_needs_review`, `renewal_lock_unavailable`, `response_signing_key_unavailable`, `price_change_not_applied`: value and threshold 1, the diagnostics page as address). Subscribers registered with three accepted arguments keep working. The diagnostics page shows a button to "Renewals to review" while its counter is above zero, and the menu entry carries a count badge.

Thresholds are settings (License settings → Operations → "Alert from: …", 0 = never alert); the filter `wplc_health_alert_thresholds` (array metric key → threshold; remove a key to silence it) decides last. Example subscriber:

```php
add_action( 'wplc/health_alert', function ( $metric, $value, $threshold, $url = '' ) {
	wp_mail( 'ops@example.com', "License server: $metric", "$metric = $value (threshold $threshold)\n$url" );
}, 10, 4 );
```

The alerts are emitted as the last task of the daily run, after the work they report on. A receiver that throws an exception is logged (WooCommerce log source `wp-license`) and does not stop the remaining alerts or the heartbeat.

Besides the daily thresholds, events that need a person are passed on to the same hook at once, with value and threshold 1: `renewal_blocked` (a charge was postponed for a shop-side reason, for example `renewal_notice_not_sent`, `renewal_gateway_unavailable` or `renewal_payment_method_missing`), `renewal_needs_review`, `license_needs_review`, `renewal_lock_unavailable` and `response_signing_key_unavailable`.

Audit actions worth watching: `renewal_blocked`, `renewal_waiting`, `renewal_disabled` (automatic renewal switched off: customer deleted the card, account deleted, privacy erasure, refund), `payment_token_detached` and `payment_method_relinked` (gateway re-created its token rows), `renewal_order_voided` (paid renewal order cancelled by the gateway after a refund at Stripe), `billing_paused` / `billing_resumed`.

Notes on reading the values:

- `overdue_renewals` counts only renewals that are stuck. With a tolerance of one hour (`Diagnostics::STUCK_RENEWAL_TOLERANCE`, the same as the daily requeue sweep), a renewal is stuck when it is
  - `scheduled`, `failed` or `reconciling` and its retry time (next attempt, retry or hourly check) passed more than an hour ago: the queued job did not run;
  - `processing` for more than an hour: the stuck check after 20 minutes did not resolve it;
  - `scheduled`, `failed` or `manual_action_required` without a retry time and its grace period ended more than an hour ago: the grace-end job did not expire the license (expiry closes the row).

  Not counted, because these are known waiting states: a future retry or check, a `failed` renewal without retries left that waits for the end of its grace period, `manual_action_required` before the grace end, `manual` (waits for the customer), and `review_required` (own metric). The daily run that emits the alert also requeues lost jobs (`requeue_overdue_renewals()`), so a lost job usually shows up in one daily check only; a value that stays above zero means the queue does not run or the row cannot be processed. Classification: `Diagnostics::is_stuck_renewal()`.
- `pending_webhooks` above zero for more than a few minutes means the background queue is not running.
- The check runs once a day. For faster detection, monitor the scheduled actions below directly.

## Scheduled jobs to watch

### WP-Cron (recurring)

| Hook | Schedule | Does |
| --- | --- | --- |
| `wplc_daily_lifecycle` | daily | Expires licenses, picks up stuck renewals, sends reminder emails, purges expired download grants and stream tokens, runs data retention, emits health alerts |
| `wplc_cleanup_security_rows` | hourly | Deletes used request nonces and old rate-limit rows |
| `wplc_send_reminders` | single event, 5 minutes later, only when a reminder run did not finish | Continues sending reminders |

If `wplc_daily_lifecycle` does not run, licenses do not expire, reminders are not sent and nothing is cleaned up. Use a real system cron for `wp-cron.php` on the license server.

### Action Scheduler (group `wplc`)

Single actions, WooCommerce → Status → Scheduled Actions, filter by group `wplc`. Without Action Scheduler the same hooks are scheduled as single WP-Cron events.

| Hook | Argument | Does |
| --- | --- | --- |
| `wplc_process_renewal` | renewal ID | Automatic charge attempt at `paid_until` and on retry days; hourly check (same idempotency key) of a `reconciling` renewal |
| `wplc_resolve_failed_renewal_order` | order ID | Records a renewal order an administrator set to Failed during reconciliation or review as a definite decline |
| `wplc_reconcile_stuck_renewal` | renewal ID | Checks a renewal left in `processing` 20 minutes after the attempt started |
| `wplc/renewal_grace_ended` | license ID | Expires the license at the end of the grace period |
| `wplc_process_stripe_webhook` | inbox ID | Reconciles a received Stripe event |
| `wplc_reconcile_paid_renewal_order` | order ID | Books a paid renewal order |

Watch for failed actions and for pending actions whose scheduled time is in the past. A failed `wplc_process_renewal` leaves the renewal `processing`; the stuck check and the daily job pick it up.

## Logs

- **WooCommerce log source `wp-license`** (WooCommerce → Status → Logs): email and reminder errors (`src/Notifications/Notifications.php`), data retention runs (`src/Maintenance/Retention.php`) and licenses not issued because `WPLC_LICENSE_KEY_ID` names no configured secret (`src/License/LicenseIssuer.php`).
- **Audit log** (table `{prefix}wplc_audit_log`): changes to licenses, activations, renewals, releases and settings (`settings_updated`), catalog CSV imports (`catalog_csv_imported`) and rejected webhook events, with action, object, acting user, source (`cli`, `cron`, `webhook`, `rest`, `admin`, `customer`, `system`; since schema 23), reason and before/after values. Visible per license on the license detail screen and as a whole under WooCommerce → License audit log; system-level entries (object ID 0, see [SUPPORT-ACTIONS.md](SUPPORT-ACTIONS.md)) only there. Actions worth alerting on: `stripe_webhook_mismatch`, `stripe_webhook_manual_review`, `stripe_webhook_amount_mismatch`, `chargeback_received`, `renewal_result_unknown`, `renewal_review_required`, `renewal_recovery_mismatch`, `renewal_recovery_amount_mismatch`, `manual_renewal_rejected`. Review resolutions are audited as `renewal_review_booked`, `renewal_result_resolved` and `renewal_review_closed` (renewal) and `renewal_booked_after_review` (license), each with the acting administrator.
- **Event inbox** (table `{prefix}wplc_event_inbox`): received Stripe events with their outcome; see [STRIPE-WEBHOOKS.md](STRIPE-WEBHOOKS.md).
- **Orders:** renewal orders with the meta `_wplc_renewal_review = yes` are paid but were not applied to a license.

Renewal charging, webhook reconciliation and the REST API write no log file entries; their trace is the audit log.

**Structure (A-133).** The lines of the source `wp-license` are written by `WPLC\Infrastructure\Log::write()` (notifications, retention, gap reconciliation and failed daily jobs use it). Each line carries the context `request_id`, a 12-character correlation ID of the PHP request; every Action Scheduler action starts a new one, so the lines of one queued job belong together. Object IDs (`license_id`, `job`, `component`, …) are part of the context; email addresses are masked as `[email]`. Lines of the level `debug` are written only with `define( 'WPLC_DEBUG', true );` or the filter `wplc_log_debug`. Other callers still write to `wc_get_logger()` directly (license issuance, plan changes, API rejections); they keep the source `wp-license` but have no `request_id` yet.

**Language.** Messages written to the WooCommerce log (source `wp-license`) are always English, whatever the site language: they are meant for operators and support, stay greppable and comparable across installations, and can be quoted in support requests and alert rules without translation. Audit log action and reason codes are machine-readable and not translated either. WP-CLI output (`wp wplc …`) is translated into the site language; the field names printed by `wp wplc signing-key` and the values of `--field` stay English. The command outputs quoted in [SECURITY-OPERATIONS.md](SECURITY-OPERATIONS.md) and [LAUNCH-EVIDENCE.md](LAUNCH-EVIDENCE.md) are the English texts; scripts that parse them should use `--field` where available or switch the site to English for the run.

## Data retention

The daily job deletes old rows (`wplc_retention_days` filter, defaults: audit log 730 days, event inbox 180 days, deactivated activations 365 days, reminder log 730 days). Monitoring that relies on the audit log or inbox must read them within these periods.

## Outside the plugin

Not covered and to be monitored at infrastructure level: availability of `/wp-json/wplc/v1/`, database, TLS certificate, the package host or private package directory, backups, and that page caches and CDNs do not cache `/wp-json/wplc/` (see [CACHING.md](CACHING.md)).
