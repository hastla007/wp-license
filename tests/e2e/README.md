# End-to-end run in a real WordPress + WooCommerce

The unit tests cover pure logic and the integration suite covers single classes. This
harness runs the whole plugin in a real shop: activation, product editor, checkout,
the REST API through the bundled `LicenseClient` over real HTTP, release uploads and
downloads, refunds, admin and customer screens, renewals, reminders, privacy tools,
deactivation and uninstall.

## Run

```bash
tests/e2e/bin/run-e2e.sh            # set up the site, reset its database, run every flow
tests/e2e/bin/run-e2e.sh 04 05      # only some flows (prefix of the file name); needs the earlier flows' state
WPLC_E2E_KEEP_DB=1 tests/e2e/bin/run-e2e.sh 07-renewals-auto   # re-run one flow on the existing database
```

Output is one `PASS`/`FAIL` line per assertion, a summary per flow, and the exit code is
non-zero when an assertion fails, a flow script aborts, or plugin code wrote to
`wp-content/debug.log` during a flow (`WP_DEBUG` and `WP_DEBUG_LOG` are on).

A full run takes about five minutes after the first setup.

### Requirements

- PHP CLI (mysqli, curl, zip), `curl`, `tar`, a `mysql`/`mariadb` client. The plugin requires PHP 8.5; on an older
  development PHP the driver lowers `Requires PHP` in its site copy and the e2e mu-plugin defines the test-only
  constant `WPLC_TESTS_IGNORE_PHP_MINIMUM`, so the flows still run (MINVER-1). Never do either on a real site.
- A MySQL/MariaDB server. The database named by `WPLC_E2E_DB_NAME` (default `wplc_e2e`)
  is **dropped and recreated** on every run without `WPLC_E2E_KEEP_DB=1`.
- Network access to wordpress.org, or `composer` and `git` for the fallback sources (below).

### Settings (environment variables)

| Variable | Default | Meaning |
| --- | --- | --- |
| `WPLC_E2E_SITE` | `${TMPDIR:-/tmp}/wplc-e2e-site` | Site directory (WordPress, WooCommerce and tools are cached here) |
| `WPLC_E2E_DB_NAME` / `_USER` / `_PASS` / `_HOST` | `wplc_e2e` / `root` / `root` / `127.0.0.1` | Database |
| `WPLC_E2E_WP_VERSION` | `latest` | WordPress version |
| `WPLC_E2E_WC_VERSION` | `11.2.2` | WooCommerce version |
| `WPLC_E2E_PORT` | `8765` | Port of the local PHP server |
| `WPLC_E2E_KEEP_DB` | `0` | `1` = keep the database and site state, only copy the plugin and run flows |
| `WPLC_E2E_SERVER_WORKERS` | `8` | Worker processes of the PHP server (flow 11 needs at least 4) |
| `WPLC_E2E_RACE_ROUNDS` | `3` | Repetitions of every concurrency scenario in flow 11 |
| `WPLC_E2E_CAPTAIN_PRO_DIST` | (unset) | `dist/` folder of a captain-pro build (`php build/build.php`); flow 14 runs the real add-on ZIPs from there and is skipped without it |

## What the driver sets up

1. **WP-CLI** (phar) into `$WPLC_E2E_SITE/.e2e-tools`.
2. **WordPress**: `wp core download`. If wordpress.org cannot be reached, the same release from
   the Composer mirror `johnpbloch/wordpress-core`.
3. **WooCommerce**: the release ZIP from downloads.wordpress.org. If that host cannot be
   reached, the Git tag of github.com/woocommerce/woocommerce (`plugins/woocommerce`,
   `composer install --no-dev`, generated feature config). That build has **no compiled
   JavaScript/CSS**. The driver therefore writes empty asset registries for the classic admin
   scripts and the mu-plugin switches the React admin off; WooCommerce *settings* screens
   cannot be opened in this build (the flows do not need them).
4. `wp-config.php` with `WP_DEBUG`, `WP_DEBUG_LOG`, no outgoing HTTP except the local server,
   and test-only `WPLC_*` key constants.
5. `wp core install` with URL **https://shop.test**, pretty permalinks, WooCommerce pages,
   currency EUR, base country DE, offline gateways enabled, "coming soon" mode off.
6. The plugin is **copied without `vendor/`, `.git` and `tests/`** to
   `wp-content/plugins/wp-license`, so every run proves the fallback autoloader.
7. `mu-plugins/wplc-e2e.php` is copied to the site (see below).
8. A PHP built-in server on `127.0.0.1:$WPLC_E2E_PORT` with `router.php` and `$WPLC_E2E_SERVER_WORKERS` worker processes. `router.php` invalidates the OPcache entry of `wp-config.php` on every request, because flow `01-vendor-onboarding` changes that file while the server runs.

