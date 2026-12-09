=== SMCStylus WooProduct Converter ===
Contributors: smcstylus
Tags: woocommerce, products, variable products, wpml, conversion
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts variable WooCommerce products into one simple product per colour, with linked WPML translations and a products backup.

== Description ==

SMCStylus WooProduct Converter turns each English variable product that has a colour attribute into one simple product per colour. The Romanian translation is converted as well and the new products are linked as WPML translations. The original variable products are set to draft.

The plugin is built for WooCommerce with WPML, English as the source language and Romanian as the translation. It includes a dry run, a dry run with debug output, an SQL backup and restore of the posts and post meta tables, duplicate clean-up and actions to publish or delete the original and derived products.

Back up your database before running a conversion.

== Installation ==

1. Place the plugin in `wp-content/plugins/smcstylus-wooproduct-converter` or upload the ZIP under Plugins > Add New.
2. Activate SMCStylus WooProduct Converter.
3. Open SMC Products in the admin menu, create a backup on the Other tab and run a dry run on the Test tab.

== Changelog ==

= 1.1.2 =
* Changed: author identity and contact details (name Mihai-Călin SIMION, smcstylus@gmail.com, www.smcstylus.com); single author. No change in behaviour.

= 1.1.1 =
* Licence changed from MIT to GPLv2 or later, the licence of WordPress. No change in behaviour.

= 1.1.0 =
* Fixed (serious): restoring a backup dropped the posts and postmeta tables and could not recreate them. Backups and restores are rewritten: products only, transactional, validated before anything is touched, with a safety copy first.
* Security: backups were saved in wp-content/ with a guessable name and could be downloaded; they now go to a closed folder with a random file name, and old ones are moved there.
* Fixed: custom fields with backslashes lost them in the copy; the variable product's own attribute list overwrote the single-colour attributes; Publish and Delete acted on drafts that were not converted by the plugin; Delete derived removed products that had sales; Delete duplicates could remove the Romanian products and kept the newest copy; price and stock now come from the variations of each colour; shipping class, featured flag and visibility are copied; the dry run reported 0 products; the conversion and restore cannot run twice at once.
* Added: uninstall.php, a test suite, Romanian translation of the new messages.

= 1.0.1 =

* Fixed: the translation links are only created when the WPML plugin is active (Polylang also defines icl_object_id(), which sent the plugin to a table that does not exist).

= 1.0.0 =
* First tagged release under the MIT licence: conversion, dry run, backup and restore, English source strings with a Romanian translation.
