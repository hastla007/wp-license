# Changelog

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow semantic versioning once the first release is published.

## [Unreleased]

Consolidation of all earlier development branches into one code base. Preview: covered by unit, integration and end-to-end tests in a real WordPress/WooCommerce installation; run against a Stripe test account without a browser on 25 Nov 2026 (T-12), not yet checked in a browser. See [docs/RELEASE-READINESS.md](docs/RELEASE-READINESS.md).

### Added (9 Dec 2026: hook contract 1.1.0, site activations for support plugins)

- **`WPLC_CONTRACT_VERSION` 1.1.0 (additive, MINOR).** Two public APIs for a support plugin in the same WordPress (a helpdesk "Customer 360" sidebar) that must not read the plugin's tables; documented in `docs/EXTENSION-POINTS.md`, `docs/LICENSE-EVENTS.md` and `docs/SUPPORT-ACTIONS.md`. Webhook envelopes carry `contract_version` 1.1.0; nothing else in them changes.
- **`WPLC\Events\LicenseReader::activations( int $license_id ): ?array`**: live-site limit, active live sites counting against it (`used`), active activations per environment (`live`, `staging`, `development`, the names of the hook contract) and the active activations, newest first, at most 50 (activation ID, environment, `activated_at`, `last_seen_at`, UTC `Y-m-d H:i:s`). Null for an unknown or pending license. SELECT queries only; never a site address, installation ID, key, key hash, IP address or email address.
- **`wplc_release_activations_v1( int $license_id, array $args = array() )`**: releases all or the selected (`activation_ids`) active site activations of a license with a required `reason` (sanitized, cut to 255 characters) for `actor_id` (default the current user), who needs `wplc_manage_licenses` (filter `wplc_capability`). Returns `array( 'released' => int, 'remaining' => int )` or a `WP_Error` (`wplc_forbidden`, `wplc_reason_required`, `wplc_license_not_found`, `wplc_activation_not_found`, `wplc_license_busy`). It runs the code of the bulk action "Release all site activations", now shared as `ActivationManager::release_for_license()`: the same lock, the same audit entries (`admin_site_released` per activation, `admin_sites_released` on the license) and `wplc/activation_removed` with the initiator `support` after the lock. Nothing is written when no selected activation is active. Error messages are developer-facing English like those of the license API; no new translatable text.
- The bulk action itself is unchanged in behaviour; it now also sends its reads to the primary database before taking the lock (B-24), as the single release always did.
- Tests: `tests/integration/SupportApiIntegrationTest.php` (shape and privacy of `activations()`, release entry for entry like the bulk action, selection, idempotence, reason, capability and filter, unknown license and foreign activations, busy license); `ActivationManagerTest` covers `release_for_license()`; `LicenseEventsTest` the contract constant and the declared function.

### Changed (8 Dec 2026: WP-CLI stubs 3)

- Development only: `php-stubs/wp-cli-stubs` ^3.0 (supersedes the Dependabot pull request 71). The new stubs declare `WP_CLI::error()` as never returning, so PHPStan reported the six `return;` statements after it in `wp wplc catalog` and `wp wplc price-change` as unreachable; they are removed. No change of behaviour: `WP_CLI::error()` always stopped the command.

### Fixed (8 Dec 2026: client library 2.5.2, accessibility of the license screen)

- **The license screen of the client library connects help texts and messages with their fields (client library 2.5.2; reported by captain-pro as Q-KE-14).** The four help texts of the screen an add-on prints with `LicenseManager::render_settings()` had no id and no field carried `aria-describedby`: a screen reader read the confirmation box of a transfer without the warning that the old address loses the license. Now each help text has an id and its field names it (confirmation of a transfer, beta box, key field of an activated site, type of the site and installation ID of the live site). The note "The license key is not stored on this site…" stands directly under the key field, in the same form (before: at the end of the other form). The message of a form action is announced (`role="alert"` for an error, `role="status"` for a success, id `{prefix}_license_message`). An error that one field can correct (no key, unknown key, key of another product, missing confirmation, missing installation ID of the live site) marks that field with `aria-invalid="true"` and is part of its description; `run_form_action()` names the field in the new optional entry `field` of its result. The status table no longer carries `role="presentation"`, which hid its row headers. No new or changed texts, no changed field name, form or handler; no **Action** needed in an add-on. Checked on the printed HTML in unit tests (red without the fix), not with a screen reader or in a browser. The library is a copy inside each add-on, so the fix reaches a site with the next release of the add-on. The version of the server plugin is unchanged. Details: `packaging/client/CHANGELOG-CLIENT.md`.

### Changed (8 Dec 2026: minimum core version with a pre-release suffix)

- **`requires_core` of a release** may carry a pre-release suffix (`0.1.0-dev`, `1.2.0-rc1`): a core plugin that is not released yet reports such a version, and its add-on names it as the minimum. Before, the server answered `invalid_requires_core`, in the admin screen, the manifest import, WP-CLI and the release API alike. `requires_php`, `requires_wp` and `tested_wp` keep the numeric form. Counterpart of Q-KE-02 in captain-pro, whose release workflow accepts the same form.

### Changed (8 Dec 2026: catalog file of Workflow Captain Pro, end-to-end driver)

- `catalogs/workflow-captain-pro.json` is the byte-identical copy of the build of captain-pro `c37c5b8`: the label of `workflow.suite_integrations` names all six adapters of the add-on (Pass, Voucher, Affiliate, Form and Review Captain and the license server) in `en`, `de_DE`, `de_DE_formal` and `de_CH`, and the field `held` names only what is still open (legal review D8, release per function). Keys, statuses and the product status `planned` are unchanged. A server whose stored product came from the shipped file follows the new file after the update (K1, `docs/CATALOG-FILE.md`); a product that came from a release package, an upload or the command line keeps its texts until that source is imported again.
- `tests/e2e/bin/run-e2e.sh` checks with `wp plugin is-active woocommerce` that WooCommerce is really active after its activation and stops with a clear message otherwise: newer WP-CLI runs `wp plugin activate` in the admin context, where the redirect of WooCommerce to its setup wizard can end the command with exit code 0 and no output.

### Fixed (7 Dec 2026: client library 2.5.1)

- **A failed update no longer drops the update offer (client library 2.5.1).** The updater of the client library forgot its cached update data after every update run that named the add-on. WordPress fires `upgrader_process_complete` after a failed update too (after every bulk run, and after a single update whose installation failed), so the last valid offer, which is kept while the license server cannot be reached, was gone: after a failed update during an outage of the shop WordPress showed the update again only once the shop answered. The cache is now dropped only when the add-on on disk is another version than the running code (the `Version` header is read from the plugin file at that moment); an error the upgrader reports for the add-on, or a main file that cannot be read, keeps it. A version that is installed already is never offered: a cache entry belongs to the installed version it was fetched for. Not a security matter (the update failed closed before and does now). No change of the public interface of the library, no new texts, nothing changes on the server; add-ons take over 2.5.1 with their next build. See `packaging/client/CHANGELOG-CLIENT.md`.

### Fixed (7 Dec 2026: findings of the code review of 1 Dec 2026, AUD-01 to AUD-15)

- **AUD-01, update download in the grace period:** `/update/download` and the download link itself did not read the license ID, so the grace period stored with an open renewal was not found and the global setting decided alone. After the setting was lowered, the update check still offered a package that the download then refused (404). Both queries read the ID now; download and check decide alike.
- **AUD-02, limit for invitations and transfer offers:** a withdrawn invitation frees its place on the license, so an account could have the shop write to any number of addresses. New setting **Invitations and transfer offers per hour and account** (License settings → Co-users and transfer; default 20, 0 = no limit; filter `wplc_account_invitations_per_hour`): an atomic hourly counter per owner account, both kinds counted together. Over the limit nothing is stored or sent, the customer sees a message, and the first refused request of an hour is written to the audit log as `license_invitation_limited` (never with the address). No existing setting or default changed.
- **AUD-04, update contract:** `docs/openapi-v1.json` and `docs/API-V1.md` describe `/update/check` and `/update/download` as the server answers (request fields `download`, `target_version`, `wp_version`, `php_version`, `core_version`; answer with `license_active`, `reason`, `blocked`, the WordPress field names and `package`; `license_inactive` is not an HTTP 403 of the check). A contract test compares the schema with the update service, and the integration tests check every answer of the update check against it.
- **AUD-05, entitlement key with a line break:** the key pattern ended in `$`, which in PHP also matches before a final line break, so a catalog file could bring in the key `"feature\n"`. The pattern is anchored at the very end (`EntitlementCatalog::KEY_PATTERN`) and the same pattern is used when a license is issued, synchronised or changes its plan.
- **AUD-06, catalog fingerprint and the order of the locales:** the same catalog with its texts in another order of the locales had another fingerprint and another export. The normal form now sorts the locales (`en` first, then by name), so fingerprint and export are stable. Transition: whether a product is unchanged is decided by comparing the fingerprint of the stored content with that of the file, not by the hash stored earlier, so after the update no product of an existing installation is reported or imported as changed; the fingerprints shown for the shipped files differ from those of earlier versions. The files under `catalogs/` are unchanged.
- **AUD-07, `installation_secret_invalid`:** `docs/API-V1.md` said only "Retry later; do not drop local rights", while the client library also shows the notice that asks for the license key. Both are right and the documents now say so: the code is a key problem of the server; the client library keeps the last signed state until `cache_expires_at`, repeats the check with its back-off, shows the notice, and recovers by itself with the next signed answer; only when the server key is gone for good does the site have to be activated again. A test of the client library holds this behaviour. The client library is unchanged (2.5.0).
- **AUD-15, account queries:** the menu check on every account page, the count and page of "Licenses" and the page "Sites" asked for `customer_id = ? OR id IN ( subquery )` and read the whole license table. The IDs of the shared licenses are read first and written into the condition (`LicenseMembers::listing_condition()`); the queries use the existing indexes. No migration. See `docs/PERFORMANCE.md`.
- Documentation only: the catalog file document names the capability `wplc_publish_releases` (AUD-08); the example answer in `docs/API-V1.md` has no duplicate keys, B-158 is named as done and the envelope is described as version 2 (AUD-09, AUD-10).

### Fixed (7 Dec 2026: the remaining findings of the code review of 1 Dec 2026, AUD-03, AUD-11 to AUD-14, AUD-16 to AUD-25)

No schema step, no migration, no change of a REST answer, no setting with a new default; the client library is unchanged (2.5.0).

- **AUD-03, public cancellation page:** the hourly limit per client counted an IPv6 client per single address, so a client with its own /64 could try any number of references; a request without a resolvable address was not counted per client at all. The page now uses the same bucket as the activation attempts (`ClientIp::current_bucket()`): IPv6 per /64, and one shared counter for requests without an address.
- **AUD-12, `wplc/health_alert`:** events passed on from other packages (`renewal_blocked`, `renewal_needs_review`, `license_needs_review`, `renewal_lock_unavailable`, `response_signing_key_unavailable`, `price_change_not_applied`) fired the action with three arguments, while `docs/MONITORING.md` documents four; a receiver that requires all four failed (the error was caught and logged, the alert was lost). Every call passes the admin URL now. The action and `wplc/cancellation_scheduled` have a docblock at their call, `docs/EXTENSION-POINTS.md` names `src/License/LicenseLifecycle.php` for the latter, and `ExtensionPointsDocTest` compares the column "Where" with the generated list.
- **AUD-16, page "Sites" and its CSV:** the product column showed the internal plan key ("Voucher Captain Pro — single-site"). It shows the plan as the license page does (`Notifications::plan_display_name()`: name of the catalog file or of the bought product, else the key made readable; filter `wplc_plan_label`).
- **AUD-17, count texts:** "with 1 entitlements", "more than 1 days", "1 licenses" and counts printed with `%d` (which cuts a localized "1,000" down to 1). The texts of the catalog import (screen, dry run, release package), the page "Sites", the result of a price announcement for a plan and `wp wplc price-change announce` use a singular and a plural form or the form "label: number", with localized digits. German texts (du and Sie) are updated.
- **AUD-18, cache of scripts and styles:** the checkout script, the screens "Renewals to review" and "Audit log" loaded their files with the bare plugin version, so after an update without a new version number a cache could keep the old file. They use `CustomerPortal::asset_version()` (version plus change time of the file) like every other asset; a test refuses the bare version in `src/`.
- **AUD-19, admin notice "automatic renewals are not charged":** the check ran on every screen of the plugin and the shop and loaded the whole WooCommerce mailer with all email classes to ask whether one email is on. The usual case (email on, no filter on `woocommerce_email_enabled_wplc_renewal_notice`) is now answered from the stored settings of the email; only a switched-off email or a filter asks the email object as before.
- **AUD-20, same-named controls:** with several licenses on the account page every button was called "Copy", and every link of the pricing table "Buy". They carry an accessible name that starts with the visible word and names the license or plan ("Copy: Voucher Captain Pro", "Buy: Agency"); while the button shows "Copied" its accessible name follows.
- **AUD-21, AUD-22, AUD-23, screen "License webhooks":** "Edit" and "Delivery log" jump to the form and to the log they open; the table of endpoints and the delivery log say what an event means next to its technical name, as the form does; the introduction said failed requests were "tried again up to five times", but the default is four retries, five attempts in all. The sentence is built from the retry schedule in force (filter `wplc_webhook_retry_delays`).
- **AUD-24, pricing table:** a variable product whose parent is a plan cost one query on the plan table per variation, on a public page. One query names the variations with a plan of their own and one loads the variations.
- **AUD-25, settings page:** the unit "days" behind a number field is tied to the field (`aria-describedby`), so a screen reader reads it with the value.
- Documentation only: `docs/RENEWALS.md` and manual chapter 8 name the settings "Grace period after the paid period" and "Retry days of a failed charge" (an empty list means no retry) next to their filters (AUD-11); `docs/ENTITLEMENTS.md` counts the six reserved keys of Voucher Captain Pro (AUD-13); the release checklist says 6 integration cells and `bin/check-consistency.php` compares that number with the workflows, the test numbers in `docs/TODO.md` are dated (AUD-14).
- `docs/openapi-v1.json`: `SignedEnvelope` named `payload_signature_ed25519` twice; a JSON parser kept the second description silently. One entry remains, and the contract test refuses duplicate keys in the file.
- `tests/e2e/bin/run-e2e.sh`: a failing `wp transient delete _wc_activation_redirect` was hidden. A transient that does not exist is only a warning of WP-CLI (exit code 0) and the run continues; any other failure stops the setup and prints what WP-CLI said.

### Added (1 Dec 2026: end-to-end run with the real captain-pro add-on packages, FR-LIC-05, WFC-LIC-06)

