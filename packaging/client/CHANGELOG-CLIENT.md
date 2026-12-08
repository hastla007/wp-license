# Changelog of the license client library

Changes of the library in `src/Client` (namespace `WPLC\Client`), by library version. The version is the `VERSION` constant of every class (`LicenseManager::VERSION`). Changes of the license server are in the changelog of the server plugin.

Every version works with every server that answers API v1 (see "Compatibility" in `README.md`). A line marked **Action** needs a change in the add-on.

## 2.5.2

Accessibility of the license screen (`LicenseManager::render_settings()`), reported by captain-pro as Q-KE-14. Read from the code and covered by unit tests on the printed HTML; not tried with a screen reader or in a browser.

- Fixed: the help texts of the license screen are the descriptions of their fields. The four help texts were paragraphs without an id, and no field carried `aria-describedby`: a screen reader read the confirmation box of a transfer without the warning that the old address loses the license. Now each help text has an id and its field names it: the confirmation box of a transfer (`wplc_confirm_move`) the warning `ui.move_warning` (with `ui.move_not_live` when shown), the beta box (`wplc_beta`) `ui.beta_help`, the key field of an activated site `ui.key_hidden`, the choice "Type of this site" (`wplc_environment`) and the field for the installation ID of the live site (`wplc_staging_parent`) `ui.site_type_help`.
- Changed: the note "The license key is not stored on this site…" (`ui.key_hidden`) stands directly under the key field, in the same form. Before, it was the last line of the first form (after "Remove license from this site"), the key field was in the second.
- Fixed: the message of a form action is announced. The notice at the top of the screen carries `role="alert"` for an error and `role="status"` for a success, and the id `{prefix}_license_message`.
- New: an error that one field can correct marks that field. `run_form_action()` returns the optional entry `field` (the `name` of the form field) next to `type` and `text`: the key field for `wplc_license_key_missing`, `invalid_key`, `invalid_activation` and `product_mismatch` of `activate` and `move`, `wplc_confirm_move` and `wplc_confirm_deactivate` for a missing confirmation, `wplc_staging_parent` for `wplc_staging_parent_missing`. On the next view the license screen gives that field `aria-invalid="true"` and adds the message to its `aria-describedby`; "Type of this site" is open when the marked field is inside. Every other error marks no field. `field` is only compared with the names of the fields of the screen, never printed.
- Fixed: the status table (and the table of the two addresses on a copy of the site) no longer carries `role="presentation"`. It is a table of names and values with row headers (`<th scope="row">`), not a layout table; the role hid the headers from a screen reader. Classes and markup are otherwise unchanged.
- Ids on the screen, all with the prefix of the add-on: `{prefix}_license_message`, `{prefix}_license_key_help`, `{prefix}_license_move_help`, `{prefix}_license_beta_help`, `{prefix}_license_site_type_help` (next to the existing `{prefix}_license_key`, `{prefix}_license_environment`, `{prefix}_license_staging_parent`).
- Not changed: field names, the two forms, the nonce, `handle_settings_form()`, the order of the buttons, every text. Admin notices outside of the license screen (`render_notice()`) are printed as before.
- No new or changed texts, no new setting, option, hook or error code. No **Action** needed for an add-on that prints the screen with `render_settings()`. An add-on with its own form can do the same with the new `field` entry (optional). Works with every server that answers API v1, as before.

## 2.5.1

