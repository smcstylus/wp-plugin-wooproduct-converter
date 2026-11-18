<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="media/readme/logo-light.svg">
  <img src="media/readme/logo.svg" alt="SMCstylus" width="72">
</picture>

# SMCStylus WooProduct Converter

**A wordpress plugin for WooCommerce that turns variable products into one simple product per colour, with linked English and Romanian WPML translations and a built-in products backup.**

[![WordPress](https://img.shields.io/badge/WordPress-6.5%20–%207.1%20tested-21759B?logo=wordpress&logoColor=white)](#requirements)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?logo=php&logoColor=white)](#requirements)
[![License: GPL v2 or later](https://img.shields.io/badge/License-GPLv2%20or%20later-2ea44f)](LICENSE)
![Languages](https://img.shields.io/badge/i18n-en%20·%20ro-0a7bbb)

[What it does](#what-it-does) · [Requirements](#requirements) · [Install](#install) · [Features](#features) · [Uninstall](#uninstall)

</div>

---

> **Read this first.** The plugin is built for one specific setup: WooCommerce with WPML, **English as the source language and Romanian as the translation**, and variable products that have a colour attribute. It makes bulk changes to your catalogue. Back up the database and try a dry run first.

## What it does

| | |
| --- | --- |
| 🎨 **One product per colour** | Every English variable product with a colour attribute becomes one simple product per colour value, titled `<product name> <colour>`. |
| 🌍 **EN + RO together** | The Romanian translation of the variable product is converted too, and the two new products are linked as WPML translations. |
| 🧪 **Dry run** | Preview what would be created, including a debug mode that explains why a product is skipped. Nothing is changed. |
| 💾 **Products backup** | Save and restore an SQL backup of the products only (posts, meta, term links and WPML links), kept in a folder closed to the web. |

## Requirements

- WordPress 6.5 or later (tested up to 7.1), PHP 7.4 or later
- WooCommerce
- WPML with English as the source language and Romanian as a second language. Without WPML every product is skipped.
- Variable products with an attribute whose key or name contains `color`

## Install

```bash
cd wp-content/plugins
git clone https://github.com/smcstylus/wp-plugin-wooproduct-converter.git smcstylus-wooproduct-converter
wp plugin activate smcstylus-wooproduct-converter
```

<details>
<summary>Manual install</summary>

1. Download the repository as a ZIP and unpack it as `wp-content/plugins/smcstylus-wooproduct-converter`.
2. Activate **SMCStylus WooProduct Converter** under Plugins.

</details>

First run: open **SMC Products** in the admin menu (it needs the `manage_woocommerce` capability), create a backup on the **Other** tab, then run a dry run on the **Test** tab.

Update: replace the plugin folder with the new version.

## Features

The **SMC Products** screen has three tabs.

- **Test.** List the variable products found (EN + RO), run a dry run, run a dry run with debug output. Dry runs never change data.
- **Conversion.**
  - *Run the conversion*: creates the simple products (English and Romanian), copies descriptions, tags, categories, shipping class and other taxonomies, featured flag, catalogue visibility, attributes and custom fields, takes the colour swatch or variation image when there is one, sets price and stock from the variations of that colour (the lowest price; the stock of its sizes added up; in stock when any size is), links the translations, and sets the original variable products to draft. The work runs in one database transaction and is rolled back on error; a second run (a double click, a second tab) is refused while one is running.
  - *Delete duplicate simple products* (same colour, parent and language; the oldest is kept; products whose language is unknown are left alone).
  - *Delete derived simple products* (EN and RO): products that have been sold are kept.
  - *Publish variable products* EN + RO that this plugin converted and that are still drafts.
- **Other.** Create a products backup, restore the latest backup, mark the converted variable products as draft again, delete the original variable products (EN + RO) that this plugin converted and that are still drafts.

Two more pages sit under the same menu: **Product links** (derived products grouped by the variable product they came from) and **Existing converted** (a table of every converted product).

### Backups

A backup holds the product rows only: the product and variation posts (every status), their meta, their term links and their WPML links. It is plain SQL, written row by row (a big catalogue needs no big memory) to `wp-content/uploads/smc-wooproduct-converter-backups/`, a folder with a deny rule and an `index.php`, with permissions `0600` and a random part in each file name (on nginx, where `.htaccess` is ignored, the random name is the protection; you can move the folder with the `smc__wooproduct_converter_backup_dir` filter). Backups made by version 1.0.1 and before sat in `wp-content/`, where the web server served them: they are moved into the closed folder the first time you open the screen (nothing is deleted).

**Restore** replaces exactly those rows: every product goes back to the state in the file, and a product created after the backup disappears (stock and sales counters go back too; orders, pages and other content are not touched). The whole file is checked first (format, table prefix, end marker, only the expected `DELETE`/`INSERT` statements), a copy of the current state is saved as `safety-<date>-….sql`, and the changes run in one transaction: if a statement fails, nothing changes. After the restore WooCommerce rebuilds its lookup tables and the term counts are refreshed. A backup that was cut short is never taken as "the latest". Backups and safety copies are never deleted by the plugin: prune the folder yourself.

## Configuration

There are no settings. The language pair (EN source, RO translation), the colour attribute match and the attribute display order are fixed in the code.

## Uninstall

Deactivate and delete the plugin. Deleting it removes its options (`smc__converted_from_ids`, `smc__converted_derived_ids`, the lock). It keeps, on purpose, the post meta `_smc_created_from_variable_id`, `_smc_color_value` and `_smc_converted_original` on the products, and the backup folder `wp-content/uploads/smc-wooproduct-converter-backups/`: those are the shop's data and its safety net. Delete them by hand if you no longer need them.

## Links

- Repository: <https://github.com/smcstylus/wp-plugin-wooproduct-converter>
- Changelog: [CHANGELOG.md](CHANGELOG.md)
- Issues: <https://github.com/smcstylus/wp-plugin-wooproduct-converter/issues>

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

© Mihai Calin Simion · [simion.mihai.calin@gmail.com](mailto:simion.mihai.calin@gmail.com) · [smcstylus.com](https://smcstylus.com) · [github.com/smcstylus](https://github.com/smcstylus)