- E2E flow `14-captain-pro-packages` installs the unchanged Form, Review and Workflow Captain Pro ZIPs of a captain-pro build with the WordPress installer, publishes them as releases (their catalog files are imported) and runs them against the server: purchase, refund, activation through the add-on's own license manager, site limits (Workflow `single`/`business`/`agency` with 1/5/25 live sites), staging, entitlement change, offline cache, update through the add-on's updater, response key rotation, deactivation with `uninstall.php`, and expiry of every Workflow plan. It runs only with `WPLC_E2E_CAPTAIN_PRO_DIST=<captain-pro>/dist` and is skipped otherwise, so CI does not depend on another repository. Checked locally with captain-pro `ecea120`: 108 of 108 assertions.
- `docs/SHOP-PRODUCTS-CAPTAIN.md`: what the owner creates in the real shop for the seven Captain Pro products (plans, live sites, price status, order of the steps, catalog CSV templates with exactly the keys that are available in the build).
- The catalog files under `catalogs/` are unchanged: all seven are byte-identical to the build of captain-pro `ecea120`.

### Changed (owner decisions of 25 Nov 2026: name, product key and license model of the server; INH-07, INH-10, PROD-05, PROD-07)

- **The sold server is called "License Captain"** (PROD-05): plugin header `Plugin Name`, `readme.txt` (title, description, installation), the vendor manual, `README.md` and the header of the translations (`Project-Id-Version: License Captain`). Folder, main file and text domain stay `wp-license`, the prefix `wplc` and the REST namespace `wplc/v1` stay, so existing installations update as before. `Contributors: hastla007` is removed from `readme.txt` (a WordPress.org field; the server is not published there). The texts inside the plugin still say "WP License Captain" and follow in one pass.
- **The server's own update path knows its product key** (INH-07): `license-captain-server` is the default when `WPLC_VENDOR_PRODUCT_KEY` is missing or empty, and the license screen is named "License Captain". The path stays off until the address of the vendor's license server (`license.<shop domain>`, INH-08) and its public key (INH-09) are configured: without an address and without public keys the state is `off`, whatever the product key. The license still gates only updates and support, never a function.
- **Catalog file of the server product** (PROD-07): `packaging/server-product/license-captain-server.json` (no entitlements, plans `single`/`business`/`agency` for 1/5/25 live shops; prices 199/399/799 EUR per year net in `docs/ENTITLEMENTS.md`). It is for the shop that sells the server only: not under `catalogs/` and not in any package; `bin/check-zip-contents.php` now refuses `packaging/` and any `license-captain-server.json`.
- `Update URI` still points to GitHub; it moves to the owner's license server once the shop domain is decided (PROD-13).

### Changed (30 Nov 2026: catalog file of Course Captain Pro from the captain-pro build)

- The shipped catalog file of Course Captain Pro is a byte-identical copy of the build of captain-pro `08e1c7c` (PROD-02; the other six files are unchanged, compared byte by byte). It was an empty placeholder; it now reserves the two keys `course.membership` (memberships as access source) and `course.commerce` (WooCommerce orders and Voucher Captain codes as access source). The add-on is built but held back as a whole until the owner releases it: product status `planned`, both keys `planned`, so the product editor neither suggests the product key nor offers a key, and nothing can be sold for it. 21 keys offered as before, 30 reserved (28 before).
- Existing installation: the next update imports the Course file once (the product followed the shipped file, or was never in the catalog); a shop that removed the product keeps it removed, and a product from another source is not touched. No plan can grant a course key yet, so no notice appears.

### Added (30 Nov 2026: the five proposals of the check on a real site)

Evidence per point in `docs/TODO.md` ("Vorschläge der Nachprüfung, gebaut am 30.11.2026").

- **Customer account, "Show the license key only on request": every shown key is in the audit log, and an account can show only so many per hour (UEB-12).** While the setting is on, each key that is handed out is written to the audit log as `license_key_shown` with the account that asked, the license, the time and `owner` or `co-user`, never with the key. One account can show 30 keys per hour (new setting **License keys shown per hour and account**, 0 to 1000, 0 = no limit; the new filter `wplc_account_key_reveals_per_hour` wins); a co-user is counted on their own account. Over the limit the page answers with HTTP 429, `Retry-After` and a message instead of the key, with and without JavaScript, and the first refused request of an hour is logged as `license_key_show_limited`. The entries follow the export and erasure rules of the audit log. With the setting off (default) nothing is counted or recorded. No schema step: the counter uses the existing `request_limits` table.

- **Client library 2.5.0: the server address that answered last is asked first.** With further addresses (`fallback_urls`) every request used to start with the configured first address; a dead first address cost its full timeout with every background check (15 seconds in WP-Cron). The library now remembers which configured address answered as the license API last (option `{prefix}_license_route`, not autoloaded, the position in the list and never an address), asks it first, falls back to the configured order when it fails, and tries the configured first address again once a day. The signature decides as before; a page view still asks nobody and does not read the option. Measured over real HTTP against a first address that never answers in time (activation, four background checks, update check, "Check now"): 85.7 seconds with 2.4.3, 5.8 seconds with 2.5.0. One new text (`debug.server_in_use`, Site Health → Info). For add-on makers: see `packaging/client/CHANGELOG-CLIENT.md`; the plugin's own uninstall removes `wplc_vendor_license_route`.

- **Client library 2.5.0: a server address that redirects says so.** When the address of the license server answers with a redirect (HTTP 3xx) and no further address serves the API, the license screen, the answer of "Check now" and Site Health read "The address of the license server (https://…) answers with a redirect to another address. This plugin does not follow redirects, …", with the advice to install the current version of the plugin or to contact its vendor, instead of "answered by a firewall or security service". New error code `wplc_server_redirects` (was `wplc_blocked_by_firewall` or `wplc_http_error`); redirects are still never followed and the target is not shown. German in both forms; the setting `texts` can replace the text.

- **One-time admin notice when an update holds back what a plan sells (PROD-14).** When an update imports the shipped catalog files by itself and such a file holds back an entitlement that an active plan grants, users who can manage the catalog see a warning on the dashboard, the plugin and update screens, the screens of this plugin and the product screens: the plans (linked to their products) with the keys, and a link to "License catalog files". "Dismiss this notice" hides it for that user and that import; a later import with such plans is shown again. No notice when no plan grants a held-back key, and none after the button or `wp wplc catalog sync`. Per site on a network; stored in the existing record `wplc_bundled_catalogs`, no new option.

- **`wp wplc catalog sync --dry-run`.** Prints per shipped product what the command would do and changes nothing (not the catalog, not the record of what was read, not the audit log): would be imported with the numbers of added, removed and changed keys, unchanged, would be skipped because of its origin (and whether the shipped file differs), would be skipped because it was removed, and the held-back keys that active plans grant. Works with `--adopt`; exit code 0.

### Fixed (30 Nov 2026: three small remarks of the check on a real site)

- `wp wplc catalog import <file>` with a path that is not a readable file said "The file could not be uploaded." It now says "The file does not exist or cannot be read."
- `wp wplc catalog sync` and the button "Read the shipped catalog files now" said "The catalog already matches the shipped files" also when a product from another source differs from its shipped file or a product was removed. Such a product is now named as kept because of its origin although the shipped file differs (with the `--adopt` command that hands it back), and the run says "No shipped file was imported. Nothing was changed."
- `wp wplc catalog sync` after a rollback (the folder was last read by a newer plugin version) and in a package without catalog files ended with "Success: The catalog files shipped with the plugin were read." It now ends with a warning that names the reason; the exit code stays 0.

### Fixed (30 Nov 2026: check of the four slices of that day on a real site)

Found by running what the builders of pull requests 62 to 65 could not run: a real site (WordPress 7.1.5, WooCommerce 11.3.0, PHP 8.5.13, MariaDB 12.3.3) updated from the package of `ea395a14`, WP-CLI sessions, parallel requests, Chromium. Evidence per point in `docs/TODO.md` ("Nachprüfung auf einer echten Website").

- Shipped catalog files, several first requests after an update (PROD-14): the import was guarded by a row written with `add_option()`. That is not exclusive (WordPress writes it with `INSERT … ON DUPLICATE KEY UPDATE`), so two requests could both import: with the timing widened, two real requests wrote `catalog_file_imported` twice for one product. And a request that reached the import after another one had finished it worked with the record it had loaded when it began (the record is an autoloaded option) and wrote that old copy back: in 37 of 40 parallel runs of an update the screen "License catalog files" afterwards named the previous import under "Last change". The catalog itself was right in every run. Now one request per site imports under a named lock of the database (`GET_LOCK`, asked without waiting), reads the record again once it has the lock, and leaves it alone when another request did the work. The row `wplc_bundled_catalogs_claim` is no longer written.
- Every catalog import (shipped files, upload, command line, release package) and `wp wplc catalog remove` start from the catalog in the database, not from the copy the request read earlier. An import that ran next to another one could take out the product the other one had just imported.
- `wp wplc catalog sync --adopt=<keys>` stops with an error when no shipped file defines one of the keys. A mistyped key was ignored and the command ended with "Success". When another request is importing right now, the command prints a warning instead of "Success".
- `wp wplc settings list --group=<group>` with a group that does not exist is an error that names the groups (as `reset --group` already did), not an empty table.
- Product editor, narrow screens: the hint "Held back, not available yet" kept the label column of 162 px below 500 px width and was 94 px wide at 375 px. It now uses the full width there, like the checklist above it.
- `bin/install-test-env.sh`: the first lines of a wrong `wp-tests-config.php` end with a line break, so the next message starts on its own line.
- One new text (the error of `--adopt`), translated to German (informal and formal). No schema step, no change to the REST API or the client library.

### Changed (30 Nov 2026: deprecation period of the hook contract; suite spec 1.0.0, R-3.7)

- Documentation only: an action of the hook contract that is deprecated stays for at least two MINOR versions **and** at least six months, whichever ends later, and keeps firing through `do_action_deprecated()` (`docs/EXTENSION-POINTS.md`). The pattern `<PREFIX>_CONTRACT_VERSION` stays; `WPLC_CONTRACT_VERSION` is unchanged (1.0.0). No code change.

### Changed (30 Nov 2026: shipped catalog files follow a plugin update, warning for held-back keys; PROD-14)

Owner decisions K1 to K3 of 30 Nov 2026. This replaces the behaviour described in the next section ("An existing installation keeps its catalog").

- **An update of the plugin imports the shipped catalog files (`catalogs/`) again** (K1). The first admin, cron or command-line request after the update compares the folder with what was read last (SHA-256 over file names and contents; also once a day, so a deployment without a new version number is noticed) and imports what changed. Which file wins: a shipped file replaces a product only when the stored definition of that product came from a shipped file. A product whose catalog came from a release package, an upload in the admin or the command line is never replaced, a product that was removed stays removed, and after a rollback to an older plugin version nothing is imported. The format has no version or date that would order two files, so the source decides. Plans and licenses are never changed. Every changed product is recorded in the audit log (`catalog_file_imported`, source `bundled`). A package without the folder (`bin/build-zip.sh --without-catalogs`) behaves as before. Details: docs/CATALOG-FILE.md, "The copies under `catalogs/`".
- New command `wp wplc catalog sync [--adopt=<product-keys>]` and the button "Read the shipped catalog files now" on the screen "License catalog files": the same import at once, with one line per product that says what happened. `--adopt` hands a product back to the shipped files.
- **Every catalog import warns when an active plan grants a key that the file holds back (`planned`)** (K2): in the result (admin notice, WP-CLI warning, message next to a new release), with keys and plans, and in the audit log with the new action `catalog_keys_planned_in_use`. The existing warning for removed keys (`catalog_keys_removed_in_use`) now also names the plans and is given by imports in the admin, on the command line and from the shipped files, not only by a release package.
- **A plan may keep selling a held-back key; it is said clearly** (K3). Nothing is blocked and no license is changed. The product editor shows "Held back, not available yet:" with label and key at such a plan, the screen "License catalog files" lists the plans, and the diagnostics page has the new figure "Plans that sell entitlements which are held back" (`plans_with_held_back_entitlements`). It raises a health alert from 1 by default; the new setting "Alert from: Plans that sell entitlements which are held back" (`alert_plans_with_held_back_entitlements`) changes the threshold, 0 switches the alert off.
- On a network every site has its own catalog and its own record of the shipped files (`wplc_bundled_catalogs`, autoloaded; removed with the other data on "Delete tables and options").
- For a shop that runs the shipped Captain files: after this update the product editor no longer offers `pass.e_invoicing` and `affiliate.automated_payouts` for new plans and offers the three released Affiliate keys, without a manual import, provided the Pass and Affiliate products still come from the shipped files. A plan that already grants one of the two held keys keeps it and is named in the warnings.
- No schema step, no change to the REST API or the client library. The filter `wplc_schema_can_migrate` now also decides whether a request may import the shipped files. 21 new texts, translated to German (informal and formal).

### Documentation (30 Nov 2026: task list brought up to date)

- docs/TODO.md: status notes of PROD-02, PROD-12, R-31, FR-LIC-01, FR-LIC-02, WFC-LIC-01 to -03 and A-136 follow what is built and decided; each now says what is still missing and who has to deliver it. No task was ticked, no code changed.
- docs/ENTITLEMENTS.md: nine reserved `workflow.*` keys, not eight (`workflow.branding` came with the catalog file of 30 Nov 2026).

### Changed (30 Nov 2026: catalog files from the captain-pro build after the owner decisions of 30 Nov)

- The shipped catalog files of Affiliate and Pass Captain Pro are byte-identical copies of the build of captain-pro `94a0cd0` (PROD-02; the files of Form, Review, Voucher and Workflow did not change). Held back there and so reserved (`planned`) here, no longer offered in the product editor of a new installation: `pass.e_invoicing` (until the core fix for the VAT per rate in invoice corrections is released and the legal review is done) and `affiliate.automated_payouts` (until a test in the PayPal sandbox has run and the tax question of payouts is answered). Released and now offered: `affiliate.leaderboard`, `affiliate.multi_tier`, `affiliate.multiple_programs`. The product editor of a new installation offers 21 keys (before: 20); 28 are reserved (before: 29). No label changed.
- An existing installation keeps its catalog: an update of the plugin does not read `catalogs/` again. It follows with the release package of the add-on or with `wp wplc catalog import catalogs/pass-captain-pro.json catalogs/affiliate-captain-pro.json`. Plans and licenses that store one of the two held keys are never changed; such a plan keeps granting the key until it is removed in the JSON field of the product editor. New tests pin this behaviour; whether an update should import the shipped copies again and whether the import should warn about a held key that an active plan grants is open (PROD-14 in docs/TODO.md). No code change, no schema step, no new text.