- Fixed: a failed update no longer drops the update offer. `Updater::after_upgrade()` (action `upgrader_process_complete`) forgot the cached update data after every update run that named the add-on. WordPress fires that action after a failed update too: after every bulk run ("Update now" in the plugin list, the updates screen, most command line tools), whatever happened to each plugin, and after a single update whose installation failed. With the cache the last valid offer was gone, the one that is kept while the license server cannot be reached (since 2.0.3): after a failed update during an outage WordPress showed the update again only once the server answered.
- Now the cache is dropped only when the add-on on disk is another version than the running code. The `Version` header is read from the plugin file itself at that moment (not from the plugin list of WordPress, not from an opcode cache). In a bulk run WordPress keeps the result of each plugin to itself and the upgrader only carries the result of the plugin handled last, so the version on disk is the one sign that holds on every way (single update, bulk run, automatic update in the background). An error the upgrader or its skin reports for the add-on (single update, or the add-on handled last in a bulk run) keeps the cache also when files of the new version are already there, because WordPress restores the previous version on shutdown. When the version cannot be read (file missing or unreadable), the cache stays.
- Keeping the cache by mistake cannot offer a version that is installed already: an entry belongs to the installed version it was fetched for and is ignored as soon as the add-on runs as another version, and both `filter_update()` and WordPress offer only a version higher than the installed one. A successful update drops the cache as before.
- The comparison uses the setting `version` of the add-on (`LicenseClient::product_version()`). An add-on whose `version` differs from the `Version` header of its main file behaves as with 2.5.0 (the cache is dropped after every run); keep both equal, as the guide says.
- Not covered: an automatic update in the background that WordPress rolls back after the action, because the updated plugin causes a fatal error. The files were replaced when the action fired, so the cache is dropped; the offer returns with the next successful check.
- No change of the public interface (no new or changed method, setting, option, hook or error code), no new or changed texts. No **Action** needed. Works with every server that answers API v1, as before.

## 2.5.0

- New: with further server addresses (`fallback_urls`) the address that answered as the license API last is asked first. Before, every request started with the configured first address again: after a domain move with a dead old address each daily check in the background waited the full timeout of that address (15 seconds in WP-Cron and WP-CLI, 5 seconds for "Check now" and an activation) before the second one was asked. Now that wait is paid once. When the remembered address fails, the other addresses follow in the configured order. The configured first address is asked first again once a day (`LicenseClient::PRIMARY_RETRY_AFTER`, 86400 seconds after it was asked last), so a recovered first address is used again and nothing more is remembered.
- What is remembered: the position in the configured list, the time the first address was asked last and the checksum of the list, in the option `{prefix}_license_route` next to the credentials (not autoloaded; a network option in network mode). Never an address: a changed record can only choose among the configured addresses, and a record of another list (after an update of the add-on with new addresses) is ignored. It is written only when something changes, read only when a request is sent anyway, and not at all with a single address. `LicenseManager::uninstall()` removes it; releasing the license keeps it, because it belongs to the addresses, not to the license.
- What is accepted is decided by the signature, as before, whichever address answered; no request is added, a page view still asks nobody.
- Site Health → Info lists "License server address asked first" (`server_in_use`) while that is not the configured first address. New methods `LicenseClient::server_host_in_use()` and `forget_route()`.
- New: a server address that answers with a redirect (HTTP 3xx) has an error of its own, `wplc_server_redirects`, when no further address serves the API. Before, the license screen said "The request was answered by a firewall or security service" (redirect with an HTML body, `wplc_blocked_by_firewall`) or "unexpected error" (`wplc_http_error`). The new text names the configured address that redirected, says that the add-on does not follow redirects, and advises to install the current version of the add-on or to contact its vendor. License screen, the answer of "Check now" and of an activation, Site Health and Site Health → Info use the same text. Redirects are still never followed, and the target is neither shown nor stored: whoever answers at the old address chooses it. Error data: `status`, `server_address`. The state handling is unchanged (`keep`: the snapshot stays until its deadline, checks are repeated with the back-off); `deactivate()` no longer asks a second time with `POST` after a redirect with an HTML body.
- The text can be replaced with the setting `texts` like every other one (`error.wplc_server_redirects`); `%s` in it is replaced by the address, a text without `%s` or with a percent sign works too. New methods `LicenseClient::redirecting_address()` and `Messages::set_server_address()`.
- New texts for the add-ons to translate: `error.wplc_server_redirects`, `debug.server_in_use`.
- **Action** for an add-on that handles error codes itself: `wplc_server_redirects` replaces `wplc_blocked_by_firewall` or `wplc_http_error` for a 3xx answer. **Action** for an add-on that does not use `LicenseManager::uninstall()`: delete the option `{credentials option}_route` in the uninstall. Works with every server that answers API v1, as before.

