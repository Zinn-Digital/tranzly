<?php
/**
 * WooCommerce products, complete in every edition: a new translation of a product is a product
 * somebody can buy.
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

namespace ZinnDigital\Tranzly\Integrations;

use ZinnDigital\Tranzly\Core\Relations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ⚖️ Owner, 2026-09-30 (L07, WordPress.org closure item T-2): the free edition copies a product's
 * OWN settings onto a NEW translation — price, sale price and its dates, SKU, stock, tax, size and
 * weight, virtual/downloadable and its files, the gallery — so a translated product has its price
 * and can be added to the cart. Before 3.18 only the Pro WooCommerce module did, and a free
 * translation of a product was a product with no price: the shape WordPress.org closed the old
 * plugin for ("product translation is intentionally restricted").
 *
 * What stays with Pro (tz-c7): keeping price and stock in step AFTER the translation exists,
 * variations, attributes, the shop/cart/checkout/account pages and their texts, customer e-mails
 * and currencies. So this copies once, at creation, and never again.
 *
 * The product's type and visibility are taxonomy terms, which every new translation already gets
 * (Core\Content::create_post_translation copies every term of the original).
 */
final class Woo_Products extends Integration {

	/** A product's own settings, copied onto a new translation. */
	public const COPY_META = array(
		'_price',
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		'_sku',
		'_global_unique_id',
		'_stock',
		'_stock_status',
		'_manage_stock',
		'_backorders',
		'_low_stock_amount',
		'_sold_individually',
		'_weight',
		'_length',
		'_width',
		'_height',
		'_tax_status',
		'_tax_class',
		'_virtual',
		'_downloadable',
		'_downloadable_files',
		'_download_limit',
		'_download_expiry',
		'_product_image_gallery',
	);

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'woocommerce-products';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'WooCommerce products', 'tranzly' );
	}

	/**
	 * Present?
	 *
	 * @return bool
	 */
	public function available(): bool {
		return class_exists( '\WooCommerce' );
	}

	/**
	 * Feature: every public post type is translated in the free edition.
	 *
	 * @return string
	 */
	public function feature(): string {
		return 'tz-c1';
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'tranzly_post_translation_created', array( self::class, 'after_created' ), 25, 2 );
		add_filter( 'wc_product_has_unique_sku', array( self::class, 'sku_taken' ), 20, 3 );
		add_filter( 'wc_product_has_global_unique_id', array( self::class, 'gtin_taken' ), 20, 3 );
	}

	/**
	 * `wc_product_has_unique_sku` (despite its name, true means "another product has this SKU"):
	 * a product and its translations are one article, so they may share it.
	 *
	 * Without this WooCommerce answered every save of a translated product, and of its original,
	 * with "Invalid or duplicated SKU.", and its REST API refused the whole update.
	 *
	 * @param bool       $taken      WooCommerce's answer.
	 * @param int|string $product_id The product being saved (0: a new one).
	 * @param string     $sku        The SKU.
	 * @return bool
	 */
	public static function sku_taken( $taken, $product_id, $sku ) {
		return $taken && self::is_only_ours( 'sku', (int) $product_id, (string) $sku ) ? false : $taken;
	}

	/**
	 * `wc_product_has_global_unique_id`: the same for the GTIN, UPC, EAN or ISBN.
	 *
	 * @param bool       $taken      WooCommerce's answer.
	 * @param int|string $product_id The product being saved (0: a new one).
	 * @param string     $gtin       The number.
	 * @return bool
	 */
	public static function gtin_taken( $taken, $product_id, $gtin ) {
		return $taken && self::is_only_ours( 'global_unique_id', (int) $product_id, (string) $gtin ) ? false : $taken;
	}

	/**
	 * Is every other product with this value a translation (or the original) of this one?
	 *
	 * @param string $column     `sku` or `global_unique_id`.
	 * @param int    $product_id The product being saved.
	 * @param string $value      The value.
	 * @return bool
	 */
	private static function is_only_ours( string $column, int $product_id, string $value ): bool {
		$group = Relations::translations( 'post', $product_id );
		if ( count( $group ) < 2 ) {
			return false;
		}
		global $wpdb;
		// The products WooCommerce's own check looks at (WC_Product_Data_Store_CPT::is_existing_sku),
		// slashed value included; it stops at the first one, so its answer cannot tell whose it is.
		// One more row than the group has members is enough: a stranger is then always among them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no function that returns every holder, and asked while a product is saved, a cached answer could let two products take one SKU.
		$holders = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM %i p INNER JOIN %i l ON p.ID = l.product_id WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status <> 'trash' AND l.%i = %s AND l.product_id <> %d LIMIT %d",
				$wpdb->posts,
				$wpdb->prefix . 'wc_product_meta_lookup',
				$column,
				wp_slash( $value ),
				$product_id,
				count( $group ) + 1
			)
		);

		return self::all_in_group( (array) $holders, $group );
	}

	/**
	 * Somebody has it, and nobody outside the group does.
	 *
	 * @param array<int, int|string> $holders The other products with the value.
	 * @param array<string, int>     $group   Language => product.
	 * @return bool
	 */
	public static function all_in_group( array $holders, array $group ): bool {
		return array() !== $holders && array() === array_diff( array_map( 'intval', $holders ), array_map( 'intval', $group ) );
	}

	/**
	 * A new product translation gets the product's own settings.
	 *
	 * @param int $source_id The original.
	 * @return array<int, string>
	 */
	public function copy_meta( int $source_id ): array {
		return 'product' === get_post_type( $source_id ) ? self::COPY_META : array();
	}

	/**
	 * `tranzly_post_translation_created`: let WooCommerce read the new product once, so its lookup
	 * table (where it answers "what price?" and "in stock?") has the copied values.
	 *
	 * @param int $target    The translation.
	 * @param int $source_id The original.
	 * @return void
	 */
	public static function after_created( $target, $source_id ): void {
		if ( 'product' !== get_post_type( (int) $source_id ) || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		// The Pro module keeps products in step and re-saves them itself; one writer at a time.
		if ( isset( Integrations::live()['woocommerce'] ) ) {
			return;
		}
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( (int) $target );
		}
		$product = wc_get_product( (int) $target );
		if ( $product ) {
			$product->save();
		}
	}
}