### Changed (30 Nov 2026: client library 2.4.3, key on request, test environment)

- Client library 2.4.3 (B-15): a further server address (`fallback_urls`) is also asked when an address answers, but not as the license API: with a redirect, with the page of another web server, or as a WordPress site without the license server (`rest_no_route`). Before, only an address without any HTTP answer was skipped, so after a domain move, when the old address still answers with something else, the fallback was never asked. Redirects are still never followed; an answer of the license API, also a refusal, is final; what is accepted is decided by the signature as before. No new texts, no change needed in an add-on. Starter re-vendored, `packaging/client/checksums.json` has 2.4.3. `docs/CLIENT-INTEGRATION.md` and chapter 6 of the manual describe how to prepare a move of the server to another domain.
- New setting "Show the license key only on request" (`account_key_on_request`, group customer account, default off = as before; UEB-12 part 4). When on, the license page of the customer account does not contain the keys; each license has the button "Show license key" (a form with its own token, works without JavaScript), and only the answer to it contains the key of that one license. Owner and co-users may ask. The template `myaccount/wplc-license.php` has a new branch for `key_hidden`; a copy in a theme needs it when the setting is switched on.
- `bin/install-test-env.sh` checks that `wp-tests-config.php` is a test configuration and runs the WordPress installer again (up to three times) when it is not. On 23 Nov 2026 one CI cell failed before any test ran because the download of the sample configuration was answered with an error page. New optional variables `WPLC_INSTALLER_FILE` and `WPLC_INSTALL_RETRY_WAIT`.
- Removed the unused method `S3Presigner::is_path_style()` (A-136).

### Changed (30 Nov 2026: catalog files from the captain-pro build, package without catalogs)

- The shipped catalog files of Affiliate, Form, Pass, Review, Voucher and now also Workflow Captain Pro are byte-identical copies of the build of captain-pro `0eeaf23` (PROD-02). `pass.card_terminal` is held back in that build until a test with real providers has passed, so it is reserved (`planned`) and no longer offered in the product editor of a new installation; twelve further keys are reserved (three of Affiliate, five of Pass, two of Voucher, `workflow.branding`). The files carry labels in `de_CH` as well. An existing installation keeps its catalog until the release package of an add-on or `wp wplc catalog import` replaces it. `docs/ENTITLEMENTS.md` follows.
- `bin/build-zip.sh --without-catalogs` builds the package for buyers of the server (PROD-13): the same files without `catalogs/`, named `wp-license-captain-<version>-without-catalogs.zip`; `bin/check-zip-contents.php --forbid-catalogs` refuses any entry under `catalogs/` in it. A server installed from it starts with an empty catalog. The release workflow is unchanged.

### Fixed (25 Nov 2026: Stripe test-mode run, T-12)

Found by running the Stripe test plan against a Stripe test account with WooCommerce Stripe Gateway 11.2.0 and 9.6.0 (docs/LAUNCH-EVIDENCE.md, section T-12).

- B-62: a declined renewal charge kept no Radar outcome, because Stripe's error answer names the charge only by its ID. The adapter now reads the outcome from the charge, so a Radar block is stored as `blocked` (order meta `_wplc_stripe_outcome_type`, order note) and never retried.
- P-16: a card detached from the customer at Stripe is answered with an `invalid_request_error` without `code` and `param`; it counted as a shop configuration problem, so the customer was never asked for a new card. The adapter now asks Stripe about the card and treats it as a missing payment method (renewal waits, one customer email, no failed attempt). The same answer for a card that still belongs to the customer stays a configuration problem.
- P-15: after a double payment, refunding the second payment at Stripe (as the order note asks) and then the order in WooCommerce kept the paid period although both payments were back with the customer. The refund now asks Stripe whether the second payment was refunded and then rolls the renewal back (new filter `wplc_duplicate_payment_refunded`).
- P-18: booking a reviewed renewal from a Stripe payment did not store the card (`_stripe_source_id`) on the order; it now stores customer and card of the PaymentIntent like an automatic charge.
- T-160: renewal charges sent `payment_method_types[]=card`, which Stripe API version 2026-11-18 and later refuses (`invalid_request_error`); they only worked because the gateway sends its own older version. The adapter now sends `automatic_payment_methods[enabled]=true` with `allow_redirects=never` (accepted by every tested version) and pins its own requests and lookups to Stripe API version `2026-03-25.dahlia` through the gateway's header filter, so neither the account default nor a gateway update changes the version it reads answers in.

### Changed (24 Nov 2026: shorter license keys, T-106)

- New license keys have 34 instead of 106 characters: the key prefix and 25 Crockford Base32 characters in five groups (`WPLC-ABCDE-FGHJK-MNPQR-STVWX-YZ012`), 125 bits of an HMAC-SHA-256 of the license UUID with the license-key secret. Like before the key is derived and never stored; only its hash is. Owner decision of 24 Nov 2026 ("shorter, about 40 characters").
- Keys are accepted in lower case, with spaces, without or with misplaced hyphens, and with `O` for `0` and `I`/`L` for `1` (after the prefix).
- Keys issued before keep their 106 characters and stay valid everywhere: REST activation, customer account, public cancellation page, admin search, `wp wplc license show`, key emails and the audit-log redaction accept both formats. Nothing in the database is rewritten; the stored hash tells which format a license has (`LicenseKey::stored_format()`). Re-issuing a key (support action, key rotation) gives a short key.
- The license reference (13 characters) is unchanged; it is no longer the start of a new key, so the customer account now shows it in its own line ("License reference:", template `myaccount/wplc-license.php`). A fragment of a short key pasted into the admin search is kept only as a hash, never as text.
- The client library accepts any key string and needs no new version (still 2.4.2).
- Format, reasoning and normalization: `docs/API-V1.md`, "License key format".

### Changed (24 Nov 2026: owner decisions UEB-07 and UEB-08)

- CI: the PHP 8.6 cells (`unit (8.6)` and the integration cell on PHP 8.6) are regular cells; a failure on PHP 8.6 fails the run and `wordpress-integration`. The minimum stays PHP 8.5 (UEB-07).
- docs/MULTISITE.md: the client mode `network => true` stays, for buyers of the license server who count differently; the Captain add-ons do not use it (B2). A staging activation on a subsite of a staging network follows the single-site rule: one per live activation, no seat of its own (UEB-08).

### Fixed (24 Nov 2026: expert reviews SET-LIC-P1 to P6)

Six reviewers read the state of `deb16fc` (settings and data, flows, law, security, usability and language, contracts and operations); seven workers fixed the findings on separate files. Details and evidence per finding in `docs/TODO.md` (section 20, "Funde der Prüfphase"); legal questions went to T-93.

- Rules of a plan that replace manufacturer rules (staging and development sites, offline period, co-users, beta versions) can only be changed by users with the capability of that setting (`wplc_manage_policy`). Without it, the product editor shows them read-only with the reason, the catalog CSV import keeps the stored values and lists the rules it kept, and every other save keeps them too. The largest quantity per order line stays with the catalog capability; WP-CLI and cron runs are unchanged (P4-M1).
- Licenses already sold keep the rules of their plan (staging and development sites, co-users, offline period, beta versions) when the product is moved to the trash. Renewal prices still use active plans only (P2-I1).
- Rules per plan are cheap again: the plan of a license is found from the order line in one query instead of loading the order, and the customer account looks up the plans of all listed licenses at once (P6-I1).
- The plan cache follows a changed product or plan key of a license and expires after 60 seconds in long WP-CLI and Action Scheduler runs (P6-M5).
- Product editor: the help texts are visible and linked to their fields; "Live site limit" and "License billing interval" have help; the global value of a plan rule is shown as text. After a validation error the form keeps the submitted values and the message names only the wrong field and its limits. A live-site limit outside 1 to 1000 is reported instead of being changed silently. The billing interval message names the choices "Monthly" and "Yearly" (P5-I3, P5-I2, P5-M17, P5-M10).
- The offline period of customer sites is at least 2 days, for the setting and per plan, longer than the daily check of the add-on. A stored 1 day counts as 2 (P2-M5).
- Settings changed with WP-CLI (and every other path outside the settings form: import, reset, country profiles) now pass the same cross checks as the form: the two customer account addresses cannot be equal or the address of a WooCommerce page such as `orders`, a value set by a constant in `wp-config.php` (object storage) stays, and the warning about a grace period not longer than the last retry day is reported (`Settings\Changes`, new row states `constant` and `conflict`).
- `wp wplc settings set` no longer reports success for a setting that was not changed (fixed key prefix, constant, address conflict, refused by the page); it fails with the reason. Imports with `--apply` list such rows as "Not changed".
- The help of `wp wplc settings list|reset --group` names every group, including `sharing` and `account`.
- The choice "When the plugin is deleted" is no longer part of exports and imports and can never be applied from an import, a reset or a country profile; "Delete" needs its own field and confirmation.
- The first save of the settings (option not stored yet) no longer reverts a confirmed "Delete tables and options" and no longer shows every message twice.
- Fields with a renderer of their own (catalog import, combined renewals, renewal notice, price change notice, suspended licenses, largest quantity, reminder days, package hosts) now name their filter and show "In effect: …" when code of the shop changes the value.
- More than 50 trusted package hosts are rejected with a message instead of being cut silently.
- Test health alerts from the settings page are limited to 10 per user and hour, like test emails.
- The settings page shows "Settings saved." after a save without any message, once.
- A rejected value is shown at its field: the field is marked `aria-invalid` with the message linked through `aria-describedby`, each message at the top links to its field, and the field shows the submitted value again (kept for five minutes for the current user only). Messages on the settings page are escaped.
- Read-only switches and choices are shown as read-only text fields instead of disabled controls, so they stay reachable with the keyboard together with the reason.
- Settings tools: unique ids for every button (no more repeated `id="submit"`), no `<label for>` without a box in the preview, the forms return to the tab they were sent from, the help of the guided questions is linked with `aria-describedby`, and the test email language list shows language names.
- Status table of the settings page without `role="presentation"`; the heading "Getting started" stands before its box instead of inside `<summary>`.
- Applying a prepared import, reset or country profile no longer overwrites a value that was changed after the preview was prepared; such rows are refused and named.
- In previews of an import or reset, rows with legal weight are never ticked in advance and are marked "unchecked"; an empty consent wording is explained as the built-in wording.
- The status row of the grace period uses the name of its setting, "Grace period after the paid period" (German "Kulanzfrist nach der bezahlten Zeit").
- Fixed: the retention rule `consents` counts from the end of the license (revocation, end of the last paid period or last change), like `anonymize_licenses`, instead of from the consent date, so the evidence of recent charges is kept (P3-A1).
- Fixed: the year-end retention rules (`anonymize_licenses`, `consents`) count whole calendar years; 3650 days no longer end up to three days early around the turn of the year (P3-A2).
- Added: the consent to a new automatic amount given with a plan upgrade is stored like the checkout consent (wording, hash, language, source `upgrade`, time) on the order and as a row in the consents table (P3-A3).
- Added: a sent price-change notice leaves a durable record in the consents table (source `price_notice`) that follows the retention of the consent evidence and is exported (P3-A4).
- Changed: the suggested privacy policy text names outgoing webhooks, the record of the consent to the immediate start, the public cancellation page, price-change notices and the upgrade consent; the privacy export contains the wording and language of the consent to the immediate start (P3-A5).
- Fixed: on the public cancellation page a license reference or key is no longer a rate limit before the lookup, so a third party who knows it can no longer block the owner's cancellation; order numbers stay limited (P3-A6).
- Added: while the email "Upcoming automatic renewal" is switched off and licenses renew automatically, license managers see an admin notice, the diagnostics page shows "Automatic renewals blocked" and the health alert `renewal_notice_disabled` fires; the notice is still never sent behind the shop's back (P2-I2).
- Fixed: access, the signed `grace_until` and the email texts use the grace period stored on the open renewal, so shortening the setting no longer cuts off a license that is still being retried (P2-I3).
- Fixed: accepting a co-user invitation respects the co-user limit in force; invitations sent before the limit was lowered stay open (P2-M4).
- Changed: very large quantities are issued in batches (50 licenses per call of the paying request, 500 per background batch through Action Scheduler; filter `wplc_license_issue_batch_size`) (P2-M6).
- Documented: an upgrade order started before upgrades were switched off stays payable while its quote applies (P2-M7).
- Fixed: the description of the email "Upcoming automatic renewal" names the configured lead time instead of a fixed 7 days (P2-M8).
- Fixed: the filter `wplc_offline_cache_days` is clamped to 2 to 90 days (P6-M3).
- Webhooks: a target URL whose host name ends with a dot (`hooks.example.com.`) is refused when saved and before every request; cURL resolved that spelling itself, past the pinned address. After the request the address cURL actually connected to must be the checked one, otherwise the attempt counts as failed (`address_mismatch`) even with a 2xx answer (P4-L2).
- Webhooks: the index of subscribed events and the list of switched-off endpoints stay as autoloaded empty arrays instead of being deleted, so license actions and admin screens no longer query a missing option on every request; a missing index is built once. The notice about switched-off endpoints checks the capability before reading the option (P6-M4).
- Webhooks screen: the admin stylesheet is loaded on it, and the endpoint and delivery log tables scroll inside themselves below 782 px; the browser check visits the screen at 1280 and 375 px (P5-I5).
- Webhooks screen: every row button and confirmation box names its endpoint (name, else host) for screen readers; "Send again" names the event (P5-I6).
- Webhooks screen: after a failed add or change, the form keeps the typed name, URL, events and switch; the error is shown at the field (`aria-invalid`, `aria-describedby`) and the notice links to it (P5-I2, webhooks part).
- Webhook delivery log: errors are stored as a code with a technical detail (`http_status:503`, `address_refused:blocked_address`, `transport_error:…`, `address_mismatch:…`, `secret_unreadable`, `endpoint_off`, `endpoint_deleted`) and translated when shown; rows from before keep their English text (P5-M9).
- Customer account: the empty copy live region stays rendered (visually hidden) so screen readers announce "Copied" (P5-M7).
- Templates: "email" instead of "e-mail", "for example" instead of "e.g." (public cancellation page, webhook form) (P5-M11, part).
- `bin/list-hooks.php` reads whole files token by token (a call with the hook name on the next line is found) and also `templates/`; docs/EXTENSION-POINTS.md now lists `wplc/activation_site_mismatch`, `wplc_renewal_order_copied_meta_keys`, `wplc_renewal_unavailable_customer_hint` and the account template actions `wplc_before_account_licenses`, `wplc_after_account_licenses`, `wplc_before_account_license`, `wplc_account_license_renewal`, `wplc_account_license_actions`, `wplc_account_license_sharing`, `wplc_after_account_license` (P6-I2).
- API-V1.md and openapi-v1.json: the grace period is the setting "Grace period after the paid period" (default 14, 1 to 90) or the filter; the offline period is the plan rule, else the setting (default 14, 2 to 90), and the filter `wplc_offline_cache_days` wins (clamped to 2 to 90); `cache_expires_at` never reaches beyond `access_until` (P6-M3, docs part).
- phpunit.yml and COMPATIBILITY.md: PHP 8.6 was released on 19 Nov 2026; its cells stay experimental until the owner decides (UEB-07) (P6-M6).
- Stored secrets are bound to what they are and where they are stored (UEB-12): `SecretCrypto` writes `v2:<key ID>:…` envelopes whose authenticated data holds key ID, purpose and context (installation secrets: installation ID; webhook secrets: endpoint ID; response signing keys: option name; the one-time display of a new webhook secret: user and endpoint). A value copied into another row, option or purpose no longer decrypts. `encrypt()`/`decrypt()` now require purpose and context.
- Values of earlier versions (`v1:` and unversioned) keep working through a marked legacy fallback and move to v2 on use, by an hourly background batch on `wplc_cleanup_security_rows` (per site, resumable, idempotent, no schema step; state in option `wplc_secret_format_migration`, removed on uninstall with data) and by `wp wplc rotate-installation-secrets --apply`. Values that cannot be decrypted are left untouched; `SecretMigration::legacy_count()` reports what is left.
- `wp wplc rotate-installation-secrets` also re-encrypts webhook secrets that use an old key or format (they count as remaining in a dry run); `pending_count()` now also counts v1 rows.
- Uploaded packages are checked against the SHA-256 registered at publish time before every delivery, on the update stream (GET and HEAD) and on the download from the customer account (UEB-12). A changed file is not sent (account: HTTP 503 page, no download allowance used; stream: `503 package_integrity_failed`), is audited as `package_checksum_mismatch`, logged as an error and raised as the health alert `package_checksum_mismatch`.
- `wp wplc webhook test` prints why a test event was not delivered in the same words as the webhook screen (for example "The receiver answered with HTTP 503.") instead of the stored error code `http_status:503`.
- A sold license whose live-site limit is not stored as an entitlement keeps the live-site limit of its plan when the product is moved to the trash, like the other rules of its plan (P2-I1). Before, the limit fell back to 1.
- The quality gates describe PHP 8.6 as released (19 Nov 2026) and experimental until the owner decides (UEB-07), like COMPATIBILITY.md.
- Catalog CSV, entitlements and the manual name the offline period of 2 to 90 days (a stored 1 counts as 2) and the rule that plan overrides replacing manufacturer rules need `wplc_manage_policy` (kept and listed for other users).
- WP-CLI chapter: `wp wplc settings set` fails with the reason for a setting that cannot change (locked, constant, conflict, refused), `import --apply` lists such rows as "Not changed", `uninstall_data` is never exported or imported; the output of `wp wplc webhook test`.
- Translator comments write "for example" instead of "e.g." (P5-M11).
- The unused constant `CombinedRenewal::OPTION` (A-136, part).
- The customer account shows the same end of the grace period for a past-due license as access checks and emails (the grace period the open renewal was scheduled with), not one computed from the current setting.
- A customer who accepts a co-user invitation while the license has no free place gets a notice meant for them ("Ask the license owner to free one; your invitation stays valid until it expires.") instead of the owner's notice to remove a co-user.
- Settings help and manual: an upgrade order the customer started before upgrades were switched off stays payable while its offer is valid; large quantities per order line are issued in background batches after payment (filter `wplc_license_issue_batch_size`).
- Privacy policy text, erasure message and public cancellation page write "email" instead of "e-mail".
- German: "grace period" is translated as "Kulanzfrist" everywhere (was partly "Kulanzzeit").

