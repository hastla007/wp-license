# Product repositories and the license client

## Who carries the client

Decision of 13 Nov 2026 (`docs/IMPLEMENTATION-PLAN.md`): the three core plugins stay free and ungated and are published on WordPress.org. They contain **no** license client, no entitlement check, no custom updater and no call to the license server. The client library (`src/Client/`, see [CLIENT-INTEGRATION.md](CLIENT-INTEGRATION.md)) is bundled only in the separate premium add-on of each product.

| Product | Core plugin (free) | Premium add-on | Product key of the add-on (decided 14 Nov 2026) |
| --- | --- | --- | --- |
| Voucher Captain | [wp-couponmaster](https://github.com/hastla007/wp-couponmaster) | `addons/voucher-captain-pro` in [captain-pro](https://github.com/hastla007/captain-pro) | `voucher-captain-pro` |
| Pass Captain | [wp-passmaster](https://github.com/hastla007/wp-passmaster) | `addons/pass-captain-pro` in captain-pro | `pass-captain-pro` |
| Affiliate Captain | [wpaffiliatemaster](https://github.com/hastla007/wpaffiliatemaster) | `addons/affiliate-captain-pro` in captain-pro | `affiliate-captain-pro` |

The product keys are fixed (decision of 14 Nov 2026) and follow the rule "product key = folder of the add-on = text domain": `voucher-captain-pro`, `pass-captain-pro`, `affiliate-captain-pro`. The key in the add-on, in the catalog of the shop and the top-level folder of every release ZIP must be the same.

The library is written for PHP 8.5 (since 2.2.0; the owner decided on 16 Nov 2026 that every Captain plugin requires the newest PHP version) and WordPress 7.0 (owner decision of 17 Nov 2026, uniform for all Captain plugins, add-ons and connectors), and needs neither WooCommerce nor a class of the license server.

### Project connectors

The second group of users are the project connectors (decision 17, [TODO.md](TODO.md) section 15): plugins built for one client, such as the connectors for BoatingSchool and LearnBoating. Each connector is its own project product with its own product key (key = folder = text domain, e.g. `learnboating-form-connector`), its own catalog file and entitlement prefix, and a license the owner issues by hand ([ENTITLEMENTS.md](ENTITLEMENTS.md#creating-a-project-product)). It carries its own copy of the library under its own namespace, exported like an add-on's (captain-pro delivers the export, `build/lib/ClientExporter.php`), and keeps its own options, named after its option prefix.

A connector and a Pro add-on on the same website are two independent clients: two installations, two activations, and each takes one place of the live-site limit of its own product only. Revoking or suspending one license leaves the other valid, and a key of one product is refused by the other client (`product_mismatch`). `tests/integration/ProjectConnectorClientIntegrationTest.php` runs this with the library of this repository for the Pro add-on and the copy vendored into the starter (`Vendor\Product\Premium\Client`) for the connector.

## Earlier pull requests against the core plugins

Before that decision, each core repository received a pull request from a branch `codex/wplc-client` (wp-couponmaster #10, wp-passmaster #20, wpaffiliatemaster #9) that added a license screen and an older copy of `LicenseClient` to the **core** plugin. They contradict the decision and must not be merged into a core plugin. They also predate version 2.0.0 of the library and its contract (server signature, signed offline window, site address, updater). Their state is not tracked in this repository.

## What an add-on has to do

Per add-on, in its own repository (the tasks are listed there, section "Premium add-on"):

1. Export the library under the add-on's namespace (`php bin/export-client.php`), or scope it in the add-on's build.
2. Add the three glue files of the example in [CLIENT-INTEGRATION.md](CLIENT-INTEGRATION.md): configuration, `register()` in the main file, `uninstall.php`.
3. Add the `Update URI` header with the stable host name of the license server and pin the public key of the server.
4. Gate the premium features with `is_entitled()` using the keys of [ENTITLEMENTS.md](ENTITLEMENTS.md).
5. Decide the multisite mode (per site or per network) before the first release.
6. Run the quick start of the integration guide against a test shop: activation, staging copy, release, update, expiry.

## Updating the library in an add-on

The library has one version for all its classes (`LicenseManager::VERSION`). To update an add-on, run the export again from the wanted tag of this repository and release the add-on. There is no shared package and no automatic distribution: each add-on ships the copy it was tested with.

## Where a copy comes from

Every export writes `wplc-client-source.json` next to the copied files. A receiver reads the origin of its copy from this file and does not write it down by hand:

| Field | Meaning |
|---|---|
| `version` | `LicenseManager::VERSION` of the copied library. |
| `source_commit` | Commit of this repository the copy was made from: from `--source-commit=`, from `SOURCE.json` of the library package `license-client-<version>.zip`, or from Git when the export runs in a checkout of this repository. `unknown` when none of them is available (the script prints a note). |
| `source_modified` | `true` when the source files differed from that commit (uncommitted changes, or an edited unpacked package). |
| `content_sha256` | Checksum of the seven source files before the export. For a published version it equals the line of that version in `packaging/client/checksums.json`. |
| `namespace`, `text_domain` | The values the export was run with. |
| `brand` | Since 2.4.0, only when given: the brand values the export wrote into `LicenseManager::BUILD_BRAND` (`support_email`, `support_url`, `key_placeholder`). |
| `files` | SHA-256 of every exported file, to check later that the copy was not edited. |

Content and version number belong together: `packaging/client/checksums.json` holds one checksum per published version, `bin/package-client.php` refuses to build a package whose content is not listed under its version, and `ClientPackageTest::test_pk06_content_and_version_number_belong_together` fails as soon as `src/Client` changes while `VERSION` stays the same. A change of the library therefore needs a new `VERSION` in every class, a section in `packaging/client/CHANGELOG-CLIENT.md` and a new line in `checksums.json`; existing lines are never changed. The list starts with 2.2.0: version 2.1.0 existed with three different contents (16 Nov 2026), which is what this rule prevents. The copy vendored into the starter by `examples/premium-addon-starter/bin/vendor-client.php` names the SHA-256 of each source file in its file header.

## Status

Stand 23 Nov 2026 (captain-pro `main` `4abdee4`):

- Six add-ons exist in [hastla007/captain-pro](https://github.com/hastla007/captain-pro): `voucher-captain-pro`, `pass-captain-pro`, `affiliate-captain-pro`, `form-captain-pro`, `review-captain-pro` and `workflow-captain-pro`. Each is built with a copy of this library from `packages/license-client` there (version 2.2.0 from commit `ec9220d0` of this repository, recorded in its `SOURCE.md`; 2.3.0, 2.4.0, 2.4.1 and 2.4.2 have not been taken over yet), a license screen, the updater and a catalog file. Pass, Form and Review Captain Pro and four functions of Affiliate Captain Pro are released by the owner; Voucher Captain Pro, Workflow Captain Pro and five further Affiliate functions are built but held back (their catalog entries stay `planned`).
- captain-pro runs its add-ons against the code of this server in its own test run. `tests/Api/ServerClientInteropTest.php` in this repository checks the signature contract with the copy of the library used there.
- Not done: no add-on has talked to a **deployed** license server. The server address and the pinned public key in the add-ons are placeholders until the permanent host name is decided (B-15 in [TODO.md](TODO.md)); no add-on release has been built for sale.
- Since 23 Nov 2026 captain-pro `main` also builds `form-captain-pro`, `review-captain-pro` and `workflow-captain-pro` (Workflow held back by the owner); the catalog files of Affiliate, Voucher, Pass, Form and Review under `catalogs/` are copies of that build (PROD-02 in [TODO.md](TODO.md)). `course-captain-pro` is not built yet.
- To do in captain-pro for library 2.4.0 (SET-LIC-33, -35): refresh `packages/license-client` from a tag with 2.4.0 (`bin/export-client.php`, which records the origin in `wplc-client-source.json`); pass the brand values of the Captain add-ons to the export (`--support-email=`, `--support-url=`, `--key-placeholder=`) or as `brand` in each add-on's configuration, within the white-label concept there (`docs/WHITE-LABEL.md`); set `allow_channel_choice => true` in each Captain add-on (owner decision E-05 of 23 Nov 2026: the customer turns beta on; the server side is done since 23 Nov 2026, SET-LIC-20: the signed answers carry `update_channels`, and a license whose plan has no beta right gets stable releases even when it asks for beta); add the 19 new texts of 2.4.0 to the German catalogs of each add-on (`de_DE` du, `de_DE_formal` Sie).
- Library 2.4.1 (24 Nov 2026) fixes the two faults captain-pro reported for its six add-ons: CP-P5-08 (Enter in the key field of the license screen ran "Save" of the beta box or "Check now" instead of "Activate"; the key field now has its own form) and CP-P6-09 (the catch-up in the admin asked the license server synchronously, up to the HTTP timeout per add-on; it now schedules a WP-Cron event and starts WP-Cron in the background once per request for all add-ons). To do in captain-pro: take over 2.4.1 instead of 2.4.0 (same steps as above; `bin/export-client.php` from a tag with 2.4.1); no new texts. Where an add-on builds its own license form (kernel form), put the key field and "Activate" in a form whose first submit button is `wplc_do=activate`; E2E steps that waited for the synchronous catch-up on an admin page must run the event `{prefix}_license_check` (WP-Cron, or `wp cron event run`) or open the add-on's own license screen, which still checks at once.
- Library 2.4.2 (24 Nov 2026) fixes CP-P6-09b, reported by captain-pro: the add-on's own license screen was recognised only with `settings_parent` set; captain-pro's kernel registers the screen itself (slug `{prefix}-license`, `settings_parent => false`), so opening it only scheduled the check. It is now recognised by its page slug. To do in captain-pro: take over 2.4.2 instead of 2.4.1 or 2.4.0 (same steps as above; `bin/export-client.php` from a tag with 2.4.2); no new or changed texts (only translator comments say "email" and "for example").
- Shorter license keys (T-106, server only, 24 Nov 2026): new keys have 34 characters (`WPLC-XXXXX-XXXXX-XXXXX-XXXXX-XXXXX`), older ones keep 106 and stay valid. No new library version: every 2.x sends the key as typed. To check in captain-pro: the kernel's own license form and any add-on form have no `maxlength`, `pattern` or length/regex check on the key (both 34 and 106 characters must pass); placeholders, help texts, screenshots and documentation that show a 106-character key or `WPLC-<UUID>-…` show the short form; test fixtures and E2E steps that build or parse keys (for example a regex on `[0-9A-F]{64}`) accept both formats; anything that treats the first 13 characters of a key as the license reference does so only for 106-character keys.
- Stand 30 Nov 2026 (captain-pro `main` `0eeaf23`, read only): `packages/license-client` there is library 2.4.2, byte-identical with `src/Client` of commit `40eb158e` of this repository, and all six add-ons set `allow_channel_choice => true`; the German catalogs there (`languages/de_DE.po`, `de_DE_formal.po`) translate all 171 texts of the library. The to-do lines above for 2.4.0 to 2.4.2 are done.
- Library 2.4.3 (30 Nov 2026, B-15): a further address in `fallback_urls` is also asked when the first one answers but not as the license API (redirect, another web server, WordPress without the license server). To do in captain-pro: take over 2.4.3 (`bin/export-client.php` from a commit with 2.4.3; no new or changed texts) and, once the owner has named the host names (B-15), set `server_url` to the permanent host name and `fallback_urls` to a second host name on another domain in every add-on; today the add-ons carry the placeholder `https://license.example.com`.
- Library 2.5.0 (30 Nov 2026, proposal 4 of the check on a real site): with `fallback_urls` the address that answered last is asked first; the first address is tried again once a day; one new option `{prefix}_license_route`, removed by `LicenseManager::uninstall()`. A server address that redirects has a text of its own (`error.wplc_server_redirects`, proposal 3) in place of "answered by a firewall". To do in captain-pro: take over 2.5.0 (`bin/export-client.php` from a commit with 2.5.0, so `wplc-client-source.json` names it) and translate the new texts in `languages/de_DE.po` and `de_DE_formal.po` (listed in `packaging/client/CHANGELOG-CLIENT.md` under 2.5.0). The kernel calls `LicenseManager::uninstall()`, so nothing else changes there; the effect shows once the add-ons carry two addresses (B-15).
- Library 2.5.1 (7 Dec 2026, reported by the Workflow session from an end-to-end run "Pro update over HTTPS"): a failed update no longer drops the cached update offer (`Updater::after_upgrade()`); it is dropped only when the add-on on disk is another version than the running code. To do in captain-pro: take over 2.5.1 (`bin/export-client.php` from a commit with 2.5.1, so `wplc-client-source.json` names it; all six files of `src/Client` change, five of them only in `VERSION`, the behaviour only in `Updater.php`). No new or changed texts, no change of the public interface, nothing to adapt in the kernel. Each add-on must pass the same `version` as the `Version` header of its main file, as before.
- The library is covered by unit tests and by integration tests against the REST server of this plugin, including an update installed by the WordPress upgrader.