### HTTPS

The plugin requires HTTPS (the client refuses `http://` servers, package URLs must be HTTPS).
No TLS certificate is involved:

- WordPress is installed as `https://shop.test`.
- `router.php` sets `HTTPS=on` and `Host: shop.test` for every request of the PHP server, so
  the server side sees a normal HTTPS request.
- The mu-plugin routes every `wp_remote_request()` for `https://shop.test/…` to
  `http://127.0.0.1:$PORT/…` (filter `pre_http_request`).

So the flows (WP-CLI process) and the shop (PHP server process) are separate PHP processes
talking real HTTP; request signatures, nonces, cookies, redirects and file streams are real.

## The mu-plugin (test only)

- HTTP routing as described above.
- **Mail capture**: `pre_wp_mail` stores every mail in the options table
  (`wplc_e2e_mails()`), nothing is sent.
- **Fake recurring gateway** `wplc_e2e_fake`: a WooCommerce gateway that supports
  tokenization plus an adapter implementing `WPLC\Gateway\RecurringGatewayAdapter`, registered
  through `wplc_recurring_gateway_adapters`. The option `wplc_e2e_fake_mode` selects the
  result of the next charge: `success`, `decline`, `manual` (`renewal_manual_action_required`)
  or `unknown` (`renewal_result_unknown`). Every charge call is recorded in the option
  `wplc_e2e_fake_charges` (order, total, token, idempotency key) and, safe under concurrency,
  as its own options row `wplc_e2e_charge_*` (`wplc_e2e_charge_rows()`). The option
  `wplc_e2e_fake_delay_ms` makes the charge call slow (flow 11).
- **Concurrency helpers** (flow 11): a request with the header `X-WPLC-E2E-At: <unix time>`
  sleeps after WordPress has loaded until that moment (start barrier; the response header
  `X-WPLC-E2E-Waited` says whether it waited). `POST /?wplc_e2e_race=1` with the header
  `X-WPLC-E2E-Race` (secret from the option `wplc_e2e_race_secret`) runs one allow-listed
  operation inside the server process (`wplc_e2e_race_op()`: payment_complete, order status,
  issue licenses, process a renewal, run an Action Scheduler action, reconcile a paid
  renewal order, admin status/extend, cancel/resume, past due, chargeback, full refund,
  expiry sweep), optionally after `delay_ms`. While the option `wplc_e2e_no_async_runner` is
  set, Action Scheduler starts no loopback queue runner.

## Flows