### Fixed (24 Nov 2026: client library 2.4.2)

- **The add-on's own license screen checks at once also when the add-on registers it itself.** Since 2.4.1 the catch-up of an overdue check only schedules a WP-Cron event, except on the add-on's license screen. That screen was recognised only with `settings_parent` set; captain-pro registers it itself with the same slug and `settings_parent => false`, so it showed the old status (CP-P6-09b). It is now recognised by its page slug. Details: `packaging/client/CHANGELOG-CLIENT.md`.
- Translator comments of the library write "email" and "for example"; the wording test now covers `src/Client`. Starter re-vendored, `packaging/client/checksums.json` has 2.4.2. No new texts.

### Fixed (24 Nov 2026: client library 2.4.1)

Two faults reported by captain-pro, which embeds the library in six add-ons (CP-P5-08, CP-P6-09). Details: `packaging/client/CHANGELOG-CLIENT.md`.

- **Enter in the key field activates.** On an activated site the key field shared one form with "Save" (beta box), "Check now" and "Remove license from this site"; Enter sent the first of them. The key field with "Activate" is now a form of its own.
- **No waiting for the license server in the admin.** The catch-up of an overdue check asked the server during the admin page view, up to the HTTP timeout per add-on when the server could not be reached. It now schedules a one-off WP-Cron event and starts WP-Cron in the background, once per request for all add-ons; only the add-on's own license screen still checks at once.
- Starter re-vendored, `packaging/client/checksums.json` has 2.4.1. No new texts.

### Added (23 Nov 2026: outgoing webhooks)

License events can be sent to other systems (CRM, accounting, automation platforms) as signed HTTPS requests, for every customer (SET-LIC-46). Nothing changes until an endpoint is added. Full description: [docs/WEBHOOKS.md](docs/WEBHOOKS.md), manual chapter 14.

- **WooCommerce → License webhooks** (capability `wplc_manage_policy`, by default administrators): endpoints with name, target URL, selected events and an on/off switch. A **secret** is generated when the endpoint is saved, shown once and stored encrypted with the installation key ring; "Generate new secret" replaces it. Every change is in the audit log (object type `webhook`, only the host of the URL, never the secret).
- **Events:** the eight actions of the hook contract (`license.issued`, `license.status_changed`, `license.plan_changed`, `license.site_limit_reached`, `activation.created`, `activation.removed`, `release.published`, `release.withdrawn`) plus the test event `webhook.test`. They are queued after the commit and sent by Action Scheduler (`wplc_webhook_deliver`); a rolled-back change sends nothing, and the request that changed the license never waits for the receiver.
- **Format:** JSON with event ID (UUID, the idempotency key), event name, action, contract version, envelope version, time, shop address and the event data by name; license events add product, plan, status and end of the paid period. No license key or key prefix, site address, email address, customer ID, payment data or reason text. Header `X-WPLC-Signature: v1=<HMAC-SHA256 of "<timestamp>.<body>">` with `X-WPLC-Timestamp`, `X-WPLC-Event-Id`, `X-WPLC-Event`, `X-WPLC-Attempt`; a PHP receiver example is in the documentation.
- **Delivery:** `wp_safe_remote_post()`, 10 seconds, no redirects; a 2xx answer is a success. **Five attempts** (at once, after 1, 5, 30 and 120 minutes; filter `wplc_webhook_retry_delays`). After **five failed deliveries in a row** the endpoint is switched off, with a notice for administrators and the action `wplc/webhook_endpoint_disabled` (filter `wplc_webhook_disable_after_failures`, 0 = never).
- **SSRF protection:** only `https://` on port 443; local host names and every host that resolves to a loopback, private, link-local, shared, documentation, multicast or reserved address (IPv4 and IPv6) are refused, when saving and again before every request; the request is pinned to the checked address.
- **Delivery log** per endpoint (status, attempt, HTTP status, duration, short error, next attempt) with **Send test event** and **Send again** (same event ID). At most the newest 100 deliveries per endpoint; new retention rule `webhook_deliveries` (setting "Keep the webhook delivery log for", default 30 days, filter `wplc_retention_days`).
- **`wp wplc webhook list|add|delete|test`.**
- **Schema 31** adds the tables `wplc_webhook_endpoints` and `wplc_webhook_deliveries` (numbers 29 and 30 are reserved for other changes of the same day). New filter `wplc_webhook_payload` for the body.

### Added (23 Nov 2026: settings for the sale, part 6: owner decisions)

The owner answered the open questions E-04, E-05, E-07 and E-08 of the settings analysis. Defaults keep the behaviour so far, except the new review notice the owner chose; existing filters still decide last.

- **Beta only with the right of the plan** (SET-LIC-20, E-05): new manufacturer rule **Beta versions for licenses** (Updates tab, default allowed as before) and, per plan, **Beta versions** under "Rules of this plan" (allowed, not allowed, or the global setting; catalog CSV column `beta_allowed`; a file with the fourteen columns of schema 28 still imports and keeps it). An update check that asks for `beta` from a license without the right is answered from the stable channel; the signed `channel` of the answer names the channel used. New filter `wplc_license_update_channels`. **API v1 (additive):** the signed entitlement answer (`POST /activations`, `POST /entitlements/check`) carries the new optional field `update_channels` (`["stable"]` or `["stable","beta"]`), which client library 2.4.0 reads to show or hide its checkbox "Receive beta versions"; `docs/openapi-v1.json` declares it and the optional `channel` of the update check. **Schema 30** adds `plans.beta_allowed` (NULL for every existing plan = the global setting). Schema 29 is left to a parallel line of work.
- **Refunds, cancellations and disputes as settings** (SET-LIC-17, E-07; legal review T-93): **Cancelled or failed order suspends its licenses** (on), **Removed order line suspends its licenses** (on), **Partial refund by amount: review notice** (new, on: no license changes, but an order note, the audit entry `partial_refund_review` per license and `wplc/license_needs_review`, which reaches the health alert recipients) and **Won payment dispute reactivates the license** (off; when on, only a license still suspended because of exactly that dispute and inside its paid period). New filters `wplc_partial_refund_review` and `wplc_restore_license_after_won_dispute`; `wplc_suspend_license_on_order_status` and `wplc_suspend_license_on_order_item_change` receive the settings. A full refund always revokes.
- **Plan changes** (E-08): still prorated by day; two switches **Customers can upgrade their plan** and **Customers can switch to a cheaper plan** (both on). Off: the offer is not shown in the account and the request is refused; a switch already scheduled stays; administrators are not limited. Filters `wplc_plan_upgrades_enabled`, `wplc_plan_downgrades_enabled`.
- **License key prefix** (E-04): **License key prefix** (manufacturer rule, default `WPLC`, four characters) can be chosen only while no license exists; afterwards the field is read-only with the reason, and the form, import, reset and WP-CLI keep it (`Registry::is_locked()`, preview state `locked`). The length of keys and references stays (T-106 is still open). License search, the public cancellation page, the redaction of the audit log, email previews and the cancellation template follow the prefix. The client library does not check the prefix of a typed key.

### Added (23 Nov 2026: client library 2.4.0)

- **Client library 2.4.0** (`packaging/client/CHANGELOG-CLIENT.md`), all optional, no action for add-ons: the customer may opt in to **beta versions** per site where the build allows it (`allow_channel_choice`; the box is shown while the signed answer does not exclude beta through `update_channels`), the **environment of an activation** can be corrected on the license screen when the detection is wrong (the server decides as before; the message says when and why a staging site counts as a live site), and **brand values** of the vendor (`brand`: support address, support page, placeholder of the key field), which `bin/export-client.php --support-email= --support-url= --key-placeholder=` writes into the exported copy.

### Added (23 Nov 2026: settings for the sale, part 4)

Setting up the shop without code. Every default is the behaviour so far and every existing filter still decides last.

- **Object storage on the settings page** (SET-LIC-30, Updates tab, administrators only): **bucket**, **region**, **endpoint** and **bucket in the path**. The access key ID and the secret stay constants in `wp-config.php`; a `WPLC_S3_*` constant that is defined wins over its field, which is then shown read-only. Below the fields the page shows the state of the storage and **Test the connection** (one signed request, nonce and capability). Not part of a settings export.
- **Test emails** (SET-LIC-43): below the settings form, any license email with the sample data of the preview to any address and in any installed language, also when the email is switched off; subject "[Test] …", at most ten per user and hour, audit entry `test_email_sent`.
- **Reminder to rotate keys** (SET-LIC-28, Operations, administrators only): **remind to rotate keys after** (default 0 = off; new filter `wplc_key_rotation_reminder_months`). The server now stores, per kind of key (license key secret, encryption key, signing key), a fingerprint of the key in use and the date it first saw it (option `wplc_key_first_seen`); the age counts from that date, for existing keys from the first day after this update. A due key is shown on the diagnostics page (rows "Age: …"), counted by the new health figure **Keys due for rotation** (alert threshold 1; 0 while the reminder is off) and named in a notice for administrators. Nothing is rotated automatically.
- **Customer account** (SET-LIC-25, new tab): **address of the license page** (default `wplc-licenses`; filter `wplc_account_endpoint_slug` wins) and **of the site page** (default `wplc-sites`; new filter `wplc_sites_endpoint_slug`), **menu items** of both pages, **licenses per page** (10), **sites per page** (25), **site counts as not seen after** (14 days) and **license counts as ending soon** (30 days). A changed address rewrites the rules on the next page view; two pages cannot share an address, nor take one of WooCommerce. The rewrite rules of the site page are written once more after this update.
- **Texts per product** (SET-LIC-24): the catalog file may carry `docs_url`, `install_steps` and `plans` (plan names), each per language. They replace the built-in installation steps, give the documentation link and name the plan in the account and the license emails; the filters `wplc_install_steps`, `wplc_product_docs_url` and `wplc_plan_label` receive them and decide last. Still format 1: an older server ignores the fields, and a product without them keeps its fingerprint.
- **Getting started as a guided step** (SET-LIC-45): the checklist has an eighth step, **Decide the rules of your shop**, with three questions in place: country profile (becomes the usual suggestion to confirm), staging sites per live site and grace period (applied at once, with the capability of each setting).

### Added (23 Nov 2026: settings for the sale, part 3)

Rules of the manufacturer level become settings: they decide how the add-ons behave on every customer site. Every default is the behaviour so far and every existing filter still decides last.

