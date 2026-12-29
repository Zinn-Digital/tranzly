<?php
/**
 * Loads and wires the translation core, its REST routes and its WP-CLI command.
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

namespace ZinnDigital\Tranzly\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/api/functions-api.php';

// The background queue's runner. It must load before `plugins_loaded`, where it elects the newest
// copy on the site (WooCommerce and other plugins bundle it too); ours may or may not be the one used.
require_once dirname( __DIR__, 2 ) . '/vendor/woocommerce/action-scheduler/action-scheduler.php';

/**
 * One entry point for the plugin's bootstrap, so the files outside this directory change by one
 * line each.
 */
final class Boot {

	/**
	 * Hook everything.
	 *
	 * @return void
	 */
	public static function register(): void {
		Schema::register();
		Content::register();
		Term_Sync::register();
		Relations::register();
		Strings::register();
		Legacy_Import::register();
		Network::register();
		Queue::register();
		Language_Packs::register();
		add_action( 'tranzly_register_engines', array( self::class, 'register_engines' ), 5 );
		\ZinnDigital\Tranzly\Api\Language_Switch::register();
		\ZinnDigital\Tranzly\Api\Rest_Content::register();
		\ZinnDigital\Tranzly\Api\Rest_Engines::register();
		Held::register();
		\ZinnDigital\Tranzly\Api\Rest_Jobs::register();
		\ZinnDigital\Tranzly\Cli\Cli::register();
		/**
		 * Fires when a Tranzly module has registered its hooks, so an add-on can add its own parts to it.
		 *
		 * @param string $module core, seo, switcher, content or workflow.
		 */
		do_action( 'tranzly_module_registered', 'core' );
		// A registry made before Tranzly started (WP-CLI, Cli_Start) is announced now.
		\ZinnDigital\Tranzly\Engines\Registry::announce();
	}

	/**
	 * The engines Tranzly ships: DeepL always; the AI models when the AI core is in this build.
	 *
	 * @param \ZinnDigital\Tranzly\Engines\Registry $registry The registry.
	 * @return void
	 */
	public static function register_engines( $registry ): void {
		$registry->add( new \ZinnDigital\Tranzly\Engines\DeepL() );
		if ( \ZinnDigital\Tranzly\Engines\Ai::available() ) {
			$registry->add( new \ZinnDigital\Tranzly\Engines\Ai() );
		}
	}

	/**
	 * Activation: create the tables straight away (an UPDATE reaches Schema::maybe_install()).
	 *
	 * @return void
	 */
	public static function activate(): void {
		Schema::install();
	}

	/**
	 * Uninstall: every table and option the core owns. The legacy plugin's post meta is left
	 * alone: it is the customer's old data, not ours.
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		global $wpdb;
		Schema::uninstall();
		foreach ( array( Options::OPTION, Secrets::OPTION, Legacy_Import::OPTION, Legacy_Import::STATUS_OPTION, Legacy_Import::FORMAT_OPTION, 'tranzly_legacy_widgets', Engine_Settings::OPTION, Engine_Settings::SPEND, Glossary::OPTION, 'tranzly_deepl_glossaries' ) as $option ) {
			delete_option( $option );
		}
		$like = $wpdb->esc_like( 'tranzly_strings_' ) . '%';
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: find our per-language options.
			delete_option( (string) $name );
		}
		delete_site_option( Network::OPTION );
		delete_post_meta_by_key( Strings::MEDIA_META );
		delete_post_meta_by_key( Held::META );
		delete_post_meta_by_key( Legacy_Import::STATUS_META );
		wp_clear_scheduled_hook( Legacy_Import::HOOK );
		delete_transient( 'tranzly_deepl_targets' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Queue::WORK );
			as_unschedule_all_actions( Queue::WATCHDOG );
		}
	}
}
