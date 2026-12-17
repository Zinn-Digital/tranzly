<?php
/**
 * Doofinder search in the reader's language (tz-r13).
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

namespace ZinnDigital\Tranzly\Integrations;

use ZinnDigital\Tranzly\Core\Translator;
use ZinnDigital\Tranzly\Assets;
use ZinnDigital\Tranzly\Languages;
use ZinnDigital\Tranzly\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Doofinder's WordPress plugin builds a separate search index per language only under WPML (its
 * Polylang branch is commented out), so on a Tranzly site the Doofinder layer searches ONE index in
 * the site's main language and a German reader's German query finds nothing. On a translated page
 * this integration translates the query the layer sends to Doofinder into the main language first
 * (Weglot 6.5 does the same), and the results come back from the one index.
 *
 * Cost and abuse: the route is public (a visitor types the query), so an answer is kept for 30 days
 * per language and query, a query is at most {@see MAX_CHARS} characters, and each visitor's address
 * gets at most {@see FRESH_PER_WINDOW} new translations per 10 minutes; past that the query is sent
 * as typed. Addresses are cheap to rotate, so the whole site also has a DAILY budget of
 * {@see DAILY_CHARS} characters sent for translation through this route (filter
 * `tranzly_search_query_daily_chars`): it is reserved atomically in the options table BEFORE the
 * engine is called, so parallel requests cannot overshoot it, and past it every query is sent as
 * typed until the next UTC day. A kept answer costs nothing and counts against nothing. Every
 * translation also goes through the engine chain, so the monthly spending caps apply as well.
 */
final class Doofinder extends Integration {

	public const MAX_CHARS        = 100;
	public const FRESH_PER_WINDOW = 30;
	public const DAILY_CHARS      = 20000;
	public const DAY_OPTION       = 'tranzly_dfq_chars_';
	private const WINDOW          = 600;
	private const KEEP            = 30 * DAY_IN_SECONDS;

	/**
	 * Machine id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'doofinder';
	}

	/**
	 * Name shown to the site owner.
	 *
	 * @return string
	 */
	public function label(): string {
		return 'Doofinder';
	}

	/**
	 * Is Doofinder active on this site?
	 *
	 * @return bool
	 */
	public function available(): bool {
		return class_exists( 'Doofinder\WP\JS_Layer' );
	}