- **New capability `wplc_manage_policy`** (by default everyone with `manage_options`, i.e. administrators) for the manufacturer rules. A shop manager sees them read-only. The **offline period of customer sites** moved from the package-host capability to it (same users by default). The settings page has an overview **Who may do what**: every capability of the plugin, its default, whether the current user holds it, and the settings that need more than `wplc_manage_settings`.
- **Customer sites:** **staging sites per live site** (default 1, 0 = none; new filter `wplc_staging_site_limit`) and **development sites per license** (default 5 and at least twice the live-site limit as before, 0 = none; filter `wplc_development_site_limit` wins). The refusals `staging_limit` and `development_limit` name the number; `staging_limit` carries `data.staging_limit` and `data.staging_count`.
- **Switches for functions that were filters only** (SET-LIC-26): **show the license term at the price** (default on), **renew licenses of products no longer sold** (default off), **deleting the saved card ends automatic renewal** (default on), **payment methods paid on delivery** (default `cod`) and **cancellation page: requests per hour** (default 5, legal review). Their filters receive the settings and decide last.
- **Downloads** (Updates tab, manufacturer rules): **downloads after the paid period** (default on), **versions to choose from in the account** (default 10), **downloads per license and hour** (default 10), **reuse of a download link** (default 0 = strict single use, at most 600 seconds) and **download link valid for** (default 300 seconds, 60 to 900; new filter `wplc_download_grant_seconds`). The limits are those the filters had; the filters still decide last.
- **Co-users and transfer** (new tab): **co-users per license** (default 5, 0 = off), **invitations valid for** (default 14 days), **customers can transfer licenses** (default on), **new license key on transfer** (default off). The filters `wplc_license_member_limit`, `wplc_license_invitation_days`, `wplc_license_transfer_enabled` and `wplc_license_transfer_new_key` receive the settings and decide last. Changed behaviour only when switched off: an open co-user invitation (co-users 0) or an open transfer (transfers off) can no longer be accepted; before, only new ones were blocked.
- **Rules per plan** (product editor, "Rules of this plan"; catalog CSV): staging sites per live site, development sites (exactly this number), offline period, largest quantity per order line and co-users per license. Empty = the global setting; a value applies to the existing licenses of the plan at once; the filters of the global values still decide last. **Schema 28** adds the five columns to the plan table (NULL for every existing plan, so nothing changes). The catalog CSV has five more columns; a file with the nine columns of before still imports and leaves the overrides alone. Beta access per plan waits for the decision on update channels.
- **Staging rules as lists:** name parts, hosting provider domains and local address endings, one per line, each with **Reset this list to the default when saving**. Only valid entries are accepted (a hosting provider domain needs at least two parts). New filters `wplc_staging_labels`, `wplc_staging_host_suffixes`, `wplc_local_host_suffixes`; `wplc_is_staging_host`, `wplc_registrable_domain` and `wplc_is_local_development_url` still decide last over the result.

### Added (23 Nov 2026: settings for the sale, part 2)

More rules of the business become settings. As before, every default is the behaviour so far and every existing filter still decides last; nothing changes for an existing installation until a value is changed.

- **Customer sites** (new tab): **offline period of customer sites** (1 to 90 days, default 14, administrators only; filter `wplc_offline_cache_days` wins; never beyond the end of access of the license) and **new sites per license and hour** (default 10, at least twice the live-site limit, 0 = no limit; filter `wplc_new_activations_per_hour` wins). The diagnostics page lists the technical limits of the license API, which stay constants.
- **Texts and support** (new tab): **support email address** (empty = the shop sender as before; filter `wplc_support_email` wins) and **support page** (new filter `wplc_support_url`), linked in the customer account and on the cancellation page.
- **Health alerts:** one threshold setting per figure of the diagnostics page ("Alert from: …", defaults as before, 0 = never alert; filter `wplc_health_alert_thresholds` wins) and a **Send test message** button below the settings form (capability and nonce; the same as `wp wplc settings test-alert`).
- **Verbose log** (Operations): debug lines for 24 hours or 7 days; then it switches itself off (an hourly job sets the field back and writes the audit log). The constant `WPLC_DEBUG` and the filter `wplc_log_debug` work as before. Not part of an export.
- **Automatic renewal:** **most licenses per combined renewal order** (default 20) and **how long an open review case defers the expiry** (default 30 days). **Rules of this shop:** **how long an upgrade offer stays payable** (default 24 hours).
- **Reminder days** are one number field per reminder instead of a text field; values that are not kept are named on the screen (before they were dropped silently).
- **Status table** of the settings page: screen readers hear the state of each row ("OK" / "Attention"), as on the diagnostics page.
- **Audit log:** a link below the settings form opens the log filtered by "Settings"; import, reset, WP-CLI and the form all write there.

### Added (23 Nov 2026: settings for the sale)

The shop that buys the server must be able to adapt it to its customers and its country. Rules of the business become settings with the behaviour so far as the default and a filter that decides last. Nothing changes for an existing installation until a value is changed. Manual chapter 13 lists every setting.

- **One register of all settings** (`WPLC\Settings\Registry`, definitions in `src/Settings/Definitions.php`): key, kind of value, default, limits, group, capability, filter, exportable. The settings page, the validation, the change log and the manual chapter are built from it; no class reads the option `wplc_settings` directly any more (four did).
- **Settings page:** tabs per group ("All settings" shows everything as before); a tab saves only its own fields. A value that cannot be accepted is reported on the screen and the stored value stays (the settings that existed before keep their behaviour: a number outside the limits moves to the nearest limit). A field says "In effect: …" when a filter of the shop changes the stored value. Action `wplc_settings_page_tools` below the form.
- **Renewal policy as settings** (License settings → Automatic renewal): **grace period after the paid period** (1 to 90 days, default 14; filter `wplc_renewal_grace_days`), **retry days of a failed charge** (up to six days, default 1,3,7; empty = no retry; filter `wplc_renewal_retry_days`), **manual renewal: days before and after the end** (0 to 365 each, default 30 and 30; new filter `wplc_manual_renewal_window_days`). The filters receive the setting and decide last. The form warns when the grace period is not longer than the last retry day. Renewals that are already scheduled keep their dates. Reminder days were a setting before and are part of the register now.
- **Values with legal weight as settings** (License settings → Legal and privacy; each help text says "legal review", the defaults are the behaviour so far and are not legal advice): the nine **retention periods** in days (0 = off; filter `wplc_retention_days` wins), the **consent to the immediate start** (automatic as before / always / never; required or optional; own wording) and the **wording of the consent to automatic renewal** (new filter `wplc_recurring_consent_text`; classic and block checkout). An empty wording means the built-in text in the language of the customer; an own wording is shown as it is in every language. The text the customer saw is stored as evidence, as before.
- **Country profiles** (below the settings form): Germany, Austria, Switzerland, European Union (general), Other country. A profile is a suggestion for the settings with legal weight, shown before and after; no row is ticked in advance and nothing changes without a confirmation. No profile has been through a legal review: every value is marked "unchecked". Germany suggests the built-in defaults; the other profiles say "please decide" and suggest no value. Checked values can be supplied with the filter `wplc_settings_country_profiles`. Retention stays technically as it is.
- **Export, import, reset:** JSON export of all settings (no secret; secrets are not settings), import with a preview of every difference, reset per group or for all settings (the trusted package hosts are never reset and change on import only for an administrator). Audit entries `settings_exported`, `settings_imported`, `settings_reset`, `settings_preset_applied`.
- **`wp wplc settings list|get|set|export|import|reset|test-alert`** with the same checks as the settings page; `import` and `reset` only show the differences unless `--apply` is given.
- **Health alerts by email** (Operations → Send health alerts to; empty by default = no email): one collected email per day to up to five addresses when a figure of the diagnostics page reaches its threshold. Filter `wplc_health_alert_recipients`; the action `wplc/health_alert` is unchanged.
- **When the plugin is deleted** (Operations): keep (default, as before) or delete tables and options; "delete" needs an administrator and a ticked confirmation (`--yes` on the command line). The constant `WPLC_REMOVE_ALL_DATA` works as before. On a network the choice is per site.
- Corrected the documented default of the filter `wplc_download_reuse_seconds` (0, not 120).
- **Change log:** the audit entry `settings_updated` holds the old and the new value of every changed setting, also of the sender note (shortened to 120 characters; email addresses are redacted by the audit log as everywhere). Before, six settings were logged with their values.

### Added (23 Nov 2026: two rules of the shop as settings)

- **Largest quantity per order line** (License settings → Rules of this shop; default 100, 0 = no limit): the largest quantity of a license product a customer can order in one line. Enforced on the server in the quantity field, when adding to the cart and again in cart and checkout, classic and Store API (block checkout). The filter `wplc_max_license_quantity_per_line` wins over the setting and receives the product. An order created in the admin or through the REST API is not blocked: it gets a note and the audit entry `order_quantity_above_limit`. Before, the quantity was unlimited.
- **Suspended licenses count as ended after … days** (same section; default 0 = never, which is the behaviour so far): with a number of days, a license that stayed suspended without interruption that long is treated like an expired or revoked one by the personal data eraser and by the retention rules. Irreversible for the data concerned; the help text says so. Filter `wplc_suspended_license_ends_after_days`. **Schema 27** adds `licenses.suspended_at` (set when a license becomes suspended, cleared when it leaves that state); licenses suspended at the upgrade count from the upgrade. One rule for "ended" in both places (`License\EndedLicenses`).

### Changed (23 Nov 2026: client library 2.3.0, license screen of the server)

- **Client library 2.3.0:** a product can give its own texts (`texts`, an array code => text or a callable) that replace texts of the library; stored credentials without a key hash no longer count as "this key is already active". No action for add-ons (`packaging/client/CHANGELOG-CLIENT.md`).
- **Own license of the server:** its license screen, notices and Site Health texts are translated (German "du" and "Sie"; the texts of the library are now part of the translation template) and no longer speak of premium features that are switched off: without a valid license the plugin keeps working and only gets no updates and no support.

### Fixed (23 Nov 2026: security audit of 14 Nov 2026 checked point by point)

- **Cash on delivery and existing licenses:** a manual renewal order or a plan upgrade order paid by cash on delivery is "processing" in WooCommerce before any money arrived. Both were booked at that moment: the term was extended, the higher plan applied. They now wait for "completed", like a first purchase (filter `wplc_issue_after_completion_gateways`, default `cod`).
- **Paid renewal order found by the renewal run:** when the automatic renewal, or the check of a stuck renewal, found its order already paid, it booked the order without the proof the payment hook asks for. Now the pre-tax line must equal the stored net renewal price, in the currency of the license; otherwise the order is flagged for review (`renewal_recovery_amount_mismatch`) and nothing is booked or charged.
- **Privacy eraser and retention:** the list of ended license states named `cancelled`, a state of renewals that no license can have; removed. Retention deletes the replay-protection rows of an installation after the installation itself, not before.
- **Build and release:** every GitHub action is named by its commit hash (version as a comment); the release workflow checks that the tag is on `main`, builds with read access and publishes from a separate job that checks nothing out and runs no script; `bin/build-zip.sh` runs Composer with `--no-plugins --no-scripts`. One implementation of the host rule for package addresses.
- No change of the REST API and none of the client library. `docs/TODO.md`, section 18, lists all 17 points of the audit with their evidence.

### Added (23 Nov 2026: origin of an exported client library, project products on the command line)

- **`wp wplc project-product save`** creates or updates a project product (a license product that is not sold: private, virtual WooCommerce product with one plan) from the command line: product key, name, plan key (default `project`), live sites, entitlements from the product's catalog file, support level; `--format=json` prints the product ID and the plan ID. A second run updates the same product and keeps the plan ID; a product that is not private is refused. With `wp wplc catalog import`, `wp wplc license issue` and `wp wplc release create` a project product no longer needs the admin screens (PK-07; manual chapter 10, `docs/ENTITLEMENTS.md`).
- **Client library, origin of a copy:** `bin/export-client.php` writes `wplc-client-source.json` next to the exported files (library version, commit of this repository, checksum of the seven source files, checksum of every exported file; `--source-commit=` overrides the commit). The library package `license-client-<version>.zip` carries the same as `SOURCE.json`, and an export from the package passes it on. `packaging/client/checksums.json` holds one content checksum per published library version, starting with 2.2.0; `bin/package-client.php` refuses a package whose content is not listed under its version, and a unit test fails when `src/Client` changes while `VERSION` stays the same (PK-06; `docs/CLIENT-REPOS.md`, "Where a copy comes from"). The library itself is unchanged (2.2.0).
- **Multisite networks of customers:** `docs/MULTISITE.md` describes the license contract for add-ons on a network (every subsite activates by itself and uses one live site, a mapped domain keeps installation and seat, a released seat is free again); `tests/integration/SubsiteSeatsIntegrationTest.php` proves it against the REST API in every CI cell and with the bundled client on real subsites in the multisite cell. No change of server behaviour.

- **Entitlement catalog from the captain-pro build (PROD-02, FR-LIC-02; R-31 waits for the owner to release the held-back Affiliate keys):** `catalogs/affiliate-`, `voucher-`, `pass-`, `form-` and `review-captain-pro.json` are now byte-for-byte copies of the catalog files the captain-pro build writes (`main` `984956b`). Form Captain Pro and Review Captain Pro become available with six keys each (`form.webhooks`, `form.advanced_logic`, `form.pdf`, `form.uploads`, `form.multi_step`, `form.woocommerce_questionnaires`; `review.platform_sync`, `review.review_requests`, `review.advanced_widgets`, `review.analytics`, `review.suite_integrations`, `review.custom_connectors`) and are suggested in the product editor; Voucher Captain Pro becomes a planned product (built, held back by the owner), so it is no longer suggested; the five further Affiliate keys stay planned for the same reason; labels and order follow the build. A release package whose catalog file equals the shipped copy now takes the product over (source `release`) instead of being reported as unchanged. An installation already past schema step 24 keeps its imported copies until the add-on's release package or `wp wplc catalog import` replaces them.

### Added (16 Nov 2026, two reserved Workflow keys and the multisite contract for add-ons; merged 23 Nov 2026)

- **Entitlement catalog:** `workflow.custom_connectors` (runtime for custom connectors) and `workflow.multisite_network` (network-wide workflows in a multisite network) are reserved as planned keys of Workflow Captain Pro in `catalogs/workflow-captain-pro.json`, like the six existing `workflow.*` keys (F-01 of the suite specification). Not offered in the product editor. There is no entitlement for delays. An installation already at schema 25 picks the two keys up with the catalog file of the add-on's release package or with `wp wplc catalog import catalogs/workflow-captain-pro.json`.

### Changed (16 Nov 2026, evening: minimum versions, MINVER-1)

