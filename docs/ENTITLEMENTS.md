# Entitlements

Entitlements are the feature rights a license grants. The server stores them per license and sends them, signed, in the `entitlements` object of an activation and of every entitlement check ([API-V1.md](API-V1.md)). A premium add-on asks `LicenseManager::is_entitled( 'pass.waiting_room' )` ([CLIENT-INTEGRATION.md](CLIENT-INTEGRATION.md)).

## Core plugins are free and ungated

Decision of 13 Nov 2026: the core plugin of each product stays completely free, with no license check and no locked features, so it can be published on WordPress.org. Consequences:

- Core features have **no** entitlement keys. Nothing in a core plugin asks the license server for anything.
- Entitlement keys exist only for features that ship in the separate premium add-on.
- An expired or missing license can only switch add-on features off. It never changes what the core plugin does, and it never removes or hides data the customer already created (vouchers sold, tickets issued, partners, reports).

## What the server delivers

`entitlements` is a JSON object: key → value. It is **empty whenever the license grants no access** (`access: false`: expired after the grace period, suspended, revoked, pending, released installation).

| Value | Example | How a client reads it |
| --- | --- | --- |
| `true` | `"pass.waiting_room": true` | The feature is granted. This is what a ticked feature of a plan becomes. |
| number | `"sites.live_limit": 3` | A limit. `is_entitled()` is true for a number above zero; read the number with `status()->entitlement( $key )`. |
| string | `"support.level": "standard"` | Information. `is_entitled()` is false for a string; read it with `entitlement()`. |
| `false`, `0`, `null`, absent key | | Not granted. |

Two keys are part of every plan and are not feature gates:

- `sites.live_limit` (number): live-site limit of the plan. The limit that is enforced is `site_limit` of the signed data; do not count sites in the add-on.
- `support.level` (string): support level of the plan.

Values that cannot be encoded as JSON (a number that is too large) are refused when a plan is saved and left out of the answer.

A client must **fail closed**: an absent key, an unexpected type or data without `access: true` means "not granted". It must authorize by key, never by the label of a feature or by the name of a plan.

## How long a client may rely on them: the offline window

A client may keep the last signed answer and use it while the server cannot be reached. That snapshot is valid until its signed **`cache_expires_at`**: 14 days after the answer (`server_time`), but never later than `access_until`, the time at which the license stops granting access if nothing changes. This is the only definition of the "maximum offline window"; there is no separate setting on the client.

- The deadline is taken from the signed data of the stored snapshot. It is not restarted by later, failed requests.
- A client must not cut it down to `paid_until` on its own: during the renewal grace period `access_until` is later than `paid_until`, and an honest customer would be locked out.
- After the deadline the client treats the license as without access until it receives a new signed answer.
- Only a signed answer may take rights away before the deadline.

The shop can change the 14 days with the setting "Offline period of customer sites" (2 to 90 days; a stored 1 counts as 2) or the filter `wplc_offline_cache_days`, which decides last.

**The clock of the customer site** (client library 2.1.0, decision of 16 Nov 2026). The client measures the window from the signed `server_time` plus the local time that passed since the answer was stored, so a wrong time zone or a clock that is behind does not shorten it. On top of that there is an absolute limit that does not depend on anything stored next to the snapshot: the snapshot is void (state `stale`, reason `clock_ahead`) as soon as the local UTC time (`time()`) is later than the signed `cache_expires_at` plus a **tolerance of one day**. The tolerance is the constant `LicenseManager::OFFLINE_TOLERANCE`; an add-on can change it with the filter `{prefix}_license_offline_tolerance` (seconds), but never beyond seven days (`LicenseManager::MAX_OFFLINE_TOLERANCE`) or below zero. Consequences:

- A clock that is constantly wrong does not matter as long as it is behind, or ahead by at most the tolerance.
- A clock that is ahead by more than the tolerance shortens the offline window by the difference. A clock that is ahead by more than 14 + 1 days makes every snapshot `stale` right after the check that stored it; the license screen and the notice then say "the clock of this site is ahead, or the offline period has expired".
- Someone who can write the options of the site can no longer extend the window by resetting the unsigned fields `fetched_at`, `clock_high` and `server_time_max` (audit of 16 Nov 2026): once the local time is past `cache_expires_at` plus the tolerance, only a new signed answer, or a system clock that is set back, makes the snapshot usable again.

