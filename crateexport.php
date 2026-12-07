<?php
/**
 * Plugin Name:       CrateExport for WooCommerce
 * Description:       Export your WooCommerce catalog — including variable products with every variation and attribute — as a clean CSV or a CSV formatted for Shopify's product import.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            James Peasley
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       crateexport-for-woocommerce
 * Requires Plugins:  woocommerce
 *
 * ---------------------------------------------------------------------
 * This is intentionally a single-file plugin. Everything (admin screen,
 * exporter, CSV builders, download handler) lives in this one file for
 * simplicity. No custom database table — exports are generated on the
 * fly and streamed straight to the browser as a file download.
 * ---------------------------------------------------------------------
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CRATEEXPORT_VERSION', '1.0.0' );
define( 'CRATEEXPORT_PLUGIN_FILE', __FILE__ );

/* =====================================================================
 * Bootstrap / WooCommerce dependency check
 * ===================================================================== */

/**
 * Tell WooCommerce this plugin is compatible with High-Performance Order
 * Storage and the block checkout. CrateExport only reads product data and
 * never touches orders or the checkout, so both declarations are accurate.
 */
function crateexport_declare_woocommerce_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CRATEEXPORT_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CRATEEXPORT_PLUGIN_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'crateexport_declare_woocommerce_compatibility' );

function crateexport_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'crateexport_missing_woocommerce_notice' );
		return;
	}
	new CrateExport_Admin();
}
add_action( 'plugins_loaded', 'crateexport_init' );

function crateexport_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' .
		esc_html__( 'CrateExport for WooCommerce requires WooCommerce to be installed and active.', 'crateexport-for-woocommerce' ) .
		'</p></div>';
}

/* =====================================================================
 * Core exporter: gathers WooCommerce product data and builds CSV rows.
 * Kept separate from the admin UI.
 * ===================================================================== */

class CrateExport_Exporter {

	/**
	 * Fetch products matching the given filters.
	 *
	 * @param array $args {
	 *     @type int[]  $category_ids   Product category term IDs. Empty = all.
	 *     @type string $stock_status   'any', 'instock', 'outofstock', 'onbackorder'.
	 * }
	 * @return WC_Product[]
	 */
	public function get_products( $args = array() ) {
		$defaults = array(
			'category_ids' => array(),
			'stock_status' => 'any',
			'limit'        => 100,
			'page'         => 1,
		);
		$args = wp_parse_args( $args, $defaults );

		$query_args = array(
			'status'  => 'publish',
			'limit'   => absint( $args['limit'] ),
			'page'    => max( 1, absint( $args['page'] ) ),
			'orderby' => 'ID',
			'order'   => 'ASC',
			'type'    => array( 'simple', 'variable' ),
			'return'  => 'objects',
		);

		if ( ! empty( $args['category_ids'] ) ) {
			$query_args['category'] = array_map( 'absint', $args['category_ids'] );
		}

		if ( 'any' !== $args['stock_status'] ) {
			$query_args['stock_status'] = $args['stock_status'];
		}

		return wc_get_products( $query_args );
	}