| File | Covers |
| --- | --- |
| `01-activation.php` | Activation hook, fallback autoloader, 14 tables, schema option, repeatable migration, cron/Action Scheduler, REST routes, every admin screen over HTTP |
| `01-vendor-onboarding.php` | PROD-09 and PROD-04 on the empty installation right after activation, with an invented vendor ("Acme Plugins", product key `acme-reports-pro`, entitlements `acme_reports.*`): the "Getting started" checklist of the settings screen is checked after every step and exactly that step turns to done: public key (`WPLC_RESPONSE_SIGNING_KEY` added to `wp-config.php`), catalog file upload, license product in the product editor (only the catalog's entitlements offered, neutral placeholder), release upload and publish (a draft does not count), test purchase; then activation, entitlement check and update check through the `LicenseClient` pinned to that key; finally `WPLC_STRIPE_WEBHOOK_SECRET`, after which the checklist folds away. The flow removes the constants and everything it created, so the later flows start from the same empty shop |
| `02-catalog.php` | Product editor POST (simple product, variations via admin-ajax, whole variable product, parent-level mapping), price changes, invalid input, CSV export/import round trip |
| `03-purchase.php` | Forced registration, checkout, quantity 2 → 2 licenses + entitlements, repeated hooks, "license issued" email (no full key by default), My Account |
| `04-client-server.php` | `LicenseClient`: activate, signed entitlement check, both response signatures, replay/expiry/tamper checks, site limit, staging, development, deactivation cascade, replacing a site, customer deactivation |
| `05-updates.php` | Release with uploaded ZIP, publish, update check, one-time download → stream, SHA-256, token reuse, customer download (owner / other customer), withdraw, manifest import |
| `06-lifecycle.php` | Renewal consent at checkout, cancel at period end + resume, partial and full refund, admin suspend/reactivate/extend/release site, manual license |
| `07-renewals-auto.php` | Automatic renewal: success, decline + retries + grace + expiry, manual action required, customer pays failed order, cancellation while past due, unknown outcome |
| `07-renewals-manual.php` | `wplc_start_renewal`, one order, pay page POST, duplicate hooks, expired license inside/outside the window, late payment |
| `07-renewals-tax.php` | 20 % tax, prices including and excluding tax, 9 prices × 2 customer countries: renewal total = purchase total (manual and automatic) |
| `08-reminders.php` | Settings screen save, expiry reminder exactly once across daily runs, renewal notice, reminders off |
| `09-privacy.php` | Exporter and eraser through the WordPress privacy AJAX endpoints |
| `10-deactivate-uninstall.php` | Deactivation and uninstall clear scheduled work and keep data; overdue renewal after re-activation |
| `11-concurrency.php` | Truly parallel requests against MySQL/MariaDB (see below): nonce replay, site limit, one-time download token and stream, state changes during a renewal charge, lifecycle races, renewal double run, manual renewal paid twice, paid-order hooks |
| `12-addon-starter.php` | `examples/premium-addon-starter`: add-on generated with `bin/init-addon.php` (product key `voucher-captain-pro`, pinned to the e2e server's Ed25519 key, WooCommerce as stand-in core plugin) and installed; purchase, activation through the settings form (nonce, capability), entitlements from the signed cache, daily refresh, outage (cache kept, rejected after 14 days [time simulated]), tampered cache, suspension, update detection without a user, a package with a wrong checksum refused by `Plugin_Upgrader`, the verified update installed, uninstall releasing the activation. A re-run with `WPLC_E2E_KEEP_DB=1` releases the next free 1.3.x version |
| `13-plan-change.php` | Plan change (T-110, T-109): two plans of one product; the account offers the upgrade with the prorated price, the upgrade order (pay page, re-used on a second click, refused for another customer), payment switches the plan with the same key and period and the activated site gets the new entitlements and site limit through the client; duplicate hooks; the admin "Change plan" form; downgrade at the next renewal scheduled and withdrawn in the account; a full refund reverts the plan; with automatic renewal the upgrade requires and stores the consent to the new amount |
| `14-captain-pro-packages.php` | The real add-on ZIPs of captain-pro (FR-LIC-05, WFC-LIC-06), only with `WPLC_E2E_CAPTAIN_PRO_DIST`: Form, Review and Workflow Captain Pro installed with the WordPress installer from the unchanged ZIP (SHA-256 of the build checked) and published as releases (their `wplc-catalog.json` imported); plans bought (Form and Review `single`, Workflow `single`/`business`/`agency` with 1/5/25 live sites); the add-on's own `LicenseManager` activates the live site, its `LicenseClient` fills every site limit and is refused one site later; one staging site per live site, for every plan; an entitlement added to the plans reaches every plan's site through `EntitlementSync`; outage keeps the signed cache, 16 days later it is stale [time simulated]; the next version (same ZIP, version raised) offered by the add-on's updater and installed by `Plugin_Upgrader`; a refund revokes, for every plan; the response signing key is rotated to the prepared key the add-ons pin (a build pinning only the old key rejects the server); deactivation frees the slot and deleting the add-on runs its `uninstall.php`; every Workflow plan expires [time simulated] and then gets no rights and no update package. The free core plugins are not installed (separate repositories): WordPress refuses to activate an add-on without them (`Requires Plugins`) and its features stay off, the license works. On a PHP below 8.5 (test-only, said in the output) the installer sees the running PHP in the `Requires PHP` header of the extracted copy, Workflow Captain Pro's platform gate is skipped and the releases name the running PHP |

### Concurrency (flow 11, T-22)

The PHP server runs `WPLC_E2E_SERVER_WORKERS` (default 8) worker processes, each with its own
database connection. `e2e_parallel()` (lib.php) sends a batch with curl_multi, 40 ms apart so
that every request lands in its own worker, and all requests wait at the start barrier of the
mu-plugin until the same moment (0.8 s after sending), so the plugin code runs concurrently.
`e2e_race()` does the same for operations without an HTTP endpoint. The flow asserts at the end
that at least 60 % of all requests really waited at the barrier.

Every scenario runs `WPLC_E2E_RACE_ROUNDS` times (default 3; e.g. `WPLC_E2E_RACE_ROUNDS=10
WPLC_E2E_KEEP_DB=1 tests/e2e/bin/run-e2e.sh 11` for a longer soak). The assertions are invariants
for every interleaving:

| Scenario | Parallel requests per round | Invariant |
| --- | --- | --- |
| Nonce replay | the same signed `entitlements/check` request 8 times | exactly 1 × 200, 7 × 409 `request_replayed`, nonce stored once |
| Site limit | 6 activations of one license with `sites.live_limit` 2, 6 different sites | exactly 2 activated, 4 × 409 `site_limit`, 2 active rows, 2 audit entries |
| Download token | one one-time download URL 6 times, then its stream URL 6 times | exactly one redirect, exactly one stream with the registry checksum, all others 404 |
| Suspend vs renewal | automatic renewal (gateway takes 400 ms) + admin suspension at +150 ms / +0 ms | at most one charge; suspension kept; renewal `paid` exactly when the period was extended, otherwise `review_required`; audit chain consistent; entitlements follow the status |
| Cancel vs renewal | automatic renewal + customer cancellation at period end | cancellation never lost; a charge is booked; the next period is not charged |
| Refund vs renewal | automatic renewal + full refund of the original order | license revoked, renewal off; a charge for the revoked license goes to `review_required` |
| Lifecycle | suspend, chargeback, past due, extend, reactivate, cancel on one license at once | final status valid; every audit entry starts where the previous ended; entitlements follow the status |
| Renewal double run | the same Action Scheduler action twice + `RenewalProcessor::process()` twice (gateway 300 ms) | charged exactly once, one renewal order, extended by one period, one `renewal_succeeded` |
| Manual renewal paid twice | `payment_complete()` twice, status completed, reconciliation twice | renewal paid once, extended by exactly one period, one `manual_renewal_paid` |
| Order paid hooks | `payment_complete()` twice, status processing, status completed, issuer twice; quantity 3 | exactly 3 licenses (units 0-2), all active, item lists all 3 IDs, 3 order notes, no database error in debug.log |

Rate limits of the activation endpoint are emptied between rounds (test setup). The flow takes
about 40-50 seconds with 3 rounds. Not covered: Stripe webhooks in parallel (no Stripe account
in the harness) and parallel requests against a database cluster (unsupported, see
docs/CONCEPT-CHECKOUT-RENEWAL.md).

Flows share state through the option `wplc_e2e_state` (IDs of products, customers, orders).
Helpers are in `lib.php`.

### Simulated time

Nothing waits for real time. Where a flow needs "the period ended an hour ago" or "grace
ended yesterday" it edits dates in the e2e database with `e2e_move_paid_until()` and
`e2e_age_renewal()` (both in `lib.php`) and then lets the plugin's own code run. Jobs are
executed through the Action Scheduler runner regardless of their scheduled date
(`e2e_run_action()`). Assertions that depend on this say `[time simulated]`.

## Not covered

- Stripe (no account): the Stripe adapter, the Stripe webhook route and dispute handling.
- Real mail delivery (mails are captured before sending) and mail client rendering.
- Anything that needs a browser: JavaScript of the product editor and account page, the block
  checkout, the classic checkout form POST (orders are created through `WC_Checkout::create_order()`
  with the real hooks), WooCommerce settings screens. These are covered by the separate browser
  pass on top of this site, `tests/browser/run-browser.sh` (see docs/BROWSER-ACCEPTANCE.md).
- Multisite, object caches, real web servers (Apache/nginx rules for the package directory).

## CI

`.github/workflows/e2e.yml` runs the full driver on every pull request, on pushes to `main`
and on demand (`workflow_dispatch`), as one job `e2e (WP latest, WC 11.2.2, PHP 8.5)`:

- `mysql:9.7` service, the minimum MySQL server (root/root on 127.0.0.1:3306, like the MySQL cells of the integration job in `phpunit.yml`);
- PHP 8.5, the minimum, via `shivammathur/setup-php` with mysqli, curl, zip (plus intl, mbstring, openssl,
  sodium like the other jobs), Composer only for the fallback sources;
- `default-mysql-client` and `psmisc` (`fuser`) from apt;
- no `composer install`: the driver copies the plugin without `vendor/` anyway, and downloads
  WP-CLI, WordPress and WooCommerce itself into `WPLC_E2E_SITE=$RUNNER_TEMP/wplc-e2e-site`;
- HTTPS as described above (no certificate, `https://shop.test` mapped to the local PHP server);
- `tests/e2e/bin/run-e2e.sh` with all flows; the step has a 15-minute timeout, the job 20 minutes.

On a CI runner wordpress.org is reachable, so the official WordPress and WooCommerce ZIPs
are used and the workarounds for the source build do not apply.

When the job fails, the artifact `e2e-logs` (kept 14 days) holds the console output
(`e2e-output.log`), the per-assertion results (`.e2e-results.tsv`), the PHP server log
(`.e2e-server.log`), `wp-content/debug.log` and, if present, the WordPress download error.

The WooCommerce version (`WPLC_E2E_WC_VERSION` in the workflow) should follow the "current"
cell of the integration matrix and the default in `run-e2e.sh`.