**Released activations and the retention of their rows.** A released activation (customer account, admin, replacement, end of the license) keeps its row with `status = deactivated`; every signed request of that installation is answered with a signed refusal, and the client locks at once. Only when the row is deleted does the server answer an unsigned `401 activation_not_found`, which the client may not trust and which therefore leaves the snapshot in force until its `cache_expires_at`. Keep the retention of deactivated activations (settings `activations` and `inactive_activations` of the data retention, default 365 days) **never shorter than the offline window** (14 days, or the value of the setting "Offline period of customer sites" or of `wplc_offline_cache_days`).

## Dates

All date-time values of the API (`paid_until`, `access_until`, `grace_until`, `server_time`, `cache_expires_at`, `deactivated_at`) are **UTC** in the form `YYYY-MM-DD HH:MM:SS`, without a time zone suffix. Parse them as UTC (`strtotime( $value . ' UTC' )`) and convert for display. `paid_until`, `access_until` and `grace_until` can be `null`.

## Product keys (decided 14 Nov 2026, T-158)

The product key on a license product in the shop and the key the premium add-on sends must be identical. Key = add-on folder = text domain; the add-ons live in hastla007/captain-pro. Each key maps to one entitlement prefix. Products, prefixes, keys and labels are not part of the server code: they come from the catalog file each add-on ships (`wplc-catalog.json`, [CATALOG-FILE.md](CATALOG-FILE.md)); the table below is what the catalog files of the Captain products contain (`catalogs/` in this repository until captain-pro delivers them). Further products are added by importing their file; the filter `wplc_known_product_keys` still works.

| Product | Product key | Entitlement prefix | Premium add-on |
|---|---|---|---|
| Pass Captain | `pass-captain-pro` | `pass.` | `pass-captain-pro` |
| Affiliate Captain | `affiliate-captain-pro` | `affiliate.` | `affiliate-captain-pro` |
| Form Captain | `form-captain-pro` | `form.` | `form-captain-pro` |
| Review Captain | `review-captain-pro` | `review.` | `review-captain-pro` |

