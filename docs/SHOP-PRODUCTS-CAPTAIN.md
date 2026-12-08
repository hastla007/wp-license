# Creating the Captain Pro products in the shop (owner checklist)

FR-LIC-03, FR-LIC-04, WFC-LIC-01 and T-42 cannot be done from a repository: the WooCommerce products exist only in the real shop of the license server (T-90, host name B-15). This page lists what to create there, in this order, and gives the catalog CSV to import afterwards ([CATALOG-CSV.md](CATALOG-CSV.md)). State of 1 Dec 2026, checked against a build of captain-pro `main` `ecea120`: its seven `dist/<slug>-catalog.json` are byte-identical to the files under `catalogs/`, and `wp wplc catalog validate` accepts all seven.

## The seven products

Every product has the three plans `single`, `business` and `agency` with 1, 5 and 25 live sites and the same keys in every plan; `agency` has support `priority`, the others `standard`, except Workflow Captain Pro, which starts with `standard` in all three plans ([ENTITLEMENTS.md](ENTITLEMENTS.md#plans-and-entitlements)). Prices are per year, net, plus VAT (owner, 16 Nov 2026): enter them as net prices and let WooCommerce add the tax.

| Product (product key) | Price `single` / `business` / `agency` | Catalog of the build `ecea120` | Sell now? |
|---|---|---|---|
| Form Captain Pro (`form-captain-pro`) | 59 / 129 / 249 EUR, **confirmed** (owner, 16 Nov 2026) | product `available`, six keys `available` | Yes. |
| Review Captain Pro (`review-captain-pro`) | 99 / 199 / 349 EUR: captain-pro `docs/TARIFE.md` records them as confirmed by the owner on 16 Nov 2026 (wp-reviewmaster `docs/m0/rc-004-planmodell.md`); this repository still lists them as open (FR-LIC-03). Confirm once, then both agree. | product `available`, six keys `available` | Yes, after the price is confirmed here. |
| Pass Captain Pro (`pass-captain-pro`) | 169 / 299 / 549 EUR: working basis ("vorerst verwenden", captain-pro `docs/TARIFE.md`, W2); T-42 notes them as confirmed on 16 Nov 2026 | product `available`; three keys `available` (`pass.white_label`, `pass.waiting_room`, `pass.write_api`), seven `planned` (two built but held: `pass.e_invoicing`, `pass.card_terminal`) | Yes, with the three available keys. |
| Affiliate Captain Pro (`affiliate-captain-pro`) | 229 / 399 / 699 EUR: same status as Pass | product `available`; six keys `available`, six `planned` (three built but held: `affiliate.automated_payouts`, `affiliate.store_credit`, `affiliate.stripe_connect`; R-31) | Yes, with the six available keys. |
| Workflow Captain Pro (`workflow-captain-pro`) | 129 / 229 / 399 EUR, **confirmed** (owner, 23 Nov 2026) | held as a whole (field `held`): product and all nine keys `planned` | No. `php build/build.php --release` refuses a held add-on. |
| Course Captain Pro (`course-captain-pro`) | no price decided (FR-LIC-03) | held as a whole: product and both keys (`course.membership`, `course.commerce`) `planned` | No. |
| Voucher Captain Pro (`voucher-captain-pro`) | 129 / 229 / 399 EUR proposal | held as a whole: product and all six keys `planned` | No (T-42: only after its features are built). |

A key that is `planned` must not go into a plan: a release ships held features switched off, so the customer would pay for something that does not run. The product editor does not offer `planned` keys, and every catalog import warns with plan and key when an active plan grants one (PROD-14).

## Steps in the shop

1. **Packages.** Build the add-on releases in captain-pro with `php build/build.php --release` on PHP 8.5, after the license server's host name, a fallback host name and the public signing keys (current and prepared next key) are filled in (`addons/<slug>/config.php`, `Update URI`; captain-pro `docs/RELEASE.md`). A development build (without `--release`) points to `license.example.com` and must not be sold.
2. **Products.** Create one virtual WooCommerce product per plan (or one variable product with three variations) and tick "License product". Price as net price. Give each a SKU, for example `FCP-SINGLE`, `FCP-BUSINESS`, `FCP-AGENCY` (Form), `RCP-…` (Review), `PCP-…` (Pass), `ACP-…` (Affiliate), later `WCP-…` (Workflow) and `CCP-…` (Course). Keep test products as drafts or in a separate category; never mix test and live products in one plan.
3. **Releases.** Upload the ZIP of each add-on on the releases screen (or `wp wplc release create --product=<key> --version=<version> --zip=<file> --publish`). The release imports the add-on's `wplc-catalog.json` (labels, product status, which keys are available); the license catalog screen then shows the product with the source `release`. From then on the product follows its release packages and no longer the copies under `catalogs/` (PROD-12).
4. **Plans.** Export the license catalog CSV once (this gives the real product IDs), or fill in the file below with your IDs and SKUs, and import it. The CSV sets the plan mapping; it cannot set prices. Optional per plan: staging sites per live site, offline period, co-users and beta versions (columns `staging_site_limit` … `beta_allowed`); empty means the shop-wide setting.
5. **Check.** Buy each plan once with a test customer, activate a test site, and refund the order (the license must be revoked). The same sequence runs automatically against the real packages of a captain-pro build in the E2E flow `tests/e2e/flows/14-captain-pro-packages.php` (`WPLC_E2E_CAPTAIN_PRO_DIST=<captain-pro>/dist tests/e2e/bin/run-e2e.sh`).

## CSV templates

Replace `<id>` with the product IDs of your shop and keep the SKUs equal to the products' SKUs. `sites.live_limit` and `support.level` come from their own columns. The keys are those `available` in the build `ecea120`; when a later release frees a key, add it to all three lines of that product.

Form Captain Pro:

```csv
product_id,variation_id,sku,product_key,plan_key,billing_interval,live_site_limit,support_level,entitlements_json,staging_site_limit,development_site_limit,offline_cache_days,max_quantity_per_line,co_user_limit,beta_allowed
<id>,0,FCP-SINGLE,form-captain-pro,single,year,1,standard,"{""form.webhooks"":true,""form.advanced_logic"":true,""form.pdf"":true,""form.uploads"":true,""form.multi_step"":true,""form.woocommerce_questionnaires"":true}",,,,,,
<id>,0,FCP-BUSINESS,form-captain-pro,business,year,5,standard,"{""form.webhooks"":true,""form.advanced_logic"":true,""form.pdf"":true,""form.uploads"":true,""form.multi_step"":true,""form.woocommerce_questionnaires"":true}",,,,,,
<id>,0,FCP-AGENCY,form-captain-pro,agency,year,25,priority,"{""form.webhooks"":true,""form.advanced_logic"":true,""form.pdf"":true,""form.uploads"":true,""form.multi_step"":true,""form.woocommerce_questionnaires"":true}",,,,,,
```

Review Captain Pro:

```csv
product_id,variation_id,sku,product_key,plan_key,billing_interval,live_site_limit,support_level,entitlements_json,staging_site_limit,development_site_limit,offline_cache_days,max_quantity_per_line,co_user_limit,beta_allowed
<id>,0,RCP-SINGLE,review-captain-pro,single,year,1,standard,"{""review.platform_sync"":true,""review.review_requests"":true,""review.advanced_widgets"":true,""review.analytics"":true,""review.suite_integrations"":true,""review.custom_connectors"":true}",,,,,,
<id>,0,RCP-BUSINESS,review-captain-pro,business,year,5,standard,"{""review.platform_sync"":true,""review.review_requests"":true,""review.advanced_widgets"":true,""review.analytics"":true,""review.suite_integrations"":true,""review.custom_connectors"":true}",,,,,,
<id>,0,RCP-AGENCY,review-captain-pro,agency,year,25,priority,"{""review.platform_sync"":true,""review.review_requests"":true,""review.advanced_widgets"":true,""review.analytics"":true,""review.suite_integrations"":true,""review.custom_connectors"":true}",,,,,,
```

Pass Captain Pro:

```csv
product_id,variation_id,sku,product_key,plan_key,billing_interval,live_site_limit,support_level,entitlements_json,staging_site_limit,development_site_limit,offline_cache_days,max_quantity_per_line,co_user_limit,beta_allowed
<id>,0,PCP-SINGLE,pass-captain-pro,single,year,1,standard,"{""pass.white_label"":true,""pass.waiting_room"":true,""pass.write_api"":true}",,,,,,
<id>,0,PCP-BUSINESS,pass-captain-pro,business,year,5,standard,"{""pass.white_label"":true,""pass.waiting_room"":true,""pass.write_api"":true}",,,,,,
<id>,0,PCP-AGENCY,pass-captain-pro,agency,year,25,priority,"{""pass.white_label"":true,""pass.waiting_room"":true,""pass.write_api"":true}",,,,,,
```

Affiliate Captain Pro:

```csv
product_id,variation_id,sku,product_key,plan_key,billing_interval,live_site_limit,support_level,entitlements_json,staging_site_limit,development_site_limit,offline_cache_days,max_quantity_per_line,co_user_limit,beta_allowed
<id>,0,ACP-SINGLE,affiliate-captain-pro,single,year,1,standard,"{""affiliate.webhooks"":true,""affiliate.white_label_portal"":true,""affiliate.extended_api"":true,""affiliate.leaderboard"":true,""affiliate.multi_tier"":true,""affiliate.multiple_programs"":true}",,,,,,
<id>,0,ACP-BUSINESS,affiliate-captain-pro,business,year,5,standard,"{""affiliate.webhooks"":true,""affiliate.white_label_portal"":true,""affiliate.extended_api"":true,""affiliate.leaderboard"":true,""affiliate.multi_tier"":true,""affiliate.multiple_programs"":true}",,,,,,
<id>,0,ACP-AGENCY,affiliate-captain-pro,agency,year,25,priority,"{""affiliate.webhooks"":true,""affiliate.white_label_portal"":true,""affiliate.extended_api"":true,""affiliate.leaderboard"":true,""affiliate.multi_tier"":true,""affiliate.multiple_programs"":true}",,,,,,
```

## Workflow, Course and Voucher (only after their release)

Create the products as drafts if you like (Workflow: 129, 229 and 399 EUR, SKUs `WCP-SINGLE`, `WCP-BUSINESS`, `WCP-AGENCY`), but import no plan until captain-pro releases the add-on: then the catalog file of the released package says which keys are `available`, and exactly those go into `entitlements_json` of all three plans (live sites 1/5/25, support `standard`/`standard`/`priority`; for Workflow `standard` in all three plans at the start, and `workflow.branding` in no plan, owner decision of 8 Dec 2026). As of `ecea120` the catalog file of Workflow lists nine keys, all `planned` (`workflow.suite_integrations`, `workflow.webhooks`, `workflow.multisite_network`, `workflow.custom_connectors`, `workflow.advanced_logic`, `workflow.event_correlation`, `workflow.recipe_templates`, `workflow.extended_logs`, `workflow.branding`), Course its two (`course.membership`, `course.commerce`; price still to be decided) and Voucher its six.