	/**
	 * Every variation of a variable product, as WC_Product_Variation objects.
	 *
	 * @param WC_Product_Variable $product
	 * @return WC_Product_Variation[]
	 */
	private function get_variations( $product ) {
		$variations = array();
		foreach ( $product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation instanceof WC_Product_Variation ) {
				$variations[] = $variation;
			}
		}
		return $variations;
	}

	/**
	 * Pipe-separated image URLs (featured image first, then gallery).
	 *
	 * @param WC_Product $product
	 * @return string
	 */
	private function get_image_urls( $product ) {
		return implode( '|', $this->get_image_url_list( $product ) );
	}

	/**
	 * Image URLs as an array (featured image first, then gallery).
	 *
	 * @param WC_Product $product
	 * @return string[]
	 */
	private function get_image_url_list( $product ) {
		$urls = array();

		$featured_id = $product->get_image_id();
		if ( $featured_id ) {
			$url = wp_get_attachment_image_url( $featured_id, 'full' );
			if ( $url ) {
				$urls[] = $url;
			}
		}

		foreach ( $product->get_gallery_image_ids() as $gallery_id ) {
			$url = wp_get_attachment_image_url( $gallery_id, 'full' );
			if ( $url ) {
				$urls[] = $url;
			}
		}

		return $urls;
	}

	/**
	 * Category names, pipe-separated, most specific first.
	 *
	 * @param WC_Product $product
	 * @return string
	 */
	private function get_category_names( $product ) {
		$names = array();
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$names[] = $term->name;
			}
		}
		return implode( '|', $names );
	}

	/**
	 * Tag names, pipe-separated.
	 *
	 * @param WC_Product $product
	 * @return string
	 */
	private function get_tag_names( $product ) {
		$names = array();
		$terms = get_the_terms( $product->get_id(), 'product_tag' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$names[] = $term->name;
			}
		}
		return implode( '|', $names );
	}

	/**
	 * A product's own attributes as "Name: Value|Name: Value".
	 * For variable products this is the set of attributes used for
	 * variations (e.g. "Size", "Color"), not each variation's value.
	 *
	 * @param WC_Product $product
	 * @return array Ordered list of attribute names (taxonomy label or custom name).
	 */
	private function get_attribute_names( $product ) {
		$names = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( $attribute->get_variation() ) {
				if ( $attribute->is_taxonomy() ) {
					$tax_object = get_taxonomy( $attribute->get_name() );
					$names[]    = $tax_object ? wc_attribute_label( $attribute->get_name() ) : $attribute->get_name();
				} else {
					$names[] = $attribute->get_name();
				}
			}
		}
		return $names;
	}

	/**
	 * A single variation's value for a given attribute name.
	 *
	 * @param WC_Product_Variation $variation
	 * @param string               $attribute_name As returned by get_attribute_names().
	 * @return string
	 */
	private function get_variation_attribute_value( $variation, $attribute_name ) {
		$attributes = $variation->get_variation_attributes( false );
		foreach ( $attributes as $key => $value ) {
			// $key looks like 'attribute_pa_size' or 'attribute_size'.
			$clean_key = preg_replace( '/^attribute_/', '', $key );
			$label     = taxonomy_exists( $clean_key ) ? wc_attribute_label( $clean_key ) : $clean_key;

			if ( strtolower( $label ) === strtolower( $attribute_name ) || strtolower( $clean_key ) === strtolower( $attribute_name ) ) {
				if ( taxonomy_exists( $clean_key ) && $value ) {
					$term = get_term_by( 'slug', $value, $clean_key );
					return $term ? $term->name : $value;
				}
				return $value;
			}
		}
		return '';
	}

	/**
	 * Meta keys already covered by dedicated columns elsewhere, or that
	 * are internal WordPress/WooCommerce bookkeeping with no export value.
	 * Anything NOT in this list falls through to "extra" custom fields —
	 * this is what catches ACF fields, Cost of Goods, Bundles data, and
	 * anything else a third-party plugin has quietly attached to the
	 * product, without needing to hard-code support for every plugin.
	 *
	 * @return string[]
	 */
	private function get_known_meta_keys() {
		return array(
			'_sku', '_regular_price', '_sale_price', '_price', '_stock', '_stock_status',
			'_manage_stock', '_backorders', '_weight', '_length', '_width', '_height',
			'_thumbnail_id', '_product_image_gallery', '_product_attributes',
			'_variation_description', '_downloadable', '_virtual', '_visibility',
			'_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date',
			'total_sales', '_default_attributes', '_product_version', '_wc_average_rating',
			'_wc_review_count', '_wc_rating_count', '_tax_status', '_tax_class',
			'_sold_individually', '_purchase_note', '_upsell_ids', '_crosssell_ids',
			// Handled as their own named columns rather than dumped generically.
			'_yoast_wpseo_title', '_yoast_wpseo_metadesc',
		);
	}

	/**
	 * Everything else attached to a product/variation as post meta —
	 * this is where ACF fields and other extension data end up, tagged
	 * with the plugin they most likely came from where it's obvious.
	 *
	 * @param int $post_id
	 * @return string "Key: Value|Key: Value"
	 */
	private function get_extra_meta_pairs( $post_id ) {
		$all_meta   = get_post_meta( $post_id );
		$known_keys = $this->get_known_meta_keys();
		$pairs      = array();

		foreach ( $all_meta as $key => $values ) {
			if ( in_array( $key, $known_keys, true ) ) {
				continue;
			}
			// Skip WordPress/plugin internal keys (leading underscore is the
			// WP convention for "hidden" meta) EXCEPT ACF fields, which are
			// almost always underscore-prefixed shadow keys of a visible
			// field — those shadow keys just store the field reference and
			// aren't useful on their own, so we still skip underscore keys,
			// but ACF's user-facing values are stored under the plain
			// (non-underscore) key, which this loop already picks up.
			if ( 0 === strpos( $key, '_' ) ) {
				continue;
			}
			$value = is_array( $values ) ? reset( $values ) : $values;
			if ( is_array( $value ) || is_object( $value ) ) {
				$value = wp_json_encode( $value );
			}
			if ( '' === (string) $value ) {
				continue;
			}
			$pairs[] = $key . ': ' . $value;
		}

		return implode( '|', $pairs );
	}

	/**
	 * Yoast SEO's title/meta description for a product, if present.
	 *
	 * @param int $post_id
	 * @return array { title, description }
	 */
	private function get_yoast_seo_fields( $post_id ) {
		return array(
			'title'       => get_post_meta( $post_id, '_yoast_wpseo_title', true ),
			'description' => get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
		);
	}

	/* -----------------------------------------------------------------
	 * Generic clean CSV — one row per simple product, one row per
	 * variation for variable products, with full attribute values.
	 * ----------------------------------------------------------------- */

	public function build_generic_rows( $products ) {
		$rows = array();

		foreach ( $products as $product ) {
			if ( $product->is_type( 'variable' ) ) {
				$attribute_names = $this->get_attribute_names( $product );
				$variations      = $this->get_variations( $product );

				foreach ( $variations as $variation ) {
					$attr_pairs = array();
					foreach ( $attribute_names as $attribute_name ) {
						$value = $this->get_variation_attribute_value( $variation, $attribute_name );
						if ( '' !== $value ) {
							$attr_pairs[] = $attribute_name . ': ' . $value;
						}
					}

					$seo = $this->get_yoast_seo_fields( $product->get_id() );

					$rows[] = array(
						'parent_sku'   => $product->get_sku(),
						'sku'          => $variation->get_sku() ? $variation->get_sku() : $product->get_sku() . '-' . $variation->get_id(),
						'type'         => 'variation',
						'name'         => $product->get_name(),
						'description'  => $product->get_description(),
						'short_desc'   => $product->get_short_description(),
						'regular_price' => $variation->get_regular_price(),
						'sale_price'   => $variation->get_sale_price(),
						'stock_qty'    => $variation->get_stock_quantity(),
						'stock_status' => $variation->get_stock_status(),
						'weight'       => $variation->get_weight(),
						'length'       => $variation->get_length(),
						'width'        => $variation->get_width(),
						'height'       => $variation->get_height(),
						'categories'   => $this->get_category_names( $product ),
						'tags'         => $this->get_tag_names( $product ),
						'attributes'   => implode( '|', $attr_pairs ),
						'images'       => $this->get_image_urls( $variation->get_image_id() ? $variation : $product ),
						'seo_title'    => $seo['title'],
						'seo_desc'     => $seo['description'],
						// Extra meta pulled from both the parent product and this
						// specific variation, since plugins can attach data to either.
						'custom_fields' => trim( $this->get_extra_meta_pairs( $product->get_id() ) . '|' . $this->get_extra_meta_pairs( $variation->get_id() ), '|' ),
					);
				}
			} else {
				$seo = $this->get_yoast_seo_fields( $product->get_id() );

				$rows[] = array(
					'parent_sku'    => '',
					'sku'           => $product->get_sku(),
					'type'          => 'simple',
					'name'          => $product->get_name(),
					'description'   => $product->get_description(),
					'short_desc'    => $product->get_short_description(),
					'regular_price' => $product->get_regular_price(),
					'sale_price'    => $product->get_sale_price(),
					'stock_qty'     => $product->get_stock_quantity(),
					'stock_status'  => $product->get_stock_status(),
					'weight'        => $product->get_weight(),
					'length'        => $product->get_length(),
					'width'         => $product->get_width(),
					'height'        => $product->get_height(),
					'categories'    => $this->get_category_names( $product ),
					'tags'          => $this->get_tag_names( $product ),
					'attributes'    => '',
					'images'        => $this->get_image_urls( $product ),
					'seo_title'     => $seo['title'],
					'seo_desc'      => $seo['description'],
					'custom_fields' => $this->get_extra_meta_pairs( $product->get_id() ),
				);
			}
		}

		return $rows;
	}

	public function generic_header_row() {
		return array(
			'Parent SKU', 'SKU', 'Type', 'Name', 'Description', 'Short Description',
			'Regular Price', 'Sale Price', 'Stock Qty', 'Stock Status',
			'Weight', 'Length', 'Width', 'Height',
			'Categories', 'Tags', 'Attributes', 'Images',
			'SEO Title', 'SEO Meta Description', 'Custom Fields',
		);
	}

	/* -----------------------------------------------------------------
	 * Shopify-ready CSV. Follows Shopify's documented product CSV spec:
	 * every variant row shares the same Handle; Option1/2 Name+Value
	 * repeat on every row; Title/Body/Vendor/Images only appear on the
	 * first row for a given product.
	 * ----------------------------------------------------------------- */

	public function build_shopify_rows( $products ) {
		$rows = array();

		foreach ( $products as $product ) {
			$handle = sanitize_title( $product->get_slug() ? $product->get_slug() : $product->get_name() );

			$images     = $this->get_image_url_list( $product );
			$variations = $product->is_type( 'variable' ) ? $this->get_variations( $product ) : array();

			if ( ! empty( $variations ) ) {
				$attribute_names = array_slice( $this->get_attribute_names( $product ), 0, 3 ); // Shopify supports up to 3 options.
				$is_first_row    = true;

				foreach ( $variations as $variation ) {
					$row = $this->shopify_base_row( $handle, $product, $variation, $is_first_row );

					for ( $i = 0; $i < 3; $i++ ) {
						$option_name  = isset( $attribute_names[ $i ] ) ? $attribute_names[ $i ] : '';
						$option_value = $option_name ? $this->get_variation_attribute_value( $variation, $option_name ) : '';
						$row[ 'Option' . ( $i + 1 ) . ' Name' ]  = $is_first_row ? $option_name : '';
						$row[ 'Option' . ( $i + 1 ) . ' Value' ] = $option_value;
					}

					if ( $is_first_row && ! empty( $images ) ) {
						$row['Image Src']      = $images[0];
						$row['Image Position'] = 1;
					}

					$rows[]       = $row;
					$is_first_row = false;
				}
			} else {
				// Simple product (or a variable product with no variations).
				$row                   = $this->shopify_base_row( $handle, $product, $product, true );
				$row['Option1 Name']   = 'Title';
				$row['Option1 Value']  = 'Default Title';
				if ( ! empty( $images ) ) {
					$row['Image Src']      = $images[0];
					$row['Image Position'] = 1;
				}
				$rows[] = $row;
			}

			// Shopify takes one image per row: extra images go on their own
			// rows that carry only the handle, the image URL and its position.
			for ( $i = 1; $i < count( $images ); $i++ ) {
				$image_row                   = $this->shopify_empty_row( $handle );
				$image_row['Image Src']      = $images[ $i ];
				$image_row['Image Position'] = $i + 1;
				$rows[]                      = $image_row;
			}
		}

		return $rows;
	}

	/**
	 * Fields common to every Shopify row, with parent-level fields
	 * blanked out unless this is the first row for the product.
	 *
	 * @param string     $handle
	 * @param WC_Product $product      The parent product (for title/body/images/tags).
	 * @param WC_Product $price_source The product or variation to pull SKU/price/stock from.
	 * @param bool       $is_first_row
	 * @return array
	 */
	private function shopify_base_row( $handle, $product, $price_source, $is_first_row ) {
		$regular = $price_source->get_regular_price();
		$sale    = $price_source->get_sale_price();

		// On sale: Shopify's price is the selling price, compare-at is the original.
		if ( '' !== $sale && null !== $sale ) {
			$price      = $sale;
			$compare_at = $regular;
		} else {
			$price      = $regular;
			$compare_at = '';
		}

		$manages_stock = $price_source->managing_stock();
		$weight        = $price_source->get_weight();
		$grams         = '' !== $weight ? round( (float) wc_get_weight( $weight, 'g' ) ) : '';

		$row                              = $this->shopify_empty_row( $handle );
		$row['Title']                     = $is_first_row ? $product->get_name() : '';
		$row['Body (HTML)']               = $is_first_row ? $product->get_description() : '';
		$row['Vendor']                    = $is_first_row ? get_bloginfo( 'name' ) : '';
		$row['Type']                      = $is_first_row ? $this->get_category_names( $product ) : '';
		$row['Tags']                      = $is_first_row ? $this->get_tag_names( $product ) : '';
		$row['Published']                 = $is_first_row ? 'TRUE' : '';
		$row['Variant SKU']               = $price_source->get_sku();
		$row['Variant Grams']             = $grams;
		$row['Variant Inventory Tracker'] = $manages_stock ? 'shopify' : '';
		$row['Variant Inventory Qty']     = $manages_stock ? (int) $price_source->get_stock_quantity() : '';
		$row['Variant Inventory Policy']  = $price_source->backorders_allowed() ? 'continue' : 'deny';
		$row['Variant Fulfillment Service'] = 'manual';
		$row['Variant Price']             = $price;
		$row['Variant Compare At Price']  = $compare_at;
		$row['Variant Requires Shipping'] = $price_source->needs_shipping() ? 'TRUE' : 'FALSE';
		$row['Variant Taxable']           = $price_source->is_taxable() ? 'TRUE' : 'FALSE';
		$row['Status']                    = $is_first_row ? 'active' : '';

		return $row;
	}

	/**
	 * A row containing only the handle, with every column present and blank
	 * and in header order, so rows always line up with the header.
	 *
	 * @param string $handle
	 * @return array
	 */
	private function shopify_empty_row( $handle ) {
		$row = array_fill_keys( $this->shopify_header_row(), '' );
		$row['Handle'] = $handle;
		return $row;
	}

	public function shopify_header_row() {
		return array(
			'Handle', 'Title', 'Body (HTML)', 'Vendor', 'Type', 'Tags', 'Published',
			'Option1 Name', 'Option1 Value', 'Option2 Name', 'Option2 Value', 'Option3 Name', 'Option3 Value',
			'Variant SKU', 'Variant Grams', 'Variant Inventory Tracker', 'Variant Inventory Qty',
			'Variant Inventory Policy', 'Variant Fulfillment Service', 'Variant Price', 'Variant Compare At Price',
			'Variant Requires Shipping', 'Variant Taxable',
			'Image Src', 'Image Position', 'Status',
		);
	}

	/**
	 * Stream an array of associative rows to the browser as a CSV download.
	 *
	 * @param string  $filename
	 * @param array   $header Column headings, in order.
	 * @param array[] $rows   Associative rows keyed the same as $header (order matters, not exact key match).
	 */
	public function stream_csv( $filename, $header, $rows ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$handle = fopen( 'php://output', 'w' );
		fputcsv( $handle, $header );
		foreach ( $rows as $row ) {
			fputcsv( $handle, array_values( $row ) );
		}
		// The php://output stream is closed by PHP when the request ends below.
		exit;
	}

	/**
	 * Stream a CSV download page by page, so large catalogues never have to
	 * be held in memory all at once.
	 *
	 * @param string   $filename
	 * @param array    $header       Column headings, in order.
	 * @param array    $query_args   Filters passed to get_products().
	 * @param callable $row_builder  Takes an array of products, returns rows.
	 */
	public function stream_csv_paged( $filename, $header, $query_args, $row_builder ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$handle   = fopen( 'php://output', 'w' );
		$per_page = 100;
		$page     = 1;

		fputcsv( $handle, $header );

		do {
			$products = $this->get_products( array_merge( $query_args, array( 'limit' => $per_page, 'page' => $page ) ) );
			foreach ( call_user_func( $row_builder, $products ) as $row ) {
				fputcsv( $handle, array_values( $row ) );
			}
			$count = count( $products );
			$page++;
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( $count === $per_page );

		// The php://output stream is closed by PHP when the request ends below.
		exit;
	}
}