## 2.4.3

- Changed: a further server address (`fallback_urls`) is also asked when an address answers, but not as the license API. Before, only an address without any HTTP answer (DNS, connection, timeout) was skipped; after a domain move the old address usually still answers, with a redirect or with another site, and the fallback was never asked. Not an answer of the license API: a redirect (3xx; redirects are still never followed), a body that is not a JSON object (the page of another web server, a parked domain, a gateway error page), a JSON object that is neither a signed envelope nor a REST error, and the REST error `rest_no_route` (a WordPress site that does not run the license server). An answer of the license API is final, also a refusal (4xx with a `code`), `rate_limited` or a server error with a `code`: no further address is asked. When no address serves the API, the answer of the first address that answered is reported, so the error codes are the same as without a fallback. Without `fallback_urls` nothing changes.
- What is accepted is decided by the signature, as before: every address must serve the same license server with the same signing key.
- No new texts. No **Action** needed. Recommended for a new add-on: a second host name on another domain in `fallback_urls` from the first release on (see "Moving the server to another domain" in `docs/CLIENT-INTEGRATION.md`). Works with every server that answers API v1, as before.

## 2.4.2

- Fixed: the license screen of the add-on is recognised also with `settings_parent => false` (CP-P6-09b, reported by captain-pro). Since 2.4.1 `catch_up()` checks at once only on the add-on's own license screen; it recognised that screen only when the library adds it to a menu itself (`settings_parent` set). An add-on that registers the screen itself under the same slug `{prefix-with-dashes}-license` (captain-pro's kernel, `settings_parent => false`) only scheduled the check there, so the screen showed the old status. Now the screen is recognised by the sanitized `page` parameter alone, whatever `settings_parent` is. `catch_up()` still runs on `admin_init` and checks the capability first.
- Translator comments in `Messages.php` write "email" and "for example". No changed texts, no **Action** needed. Works with every server that answers API v1, as before.

## 2.4.1

- Fixed: Enter in the key field of the license screen activates (CP-P5-08, reported by captain-pro). On an activated site the key field was in one form with "Save" (beta box), "Check now" and "Remove license from this site", and a browser sends the first submit button of a form on Enter, so Enter saved the channel or checked instead of activating the new key. The key field, "Activate" and "Type of this site" are now a form of their own (same `admin-post.php` action and nonce; `handle_settings_form()` and `run_form_action()` unchanged). The other buttons work by keyboard as before. The screens before the activation and of a copy of the site already had "Activate" as their first button.
- Fixed: the catch-up in the admin no longer waits for the license server (CP-P6-09, reported by captain-pro). When the daily check was overdue or a failed check was due again, the next admin page view asked the server synchronously; with an unreachable server each add-on held the page up to its HTTP timeout (six add-ons: up to 30 seconds). `catch_up()` now schedules a one-off event `{prefix}_license_check` (at most every 15 minutes, transient `{prefix}_license_recheck`, as the recheck after a clock correction) and starts WP-Cron in the background with `spawn_cron()`, at most once per request for all add-ons that embed the library (`$GLOBALS['wplc_client_cron_spawned']`, new constant `LicenseManager::CRON_SPAWNED_GLOBAL`; the name is the same in every exported copy). Not with `DISABLE_WP_CRON` (the system cron runs the event) or `ALTERNATE_WP_CRON` (WordPress runs it on the next page view). On the license screen of the add-on itself the check is still made at once; the daily check, "Check now" and the back-off after failed checks are unchanged.
- No new texts. No **Action** needed. An add-on that builds its own license form should put the key field and "Activate" in a form whose first submit button is `wplc_do=activate` (see "The license form" in `docs/CLIENT-INTEGRATION.md`). Works with every server that answers API v1, as before.

