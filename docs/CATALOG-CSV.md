# WooCommerce license catalog CSV

Users who may manage the license catalog can export the current plans and import a file from **WooCommerce → License catalog CSV**.

> The CSV transfers **plan mappings** (which WooCommerce product sells which plan with which entitlements). Which entitlement keys exist at all, with their labels, is defined by the **catalog files** of the add-ons (`wplc-catalog.json`); see [CATALOG-FILE.md](CATALOG-FILE.md). The CSV accepts any valid key in `entitlements_json`, also one that no catalog file lists; such a key is stored and shown in the advanced JSON field of the product editor.

## Who may use it

The screen, the export and the import need the catalog capability: `manage_woocommerce` by default, changeable with the filter `wplc_capability` (second argument `manage_catalog`). The same capability is needed to see and save the license fields in the product editor. Being allowed to edit products is neither needed nor enough.

The rules of a plan that replace manufacturer rules of the license settings (`staging_site_limit`, `development_site_limit`, `offline_cache_days`, `co_user_limit`, `beta_allowed`) can only be changed by users who also have the capability of those settings, `wplc_manage_policy` (`manage_options` by default). For a user without it, the import keeps the stored values of these columns, imports the rest of the row and lists the lines and rules it kept on the result screen; the product editor shows them read-only with the reason. `max_quantity_per_line` stays with the catalog capability. WP-CLI and cron runs are not limited.

## File format

Columns, in this order:

`product_id,variation_id,sku,product_key,plan_key,billing_interval,live_site_limit,support_level,entitlements_json,staging_site_limit,development_site_limit,offline_cache_days,max_quantity_per_line,co_user_limit,beta_allowed`

A file with only the first nine columns (exported before the overrides per plan existed) still imports; it leaves the overrides of the plans as they are. So does a file with fourteen columns (exported before `beta_allowed`, schema 28): it leaves the beta right of the plans as it is.

| Column | Rule |
|---|---|
| `product_id` | ID of the product; for a variation the ID of its parent product. |
| `variation_id` | ID of the variation, `0` for a simple product or a plan stored on a variable parent. |
| `sku` | Must equal the SKU of that product in this shop. This stops a file from another shop from being applied to the wrong products. |
| `product_key` | 2 to 100 characters: lowercase letters, digits and hyphens, starting with a letter or digit. The three add-on keys are `voucher-captain-pro`, `pass-captain-pro` and `affiliate-captain-pro`. |
| `plan_key` | 1 to 100 characters, same characters. The decided catalog uses `single`, `business` and `agency` (1, 5 and 25 live sites, same features; [ENTITLEMENTS.md](ENTITLEMENTS.md#plans-and-entitlements)); the import accepts any key. |
| `billing_interval` | `month` or `year`. |
| `live_site_limit` | Whole number from 1 to 1000. |
| `support_level` | `community`, `standard` or `priority`. |
| `entitlements_json` | JSON object with simple values, at most 4096 characters, or empty. |
| `staging_site_limit` | Staging sites per live site of this plan, 0 to 10, or empty for the global setting. |
| `development_site_limit` | Development sites of a license of this plan, exactly this number, 0 to 100, or empty. |
| `offline_cache_days` | Offline period of the customer sites of this plan in days, 2 to 90, or empty. A stored 1 of an older version counts as 2. |
| `max_quantity_per_line` | Largest quantity of this plan in one order line, 0 to 100000 (0 = no limit), or empty. |
| `co_user_limit` | Co-users per license of this plan, 0 to 100, or empty. |
| `beta_allowed` | `1` = customer sites of this plan may receive beta versions, `0` = stable versions only, empty = the setting "Beta versions for licenses" (SET-LIC-20). |

Keys are validated, never rewritten: `Jährlich` or `my_plan` is rejected with a reason instead of being stored as something else. Capital letters and surrounding blanks are the only things that are normalized. The product editor applies the same rules.

Comma and semicolon separated files are both accepted, with or without a UTF-8 byte order mark, so a file edited and saved in Excel imports. The header line must stay unchanged (or be the nine- or fourteen-column header of an older export).

Prices and currency are read from the WooCommerce product at import time; the CSV cannot set a price. The customer-facing name of a license product is not part of the file and is not changed by an import.

## Example: Voucher Captain Pro

The three plans of the decision of 16 Nov 2026 (`docs/ENTITLEMENTS.md`, "Proposed plan mapping"): every plan has the same Pro functions, plans differ by live sites. The example gives Agency priority support to show the column; the Captain products start with `standard` in all plans (owner decision of 8 Dec 2026, `docs/ENTITLEMENTS.md`). Product IDs and SKUs are those of your shop. `sites.live_limit` and `support.level` come from their own columns and are not repeated in the JSON.

```csv
product_id,variation_id,sku,product_key,plan_key,billing_interval,live_site_limit,support_level,entitlements_json,staging_site_limit,development_site_limit,offline_cache_days,max_quantity_per_line,co_user_limit,beta_allowed
120,121,VCP-SINGLE,voucher-captain-pro,single,year,1,standard,"{""voucher.bulk_orders"":true,""voucher.wallet_passes"":true,""voucher.sms_delivery"":true,""voucher.white_label"":true}",,,,,,
120,122,VCP-BUSINESS,voucher-captain-pro,business,year,5,standard,"{""voucher.bulk_orders"":true,""voucher.wallet_passes"":true,""voucher.sms_delivery"":true,""voucher.white_label"":true}",,,,,,
120,123,VCP-AGENCY,voucher-captain-pro,agency,year,25,priority,"{""voucher.bulk_orders"":true,""voucher.wallet_passes"":true,""voucher.sms_delivery"":true,""voucher.white_label"":true,""voucher.priority_support"":true}",3,,30,,10,1
```

Here Agency also allows three staging sites per live site, a 30-day offline period, ten co-users and beta versions; the other plans use the global settings. Importing this file changes the plans for new licenses only (the overrides apply to existing licenses of the plan at once); existing licenses keep the keys they stored (see "Changing a plan that licenses already use" in `docs/ENTITLEMENTS.md`).

## Export

The export is read from the license catalog (table `wplc_plans`), one line per active plan. Cells that start with `=`, `+`, `-`, `@`, a tab or a carriage return get a leading apostrophe, so a spreadsheet program does not run them as formulas. The import removes that apostrophe again.

## Import

- At most 1,000 rows and 2 MB per file.
- Every rejected row is listed with its line number and the reason (unknown product, SKU mismatch, invalid key, invalid interval, product open in the editor, …).
- A product that another user has open in the product editor is skipped (`product is being edited`): saving that editor form afterwards would silently undo the import. Import the row again when the editor is closed.
- Rows are independent and an import updates existing plans in place (plan IDs do not change). Importing the same file twice is harmless.
- The import stops before PHP's time limit (90 seconds by default, filter `wplc_catalog_csv_time_budget`) and reports the line it stopped at. Import the same file again to finish.
- Each import writes an audit entry `catalog_csv_imported` with the counts; each plan that changes writes `catalog_plan_created`, `catalog_plan_changed` or `catalog_plan_deleted`.

Use a staging backup first. Export and import contain product mapping data only, never license keys, activations, customer records, payment tokens, or secrets. The code supplies a transfer mechanism; it does not know the shop's actual product IDs. Import the real catalog in the seller's WooCommerce installation before activation.