- **WooCommerce 11.2.2 instead of 11.2.0 as the minimum** (11.2.0 carried order and payment data of an earlier Store API checkout into a later one in the same PHP process). **On MariaDB 11.6.2 and later the renewal transaction switches `innodb_snapshot_isolation` off for its connection**, so a row changed by another request between read and update no longer fails with error 1020 and rolls back the whole renewal; MySQL is not affected.
- **WordPress 7.0 and WooCommerce 11.2 are the minimum versions** (owner decision of 17 Nov 2026, the same for all Captain plugins, add-ons and connectors; previously 6.5 and 8.9). Below WooCommerce 11.2 activation is refused and an active copy shows a notice; an older WordPress also gets a notice; the diagnostics rows show the minimums. CI runs WordPress 7.0 with WooCommerce 11.2.2 and the latest WordPress with WooCommerce 11.3.0. Client library 2.2.0 and the add-on starter require WordPress 7.0.
- **Requires PHP 8.5 or later; supported database servers are MySQL 9.7 and MariaDB 12.3 or later** (owner decision of 16 Nov 2026 for all Captain plugins). Below PHP 8.5 the plugin shows a notice and does not load; an older database server only gets a warning in Site Health and on the diagnostics page. CI runs on PHP 8.5 with MySQL 9.7 and MariaDB 12.3, PHP 8.6 as an experimental cell. License client 2.2.0 and the add-on starter require PHP 8.5.

### Added (16 Nov 2026, evening: post-launch features built now)

- **Co-users and transfer by the customer (B-139, schema 26).** The owner invites co-users by email (at most 5, single-use link valid for 14 days); co-users see the key, sites and downloads and may release sites, everything else stays with the owner. A transfer takes effect only when the recipient accepts it in their account; automatic renewal ends, the payment method is detached, co-users are removed and both parties get an email. New table `wplc_license_members`, three new emails, privacy export and erasure.
- **Renewal in the order currency (B-189).** Prices and plans use the stored shop currency, not the visitor's; a license bought in another currency keeps it; every renewal order carries the license currency, and a renewal whose currency was changed by another plugin or is not accepted by the payment method is held with a visible reason instead of being charged.
- **Combined automatic renewals (B-191, off by default).** New setting "Combine automatic renewals": licenses of one customer due on the same day with the same card, currency and interval are renewed with one order, one charge and one email; each license keeps its own renewal, refunds per line, disputes and retries after a decline apply per license.
- **External package storage (T-31).** Release packages can live in a private S3-compatible bucket (`s3://bucket/key`; AWS S3, Cloudflare R2, MinIO, Backblaze B2, Google Cloud Storage); configuration only through `WPLC_S3_*` constants, delivery through short-lived signed URLs (default 5 minutes), `wp wplc storage check`.
- **License actions for the workflow add-on (WFC-LIC-04, -05, -07).** `WPLC_CONTRACT_VERSION` 1.0.0; new actions `wplc/activation_created`, `wplc/activation_removed`, `wplc/site_limit_reached`, `wplc/release_published` and `wplc/release_withdrawn` with scalar IDs only (license ID, never the key or its prefix); these and the three existing license actions fire only after the commit and not after a rollback; read-only facade `WPLC\Events\LicenseReader`; "Since" and "After commit" for every action in docs/EXTENSION-POINTS.md.

### Added (16 Nov 2026, project products, client 2.1.1 and the client package)

- **Project products (PK-01 to PK-05, decision 17).** Catalog files whose prefix contains an underscore (`learnboating_form`, `boatingschool_form`) live next to `learnboating`; the product editor maps groups only through the catalog, without the old substring fallback. A connector package with `wplc-catalog.json` can be the first release of a product. A private WooCommerce product with a plan can be licensed by hand, but is not offered in the pricing table, other customers' accounts or the cart. New `wp wplc license issue` issues a license by hand (it never prints the key). A connector and a Pro add-on on the same site keep separate options, activations and site limits. Integration tests: `ProjectProductIntegrationTest`, `ProductIsolationIntegrationTest`, `ProjectConnectorClientIntegrationTest`.
- **Expiry reminders for products that cannot be bought** no longer say "Renew now"; they ask the customer to get in touch before the end date (`Catalog::is_for_sale()`, view key `sold_in_shop`).
- **Client library 2.1.1 (AL-4):** a Site Health test "License check" per add-on (good while the last successful check is at most 36 hours old; recommended when a check failed, is overdue or the offline period runs low; critical when the license is no longer confirmed or was released). Without key or secret.
- **Client library package (PROD-08).** `bin/package-client.php` builds `license-client-<version>.zip` with a checksum: the library, the export script, a README with the API v1 compatibility promise, its own changelog and a contract test (`bin/client-contract-test.php`) that vendors run against their server. `bin/build-zip.sh` builds it and the release workflow attaches it.

- **Vendor-neutral code (PROD-04).** Placeholders, help texts, WP-CLI examples and comments use neutral examples such as `acme-pro` instead of the owner's products. `tests/Contract/VendorNeutralSourceTest.php` scans `src/` (except the add-on library `src/Client/`), `templates/` and `assets/` for every product key, name and entitlement of `catalogs/*.json`.
- **Guided setup for a new vendor (PROD-09).** The "Getting started" checklist under License settings has seven steps (secrets, public key in `wp-config.php`, catalog file, license product, first release, test purchase, Stripe webhook), each with a hint and a link; its state is read from the site on every visit. A new E2E flow (`01-vendor-onboarding`) runs the steps with an invented vendor on an empty installation.

- **Vendor manual (PROD-10, English).** `docs/manual/` with an index and twelve chapters (installation and keys, catalog files, license products, releases, client integration, customer account, renewals and Stripe, operations, WP-CLI, troubleshooting, upgrading) ships in the plugin ZIP; `bin/check-zip-contents.php` requires every chapter and refuses internal documents. A German edition follows after the sale start.

- **Customer renewal of products that are not for sale is off (PK-05).** The account no longer offers "Renew now" for private, draft or otherwise unbuyable products and refuses such renewals, so only the shop owner extends them with "Change term" (owner decision of 16 Nov 2026: project licenses run one year and are extended by hand); the filter `wplc_manual_renewal_for_unsold_products` returning true restores the customer renewal.

- **`wp wplc license issue` says why it failed.** A license key ID without a secret in `WPLC_LICENSE_KEY_SECRETS` and a failed database insert now get their own message instead of only "The license could not be issued." (`LicenseIssuer::last_failure()`; no key ID value or secret is printed).

- **Ended licenses are anonymised after ten years by default (B-45).** Owner decision of 16 Nov 2026, the same rule as the other plugins of the suite: ten years from the end of the year in which the license ended (section 147 AO / section 257 HGB; Austria 7 years). The consent evidence is also counted from the end of the year. `wplc_retention_days` changes the period, 0 switches it off.

- **Price changes need an administrator (T-94).** New capability `wplc_change_prices` (default `manage_options`) for announcing and withdrawing a renewal price; shop managers keep every support capability. Owner decision of 16 Nov 2026: support is done by a named shop manager, the administrator can do support as well.

### Fixed (16 Nov 2026, product isolation)

- **A download token could deliver another product's URL package (PK-03).** `ReleaseRegistry::grant_is_deliverable()` now refuses a URL that matches only releases of other products, and `PackageStream::serve()` checks that the release belongs to the product of the license.

### Removed (16 Nov 2026, dead code, A-136)

- `Requirements::unique_mode()` with two constants, `SiteUrl::identity_candidates()`/`legacy_normalize()` (stored addresses still match through `comparison_key()`, covered by a test), `StripeRecurringAdapter::request_metadata()`, `StripeWebhook::verify_signature()` and three unused constants.

### Added (16 Nov 2026, catalog file from the release package)

- **The catalog travels with the release (PROD-03).** When a release is created from a ZIP, the server reads `<plugin folder>/wplc-catalog.json` from the package and imports it into the license catalog (source `release`). The release is never refused because of the file: an invalid file, a file for another product or an oversized file is not imported, the uploader sees the reason and the audit log records `catalog_release_import_refused`. A package older than an existing release does not turn the catalog back. Removed keys that active plans still grant are named in a warning (`catalog_keys_removed_in_use`); plans and licenses are never changed. The archive is read in memory, one entry, at most 256 KB. New setting "Import the catalog file from release packages" (on by default) and filter `wplc_catalog_auto_import`.

### Added (16 Nov 2026, own update path, off by default)

- **Updates of the plugin from a license server (E8b, PROD-06).** A copy of the plugin can get its own updates from the license server of its vendor through the client library it ships (`src/Infrastructure/SelfLicense.php`). Configuration with the constants `WPLC_VENDOR_SERVER_URL`, `WPLC_VENDOR_PRODUCT_KEY`, `WPLC_VENDOR_PUBLIC_KEYS` and `WPLC_VENDOR_ACCOUNT_URL` or the filter `wplc_vendor_license_config`. **Off unless configured:** without it nothing is registered and no new request is made. The own license gates updates and support only: the shop's licenses are sold, checked and renewed the same with or without it. An endpoint on the same site is refused. See `docs/PRODUCTION-OPERATIONS.md`.

### Added (16 Nov 2026, renewal price change with notice)

- **The price guarantee can end (INH-05).** A higher renewal price can be announced for existing licenses: for one license on the license page, for every license of a product and plan under WooCommerce → Renewal price change, or with `wp wplc price-change announce|withdraw`. The customer gets the new email "License renewal: new price announced" with the current price, the new price, the date and how to cancel. Until the date every renewal, automatic and manual, costs the stored amount; the new amount is only charged when the email was accepted by the mailer at least the notice period before (setting "Price change notice period", default 60 days, floor 30). Without a recorded notice the old amount stays and the shop is alerted (`wplc/price_change_not_applied`, health metric `price_change_not_applied`). An announcement can be withdrawn; the customer is told with a second new email. Details and the interplay with plan changes, suspended licenses and paused billing: `docs/RENEWALS.md`.
- **Not legally reviewed:** the notice period and the wording of the two emails (T-93).
- Privacy: the personal data export lists an announced renewal price (amount, date, time of the announcement and of the notice); erasure, account deletion and the anonymisation rule remove the announcement together with the owner (INH-11).
- **Database schema 25:** five nullable columns on the licenses table (`price_change_*`).
- New filter `wplc_price_change_notice_days`, new action `wplc/price_change_not_applied`, new audit actions `renewal_price_change_announced|notified|applied|withdrawn|dropped|not_applied`. 72 new texts, translated in `de_DE` and `de_DE_formal`.

### Changed (16 Nov 2026, the entitlement catalog is data)

- **Catalog files (T-150, PROD-01).** The server code no longer contains products, entitlement keys or their labels. They come from catalog files (`wplc-catalog.json`, format 1; `docs/CATALOG-FILE.md`, JSON schema `docs/catalog-file.schema.json`) that the add-on of each product ships and the shop imports: under WooCommerce → License catalog files (capability `wplc_manage_catalog`), with `wp wplc catalog import|validate|list|export|remove`, and on upgrade by schema step 24, which imports the files shipped in `catalogs/` (the seven Captain products; they move to the build of captain-pro). Imports by a person are audited (`catalog_file_imported`, `catalog_product_removed`); importing an unchanged file changes nothing.
- Removing a product from the catalog needs a ticked confirmation in the form (no JavaScript involved) and never changes plans or licenses.
- **Database schema 24** (catalog). No table changes; new option `wplc_entitlement_catalog` (not autoloaded), removed with the other data on uninstall with `WPLC_REMOVE_ALL_DATA`.
- Behaviour is unchanged for an existing shop: the same keys are offered in the product editor and the pricing table, planned products and keys are not offered (`wplc_offer_planned_entitlements`), the filters `wplc_entitlement_catalog` and `wplc_known_product_keys` still work, and a plan keeps keys the catalog does not know in the advanced JSON field. Visible differences: the heading of a group in the product editor is the product name from the file ("Pass Captain Pro" instead of "Pass Captain"), groups follow the order of import, and `course-captain-pro` (`course.`) is a fourth planned product key.
- **For developers:** `EntitlementCatalog::PRODUCT_KEYS` and `EntitlementCatalog::PLANNED_PRODUCT_KEYS` are gone; use `EntitlementCatalog::known_product_keys()` and `::planned_product_keys()`. New classes `WPLC\Catalog\CatalogFile` (validator) and `WPLC\Catalog\CatalogStore`.
- Translations: the 25 labels of Captain functions and products left `languages/`; 50 texts of the new screen and command were added (1,602 texts, `de_DE` and `de_DE_formal` complete).
- New document `docs/PRODUCT-PLAN.md` (German): what selling the license server to other vendors requires, as 13 work packages, and the questions for the owner.

### Fixed (16 Nov 2026, found by the PHP 8.5 job)

- Site URL normalization without the intl extension: a host with a capital letter from outside the handled scripts whose lower-case form lies inside them was accepted or rejected depending on the Unicode version of the running PHP (PHP 8.5 lower-cases U+A7DC to U+019B), while the path with intl rejects it. The fallback now checks the input before lower-casing and rejects such a host on every PHP version. Also rejected without intl now: U+2C7E, U+2C7F, the Kelvin sign and the Angstrom sign (intl maps them; a site without intl must write the host in lower case or as Punycode).
- CI: PHP 8.5 runs as a fifth unit job and an eighth integration cell.

### Changed (16 Nov 2026, owner decisions)

- **Price guarantee for renewals (INH-01).** A manual renewal now bills the amount stored on the license at purchase, exactly like the automatic renewal. Before, it used the current regular price of the purchased product, so a price change in the shop reached customers who renew by hand but not those who renew automatically. A license without a stored amount is still priced from the catalog when the customer renews by hand. A plan change scheduled for the next renewal is billed at the price of the new plan, as before. The support action "Change renewal amount" is now also offered for licenses without automatic renewal. **Behaviour change for shops:** raising a product price no longer changes what existing licenses pay.
- **Entitlement catalog (R-24).** The keys `affiliate.priority_support`, `voucher.priority_support` and `pass.priority_support` are removed; support is the plan attribute `support.level`. A plan or license that stores one of the keys keeps it in the advanced JSON field.
- **German (B-120).** `de_DE` is now an informal ("du") translation, as in WordPress and WooCommerce; 358 of 1,577 texts differ from `de_DE_formal`, which stays formal ("Sie"). Shops that want the formal texts set the site language to "Deutsch (Sie)". `de_AT`, `de_CH` and other German variants keep loading `de_DE_formal`.
- Documentation: the Stripe webhook is named as the authoritative reconciliation of payment events (`docs/STRIPE-WEBHOOKS.md`).

### Changed (16 Nov 2026)