	/**
	 * The feature record this integration belongs to.
	 *
	 * @return string
	 */
	public function feature(): string {
		return 'tz-r13';
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'wp_footer', array( self::class, 'script' ), 5 );
	}

	/**
	 * `GET tranzly/v1/search-query?lang=de_DE&q=…` → `{ "q": "<the query in the main language>" }`.
	 */
	public static function routes(): void {
		register_rest_route(
			'tranzly/v1',
			'/search-query',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'answer' ),
				'permission_callback' => '__return_true', // A visitor's search box: public on purpose, bounded below.
				'args'                => array(
					'lang' => array(
						'type'     => 'string',
						'required' => true,
					),
					'q'    => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Translate one visitor query into the main language (kept, bounded).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function answer( \WP_REST_Request $request ): \WP_REST_Response {
		$main  = Languages::default_code();
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$chain = Translator::chain( '', $main );
		$out   = self::serve(
			(string) $request->get_param( 'q' ),
			Languages::resolve( (string) $request->get_param( 'lang' ) ),
			$main,
			$ip,
			static function ( string $q, string $lang ) use ( $main, $chain ) {
				$ran = Translator::through_chain( $chain, array( 'text' => array( 'q' => $q ) ), $lang, $main, Translator::options_for( $main, $chain[0] ) );

				return is_wp_error( $ran ) ? $ran : (string) ( $ran['texts']['q'] ?? '' );
			},
			! is_wp_error( $chain ) && array() !== $chain
		);

		return self::reply( $out['q'], $out['how'] );
	}

	/**
	 * The route's decision, with the one paid step passed in: the kept answer first (free), then the
	 * visitor's window, then the site's daily character budget, and only then `$translate`.
	 *
	 * ⛔ No engine set up (`$ready` false) answers `unavailable` BEFORE the window and the budget: a
	 * site with no working engine used to count every query against both and answer "as typed", so
	 * nothing showed the search was never translated (PLUGINGAPS r38). A failed engine call answers
	 * `failed` and gives its characters back to the day's budget (nothing was translated).
	 *
	 * @param string      $q         The visitor's query.
	 * @param string|null $lang      The visitor's language (null = unknown).
	 * @param string      $main      The site's main language.
	 * @param string      $ip        The visitor's address.
	 * @param callable    $translate fn( string $q, string $lang ): string|\WP_Error, `$q` into `$main`; a WP_Error or '' on failure.
	 * @param bool        $ready     Is an engine set up to translate into `$main`.
	 * @return array{q: string, how: string}
	 */
	public static function serve( string $q, ?string $lang, string $main, string $ip, callable $translate, bool $ready = true ): array {
		$q = trim( sanitize_text_field( $q ) );
		if ( '' === $q || null === $lang || $main === $lang || mb_strlen( $q ) > self::MAX_CHARS ) {
			return array(
				'q'   => $q,
				'how' => 'as-typed',
			);
		}
		$key  = 'tz_dfq_' . md5( $lang . '|' . mb_strtolower( $q ) );
		$kept = get_transient( $key );
		if ( is_string( $kept ) && '' !== $kept ) {
			return array(
				'q'   => $kept,
				'how' => 'kept',
			);
		}
		if ( ! $ready ) {
			return array(
				'q'   => $q,
				'how' => 'unavailable',
			);
		}
		if ( ! self::within_limit( $ip ) || ! self::reserve_today( mb_strlen( $q ) ) ) {
			return array(
				'q'   => $q,
				'how' => 'limited',
			);
		}
		$ran    = $translate( $q, $lang );
		$answer = is_wp_error( $ran ) ? '' : trim( sanitize_text_field( (string) $ran ) );
		if ( '' === $answer ) {
			self::release_today( mb_strlen( $q ) );

			return array(
				'q'   => $q,
				'how' => 'failed',
			);
		}
		set_transient( $key, $answer, self::KEEP );

		return array(
			'q'   => $answer,
			'how' => 'translated',
		);
	}

	/**
	 * Count one fresh translation against this visitor's address; false once the window is full.
	 *
	 * @param string $ip The visitor's address.
	 */
	private static function within_limit( string $ip ): bool {
		$key = 'tz_dfq_ip_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= self::FRESH_PER_WINDOW ) {
			return false;
		}
		set_transient( $key, $n + 1, self::WINDOW );

		return true;
	}

	/**
	 * Reserve `$chars` of today's site-wide budget; false (and nothing reserved) when it would go
	 * past it. One conditional UPDATE does the check and the add together, so two requests at once
	 * cannot both take the last room. The day's row is created on first use and older days' rows go.
	 *
	 * @param int $chars Characters about to be sent for translation.
	 */
	public static function reserve_today( int $chars ): bool {
		global $wpdb;
		/**
		 * Filters the characters a day the whole site may send for translation through the public
		 * Doofinder search route (0 turns fresh search translation off; kept answers still serve).
		 *
		 * @param int $chars Characters per UTC day. Default 20,000.
		 */
		$cap = (int) apply_filters( 'tranzly_search_query_daily_chars', self::DAILY_CHARS );
		if ( $cap <= 0 || $chars <= 0 || $chars > $cap ) {
			return false;
		}
		$name = self::DAY_OPTION . gmdate( 'Ymd' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- an atomic check-and-add is the point: the options API reads then writes, which lets parallel requests overshoot the budget.
		$new = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, '0', 'no' )", $name ) );
		if ( 1 === $new ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s", $wpdb->esc_like( self::DAY_OPTION ) . '%', $name ) );
		}
		$took = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s AND option_value + %d <= %d", $chars, $name, $chars, $cap ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );

		return 1 === $took;
	}

	/**
	 * Give `$chars` back to today's budget after a reserved translation failed (never below 0).
	 *
	 * @param int $chars Characters reserved for the failed call.
	 */
	private static function release_today( int $chars ): void {
		global $wpdb;
		if ( $chars <= 0 ) {
			return;
		}
		$name = self::DAY_OPTION . gmdate( 'Ymd' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the same atomic row reserve_today() adds to.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = GREATEST( option_value - %d, 0 ) WHERE option_name = %s", $chars, $name ) );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * The route's answer.
	 *
	 * @param string $q   Query to send to Doofinder.
	 * @param string $how translated | kept | limited | as-typed | unavailable | failed.
	 */
	private static function reply( string $q, string $how ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'q'   => $q,
				'how' => $how,
			)
		);
	}

	/**
	 * Is Doofinder's JS layer switched on? A yes/no read of Doofinder's own setting; nothing
	 * from it is printed.
	 *
	 * @return bool
	 */
	private static function layer_on(): bool {
		// wporg-allowlist: the (bool) cast; only true/false leaves this read and nothing from the option is printed.
		return (bool) get_option( 'doofinder_for_wp_enable_js_layer' );
	}

	/**
	 * On a translated page with Doofinder's layer on: load `assets/doofinder.js`, which rewrites the
	 * `query` the layer sends to `*.doofinder.com` through `fetch` with the route's answer. Enqueued
	 * only there (CLAUDE.md §2.22); the route URL and language pass as JSON data, never as code.
	 */
	public static function script(): void {
		if ( is_admin() || ! self::layer_on() ) {
			return;
		}
		$lang = Languages::current();
		if ( Languages::default_code() === $lang ) {
			return;
		}
		$handle = Assets::enqueue_script( 'doofinder.js' );
		if ( null === $handle ) {
			return;
		}
		$config = array(
			'url'  => rest_url( 'tranzly/v1/search-query' ),
			'lang' => $lang,
		);
		wp_add_inline_script( $handle, 'window.' . Settings::prefix() . 'Ldf=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
