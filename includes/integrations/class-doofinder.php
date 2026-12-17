<?php
/**
 * Doofinder search in the reader's language (tz-r13).
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

namespace ZinnDigital\Tranzly\Integrations;

use ZinnDigital\Tranzly\Core\Translator;
use ZinnDigital\Tranzly\Languages;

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
 * as typed. Every translation goes through the engine chain, so the monthly spending caps apply.
 */
final class Doofinder extends Integration {

	public const MAX_CHARS        = 100;
	public const FRESH_PER_WINDOW = 30;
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
		$q    = trim( sanitize_text_field( (string) $request->get_param( 'q' ) ) );
		$lang = Languages::resolve( (string) $request->get_param( 'lang' ) );
		$main = Languages::default_code();
		if ( '' === $q || null === $lang || $main === $lang || mb_strlen( $q ) > self::MAX_CHARS ) {
			return self::reply( $q, 'as-typed' );
		}
		$key  = 'tz_dfq_' . md5( $lang . '|' . mb_strtolower( $q ) );
		$kept = get_transient( $key );
		if ( is_string( $kept ) && '' !== $kept ) {
			return self::reply( $kept, 'kept' );
		}
		if ( ! self::within_limit() ) {
			return self::reply( $q, 'limited' );
		}
		$chain = Translator::chain( '', $main );
		if ( is_wp_error( $chain ) || array() === $chain ) {
			return self::reply( $q, 'as-typed' );
		}
		$ran    = Translator::through_chain( $chain, array( 'text' => array( 'q' => $q ) ), $lang, $main, Translator::options_for( $main, $chain[0] ) );
		$answer = is_wp_error( $ran ) ? '' : trim( sanitize_text_field( (string) ( $ran['texts']['q'] ?? '' ) ) );
		if ( '' === $answer ) {
			return self::reply( $q, 'as-typed' );
		}
		set_transient( $key, $answer, self::KEEP );

		return self::reply( $answer, 'translated' );
	}

	/**
	 * Count one fresh translation against this visitor's address; false once the window is full.
	 */
	private static function within_limit(): bool {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'tz_dfq_ip_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= self::FRESH_PER_WINDOW ) {
			return false;
		}
		set_transient( $key, $n + 1, self::WINDOW );

		return true;
	}

	/**
	 * The route's answer.
	 *
	 * @param string $q   Query to send to Doofinder.
	 * @param string $how translated | kept | limited | as-typed.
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
	 * On a translated page with Doofinder's layer on: rewrite the `query` the layer sends to
	 * `*.doofinder.com` through `fetch` (the layer's transport) with the route's answer. Printed only there
	 * (CLAUDE.md §2.22), tiny, no file.
	 */
	public static function script(): void {
		if ( is_admin() || ! get_option( 'doofinder_for_wp_enable_js_layer' ) ) {
			return;
		}
		$lang = Languages::current();
		if ( Languages::default_code() === $lang ) {
			return;
		}
		$config = array(
			'url'  => rest_url( 'tranzly/v1/search-query' ),
			'lang' => $lang,
		);
		$js     = '(function(c){var m={};function df(u){try{var x=new URL(u,location.href);return /(^|\.)doofinder\.com$/.test(x.hostname)&&/search/.test(x.pathname)&&x.searchParams.has("query")?x:null}catch(e){return null}}'
			. 'function tr(q){if(!q)return Promise.resolve(q);if(m[q])return m[q];var r=new URL(c.url,location.href);r.searchParams.set("lang",c.lang);r.searchParams.set("q",q);'
			. 'return m[q]=F(r.toString(),{credentials:"omit"}).then(function(s){return s.json()}).then(function(j){return j&&j.q||q})["catch"](function(){return q})}'
			. 'var F=window.fetch&&window.fetch.bind(window);if(F){window.fetch=function(i,o){var u=typeof i==="string"?i:i&&i.url,x=u&&df(u);if(!x)return F(i,o);'
			. 'return tr(x.searchParams.get("query")).then(function(t){x.searchParams.set("query",t);return F(typeof i==="string"?x.toString():new Request(x.toString(),i),o)})}}'
			. '})(' . wp_json_encode( $config ) . ');';
		wp_print_inline_script_tag( $js, array( 'id' => 'tranzly-doofinder' ) );
	}
}
