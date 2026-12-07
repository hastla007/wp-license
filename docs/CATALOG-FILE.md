# Catalog file (`wplc-catalog.json`)

A catalog file tells the license server which entitlements a license product has: their keys, their labels per language and whether they are released. The add-on (or its vendor's build) ships the file; the server imports it. The server code contains no product key, no entitlement key and no label of any vendor (owner decisions G2 and E8 of 16 Nov 2026, T-150); placeholders, help texts and examples use invented names such as `acme-pro`. `tests/Contract/VendorNeutralSourceTest.php` scans `src/` (except the client library `src/Client/`, which is shipped to add-ons), `templates/` and `assets/` for the product keys, names and entitlement keys of the files under `catalogs/` and for other names of the Captain products (PROD-04).

This page is the contract for whoever generates the file, for example the build of an add-on. Format version: **1**. The JSON schema is [catalog-file.schema.json](catalog-file.schema.json); the validator is `WPLC\Catalog\CatalogFile` (`src/Catalog/CatalogFile.php`).

## Where an add-on puts the file

- **In the add-on:** one file per add-on, named `wplc-catalog.json`, in the root folder of the add-on (next to its main plugin file), so that it is part of the release ZIP.
- **In the shop:** the vendor imports the file when a version of the add-on is released that adds, renames or releases an entitlement (see "Import"). The add-on itself does not read the file at run time.
- **In this repository, for now:** the files of the seven Captain products lie under `catalogs/<product-key>.json`. Since 30 Nov 2026 all seven are byte-identical copies of `dist/<product-key>-catalog.json` of the captain-pro build (`08e1c7c`; `course-captain-pro.json` was an empty placeholder before and now carries the two reserved keys `course.membership` and `course.commerce`, product status `planned`): 21 keys offered, 30 reserved. The field `held` that the build writes for an add-on held back as a whole is ignored like `generator` and `addon`. An existing installation gets the changed Course file with the next update by rule 2 below, or by rule 3 when it never had the product (`CatalogFileIntegrationTest::test_an_update_brings_the_course_catalog_to_an_existing_installation_once`). Schema step 24 imports them on a new installation, and every update of the server reads the folder again (see "The copies under `catalogs/`"). They move to the build of `hastla007/captain-pro` (PROD-02 in [PRODUCT-PLAN.md](PRODUCT-PLAN.md)).

- **The server product itself** (PROD-07): the catalog file of License Captain, `license-captain-server`, lies under `packaging/server-product/license-captain-server.json`, not under `catalogs/`. It is for the shop that sells the server and is imported there by hand; it is not in the plugin ZIP and never reaches a buyer's installation ([ENTITLEMENTS.md](ENTITLEMENTS.md#license-captain-as-a-product-prod-07-inh-10)).

## Example

```json
{
  "format": 1,
  "product_key": "pass-captain-pro",
  "prefix": "pass",
  "name": "Pass Captain Pro",
  "status": "available",
  "entitlements": [
    {
      "key": "pass.waiting_room",
      "label": {
        "en": "Virtual waiting room",
        "de_DE": "Virtueller Warteraum",
        "de_DE_formal": "Virtueller Warteraum"
      },
      "description": {
        "en": "Queue for the start of a sale with many visitors."
      },
      "status": "available"
    },
    {
      "key": "pass.season_tickets",
      "label": "Season tickets",
      "status": "planned"
    }
  ]
}
```

## Fields

| Field | Required | Type | Meaning |
| --- | --- | --- | --- |
| `format` | yes | integer | Always `1`. A file with another number is rejected; the server is updated first. |
| `product_key` | yes | string | The license product key: what the add-on sends to the server and what the shop enters on the license product. Lowercase letters, digits and hyphens, 2 to 100 characters, starting with a letter or digit (`^[a-z0-9][a-z0-9-]{1,99}$`). |
| `prefix` | see text | string | The part of every entitlement key before the first dot (`pass` for `pass.waiting_room`). It groups the keys in the product editor. `^[a-z][a-z0-9_-]{0,39}$`. May be left out when the file lists at least one entitlement (it is then read from the first key); required when `entitlements` is empty. One prefix belongs to one product: a file whose prefix another product in the catalog uses is rejected. |
| `name` | yes | text | Name of the product; the heading of its entitlements in the product editor. |
| `status` | no | string | `available` (default): the product is released; the product editor suggests its key and offers its available entitlements. `planned`: the product key is reserved and resolves to its prefix, but the editor neither suggests it nor offers any of its entitlements. |
| `entitlements` | yes | list | The entitlements, at most 500. May be empty (a planned product without defined keys). |
| `entitlements[].key` | yes | string | The key the add-on checks. Must start with the prefix and a dot. Characters: letters, digits, `.`, `_`, `-`; at most 120. Lowercase snake_case after the prefix is the convention. Each key once per file. |
| `entitlements[].label` | yes | text | Short name shown next to the tick box and in the pricing table. At most 190 characters. |
| `entitlements[].description` | no | text | Longer explanation, at most 1000 characters. Stored and exported; not shown in the product editor yet. |
| `docs_url` | no | text | Address of the documentation of the product (`http://` or `https://`, at most 500 characters), per locale. The customer account and the license email link to it next to the installation steps (SET-LIC-24). The filter `wplc_product_docs_url` receives it and decides last. |
| `install_steps` | no | list of texts | 1 to 10 installation steps of the product (each at most 500 characters), per locale. They replace the three built-in steps in the account and in the license email (SET-LIC-24); the filter `wplc_install_steps` receives them and decides last. |
| `plans` | no | object | Names of the plans shown to customers: plan key (as on the license product, `^[a-z0-9][a-z0-9-]{0,99}$`) => `{ "name": text }`, at most 50 plans (SET-LIC-24). The name is shown in the account and as the plan row of the license emails instead of the name of the WooCommerce product; a plan without a name keeps the product name. The filter `wplc_plan_label` decides last. |
| `entitlements[].status` | no | string | `available` (default): a released version of the add-on checks the key; the product editor offers it. `planned`: reserved, not offered, so that a shop does not sell what does not exist. |

**Text** (`name`, `label`, `description`, `docs_url`, each entry of `install_steps`, `plans.*.name`) is either a string, read as the English text, or an object with one text per locale:

- `en` is required. It is the fallback for every language without its own text.
- Further keys are WordPress locales: `de_DE` (informal German, "du"), `de_DE_formal` (formal German, "Sie"), `fr_FR` and so on (`^[a-z]{2,3}_[A-Z]{2}(_[a-z0-9]+)?$`).
- The server shows the text of the locale of the request; if the file has none, the text of the plugin's fallback for that locale (`de_AT`, `de_CH` and other German variants read `de_DE_formal`, their `_informal` forms `de_DE`; filter `wplc_translation_fallback_locale`); then `en`.
- Plain text only: no HTML, no line breaks, no control characters. A text with markup is rejected, not cleaned.

**Unknown fields are ignored**, at the top level and inside an entitlement. A build may add its own fields (for example `generator`, `addon` or `since`), with any JSON value; the server does not store them, does not export them and does not count them when it compares two files (`CatalogFileTest::test_unknown_fields_are_ignored_and_a_byte_order_mark_is_accepted`). The JSON schema allows additional properties for the same reason. Fields that change the meaning of the file will come with a new `format`.

A file may be at most 256 KB. A UTF-8 byte order mark is accepted.

**Texts for customers** (`docs_url`, `install_steps`, `plans`, SET-LIC-24) are optional and do not change what the file grants. A file with them still has format 1: a server without SET-LIC-24 ignores them like any unknown field. A product imported without them keeps its fingerprint, so importing the same file again stays a no-op. They are shown in the language of the customer: an email in the language of the purchase, the account in the language of the request; a multilingual plugin that switches the locale gets the text of that locale. Example:

```json
{
  "docs_url": { "en": "https://acme.example/docs/reports", "de_DE": "https://acme.example/de/docs/reports" },
  "install_steps": [
    { "en": "Download the ZIP file in your account.", "de_DE": "Lade die ZIP-Datei in deinem Konto herunter." },
    "Upload it under Plugins > Add New > Upload Plugin and activate it.",
    "Enter your license key under Acme Reports > License."
  ],
  "plans": {
    "single": { "name": { "en": "One site", "de_DE": "Eine Website" } },
    "agency": { "name": "Agency" }
  }
}
```

## What the server does with it

- **One file, one product.** An import replaces the whole definition of that product. A key that is no longer in the file leaves the catalog.
- **Removing a product takes nothing away from what was sold.** Its keys are no longer offered as tick boxes and its product key is no longer suggested; plans keep their entitlements and keep selling, licenses keep theirs, and installations notice nothing (`CatalogFileIntegrationTest::test_removing_a_product_leaves_plans_and_licenses_untouched`).
- **Plans and licenses are never changed by an import.** They store their entitlement keys themselves. A plan that stores a key the catalog no longer knows keeps it; the product editor shows it in the field "Advanced: additional entitlements (JSON)" instead of as a tick box (the same rule as for the keys removed on 16 Nov 2026).
- **A key that becomes `planned` stays on what was sold, and the shop owner is warned** (PROD-14, owner decisions K2 and K3 of 30 Nov 2026). When a new file holds back a key that was offered before (status `available` to `planned`), the product editor no longer offers it as a tick box. Nothing is blocked: a plan that stores it keeps it (shown in the JSON field), keeps granting it to new licenses until the shop owner removes it there, and licenses keep it. The warning appears in four places: (1) the result of every import (admin notice, WP-CLI warning, the message next to a new release) names the keys and the plans as `plan key (product key, #ID of the shop product)`, also in a dry run and when the file is unchanged; (2) an import that writes records `catalog_keys_planned_in_use` in the audit log with product key, keys, plans and source (object: the release for a release package, otherwise the catalog); (3) the product editor shows "Held back, not available yet:" with label and key above the JSON field of such a plan; (4) the screen "License catalog files" lists the plans, and the diagnostics page counts them as the figure `plans_with_held_back_entitlements`, which raises a health alert from the threshold of the setting "Alert from: Plans that sell entitlements which are held back" (default 1, 0 = never). "Held back" means a key with the status `planned` and every key of a product with the status `planned`; a plan "grants" a key when its entitlement map holds it with a value other than `false` or `null`. Source: `WPLC\Catalog\PlanKeyCheck` (`CatalogFileIntegrationTest::test_an_update_of_the_plugin_imports_the_shipped_files_again_and_warns_about_held_keys`, `::test_an_import_by_hand_warns_about_removed_and_held_keys_that_plans_grant`, `ReleaseCatalogIntegrationTest::test_a_key_that_becomes_planned_is_named_in_a_warning_with_its_plans`, `EntitlementCatalogTest::test_a_key_held_back_after_it_was_offered_stays_on_a_stored_plan_and_is_named_as_held_back`).
- **Removed keys that plans still grant** are reported the same way by every import (before PROD-14 only by a release package): the result names keys and plans, and the audit log gets `catalog_keys_removed_in_use`.
- **Idempotent.** Importing a file with the same content again changes nothing and writes no audit entry. Two files with the same meaning (other order of the object keys, of the locales of a text or of the plans, other white space) count as the same: the server stores every text with `en` first and the other locales in byte order, and compares a file with the stored product by content. Until 7 Dec 2026 the order of the locales in the file counted (AUD-06); a product stored by an earlier version keeps its stored form and its stored fingerprint until its file really changes, and is not reported as changed by the update (`CatalogFileIntegrationTest::test_aud06_an_update_does_not_report_the_products_of_an_earlier_version_as_changed`).
- **Planned stays out.** A planned product or entitlement is not offered. A shop that delivers such a function itself can offer every planned key with `add_filter( 'wplc_offer_planned_entitlements', '__return_true' );`.
- **The product key selects the group, nothing else.** The product editor offers a license product only the entitlements of the prefix its product key maps to in the catalog. There is no match by substring: `learnboating-form-connector` is never offered the keys of the prefix `learnboating`. A product key the catalog does not know is offered no group (the editor says so) until its file is imported; a group whose keys are ticked on the plan stays visible (`EntitlementCatalog::groups_for_product_key()`, `assets/js/wplc-product-editor.js`).
- **Filters stay.** `wplc_entitlement_catalog` and `wplc_known_product_keys` receive what the catalog offers and can still add or remove entries ([EXTENSION-POINTS.md](EXTENSION-POINTS.md)). A group added with `wplc_entitlement_catalog` is offered only to a product key that `wplc_known_product_keys` maps to it.
- **Storage.** The option `wplc_entitlement_catalog` (not autoloaded) holds every imported product with the source (`bundled`, `admin`, `cli`, `release`), the time of the import (UTC) and a fingerprint (SHA-256 of the normalized file; informational, the comparison reads the content). The option `wplc_bundled_catalogs` (autoloaded, small) records which shipped files were read: plugin version, SHA-256 of the folder, time of the last comparison, the fingerprint of the file last read per product and the last run that changed something. Both are removed with the other data when the plugin is deleted with `WPLC_REMOVE_ALL_DATA`. On a network every site has its own catalog and its own record.
- **Audit.** Every import that changes something is recorded as `catalog_file_imported` (object type `catalog`, with the product key, the status, the number of entitlements, the added, removed and changed keys and the source), a removal as `catalog_product_removed`. The first import of the shipped files by schema step 24 is part of the installation and is not recorded; a later update of the server that replaces a product with a changed shipped file is recorded with the source `bundled` and no user. The two warnings `catalog_keys_removed_in_use` and `catalog_keys_planned_in_use` are recorded for every source.

## Project products

A connector built for one customer project (decision 17 of 16 Nov 2026, for example the connectors of BoatingSchool and LearnBoating) is a license product of its own, with its own catalog file, its own product key and **one prefix per connector**. Two connectors of the same project never share a prefix, and a connector never uses the prefix of the add-on it extends. For example:

| Connector (product key) | Prefix | Example key |
| --- | --- | --- |
| `learnboating-connector` | `learnboating` | `learnboating.sync` |
| `learnboating-form-connector` | `learnboating_form` | `learnboating_form.sync` |
| `boatingschool-form-connector` | `boatingschool_form` | `boatingschool_form.sync` |

- Prefixes with an underscore are allowed (`^[a-z][a-z0-9_-]{0,39}$`) and live side by side. A second file with a prefix that another product already uses is refused (`prefix_in_use`), and a file cannot define keys of another prefix: `learnboating_form.sync` does not belong to `learnboating`.
- The rights of a project product are offered only to its own product key; `learnboating-form-connector` is not offered the keys of `learnboating`, even before its own file is imported (`CatalogFileTest::test_project_connectors_with_underscore_prefixes_live_side_by_side`, `ProjectProductsIntegrationTest`).
- The file comes with the first release of the connector ("Import from the release package"); no MU plugin and no filter is needed. The order: create the license product first (a WooCommerce product with the product key; it may stay private, the product is not sold), then upload the first release. Before that, the release screen does not list the key and refuses the upload with "This product key is not registered".
- `status` `available` is right for a released connector even though it is not for sale: the product editor then suggests its key, which only the shop owner sees.

## Import

| Way | How | Needs |
| --- | --- | --- |
| Admin | WooCommerce → License catalog files → "Import a catalog file" (upload). The screen lists every product with its entitlements, exports a product as a file and removes a product. Removing needs the capability, the nonce of the screen and a ticked confirmation box in the form (checked by the server; no script is involved), and is audited. | Capability `wplc_manage_catalog` |
| WP-CLI | `wp wplc catalog import <file>... [--dry-run]`, `wp wplc catalog validate <file>...`, `wp wplc catalog list [--format=json]`, `wp wplc catalog export <product-key>`, `wp wplc catalog remove <product-key> [--yes]` | Shell access |
| **Release package (automatic)** | When a release is created from a ZIP (upload on the releases screen, `wp wplc release create --zip=…`), the server reads `<plugin folder>/wplc-catalog.json` from the package and imports it. See "Import from the release package" below. | Capability `wplc_publish_releases`; setting "Import the catalog file from release packages" (on by default) |
| Upgrade | Schema step 24 imports the files shipped under `catalogs/`. A product that was imported from a release package, in the admin or with WP-CLI is never replaced by a shipped file. | – |

The step "Import your catalog file" of the "Getting started" checklist (WooCommerce → License settings) counts as done once one product was imported by the admin screen, WP-CLI or a release package; the shipped copies imported by the upgrade do not count (PROD-09, [SUPPORT-ACTIONS.md](SUPPORT-ACTIONS.md#settings)).

### Import from the release package (PROD-03)

Owner decision of 16 Nov 2026: the catalog file travels with the release. The normal way to keep the catalog current is therefore to do nothing: build the add-on with `wplc-catalog.json` in its folder and upload the ZIP as a release. Source: `src/Catalog/ReleaseCatalog.php`.

- **Where the file must be.** A release package has exactly one top-level folder (the plugin folder, see [UPDATES.md](UPDATES.md#what-a-package-must-look-like)). The server reads exactly `<plugin folder>/wplc-catalog.json`. A file with that name anywhere else in the archive is ignored.
- **When.** When the release is created from the ZIP, also as a draft: the statuses in the file (`available`, `planned`) decide what the product editor offers, not the state of the release. A release registered by URL is not read (the server does not download packages); import its file by hand.
- **A package without the file changes nothing.**
- **The release never fails because of its catalog file.** The file is refused, the release is created, the person who uploaded the package sees the reason next to "Draft release created", and the audit log gets `catalog_release_import_refused` (object: the release) when
  - the file is not a valid catalog file (the first error is named with its field),
  - its `product_key` is not the product of the release: a package must not redefine the catalog of another product,
  - it is larger than 256 KB or cannot be read.
- **An older package does not turn the catalog back.** When the product already has a release with a higher version, the file of the new package is not imported (no audit entry; the screen says so).
- **Removed or held-back keys that plans still grant.** The import is carried out. The message names the keys and the plans, and the audit log gets `catalog_keys_removed_in_use` or `catalog_keys_planned_in_use` for the release. Plans and licenses keep the keys; the product editor shows them in the JSON field and marks held-back ones.
- **Idempotent and audited** like every import: source `release`, audit `catalog_file_imported` with the acting user; an unchanged file writes nothing.
- **Safe reading.** The archive is opened read-only and nothing is extracted to disk. Only the one entry is read, as a stream, and never more than 256 KB plus one byte of it, whatever size the archive declares (a file that inflates to more is refused).
- **Switching it off.** WooCommerce → License settings → Updates → "Import the catalog file from release packages", or the filter `wplc_catalog_auto_import`. Catalogs are then imported in the admin or with WP-CLI only.
- **The copies under `catalogs/`: what an update of the server does** (PROD-14, owner decision K1 of 30 Nov 2026). An update of the server imports the shipped files again, as long as the folder exists. Source: `WPLC\Catalog\BundledCatalogs`.
  - **Which file wins.** The format has no version and no date that would order two files of one product (`generator` and `addon` are fields of the captain-pro build that the server ignores, and `addon` is the version of the add-on, not of the file), and a shipped copy carries no release number. So the origin of the stored product decides, which is the safest rule: (1) a product whose stored definition came from a release package, an upload in the admin or the command line belongs to that source, and a shipped file never replaces it, whatever it contains; this holds even when the package file is identical to the shipped copy (the import then reports the product as updated with no key added, removed or changed, and its source becomes `release`). (2) A product whose stored definition came from a shipped file follows the shipped file. (3) A product that is not in the catalog is imported, unless a shipped file of that product was read before on this site: then somebody removed it, and it stays removed. On the first update after PROD-14 there is no record yet of what was read, so a missing product is imported once (this is how `workflow-captain-pro` reaches an installation that ran step 24 before the file existed). (4) An older server never turns the catalog back: when the folder was last read by a higher plugin version (a rollback), nothing is imported. (5) Plans and licenses are never changed.
  - **When.** The folder is compared with what was read last (SHA-256 over file names and contents) when the plugin version differs from the one that read it, and otherwise once a day, so a deployment without a new version number is noticed, too. Only admin, cron and command-line requests do this (the rule of schema migrations, filter `wplc_schema_can_migrate`), and only after pending schema steps ran. Every other request reads one autoloaded option and no file. Two requests at the same moment: one imports, the other leaves it. An invalid shipped file is skipped, shown under "failed jobs" on the diagnostics page and tried again at the next comparison.
  - **Idempotent and audited.** An unchanged file writes nothing. A changed product is recorded as `catalog_file_imported` with the source `bundled`; held-back or removed keys that active plans still grant are recorded and shown as for every import.
  - **One-time notice after an update** (proposal 5 of the check of 30 Nov 2026). When an automatic import holds back a key that an active plan grants, the record `wplc_bundled_catalogs` keeps the plans and keys of that import (`notice`), and users who can manage the catalog see a warning on the dashboard, the plugin and update screens, the screens of this plugin and the product screens: when the files were imported, the plans (linked to their products) with the held-back keys, and a link to "License catalog files". "Dismiss this notice" stores the dismissal for that user and that import, so the same import is not shown to that user again; a later automatic import with such plans is a new notice. Nothing is shown when no plan grants a held-back key (at the import or any more), and nothing after an import by the button or the command line, whose result is shown at once. Per site on a network. Source: `WPLC\Admin\BundledCatalogNotice` (`CatalogFileIntegrationTest::test_an_automatic_import_that_holds_back_what_a_plan_grants_leaves_a_one_time_notice`, `::test_no_notice_when_nothing_is_held_in_use_or_when_somebody_started_the_import`, `MultisiteIntegrationTest::test_the_notice_about_held_back_entitlements_is_per_site`).
  - **By hand.** `wp wplc catalog sync` and the button "Read the shipped catalog files now" on the screen "License catalog files" read the folder at once, with the same rules, and say per product what happened and why a product was left alone. `wp wplc catalog sync --adopt=<product-key>[,<product-key>]` hands a product back to the shipped files: it is replaced by its shipped copy whatever its source is, also when it was removed, and follows the shipped files from then on. `--adopt` with a key that no shipped file defines is an error and changes nothing. `wp wplc catalog sync --dry-run` (`BundledCatalogs::preview()`, also with `--adopt`) prints one line per shipped product and writes nothing, neither the catalog nor the record nor the audit log: would be imported (created, or updated with the numbers of added, removed and changed keys), unchanged, would be skipped because of its origin (and whether the shipped file differs from the stored product), would be skipped because it was removed, and for products that would be imported or are unchanged the held-back keys that active plans grant, with the plans. Both forms name a product that is kept for its origin although its shipped file differs, and say "The catalog already matches the shipped files" only when no such product and no removed product exists. When nothing can be read (rollback, no folder, another request importing) the command ends with a warning that names the reason and exit code 0 (`CatalogFileIntegrationTest::test_the_dry_run_of_sync_says_per_product_what_would_happen_and_changes_nothing`, `::test_sync_after_a_rollback_ends_with_a_warning_that_names_the_reason`).
  - **Several requests at once.** One request per site imports at a time (a named lock of the database, `GET_LOCK`); a request that arrives meanwhile does nothing (`wp wplc catalog sync` then prints a warning). The request that holds the lock reads the record `wplc_bundled_catalogs` again from the database before it decides, so a request that began before another one finished neither imports a second time nor writes over what the other one recorded. Every import starts from the catalog in the database. Checked with parallel requests on a real site (30 Nov 2026).
  - **Without the folder** (`bin/build-zip.sh --without-catalogs`, the package for buyers of the server, PROD-13) nothing is imported and the screen shows no section about shipped files; the record only notes that there is no folder.
  - **Example.** The copies of 30 Nov 2026 hold `pass.e_invoicing` and `affiliate.automated_payouts` back and release three Affiliate keys. An installation whose Pass and Affiliate products came from the shipped files offers the new state after the first admin, cron or command-line request following the update, and a plan that still grants `pass.e_invoicing` is named in the audit log, in the product editor and on the diagnostics page. An installation where these products came from a release package or a manual import keeps them; import the file of the add-on, or hand the product back with `--adopt`.
  - The shipped copy of a product becomes dead weight with the first release of that add-on that carries the file; the folder is deleted when every sold add-on does (PROD-02, PROD-12 in [TODO.md](TODO.md)).

`--dry-run` and `validate` check the file and print what an import would change, without writing. A rejected file is reported with the path of the field and the reason, for example `entitlements[3].key: The entitlement key is listed twice.` The codes are listed in `CatalogFile::describe()`.

## For the generator (checklist)

1. One file per add-on, `format` 1, `product_key` equal to the add-on's folder and text domain.
2. Every key the add-on checks appears once, with `status` `available` if a released version checks it, `planned` otherwise.
3. Every label has `en`; add `de_DE` and `de_DE_formal` when the add-on is translated (for nouns both are usually equal, give both anyway).
4. Validate against [catalog-file.schema.json](catalog-file.schema.json) in the build, or run `wp wplc catalog validate`.
5. Do not remove a key that was sold unless the function is gone: the tick box disappears from the product editor (stored plans keep the key). Holding a sold key back (`planned`) has the same effect, and the shop is warned about every active plan that still grants it.
