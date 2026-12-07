=== CrateExport for WooCommerce ===
Contributors: jpeasley
Tags: woocommerce, export, csv, migration, products
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export your WooCommerce products to a clean CSV, or a CSV formatted for Shopify's product import, with every variation and attribute included.

== Description ==

CrateExport exports your WooCommerce catalog to a CSV file. It is built to handle variable products properly: every variation gets its own row, with its SKU, price, stock and attribute values filled in.

**What CrateExport exports:**

* Simple and variable products, with one row per variation and every attribute (Size, Color, etc.) matched to its value
* SKUs, regular and sale prices, stock quantity and status, weight and dimensions
* Categories, tags, and full and short descriptions
* Featured image and gallery image URLs
* Yoast SEO title and meta description, if Yoast SEO is active
* Custom fields added by other plugins, including Advanced Custom Fields (ACF) values stored as post meta
* A **generic CSV** for spreadsheets, backups, or your own import mapping
* A **CSV formatted for Shopify's product import** (Handle, Option1-3 Name/Value, one row per variant, one row per extra image)

Large catalogs are exported in batches, so the export does not need to load every product into memory at once.

**Please test before a full migration.** Product data varies a lot between stores. Import a handful of products into Shopify first and check the result before you import everything. Shopify supports a maximum of three options per product, so only the first three attributes of a variable product are exported as options.

CrateExport only exports from WooCommerce. It does not import data into another platform. CrateExport is not affiliated with or endorsed by Shopify or Automattic. Shopify and WooCommerce are trademarks of their respective owners.

= Privacy =

CrateExport reads only the WooCommerce product data already in your own database and streams it to your browser as a CSV download. It does not send data to any external server, does not phone home, and does not set cookies or track anything.

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/crateexport`, or install the plugin directly through the Plugins screen in wp-admin.
2. Activate the plugin. WooCommerce must already be installed and active. CrateExport shows a notice if it isn't.
3. Go to WooCommerce > CrateExport, choose a format, and click Export Now.

== Frequently Asked Questions ==

= Do I need WooCommerce for this to work? =

Yes. CrateExport exports WooCommerce product data and requires WooCommerce to be installed and active.

= Does it export variations and attributes? =

Yes. Every variation of a variable product gets its own row with its attribute values, in both the generic and Shopify formats.

= Does it export custom fields from Advanced Custom Fields or similar plugins? =

The generic CSV includes a "Custom Fields" column that captures extra post meta attached to a product, which includes values stored by ACF. Fields that other plugins store outside normal post meta may not be included.

= Does this import data into another platform for me? =

No. CrateExport only exports from WooCommerce. Upload the Shopify-formatted file in Shopify's own product importer.

= Does it export orders, customers or reviews? =

No. CrateExport exports published simple and variable products only.

= Does it modify or delete any of my product data? =

No. CrateExport only reads data to build the export file.

== Screenshots ==

1. The CrateExport screen: choose a format, filter by category or stock status, and export.
2. A generic CSV opened in a spreadsheet, showing variation and attribute data.

== Changelog ==

= 1.0.0 =
* Initial release: generic CSV and Shopify-formatted CSV export, variation and attribute support, category and stock filtering, Yoast SEO fields, and custom field capture.