## 2.4.0

- New: beta versions by choice of the customer (SET-LIC-33). With the setting `allow_channel_choice => true` (default false) and `channel` `stable`, the license screen of an activated site shows the checkbox "Receive beta versions" (default off). The choice is stored per site (`{prefix}_license_channel`; a network option in network mode) and sent as `channel` with the update checks; changing it drops the cached update offer. The box is shown while the verified signed answer does not exclude beta: a server that limits beta lists the channels of the license in `update_channels` (planned with SET-LIC-20); without that list (every server so far) the box is shown, because those servers give beta to every client that asks. New methods `LicenseManager::update_channel()`, `beta_chosen()`, `offers_channel_choice()`, `choose_beta( bool )`; new form action `channel`. `channel => beta` in the build works as before.
- New: the environment of an activation can be chosen on the license screen when the detection from `wp_get_environment_type()` is wrong (SET-LIC-34): "Type of this site" with "Detected automatically" preselected, live, staging or development, and for a staging site the installation ID of its live site. The server decides as before; when it counts a staging request as a live site (address unrelated to the live site), the message says so and why, also with `409 site_limit`. A staging activation without a live site's ID on a site without any activation is stopped before the request (`wplc_staging_parent_missing`). New constant `LicenseClient::ENVIRONMENTS`; `run_form_action()` takes a fourth, optional parameter `$options` (`environment`, `staging_parent`, `beta`).
- New: brand values of the vendor (SET-LIC-35): setting `brand` with `support_email`, `support_url` and `key_placeholder` (default `WPLC-…`), and `LicenseManager::BUILD_BRAND`, which `bin/export-client.php --support-email= --support-url= --key-placeholder=` fills in the exported copy (`wplc-client-source.json` lists them under `brand`). The support contact is shown under the license screen and appended to the notices of a suspended or revoked license. New method `LicenseManager::brand()`.
- Site Health → Info lists the update channel (`channel`).
- New texts for the add-ons to translate: `error.wplc_staging_parent_missing`, `error.wplc_beta_unavailable`, `error.wplc_setting_not_saved`, `notice.support`, `ui.site_type`, `ui.site_type.detected`, `ui.site_type_help`, `ui.staging_parent`, `ui.saved.activated_as_live`, `ui.staging_counted_as_live`, `ui.channel`, `ui.channel.stable`, `ui.channel.beta`, `ui.beta`, `ui.beta_help`, `ui.save_channel`, `ui.saved.channel_beta`, `ui.saved.channel_stable`, `ui.support`.
- No **Action** needed: without the new settings an add-on behaves as with 2.3.0 (the license screen additionally offers "Type of this site", collapsed on a live site). Works with every server that answers API v1, as before.

## 2.3.0

- New: own texts of the product. `LicenseManager` (and `LicenseClient`) accept `texts`: an array code => text, or a callable that returns one, which replaces texts of the library (`notice.expired`, `ui.access_until`, `health.good_text` and so on; the codes are the keys of `Messages`). For a product whose license does not switch "premium features" on and off, for example one whose license only covers updates and support. Without `texts` nothing changes.
- Changed: stored credentials without a key hash (written by a library before 2.0, which was never delivered) no longer count as "this key is already active" for every key; the entered key is activated. No effect on credentials written by 2.x.
- No **Action** needed. Works with every server that answers API v1, as before.

## 2.2.0

- **Action:** the library needs PHP 8.5 or later, the newest PHP release line (2.1.1 ran on PHP 7.4). Raise `Requires PHP` of the add-on to at least 8.5 before you ship it with this version. No change of behaviour or of the API; works with every server that answers API v1, as before.
- **Action:** the library is supported on WordPress 7.0 or later (owner decision of 17 Nov 2026, uniform for all Captain plugins, add-ons and connectors). Raise `Requires at least` of the add-on to at least 7.0. The library does not check the WordPress version itself.

## 2.1.1