/* =====================================================================
 * Admin: menu, export screen, and the download handler.
 * ===================================================================== */

class CrateExport_Admin {

	/** @var CrateExport_Exporter */
	private $exporter;

	public function __construct() {
		$this->exporter = new CrateExport_Exporter();

		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_crateexport_export', array( $this, 'handle_export' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CRATEEXPORT_PLUGIN_FILE ), array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Adds an "Export" shortcut next to Deactivate on the Plugins screen.
	 */

	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'CrateExport', 'crateexport-for-woocommerce' ),
			__( 'CrateExport', 'crateexport-for-woocommerce' ),
			'manage_woocommerce',
			'crateexport',
			array( $this, 'render_page' )
		);
	}

	public function add_plugin_action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=crateexport' ) ) . '">' . esc_html__( 'Export', 'crateexport-for-woocommerce' ) . '</a>'
		);
		return $links;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'CrateExport', 'crateexport-for-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'Export your WooCommerce products to a clean CSV, or a file mapped for a specific destination. Variable products export with every variation and attribute intact, and the generic CSV also captures SEO title/description (Yoast) and any custom fields added by other plugins (like ACF), so nothing quietly gets left behind.', 'crateexport-for-woocommerce' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="crateexport_export" />
				<?php wp_nonce_field( 'crateexport_export', 'crateexport_nonce' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Export format', 'crateexport-for-woocommerce' ); ?></th>
						<td>
							<label><input type="radio" name="crateexport_format" value="generic" checked="checked" /> <?php esc_html_e( 'Generic clean CSV', 'crateexport-for-woocommerce' ); ?></label><br />
							<label><input type="radio" name="crateexport_format" value="shopify" /> <?php esc_html_e( 'Shopify-ready CSV', 'crateexport-for-woocommerce' ); ?></label>						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Category', 'crateexport-for-woocommerce' ); ?></th>
						<td>
							<select name="crateexport_category">
								<option value=""><?php esc_html_e( 'All categories', 'crateexport-for-woocommerce' ); ?></option>
								<?php if ( ! is_wp_error( $categories ) ) : ?>
									<?php foreach ( $categories as $category ) : ?>
										<option value="<?php echo esc_attr( $category->term_id ); ?>"><?php echo esc_html( $category->name ); ?></option>
									<?php endforeach; ?>
								<?php endif; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Stock status', 'crateexport-for-woocommerce' ); ?></th>
						<td>
							<select name="crateexport_stock_status">
								<option value="any"><?php esc_html_e( 'Any', 'crateexport-for-woocommerce' ); ?></option>
								<option value="instock"><?php esc_html_e( 'In stock', 'crateexport-for-woocommerce' ); ?></option>
								<option value="outofstock"><?php esc_html_e( 'Out of stock', 'crateexport-for-woocommerce' ); ?></option>
								<option value="onbackorder"><?php esc_html_e( 'On backorder', 'crateexport-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Variations', 'crateexport-for-woocommerce' ); ?></th>
						<td>
							<label><input type="checkbox" checked="checked" disabled="disabled" /> <?php esc_html_e( 'Include every variation and attribute (always on — this is the whole point)', 'crateexport-for-woocommerce' ); ?></label>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Export Now', 'crateexport-for-woocommerce' ) ); ?>
			</form>

			<p style="color:#666;margin-top:2em;">
				<?php esc_html_e( 'CrateExport is not affiliated with or endorsed by Shopify. Always run a test import with a few products before importing your whole catalog.', 'crateexport-for-woocommerce' ); ?>
			</p>
		</div>
		<?php
	}

	public function handle_export() {
		if ( ! isset( $_POST['crateexport_nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['crateexport_nonce'] ) ), 'crateexport_export' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'crateexport-for-woocommerce' ) );
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'crateexport-for-woocommerce' ) );
		}

		$allowed_formats = array( 'generic', 'shopify' );
		$format          = isset( $_POST['crateexport_format'] ) ? sanitize_key( $_POST['crateexport_format'] ) : 'generic';
		if ( ! in_array( $format, $allowed_formats, true ) ) {
			$format = 'generic';
		}

		$category_id  = isset( $_POST['crateexport_category'] ) ? absint( $_POST['crateexport_category'] ) : 0;
		$category_ids = $category_id ? array( $category_id ) : array();

		$allowed_stock = array( 'any', 'instock', 'outofstock', 'onbackorder' );
		$stock_status  = isset( $_POST['crateexport_stock_status'] ) ? sanitize_key( $_POST['crateexport_stock_status'] ) : 'any';
		if ( ! in_array( $stock_status, $allowed_stock, true ) ) {
			$stock_status = 'any';
		}

		$query_args = array(
			'category_ids' => $category_ids,
			'stock_status' => $stock_status,
		);

		$date = gmdate( 'Y-m-d' );

		if ( 'shopify' === $format ) {
			$this->exporter->stream_csv_paged(
				"crateexport-shopify-{$date}.csv",
				$this->exporter->shopify_header_row(),
				$query_args,
				array( $this->exporter, 'build_shopify_rows' )
			);
		} else {
			$this->exporter->stream_csv_paged(
				"crateexport-{$date}.csv",
				$this->exporter->generic_header_row(),
				$query_args,
				array( $this->exporter, 'build_generic_rows' )
			);
		}
	}
}