- Entitlement catalog: the product editor offers only keys of functions a released premium add-on ships. Removed are 17 keys that named functions of the free core plugins (eight `affiliate.*`, eight `voucher.*`, `voucher.staff_roles`); a plan or license that still stores one keeps it (advanced JSON field). Six keys of planned functions (`affiliate.store_credit`, `affiliate.stripe_connect`, `affiliate.leaderboard`, `affiliate.multi_tier`, `affiliate.multiple_programs`, `voucher.white_label`) are offered only with the new filter `wplc_offer_planned_entitlements`. `pass.e_invoicing` is labelled "E-invoicing (XRechnung XML)". The planned product keys `workflow-captain-pro`, `form-captain-pro` and `review-captain-pro` are known but neither suggested nor sellable.
- Documentation: one plan model for every product (`single`/`business`/`agency`, 1/5/25 live sites, same features); download links are valid for five minutes.

### Fixed (16 Nov 2026, client library 2.1.0)

- **Client library 2.1.0** (`src/Client`, the copy every add-on ships): storage is confirmed in both directions.
  - A signed answer that could not be stored no longer leaves the older stored state in charge. Before, `LicenseManager` ignored a failed write: an answer that suspended or revoked the license, or removed a right, had no effect until the offline window of the older answer ended. Now the request that received the answer follows it, a stored older state that granted more is deleted (the add-on reports "stale" until an answer can be stored), and `refresh()` returns the new error `wplc_state_not_saved`. An older state that grants the same is kept, so a database hiccup does not switch a paid add-on off.
  - `OptionStore::delete()`, `LicenseClient::forget()` and `LicenseManager::forget_locally()` return `bool` (before: nothing) and confirm by reading back. `deactivate()` returns the new error `wplc_credentials_not_removed` when the activation was released but the database kept the credentials or the cached rights; before, it reported success.
  - Two new texts in `Messages` (`error.wplc_credentials_not_removed`, `error.wplc_state_not_saved`); add-ons translate them in their own text domain.
  - **Action for add-ons:** `hastla007/captain-pro` must refresh its vendored copy with `bin/sync-client.sh /path/to/wp-license` and rebuild. A class that extends `OptionStore` (test doubles) must declare `delete(): bool`.
  - The examples in the doc comments name an existing entitlement key (`pass.waiting_room`) instead of the removed `voucher.qr_redemption`; a test checks it.

### Changed (16 Nov 2026, translations and checks)

- Translations: `languages/wp-license.pot` regenerated for 0.2.0 (1,573 texts), `de_DE` and `de_DE_formal` brought in line and recompiled. 130 entries left the catalog: 113 texts of the client library `src/Client` (they are shown by the add-ons in their own text domain, never by this plugin; `bin/make-pot.sh` has excluded them since the 15 Nov audit, the files had not been regenerated since) and 17 labels of the catalog keys removed on 16 Nov. The German texts of the client library remain available in the history of this repository (`languages/wp-license-de_DE_formal.po` before this change) for the add-ons that want to ship them.
- `bin/make-pot.sh` no longer reads `build/`, `dist/` (output of `bin/build-zip.sh`, which doubled every source reference when present) and `examples/`, and carries the version and creation date of the template into the `.po` headers.
- Entitlement catalog: the six keys of the planned Workflow Captain Pro (`workflow.suite_integrations`, `workflow.webhooks`, `workflow.event_correlation`, `workflow.advanced_logic`, `workflow.recipe_templates`, `workflow.extended_logs`) are reserved in `EntitlementCatalog::planned()`. They are not offered in the product editor.
- Removed two methods that only tests still called: `Catalog::accepts_product_key()` and `StripeRecurringAdapter::attempt_marker_allowed()`.
- Documentation: `docs/RENEWALS.md` said the block checkout shows no opt-in; it describes the additional checkout field and its limit on WooCommerce 8.9 to 9.8 now (also in `docs/COMPATIBILITY.md`).
- Rehearsals repeated on version 0.2.0 with schema 23 (release ZIP on an empty WordPress, a real multisite network, key rotation and restore on a database copy); records in `docs/LAUNCH-EVIDENCE.md`. They have to be repeated with the release commit.
- New `bin/check-consistency.php` with `ConsistencyCheckTest` (unit job): the counted overview of `docs/TODO.md`, the CI job numbers in `docs/QUALITY-GATES.md` and `docs/TODO.md`, and the translations against the template.

### Added