- Site Health test "License check" (`{prefix}_license_check`, Tools → Site Health → Status), added by `LicenseManager::register()`: *good* while the last successful check is at most 36 hours old, *recommended* when the last check failed, the check is overdue, the server no longer knows the activation, the site address changed or less than three days of the offline window are left, *critical* when the stored answer is `stale` or a signed answer released the activation. No key, secret or snapshot in the result. New public methods `LicenseManager::site_status_tests()` and `site_health_test()`, constant `LicenseManager::HEALTH_LOW_WINDOW`.
- New texts for the add-ons to translate: `health.good`, `health.failing`, `health.overdue`, `health.running_low`, `health.site_changed`, `health.stale`, `health.locked`, `health.good_text`, `health.failing_text`, `health.overdue_text`.
- First release as a separate package (`license-client-2.1.1.zip`) with the export script, this changelog and a contract test (`bin/client-contract-test.php`).

## 2.1.0

- Offline window: a stored answer is also `stale` (reason `clock_ahead`) as soon as the local time is later than its signed `cache_expires_at` plus one day (`LicenseManager::OFFLINE_TOLERANCE`, filter `{prefix}_license_offline_tolerance`, at most seven days). Resetting the unsigned clock fields in the database no longer revives an old signed answer. New `LicenseStatus::$reason`.
- Signed `409 site_mismatch`: a verified answer removes only the local credentials (`status: removed_locally`, `reason: site_mismatch`, `LicenseClient::is_signed_site_mismatch()`); an unsigned 409 of an older server keeps them.
- API requests use `wp_safe_remote_request()`. A license server on a local or private address needs `{PREFIX}_LICENSE_DEV` or the filter `{prefix}_license_allow_local_server`. New `LicenseClient` argument `allow_local_server`.
- Site Health section under Tools → Site Health → Info (`LicenseManager::debug_information()`).
- **Action:** "Remove license from this site" needs a confirmation; `run_form_action( 'deactivate', '', true )` for callers without the form.
- No translation before `init`: errors created that early carry their code as message; `LicenseManager::error_text()` and `Messages::ready()`.
- A signed answer that cannot be stored no longer leaves an older state that granted more in charge (`wplc_state_not_saved`).

## 2.0.3

- Signed activation, entitlement and update answers must carry `product_key`; without it they are `wplc_response_invalid`.
- The `activation_id` of an activation answer must be a positive integer.
- **Action (test doubles):** `OptionStore::delete()`, `LicenseClient::forget()` and `LicenseManager::forget_locally()` return `bool`; subclasses of `OptionStore` must declare `delete(): bool`. `deactivate()` reports `wplc_credentials_not_removed` while the credentials stay.
- A failed update check keeps the last valid offer until it expires.

## 2.0.2

- Only the v2 response signature (`payload_signature_ed25519`, bound to the request nonce) is accepted.
- Network mode posts its form to `wp-admin/admin-post.php`; "transfer activation" asks for a confirmation; an immediate re-check after the clock went back; the site identity comes from the unfiltered `home` option; new setting `settings_url`.

## 2.0.1

- The offline window is measured from the signed `server_time`; a stored `fetched_at` in the future voids the snapshot.
- The server signature of the stored snapshot is checked on every read; without any Ed25519 implementation nothing is accepted (`wplc_ed25519_unavailable`).
- Update packages only over HTTPS, at most 100 MB (filter `{prefix}_license_max_package_bytes`).
- `deactivate()` keeps the credentials on an unsigned `site_mismatch` or `activation_not_found`; `LicenseManager::forget_locally()`.
- The filter `{prefix}_license_public_keys` only works with `{PREFIX}_LICENSE_DEV`.

## 2.0.0

- The `LicenseManager` facade: status, feature gate, stored signed snapshot, daily check, notices, license screen, updater and uninstall. `LicenseClient` keeps the 1.x helpers `check_entitlements_envelope()`, `verify_cached_envelope()` and `verified_server_data()`.