The product editor suggests these keys. The plan key (`single`, `business` or `agency`, see [Plans and entitlements](#plans-and-entitlements)) is set per product or variation and is independent of the product key.

Planned add-ons, not released and not for sale yet (status `planned` in their catalog file): `voucher-captain-pro` (`voucher.`; built in captain-pro, but held back by the owner), `workflow-captain-pro` (`workflow.`; built, held back), `course-captain-pro` (`course.`; built in captain-pro since `08e1c7c`, held back as a whole until the owner releases it).

## Identifier rules

- Prefix keys by product: `affiliate.`, `pass.`, `form.` or `review.` (planned: `voucher.`, `workflow.`, `course.`). One prefix belongs to one product.
- Use lowercase snake_case after the prefix; never reuse a key for different behavior.
- Server plans return a boolean or a documented numeric limit. Clients fail closed for new premium features when an entitlement is absent or invalid.
- Plan key/SKU assignment is a separate configuration step; the tables below are the decided model, not live catalog data.
- Site counts are license limits, not feature entitlements. Staging does not consume another live site.
- The keys the shop offers as tick boxes in the product editor come from the imported catalog files (`WPLC\Catalog\CatalogStore`, read by `WPLC\Catalog\EntitlementCatalog`; filter `wplc_entitlement_catalog`). A key is offered when its product and the key itself have the status `available`. Further keys and numeric limits can be entered as JSON.
- A license stores a snapshot of its plan's entitlements. A plan change (upgrade, downgrade at the next renewal, administrator change) replaces the whole snapshot with the new plan's entitlements; clients see the change at their next entitlement check, without re-activation. A lower live site limit deactivates no site, it only blocks new activations (see [RENEWALS.md](RENEWALS.md#plan-changes)).

## Changing a plan that licenses already use (A-23)

Saving a plan in the product editor (or the catalog CSV import) changes what **new** licenses get. Existing licenses keep the snapshot from their purchase or last plan change, also when they renew; a customer's rights never change behind their back. To give existing licenses a feature or a higher site limit that their plan gained, run the opt-in sync:

```
wp wplc sync-entitlements --product=voucher-captain-pro --plan=business          # dry run: lists every license that differs
wp wplc sync-entitlements --product=voucher-captain-pro --plan=business --apply  # writes the changes
```

- The plan of a license is the catalog mapping of the product it renews with (its product key, plan key and billing interval must still match); licenses without one are reported as "no current plan" and left alone. Only `active` and `past_due` licenses are changed.
- The whole snapshot is replaced, the same way as for a plan change. A change that takes something away (a removed or switched-off feature, a lower number, a lower support level, any changed text value) is skipped and reported unless `--allow-reductions` is given. Check your terms before taking rights away from paying customers.
- `--license=<id>` syncs one license; `--max-rows` and `--after-id` split large runs. Without `--apply` nothing is written. The command ends with exit code 1 while licenses remain that differ from their plan.
- Each change is audited as `license_entitlements_synced` (before and after values of the changed keys) and fires `wplc/license_entitlements_synced`. Clients see it at their next entitlement check.

## Plans and entitlements

Decided on 14 Nov 2026 (captain-pro `docs/TARIFE.md`, `docs/PREMIUM-ENTSCHEIDUNGEN.md`): **every product has the same three plans, and every plan of a product contains every premium function of its add-on.** Plans differ only by the number of live sites; the support level `priority` of `agency` is planned but not offered at the start (see below the table).

| Plan key | Name | Live sites (`sites.live_limit`) | Support (`support.level`) |
|---|---|---:|---|
| `single` | Single | 1 | `standard` |
| `business` | Business | 5 | `standard` |
| `agency` | Agency | 25 | `standard` at the start (later `priority`) |

Owner decision of 8 Dec 2026: at the start every product has the support level `standard` in all three plans, `agency` included; `priority` is offered nowhere for now. The plans change to `priority` for `agency` only when there is capacity for priority support. The server keeps the value `priority` as a possible support level.

Prices are not part of this document. The prices proposed in captain-pro `docs/TARIFE.md` are not confirmed yet (see "Offene Entscheidungen" in [TODO.md](TODO.md), T-42). Confirmed by the owner on 16 Nov 2026 are only the prices of the planned Form Captain Pro: 59, 129 and 249 EUR per year net, plus VAT, for `single`, `business` and `agency` (owner decision of 16 Nov 2026, corrected from gross to net). Confirmed on 23 Nov 2026 (E9/F-19): Workflow Captain Pro costs 129, 229 and 399 EUR per year net, plus VAT, for `single` (1 site), `business` (5 sites) and `agency` (25 sites), with the same Pro features in every plan. Also decided on 16 Nov 2026: all prices of all Pro add-ons and plans are net, plus VAT; the amounts of the other products (except Form and Workflow) stay unconfirmed.

The keys below are the ones the product editor offers as tick boxes (`WPLC\Catalog\EntitlementCatalog::all()`, filled from the catalog files). A key has the status `available` only when the premium add-on ships the function; the core plugins have no keys. The labels (English, `de_DE`, `de_DE_formal`) are in the catalog files, not in the translations of the server.

| Product (product key) | Keys in every plan (`single`, `business`, `agency`) | State of the add-on (captain-pro) |
|---|---|---|
| Affiliate Captain Pro (`affiliate-captain-pro`) | `affiliate.webhooks`, `affiliate.white_label_portal`, `affiliate.extended_api`, `affiliate.leaderboard`, `affiliate.multi_tier`, `affiliate.multiple_programs` | Built. Leaderboard, sub-affiliates and several partner programs are released since the build of captain-pro `94a0cd0` (owner decision F3 of 30 Nov 2026, after the check against the real core). Three further functions are built but held back (status `planned`, next section): the PayPal payouts (decision F4 of 30 Nov 2026; offered until `0eeaf23`), store credit and Stripe Connect. |
| Pass Captain Pro (`pass-captain-pro`) | `pass.waiting_room`, `pass.write_api`, `pass.white_label` | Built. Two further functions are built but held back in the build of captain-pro (see the planned keys below): the card terminals since `0eeaf23`, until a test with real providers has passed, and the e-invoices since `94a0cd0` (owner decision F1 of 30 Nov 2026; offered until `0eeaf23`). |
| Form Captain Pro (`form-captain-pro`) | `form.webhooks`, `form.advanced_logic`, `form.pdf`, `form.uploads`, `form.multi_step`, `form.woocommerce_questionnaires` | Built and released by the owner (catalog file from the captain-pro build). |
| Review Captain Pro (`review-captain-pro`) | `review.platform_sync`, `review.review_requests`, `review.advanced_widgets`, `review.analytics`, `review.suite_integrations`, `review.custom_connectors` | Built and released by the owner (catalog file from the captain-pro build); replies on the platforms follow after the MVP. |
| Voucher Captain Pro (`voucher-captain-pro`) | none yet | Company orders, wallet passes, SMS delivery and white label are built in captain-pro, but the owner holds the add-on back (decision H1): product status `planned`, all six keys of the catalog file `planned` (next section): the four built functions, plus accounting exports and settings for several sites, which are reserved. Nothing can be sold for it yet. |
| Workflow Captain Pro (`workflow-captain-pro`) | none yet | Built in captain-pro, held back by the owner (product status `planned` in the catalog file). The product key resolves to the prefix `workflow.`; the product editor does not suggest it and offers no key for it. Nine `workflow.*` keys are reserved (next section). |
| Course Captain Pro (`course-captain-pro`) | none yet | Built in captain-pro since `08e1c7c` (30 Nov 2026), held back as a whole: Course Captain is not published and the release by the owner is pending (product status `planned`, field `held` of the catalog file). The product key resolves to the prefix `course.`; the product editor does not suggest it and offers no key for it. Its two keys (memberships, and WooCommerce orders and Voucher Captain codes, each as access source) are reserved (next section). Nothing can be sold for it yet. |

Support is the plan attribute `support.level` (`standard` or `priority`) and nothing else (owner decision of 16 Nov 2026, R-24). The three former keys `*.priority_support` (one each for `affiliate.`, `voucher.` and `pass.`), which no add-on checked, are no longer in the catalog. A plan or license that still stores one keeps it in the advanced JSON field; it has no effect.

Plan keys and product keys are assigned in the product editor or by the catalog CSV ([CATALOG-CSV.md](CATALOG-CSV.md)). The server does not enforce the three plan keys: a shop can name plans differently, and a custom key is only a label. Clients must authorize by entitlement key, never by plan key.

## License Captain as a product (PROD-07, INH-10)

The license server itself is sold in the owner's shop (owner decisions of 25 Nov 2026, recorded in [TODO.md](TODO.md), section 14): name **License Captain** (PROD-05), product key **`license-captain-server`** (INH-07). It is the same plugin as every buyer gets; there is one edition (E-01).

| Plan key | Name | Live shops (`sites.live_limit`) | Price per year |
|---|---|---:|---:|
| `single` | Single | 1 | 199 EUR |
| `business` | Business | 5 | 399 EUR |
| `agency` | Agency | 25 | 799 EUR |

- **Prices** are net, plus VAT (as for all products since 16 Nov 2026). Billing interval: one year (E-03).
- **Plan keys** are the three keys of [Plans and entitlements](#plans-and-entitlements) with the same site limits, so the server product needs no model of its own; the owner named prices and shop counts, no other plan names, so the names stay Single, Business and Agency. `support.level` follows the same model (`standard` in all three plans at the start, owner decision of 8 Dec 2026).
- **What counts as a site:** one live installation of the server, i.e. one shop, is one live site of the license; each live shop may run one staging copy free of charge (E-02; global setting "Staging sites per live site", default `1`, or "Rules of this plan" on the product).
- **No entitlements.** Every plan contains the whole server; the license of the server gates updates and support only, never a function (PROD-06/INH-06). The catalog file therefore lists no entitlement key.
- **After expiry** the server keeps working unchanged; only updates and support end. This is the built rule of the server's own update path (INH-06): nothing in the server asks its own license (`SelfLicenseIntegrationTest::test_the_shop_works_fully_without_a_valid_own_license`), and the license screen says "the license has expired. The plugin keeps working with all its functions; updates and support are no longer available" (`SelfLicense::texts()`, `notice.expired`).
- **Catalog file:** `packaging/server-product/license-captain-server.json` (format [CATALOG-FILE.md](CATALOG-FILE.md); product key, prefix `license_captain`, no entitlements, the three plan names in English and both German forms). Prices are not part of a catalog file; they are set on the WooCommerce products. The file is for the owner's shop only: it does not lie under `catalogs/`, so schema step 24 never imports it into a buyer's installation, and `bin/build-zip.sh` does not copy `packaging/`; `bin/check-zip-contents.php` refuses `packaging/` and any `license-captain-server.json` in a package (`ServerProductCatalogTest`, `ReleasePackageTest::test_no_package_carries_the_catalog_file_of_the_server_product`). The owner imports it by hand: `wp wplc catalog import packaging/server-product/license-captain-server.json` (or WooCommerce → License catalog files).
- **In the owner's shop**, three WooCommerce products (or one variable product) with product key `license-captain-server`, plan keys `single`/`business`/`agency`, live site limit 1/5/25, interval one year, and the prices above. The sold copies ask that shop for updates once its address and public key are known (INH-08, INH-09; [PRODUCTION-OPERATIONS.md](PRODUCTION-OPERATIONS.md), "Updates of the plugin from a license server").

## Planned, not deliverable yet

These keys are reserved for functions that are planned but that no released add-on checks. They are **not** offered in the product editor and not shown in the pricing table (status `planned` in the catalog file, `EntitlementCatalog::planned()`), so that a shop does not sell what does not exist. A shop that ships such a function itself can offer them with `add_filter( 'wplc_offer_planned_entitlements', '__return_true' );`.

| Key | Planned function |
|---|---|
| `affiliate.automated_payouts` | Automatic payouts through PayPal; built, held back by the owner since captain-pro `94a0cd0` until a test in the PayPal sandbox has run and the tax question of payouts is answered (decision F4 of 30 Nov 2026). Offered until `0eeaf23`. |
| `affiliate.store_credit` | Payouts as store credit (WooCommerce coupons); built, held back by the owner (H1) until the tax effect and the expiry of the credit are reviewed |
| `affiliate.stripe_connect` | Payouts through Stripe Connect; built, held back by the owner (H1) until a test with a Stripe test key has run |
| `affiliate.automation` | Affiliate Captain Pro: automation rules for partners and commissions |
| `affiliate.fraud_rules` | Affiliate Captain Pro: extended fraud rules |
| `affiliate.accounting_export` | Affiliate Captain Pro: accounting export (DATEV, lexoffice, sevDesk) |
| `pass.e_invoicing` | Pass Captain Pro: e-invoices (XRechnung 3.0 as UBL and CII XML, ZUGFeRD PDF/A-3 with the XML embedded); built, held back by the owner since captain-pro `94a0cd0` until the core fix for the VAT per rate in invoice corrections is released and the legal review is done (decision F1 of 30 Nov 2026). Offered until `0eeaf23`. |
| `pass.card_terminal` | Pass Captain Pro: card terminals at the box office (Stripe Terminal, SumUp); built, held back by the owner until a test with real providers has passed (captain-pro decision P6-03) |
| `pass.template_designer` | Pass Captain Pro: designer for tickets, documents and emails |
| `pass.cancellation_rules` | Pass Captain Pro: cancellation rules (tiers, fees, exceptions) |
| `pass.accounting_exports` | Pass Captain Pro: accounting exports for further programs |
| `pass.settings_sync` | Pass Captain Pro: settings for several sites (distribute and lock) |
| `pass.e_invoice_network` | Pass Captain Pro: e-invoices through a network (Peppol, SdI) |
| `voucher.bulk_orders` | Voucher Captain Pro: company orders (many vouchers from a CSV list); built, held back (H1) |
| `voucher.wallet_passes` | Voucher Captain Pro: Apple and Google Wallet passes for vouchers; built, held back (H1) |
| `voucher.sms_delivery` | Voucher Captain Pro: voucher link by SMS; built, held back (H1) |
| `voucher.white_label` | Voucher Captain Pro: white label, own product name and logo (owner decision E2 of 16 Nov 2026); built, held back (H1) |
| `voucher.accounting_exports` | Voucher Captain Pro: accounting exports (DATEV, lexoffice, sevDesk) |
| `voucher.network_settings` | Voucher Captain Pro: settings for several sites (distribute and lock) |
| `course.membership` | Course Captain Pro: memberships as access source; built, held back with the add-on until the owner releases it (catalog file from the captain-pro build `08e1c7c`) |
| `course.commerce` | Course Captain Pro: WooCommerce orders and Voucher Captain codes as access source; built, held back with the add-on until the owner releases it |
| `workflow.suite_integrations` | Workflow Captain Pro: integrations with the other Captain plugins |
| `workflow.webhooks` | Workflow Captain Pro: webhooks |
| `workflow.event_correlation` | Workflow Captain Pro: event correlation |
| `workflow.advanced_logic` | Workflow Captain Pro: advanced logic |
| `workflow.recipe_templates` | Workflow Captain Pro: recipe templates |
| `workflow.extended_logs` | Workflow Captain Pro: extended logs |
| `workflow.custom_connectors` | Workflow Captain Pro: runtime for custom connectors (the connectors of customer projects are products of their own) |
| `workflow.multisite_network` | Workflow Captain Pro: network-wide workflows in a multisite network |
| `workflow.branding` | Workflow Captain Pro: own branding of messages and pages |

The nine `workflow.*` keys are boolean. Owner decision of 8 Dec 2026 for the start of Workflow Captain Pro: a plan contains only the keys whose function is built and tested at the release (the keys with the status `available` in the catalog file of the released package), `workflow.branding` is in no plan at the start (it stays reserved with the status `planned`), all three plans including `agency` have the support level `standard` (as for every product), and a plan change is offered only as an upgrade, and only if it was tested before the release. With these limits the keys belong to every plan (`single`, `business`, `agency`) once the add-on is released; captain-pro uses the same names (its TODO, WFC-PRO-03). `workflow.custom_connectors` and `workflow.multisite_network` were reserved on 16 Nov 2026 (F-01 of the suite specification in wp-workflowmaster), `workflow.branding` came with the catalog file of the captain-pro build on 30 Nov 2026; there is no entitlement for delays, waiting steps stay in the free Workflow core. The add-on exists in captain-pro but is held back (not released); `workflow-captain-pro` stays a planned product key that the product editor does not suggest. On a multisite network every participating subsite of `workflow.multisite_network` holds its own activation and uses one live site (`MULTISITE.md`, "Add-ons on a customer network").

## Creating a project product

A project product is a plugin built for one client (for example a connector for BoatingSchool or LearnBoating, decision 17 in [TODO.md](TODO.md), section 15). It is licensed and updated like a Pro add-on, but it is not sold in the shop: the owner issues its license by hand. No special server setting is needed; a private WooCommerce product carries the plan (PK-02, `tests/integration/ProjectProductIntegrationTest.php`).

1. **Product.** Create a simple, virtual WooCommerce product, named the way the client should see it in their account and emails, and set its visibility to **Private** (Publish box → Visibility). Tick "License product" and enter the product key of the connector: key = plugin folder = text domain, for example `learnboating-form-connector`. The connector's catalog file uses its own entitlement prefix (one prefix per connector, see [CATALOG-FILE.md](CATALOG-FILE.md)). The price may stay at 0.
2. **Plan.** In the same product box choose the plan key (for example `project`), the number of live sites and the entitlements of the connector. The plan stays active while the product is private; only moving the product to the trash deactivates it.

   Steps 1 and 2 on the command line, after the catalog file of the connector was imported (`wp wplc catalog import <file>`):

   ```
   wp wplc project-product save --product=learnboating-form-connector --name="LearnBoating Form Connector" --sites=1 --format=json
   ```

   It creates the private product with the plan `project` and every available entitlement of the catalog file, or updates it when it exists, and prints the product ID and the plan ID (`docs/manual/10-wp-cli.md`; PK-07, `tests/integration/ProjectProductCliIntegrationTest.php`).
3. **License by hand.** WooCommerce → Licenses → **Add license manually**: customer (user ID or email address of the client's account), the plan of the project product, the end date and a reason. Or on the command line:

   ```
   wp wplc license issue --product-id=<WooCommerce product ID> --customer=<user ID or email> --expires=2027-12-31 --reason="Project contract"
   ```

   `--plan-id=<id>` instead of `--product-id`, `--plan=<plan key>` when the product has several plans, `--skip-email` to send no key email, `--yes` to skip the question. The key is never printed; the client gets it by email and finds it in their account. Every manual license needs an end date. Extend it on the license page with **Change term**; it never renews automatically.
4. **Release.** Upload the connector ZIP on WooCommerce → License releases (or `wp wplc release create --product=<key> --version=<version> --zip=<file> --publish`). The top-level folder of the ZIP is the product key, and the connector's `Update URI` names the license server. Only installations activated with a license of this product get the update or the download; a license of any other product, and a suspended or revoked license of this one, get nothing of it (PK-03, `tests/integration/ProductIsolationIntegrationTest.php`).

What stays private: the product is not in the pricing table, not in the account of other customers, and nobody but an administrator can put it into the cart (WooCommerce does not sell private products). Expiry reminders for it do not offer "Renew now"; they ask the client to contact the shop before the end date. The customer account shows no "Renew now" for a product that is not for sale and refuses to start such a renewal, so only "Change term" extends these licenses (products on sale are not affected); `add_filter( 'wplc_manual_renewal_for_unsold_products', '__return_true' );` allows the customer renewal at the plan's price again. How long project licenses run (one year with an extension by hand, or a far end date) and whether clients may renew them themselves are open owner decisions (PK-05).

## Contract examples

Signed data of a license with access:

```json
{
  "access": true,
  "license_status": "active",
  "entitlements": {
    "pass.waiting_room": true,
    "pass.write_api": true,
    "sites.live_limit": 5,
    "support.level": "standard"
  },
  "server_time": "2026-11-12 00:00:00",
  "cache_expires_at": "2026-11-26 00:00:00"
}
```

The same license after its paid period and grace period:

```json
{
  "access": false,
  "license_status": "expired",
  "entitlements": {},
  "access_until": null
}
```

Clients may cache only a verified signed entitlement response under the separately specified maximum offline window. Entitlements must not disable existing customer data or already purchased vouchers/tickets when a license expires.

## Removed keys

Removed on 14 Nov 2026 by decision of the owner. Licenses that stored one of them keep the value (the product editor keeps unknown keys as JSON); nothing checks them any more.

| Key | Reason | Where the function lives now |
|---|---|---|
| `voucher.central_license_overview` | An overview of a customer's sites is a function of the customer account, not of the plugin on each site. | Customer account → **Sites** (`WPLC\Account\SiteOverview`), for every customer, all products. |
| `pass.client_license_management` | Same as above. | Customer account → **Sites**. |
| `pass.team_assignment` | Ships in the free core: seven staff roles and per-event check-in staff. | Pass Captain (core). |
| `affiliate.bonuses` | Ships in the free core: monthly tier bonuses (marginal or retroactive). | Affiliate Captain (core). |
| `pass.woocommerce_sales`, `pass.membership_passes`, `pass.campaign_codes`, `pass.waitlist`, `pass.csv_export`, `pass.seating`, `pass.service_slots`, `pass.pos`, `pass.offline_checkin`, `pass.advanced_reports`, `pass.api_webhooks` | Pass Pro was re-cut on 14 Nov 2026 (captain-pro `docs/PASS-PRO.md`): these functions ship in the free Pass core; Pass Pro sells e-invoicing, card terminal, white label, waiting room and write API, in every plan (plans differ by sites). | Pass Captain (core). |
| `affiliate.partner_portal`, `affiliate.coupon_attribution`, `affiliate.order_refund_handling`, `affiliate.basic_commissions`, `affiliate.manual_payout_csv`, `affiliate.partner_groups`, `affiliate.product_category_rates`, `affiliate.recurring_commissions` | Removed on 16 Nov 2026 (R-07): each names a function of the free Affiliate Captain core (checked against its code: partner portal, partner codes and coupon link, refund corrections in the ledger, commission rules by product, category, tag and SKU, payout runs with SEPA and CSV export, partner groups, lifetime and subscription commissions). A core function is never license-gated. | Affiliate Captain (core). |
| `voucher.custom_branding`, `voucher.pdf_templates`, `voucher.automatic_delivery`, `voucher.qr_redemption`, `voucher.partial_balance`, `voucher.scheduled_delivery`, `voucher.bulk_import_export`, `voucher.reports` | Removed on 16 Nov 2026 (R-07): each names a function of the free Voucher Captain core (visual PDF designer with own templates, delivery at a chosen order status and scheduled delivery, QR scanner, balance-tracked gift cards, code import from CSV/XLS/XLSX/ODS, reports). | Voucher Captain (core). |
| `voucher.staff_roles` | Removed on 16 Nov 2026 (R-08): the re-cut of Voucher Pro of 14 Nov 2026 moves the cashier role and locations into the free core (captain-pro `docs/PREMIUM-ENTSCHEIDUNGEN.md`, row "Voucher Pro neu zugeschnitten", and `docs/VOUCHER-PRO.md`); no add-on builds it. | Voucher Captain (core, from 1.2.0). |