- Customer account → **Sites**: every site the customer activated, across all licenses and products, in one table with product, environment, installed and latest version, last contact and license state. Flags what needs attention (license not active, payment overdue, license ends without renewal, update available, no contact for 14 days), with search, filters, CSV export and the existing site deactivation. Replaces the entitlements `voucher.central_license_overview` and `pass.client_license_management`.
- Manual renewal: customers can renew a license in their account with any payment method, from 30 days before to 30 days after the end date. The license key and site activations stay the same. An expired license becomes active again when renewed inside this period.
- Customer emails: license issued, reminder before the license ends, notice before an automatic renewal is charged, payment failed, license renewed, license expired.
- Customer account: copy button for the license key, translated status names, dates in the shop's format and timezone, confirmation before deactivating a site, cancel and resume automatic renewal, download of the latest plugin version.
- Admin: license list with sorting, filters and search by full license key, customer email, license ID or product; license detail screen with activations, renewals, entitlements and audit history.
- Admin actions: add a license manually, change the term of a license, reactivate an expired license, release a site activation. Each requires a reason and is recorded in the audit log.
- Release management: upload plugin ZIP files to private storage or register a package URL, publish and withdraw versions. Licensed sites are offered the highest published version.
- Settings page with the status of the Stripe webhook secret, key configuration, checkout type and trusted package hosts.
- Admin warning while license keys still depend on the WordPress security salts.
- Stripe disputes suspend the affected license.
- Refunding a renewal order takes back the renewed period.
- Automatic deletion of old audit, event and activation records after configurable retention periods.
- German translation (formal), translation template and `bin/make-pot.sh`.
- Diagnostics: package storage check (is the private ZIP directory publicly readable?), metric for renewals with an unknown payment result, settings changes and catalog CSV imports in the audit log.
- `WPLC_PACKAGE_STORAGE_DIR` puts uploaded ZIP files outside the web root.
- Product-plugin client: pinned Ed25519 server keys and helpers for a verified offline cache.
- End-to-end test run as a GitHub Actions job.
- Premium add-on starter (`examples/premium-addon-starter/`) for the product add-ons, tested end to end against the server.
- Load-test tooling (`tests/load/`) and indexes for large shops (database schema 15).
- Multisite integration tests and a CI cell for networks; release ZIP built on every pull request.
- Bulk actions and new filters on the license list; a read-only license audit log page.
- Customer account page "Sites" with all active sites across licenses (from PR #39).
- Responses carry `payload_signature_ed25519` and the access fields (`access`, `access_until`, `grace_until`, `activation_status`, `product_key`) read by the add-on client library.
- Admin page "Renewals to review" for renewals whose payment may have been taken without extending the license (unknown result, license changed during the charge, late manual payment), with book / mark as not paid / close actions.

### Changed

- Entitlement catalog: removed `voucher.central_license_overview`, `pass.client_license_management` (now the Sites page of the customer account), `pass.team_assignment` and `affiliate.bonuses` (free in the core plugins). Licenses that stored one of them keep the value; see `docs/ENTITLEMENTS.md`, "Removed keys".
- Entitlement catalog: added `affiliate.automated_payouts` (automatic payouts through PayPal in Affiliate Captain Pro).
- Entitlement catalog, Voucher Captain Pro (decision of 16 Nov 2026): the add-on sells only its own functions, `voucher.bulk_orders` (company bulk orders), `voucher.wallet_passes`, `voucher.sms_delivery`, `voucher.white_label` and `voucher.priority_support` (Agency). Plans `single`, `business` and `agency` (1/5/25 live sites) contain the same functions, as for Pass Captain Pro. Removed, because they ship in the free Voucher core: `voucher.custom_branding`, `voucher.pdf_templates`, `voucher.automatic_delivery`, `voucher.qr_redemption`, `voucher.partial_balance`, `voucher.staff_roles`, `voucher.scheduled_delivery`, `voucher.bulk_import_export`, `voucher.reports`. Licenses that stored one of them keep the value; see `docs/ENTITLEMENTS.md`, "Removed keys". The three new labels are translated in the `.po` files; the `.mo` files still have to be rebuilt with `bin/make-pot.sh` (needs WP-CLI).
- Automatic renewal is now an opt-in at checkout and no longer a condition for buying. Without it the license runs for the paid period and can be renewed manually.
- Buying a license requires a customer account.
- Failed automatic renewals are retried on day 1, 3 and 7; the license keeps working for 14 days after the end date before it expires.
- The price of an automatic renewal is the product's regular price at purchase, not a temporary sale price.
- Deactivating a live site also deactivates its staging site.
- Activating a site that is already activated on the same license replaces the old activation instead of using another site slot.
- Server responses to product plugins are signed over the exact transmitted data and bound to the request.
- Rejected admin actions return to the screen with an explanation instead of an error page.
- The plugin loads without Composer.
- When the payment gateway gives no definite result for an automatic renewal, the license is left untouched, the customer gets no "payment failed" email, and the payment is checked again hourly with the same idempotency key; after 12 hours the renewal goes to admin review.
- A partial refund of a renewal order keeps the renewed term and is recorded; refunds adding up to the total take the period back.
- Audit reasons are stored as codes and shown in the admin's language.
- The activation limit per address counts only failed attempts, so a valid license key is not blocked by other people's mistakes.
- Site URLs: non-canonical IPv4 spellings are rejected, paths are normalized, internationalized domains work without the `intl` extension.
- The customer account shows the product name instead of the internal plan key.
- The "overdue renewals" alert counts only renewals that are really stuck.
- Classic checkout shows the automatic-renewal opt-in only while a payment method that can renew is selected.
- License emails show the bought variation instead of the internal plan key.
- Both parallel development lines are merged into one plugin (database schema 21). Where both solved the same problem, one behaviour remains:
  - Renewals that need an administrator have one status, `review_required`, with the "Renewals to review" screen. Rows of the former status `payment_review` are moved by schema step 21. An unknown payment result waits in `reconciling` for up to 12 hours.
  - Download grants and package stream links are single use on first presentation by default. The reuse window for interrupted downloads (`wplc_download_reuse_seconds`) is opt-in; HEAD requests never use a link up. Customer account downloads of local packages are sent in the response to the form, without a link.
  - The admin license search is posted and kept as an opaque token (`wplc_search`); neither the term nor the license ID appears in a URL.
  - Settings changes are audited as `settings_updated` with the names of all changed keys and the values of package hosts and reminder days.
  - The audit log keeps the site address of an activation (it is needed to follow address changes).
  - A suspended license whose term ended while it was suspended moves to `expired` when it is reactivated.
  - Site URLs with dot segments (`/./`, `/../`) are rejected instead of resolved.
  - The add-on starter uses the client library 2.0 (`LicenseClient`, `OptionStore`, `Messages`).

### Fixed

- Tax was added twice to renewal orders in shops that enter prices including tax.
- Every retry of a failed renewal payment received the first decline again from Stripe.
- A renewal interrupted between charging and booking stayed unfinished; such renewals are now picked up and completed without charging twice.
- Suspended and expired licenses could still be charged.
- A full refund without line items did not revoke the license.
- The Stripe webhook rejected ordinary shop payments, which could lead Stripe to disable the endpoint.
- The 14-day grace period after a failed renewal had no effect.
- The activation limit counted all customers behind a proxy or CDN as one address.
- Licenses for a variation of a variable product mapped only on the parent product renewed at the lowest variation price. A license now stores the regular price of the bought variation and renews at it (database schema 13).
- The sender note setting was saved but never shown in emails.
- The reminder log table was created outside the versioned schema (now schema 12).
- A refused package URL used up the one-time download link.
- Network deactivation and uninstall on multisite cleaned up only one site; tables of deleted sites could stay behind.
- After a manual change of a license's key ID the customer account showed a wrong license key.

### Security

- Secrets for license keys and installation credentials can be set as constants in `wp-config.php` and rotated.
- One-time, short-lived download links; packages are only delivered from private storage or trusted HTTPS hosts.
- A full license key typed into the admin search no longer appears in URLs, browser history or server logs.
- Product plugins can reject data that was not signed by the license server, even if the site's own database was changed.
- One-time download links are used up on first use, last 5 minutes and are bound to the installation.
- Rotating the installation encryption key also re-encrypts the response signing key; before, retiring the old key silently switched the server signature off. `wp wplc signing-key --prepare` publishes the next public key before it is used.
- Client library 2.0.1 (`src/Client`, re-vendored into the add-on starter), after an external audit:
  - The offline window is measured from the signed `server_time` inside the verified payload only; a stored `fetched_at` in the future voids the snapshot and triggers a new check, so editing the option no longer keeps features unlocked for good.
  - The server signature of the stored snapshot is checked on every read; the unsigned `verified_at` no longer skips it for 12 hours without ext-sodium. A PHP with no Ed25519 implementation at all accepts nothing (`wplc_ed25519_unavailable`).
  - Update packages are only downloaded over HTTPS (also after redirects; `http://` only for localhost) and are capped at 100 MB (filter `{prefix}_license_max_package_bytes`).
  - `deactivate()` keeps the credentials on an unsigned `site_mismatch` or `activation_not_found`; only a signed refusal removes them. When the server really no longer knows the installation, the settings screen offers "Remove the license data from this site only" (`LicenseManager::forget_locally()`). The add-on starter follows the same rule.
  - The filter `{prefix}_license_public_keys` (and the starter's `<prefix>_server_public_keys`) only works when `{PREFIX}_LICENSE_DEV` is defined, so another plugin cannot pin a key.
  - Uninstall cleans every site of a multisite in batches (was capped at 500); the privacy text names the product key and the environment that are sent.
  - Texts are built once per request; `is_activated()` and the other state checks no longer create a `WP_Error`.

### Audit panel (15 Nov 2026)

Eight reviewers (security admin/frontend, REST pentest, billing QA, client QA, performance, standards/multisite, Stripe, privacy/crypto) found 64 issues (`docs/TODO.md` §10, P-01–P-64); all were worked on, five only partly.

- **Money:**
  - P-02: license and renewal are re-checked under lock right before every charge, so nothing is charged after a confirmed cancellation, revocation, expiry or switch-off. A cancellation during a running charge opens a review case.
  - P-03: the Stripe idempotency key of an attempt is frozen before sending and reused while `reconciling`, also after a card or amount change. A refused Stripe search no longer counts as "nothing found".
  - P-04 / P-06: a plan change stores the gross/net flag with the renewal amount (no more 177.31 instead of 149.00). Upgrade/downgrade and credit use the license's contract price, not today's catalog price.
  - P-05 / P-15 / P-18 / P-19 / P-60 (review cases and bookings):
    - A refund or cancellation closes the review case.
    - Refunding one of two payments for the same period keeps the renewal.
    - "Book after review" stores the Stripe reference.
    - Money that cannot be booked raises a review case and an alert.
    - An order marked paid by hand without proof goes to review, and amount increases on automatic orders are refused.
  - P-16 / P-17 / P-58 / P-59 / P-61 (Stripe events and upgrade orders):
    - A card removed at Stripe is reported to the customer.
    - Open upgrade orders expire, and a cancelled or failed paid upgrade reverts the plan.
    - An early fraud warning switches renewal off.
    - A success without a charge ID is never a decline.
    - A new order gets its own Stripe key.
  - P-43–P-46: late attempt after grace counts from the charge date, rows without `grace_ends_at` are not expired at once, a failed refund revocation is retried, a tax rate change no longer creates an order every 6 h.
- **API:**
  - P-09 / P-10: the activation limiter per key prefix counts per prefix and client address, so a public prefix can't lock out the owner. New installations per license and hour are capped (`wplc_new_activations_per_hour`).
  - P-11: at most two open download grants per installation and package.
  - P-12: signed routes read parameters only from the signed JSON body (`400 request_parameters_unsigned`).
  - P-13 / P-22: `.dev` and labels on other domains are not staging, and a live activation can't move to a staging address (`409 site_move_refused`).
  - P-40–P-42 / P-50: no replay at the window edge. A per-IP limit applies before authentication, with the same answer for an unknown installation and a bad signature. The proxy header is ignored without `WPLC_TRUSTED_PROXIES`, with a diagnostics warning. `last_seen_at` is written at most hourly.
- **Admin, account, privacy:**
  - P-07: granular `wplc_*` capabilities everywhere.
  - P-08 / P-37: public cancellation only for the current owner, with atomic limits and asynchronous mail.
  - P-20: WooCommerce Subscriptions renewals issue no license.
  - P-27 / P-28: the duplicate audit page is removed; the kept one has a license filter and a redacted, audited CSV export. CSV exports are streamed.
  - P-35 / P-36 / P-64: the privacy eraser redacts audit snapshots, cancels open manual renewals, finds data by billing email and clears Stripe references. The exporter has the missing fields, and the policy text names Stripe metadata and external package hosts.
  - P-38: owner change issues a new key by default.
  - P-39: "Sites" deactivates through the account.
  - P-55: plural forms.
  - P-62 / P-63: the follow-up mail only sends a key that matches its hash; UUIDs come from `random_bytes`.
- **Client library 2.0.2 and starter:**
  - P-01: network mode form posts to `wp-admin/admin-post.php`.
  - P-14: `verified_server_data()` requires the v2 signature with nonce.
  - P-21: multisite per-site updates use one site's credentials.
  - P-22: "transfer activation" asks for confirmation.
  - P-23: an immediate re-check after the clock is set back.
  - P-24: the site identity comes from the unfiltered `home` option.
  - P-25: Ed25519 results are cached without sodium.
  - P-26: the starter gets the 2.0.1 hardenings.
  - P-47–P-49: no texts before `init`, late filters, new `settings_url` option.
- **Operations:**
  - P-29 / P-30: gap reconcile works with a cursor, and every daily job is its own Action Scheduler action.
  - P-31 / P-53: schema 22 adds indexes on `licenses.payment_token_id` and `event_inbox (source, received_at)`; the structure check repairs missing indexes.
  - P-32: site deletion drops the site's `wplc_*` tables; `wp wplc schema orphans` finds leftovers.
  - P-33: `Update URI` header.
  - P-34: `signing-key --rotate` and `activation release --license` ask for confirmation.
  - P-51 / P-52 / P-54 / P-56 / P-57: yesterday's API counters are kept, less admin overhead, uninstall removes cron events with arguments, the PHPCS gate compares per source line, readme says schema 22.

### Add-on audits (16 Nov 2026)

- **Client library 2.0.3** (add-on audits of 16 Nov 2026, captain-pro `docs/AUDIT-LIZENZ-PRS.md`; `docs/TODO.md` section 16):
  - Signed activation, entitlement and update answers must carry `product_key`; without it they are `wplc_response_invalid`. Only the signed "deactivated" answer, which grants nothing, may omit it. A stored snapshot without it grants nothing.
  - The `activation_id` of an activation answer must be a positive integer; otherwise nothing is stored and `activate()` returns `wplc_response_invalid` (was: `-5` stored, `"abc"` stored as 0 and reported as activated).
  - `LicenseManager` checks that the state was written. When the two development lines were merged (16 Nov 2026), this follows R-26 (see above): the older state is deleted only when it granted more than the answer that could not be stored, and the error is `wplc_state_not_saved`.
  - `OptionStore::delete()`, `LicenseClient::forget()` and `LicenseManager::forget_locally()` return whether the data is gone (were `void`); `deactivate()` and the form actions report `wplc_credentials_not_removed` (new text) instead of "removed" while the credentials stay. Subclasses of `OptionStore` (only the test kit) must declare `delete(): bool`.
  - Updater (P11): a failed update check no longer replaces the last valid offer; it stays until its own expiry (12 h after the successful check) with the error in `last_error`, and the check is repeated after an hour. WordPress therefore keeps showing an update that a cron check could not confirm. A signed refusal ends the offer at once.
  - Re-vendored into the add-on starter.
- **Client library 2.1.0** (owner decisions of 16 Nov 2026 on AL-1, AL-3 to AL-6; `docs/TODO.md` section 16):
  - Offline window (AL-1): a stored snapshot is also `stale` as soon as the local UTC time is later than its signed `cache_expires_at` plus a tolerance of one day (`LicenseManager::OFFLINE_TOLERANCE`, filter `{prefix}_license_offline_tolerance`, at most seven days), whatever the unsigned fields `fetched_at`, `clock_high` and `server_time_max` say. Resetting those fields in the database no longer makes an old signed snapshot usable again. A clock that is ahead by more than the tolerance shortens the window; one that is ahead by more than 15 days makes the snapshot `stale` after every check. New `LicenseStatus::$reason` (`clock_ahead`) with its own notice and line on the license screen.
  - Signed `409 site_mismatch` (AL-6): the client verifies the new `data.signed` of the server; a verified answer removes only the local credentials (`status: removed_locally`, `reason: site_mismatch`, `LicenseClient::is_signed_site_mismatch()`). An unsigned 409 of an older server keeps them, as before.
  - API requests use `wp_safe_remote_request()` instead of `wp_remote_request()` (AL-6). A license server on a local or private address (development, tests) needs the development build (`{PREFIX}_LICENSE_DEV`) or the new filter `{prefix}_license_allow_local_server`; only the host and port of the configured server addresses are then let through, for the duration of each request. New `LicenseClient` argument `allow_local_server`.
  - Site Health (AL-4): a section per add-on under Tools → Site Health → Info with state and reason, last check, last error, end of the offline window, environment, shortened installation ID, server host, signature check, key fingerprints and library version; no key, secret or snapshot.
  - "Remove license from this site" needs a confirmation (AL-5): checkbox `wplc_confirm_deactivate` on the license screen; `run_form_action( 'deactivate', '', true )` for callers without the form. `run_form_action( 'deactivate' )` without the confirmation now returns an error and sends nothing (except on a copy of the site, which only removes local data). See `docs/CLIENT-INTEGRATION.md`, "The license form and `run_form_action()`".
  - No translation before `init` (captain-pro finding): errors created before `init` carry their code as message instead of a translated text, so WordPress 6.7 no longer reports translations loaded too early when an add-on asks for its license on `plugins_loaded`. New `LicenseManager::error_text()` and `Messages::ready()`; the license form uses them.
  - New texts for the add-ons to translate (listed in `docs/CLIENT-INTEGRATION.md`, "Translations"). Re-vendored into the add-on starter, whose development build may reach a local license server.
- **Server, signed `409 site_mismatch`** (AL-6): `DELETE /activations/{id}` from an address the activation does not belong to answers with `data.signed`, an envelope bound to the request nonce with `site_match: false` (the stored address is not disclosed). `docs/API-V1.md` and `docs/openapi-v1.json` (`SiteMismatchData`) describe it. `Authenticator::deactivated_refusal()` builds the signed refusal of released activations in one place.
- **Tests** (AL-3): released activations reach the client as signed refusals when they are released through `ActivationManager::deactivate()` (customer account, support, end of the license), as unit interop test against the server code and as integration tests through the real REST routes.
- **Translations:** the Voucher Captain Pro catalog labels "Company bulk orders", "Wallet passes (Apple, Google)" and "SMS delivery" are translated in `de_DE` and `de_DE_formal` (`.po`; the `.mo` files are rebuilt by `bin/make-pot.sh`, which needs WP-CLI).

### Open items from the 13 Nov audits (15 Nov 2026, wave 2)

- **Renewals and orders:**
  - Every renewal status change writes its own audit entry (A-73), including on owner changes.
  - Removing a line from a paid order, or lowering its quantity, suspends the surplus licenses. The suspension is reversible; switch it off with the filter `wplc_suspend_license_on_order_item_change` (B-36).
  - Orphaned unpaid renewal orders are closed daily (B-190).
  - A period that ends in a shorter month runs until 23:59:59 UTC of its last day. A later purchase never ends earlier than an earlier one (B-178).
- **Catalog and keys:**
  - `wp wplc sync-entitlements` copies changed plan entitlements to existing licenses. It is a dry run by default, and reductions only happen with `--allow-reductions` (A-23).
  - `wp wplc rekey-licenses --from=<key-id>` re-keys all licenses issued under a leaked key secret (B-155).
  - "URL" releases without a resolver are no longer delivered, so the filter `wplc_require_package_resolver` now defaults to true (A-32).
  - WooCommerce Subscriptions products can't be mapped as license products (P-20).
- **Checkout and EU law:**
  - Licence products ask for consent to immediate performance (withdrawal right for digital content). The consent is required by default, stored on the order with time and wording, confirmed in the order emails, and off when Germanized or German Market is active (B-39). The legal wording is the shop owner's decision.
  - First orders show "License" and "Service period (UTC)" on the line item (B-42).
  - Checkout boxes stay ticked when WooCommerce reloads the payment section (A-118).
  - The block opt-in no longer repeats its long label in the confirmation and emails (B-114).
  - New block "My licenses", plus the shortcode `[wplc_changelog]` and a "Changelog" block (B-117).
- **Admin and support:**
  - Support can lower the renewal amount (A-11).
  - Support can cancel automatic renewal at the end of the term, and withdraw the cancellation (A-21).
  - Rejected Stripe signatures are counted and raise an alert (A-72).
  - New "Getting started" checklist (A-121).
  - Readable audit action names, with the timezone shown (A-122).
  - The search finds order numbers, and orders link to their licenses. The manual-license form keeps its input and lets you skip the email. Suspending a license and releasing a site ask for confirmation (A-123).
  - Diagnostics name switched-off license emails (A-132) and warn about read/write-splitting database layers (B-24).
  - A notice appears for new releases of this plugin. It reads GitHub, is cached for 12 h, never installs anything, and is switched off with `WPLC_DISABLE_UPDATE_CHECK` (A-42).
- **Quality and operations:**
  - Unified logging with a `request_id` per request or action, masked emails and `WPLC_DEBUG` (A-133).
  - `docs/EXTENSION-POINTS.md` lists every action and filter and is kept current by a test (A-134).
  - The grace period is defined in one place, with the filter `wplc_renewal_grace_days` (A-135).
  - Stress runs report pass or fail through the exit code (B-196).
  - Flaky API tests are fixed: rate limits count per calendar minute, and that boundary caused the failures (B-195, T-148).
  - The output-buffer loop in downloads is fixed (B-104).
  - No file-wide `phpcs:disable` remains; the baseline is down to 56 entries (P-56).
  - de_AT, de_CH and other German variants without their own file use the German translation (B-120).

### Remaining items without owner decisions (15 Nov 2026, wave 3)

- **Audit source (A-76):** every audit entry stores where it came from: CLI, cron/Action Scheduler, Stripe webhook, REST, admin, customer or internal (filter `wplc_audit_source`). The source can be filtered in the audit log and appears in the CSV export and in the license history. Database schema 23.
- **Moving sites (A-22):** customers can move a site from an ended or ending license to a newer license of the same product in their account. The plugin keeps working without a new key, and the limits apply. Cart and checkout show a "Renew instead" hint to customers who already have an active or recently expired license. Nothing is moved automatically.
- **Pricing table (B-117):** new block and shortcode `[wplc_pricing product="…"]` listing a product's plans with price (following the shop's tax display), term, site limit, features and a buy button.
- **Pass Captain Pro catalog:** e-invoicing, card terminal, waiting room, write API and white label, in every plan; plans differ by number of sites. This follows the owner decision of 14 Nov 2026, and the former Pass keys moved to the free core.
- **Browser acceptance (T-130, partly):** `tests/browser/run-browser.sh` runs Chromium through checkout, the account, all admin pages and the product editor at 1280/375 px and right-to-left.
  - It fixed overflowing admin tables on phones (A-126).
  - The "Sites" page now loads its stylesheet and the confirmation before "Deactivate".
  - Long site addresses now wrap on phones.
- **Multisite (P-32):** an optional must-use helper (`wp wplc schema install-mu-helper`) drops a deleted site's tables even when the plugin was only active there.
- **Release checks (A-91):** CI also runs the declared minimum WordPress 6.5 / WooCommerce 8.9.3 / PHP 7.4. Version statements across README, readme.txt and the docs are consistent and checked by a test.
- **Scheduling:** recurring events are no longer rescheduled once the plugin is inactive in the database. Before, a request that loaded the plugin before an uninstall could bring them back.
- **Cleanup:** unused methods, constants and imports from the merged branches removed (A-136, partly).

### Behaviour changes in 0.2.0 (B-197)

Compared with 0.1.0:
- Charges only happen after the advance notice.
- An unknown payment result waits for up to 12 h in `reconciling` and then goes to review.
- Downloads are single-use by default.
- Signed routes only read the signed JSON body.
- A wrong request signature answers like an unknown installation.
- A paid order that is cancelled without a refund suspends its licenses.
- Plan changes are priced from the contract price.
- Period ends at month ends move to the end of the last day.
- "URL" releases need a resolver.
- Licence products require the withdrawal consent at checkout.
- Client library 2.0.2 requires the v2 response signature.

### Known limitations

- Automatic renewal works only with the classic checkout and the WooCommerce Stripe gateway, and is not verified against Stripe yet.
- No automatic renewal with PayPal.
- Product plugins are not yet updated to this server version.

## [0.1.0] - Engineering preview

### Added

- WooCommerce catalog mapping and order-based license issuance.
- License lifecycle, activation limits, customer account page and administrative controls.
- Authenticated REST API, renewal adapter contract, premium update delivery and shared client class.
