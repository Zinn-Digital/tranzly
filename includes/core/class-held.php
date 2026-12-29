<?php
/**
 * A new translation of a live page waits beside it instead of taking the page offline.
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

namespace ZinnDigital\Tranzly\Core;

use ZinnDigital\Tranzly\Workflow\Staleness;
use ZinnDigital\Tranzly\Workflow\Status;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Until 2026-12-28 a re-translation asked for "as a draft", and every re-translation while approval
 * was on, changed the status of the ONE post that is both the live page and the new text: visitors
 * lost the page until somebody acted. Now the live post is left alone and the new text is kept in
 * one meta row on it until it is published, approved or discarded.
 *
 * Holding marks the translation as up to date and waiting for review, so a second "translate what is
 * out of date" does not translate, or bill, the same text again.
 */
final class Held {

	/** Post meta on the translation: the text that waits. */
	public const META = '_tranzly_held';

	/**
	 * The translation whose held text is being published right now (0: none).
	 *
	 * @var int
	 */
	private static int $releasing = 0;

	/**
	 * Hook it.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Must a new text for this translation wait?
	 *
	 * @param int    $target The translation.
	 * @param string $status The status asked for (`publish`, `draft` or empty).
	 * @return bool
	 */
	public static function must_hold( int $target, string $status ): bool {
		if ( 'publish' !== get_post_status( $target ) ) {
			return false;
		}

		/**
		 * Filters whether a new translation of a LIVE translation waits beside it. A draft always
		 * waits; Tranzly Pro's approval setting makes every new text wait.
		 *
		 * @param bool   $hold   True when a draft was asked for.
		 * @param int    $target The translation.
		 * @param string $status The status asked for.
		 */
		return 'draft' === $status || (bool) apply_filters( 'tranzly_hold_live_translation', false, $target, $status );
	}

	/**
	 * Keep a new text beside the live translation. A newer text replaces one that already waits.
	 *
	 * @param int                   $target The live translation.
	 * @param \WP_Post              $source The original.
	 * @param string                $code   The language.
	 * @param array<string, string> $texts  Segment key => translated text.
	 * @param array<string, mixed>  $args   `mark`, `engine`, `model`, `hash` (of the segments used).
	 * @return void
	 */
	public static function keep( int $target, \WP_Post $source, string $code, array $texts, array $args ): void {
		$before = self::get( $target );
		update_post_meta(
			$target,
			self::META,
			wp_slash(
				array(
					'texts'       => $texts,
					'lang'        => $code,
					'source'      => $source->ID,
					'mark'        => (string) ( $args['mark'] ?? 'machine' ),
					'engine'      => (string) ( $args['engine'] ?? '' ),
					'model'       => (string) ( $args['model'] ?? '' ),
					'hash'        => (string) ( $args['hash'] ?? '' ),
					'source_hash' => Staleness::current_hash( $source ),
					'live'        => self::fingerprint( $target ),
					'user'        => get_current_user_id(),
					'time'        => time(),
					// What to put back when the text is discarded: from before the FIRST hold.
					'was_hash'    => null === $before ? (string) get_post_meta( $target, Translator::SOURCE_HASH_META, true ) : (string) $before['was_hash'],
					'was_review'  => null === $before ? (string) get_post_meta( $target, Status::REVIEW_META, true ) : (string) $before['was_review'],
				)
			)
		);
		update_post_meta( $target, Translator::SOURCE_HASH_META, (string) ( $args['hash'] ?? '' ) );
		update_post_meta( $target, Status::REVIEW_META, 'pending' );
	}

	/**
	 * The text that waits for a translation.
	 *
	 * @param int $target The translation.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $target ): ?array {
		$held = get_post_meta( $target, self::META, true );

		return is_array( $held ) && isset( $held['texts'], $held['lang'], $held['source'], $held['source_hash'], $held['live'], $held['was_hash'], $held['was_review'] ) && is_array( $held['texts'] ) ? $held : null;
	}

	/**
	 * Is this translation's held text being published right now?
	 *
	 * @param int $target The translation.
	 * @return bool
	 */
	public static function is_releasing( int $target ): bool {
		return $target > 0 && self::$releasing === $target;
	}

	/**
	 * A newer text was written into the translation: what waited is history.
	 *
	 * @param int $target The translation.
	 * @return void
	 */
	public static function forget( int $target ): void {
		if ( null !== self::get( $target ) ) {
			delete_post_meta( $target, self::META );
			delete_post_meta( $target, Status::REVIEW_META );
		}
	}

	/**
	 * Publish the held text. The caller has checked who asks.
	 *
	 * ⛔ Refused when a person changed the live text after the hold (their words would be lost), and
	 * when the original changed (its texts no longer fit the original's structure).
	 *
	 * @param int $target The translation.
	 * @return int|\WP_Error The translation's ID.
	 */
	public static function release( int $target ) {
		$held = self::get( $target );
		if ( null === $held ) {
			return self::nothing();
		}
		if ( self::fingerprint( $target ) !== $held['live'] && in_array( (string) get_post_meta( $target, Translator::STATUS_META, true ), Translator::PROTECTED, true ) ) {
			return new \WP_Error( 'tranzly_protected', __( 'This translation was edited by a person (or imported), so it is protected. Unlock it to translate it again.', 'tranzly' ), array( 'status' => 409 ) );
		}
		$source = get_post( (int) $held['source'] );
		if ( ! $source instanceof \WP_Post || Staleness::current_hash( $source ) !== $held['source_hash'] ) {
			return new \WP_Error( 'tranzly_held_outdated', __( 'The original changed after this translation was made. Translate it again.', 'tranzly' ), array( 'status' => 409 ) );
		}

		// WordPress filters HTML by the current user. The text gets the filter of whoever made it: an
		// approver must neither let through what the maker could not write nor cut what the maker could.
		$strict          = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		self::$releasing = $target;
		self::filter_html( ! user_can( (int) ( $held['user'] ?? 0 ), 'unfiltered_html' ) );
		try {
			return Translator::save_translation( $target, $source, (string) $held['lang'], $held['texts'], $held );
		} finally {
			self::filter_html( $strict );
			self::$releasing = 0;
		}
	}

	/**
	 * Turn WordPress's own HTML filter for saved posts on or off.
	 *
	 * @param bool $on Filter.
	 * @return void
	 */
	private static function filter_html( bool $on ): void {
		kses_remove_filters();
		if ( $on ) {
			kses_init_filters();
		}
	}

	/**
	 * Throw the held text away: the live text stays, and counts as out of date again.
	 *
	 * @param int $target The translation.
	 * @return true|\WP_Error
	 */
	public static function discard( int $target ) {
		$held = self::get( $target );
		if ( null === $held ) {
			return self::nothing();
		}
		foreach ( array(
			Translator::SOURCE_HASH_META => (string) $held['was_hash'],
			Status::REVIEW_META          => (string) $held['was_review'],
		) as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $target, $key );
			} else {
				update_post_meta( $target, $key, $value );
			}
		}
		delete_post_meta( $target, self::META );

		return true;
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			\ZinnDigital\Tranzly\Rest::NAMESPACE,
			'/posts/(?P<id>\d+)/held',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'read' ),
					'permission_callback' => static fn( \WP_REST_Request $r ): bool => current_user_can( 'edit_post', (int) $r['id'] ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'decide' ),
					'permission_callback' => static fn( \WP_REST_Request $r ): bool => self::may_decide( (int) $r['id'] ),
					'args'                => array(
						'action' => array(
							'type'     => 'string',
							'enum'     => array( 'publish', 'discard' ),
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * May the current user publish or discard the held text of this translation?
	 *
	 * @param int $target The translation.
	 * @return bool
	 */
	public static function may_decide( int $target ): bool {
		$type = get_post_type_object( (string) get_post_type( $target ) );
		$may  = null !== $type && current_user_can( 'edit_post', $target ) && current_user_can( $type->cap->publish_posts );

		/**
		 * Filters who may publish or discard a held translation. With approval on, Tranzly Pro
		 * allows reviewers only.
		 *
		 * @param bool $may    May edit the translation and publish its kind of content.
		 * @param int  $target The translation.
		 */
		return $may && (bool) apply_filters( 'tranzly_may_decide_held', $may, $target );
	}

	/**
	 * `GET posts/{id}/held`.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function read( \WP_REST_Request $request ) {
		$held = self::get( (int) $request['id'] );
		if ( null === $held ) {
			return self::nothing();
		}
		$texts = array();
		foreach ( $held['texts'] as $key => $text ) {
			$texts[] = array(
				'key'  => (string) $key,
				'text' => (string) $text,
			);
		}

		return new \WP_REST_Response(
			array(
				'id'         => (int) $request['id'],
				'lang'       => (string) $held['lang'],
				'texts'      => $texts,
				'made'       => gmdate( 'c', (int) ( $held['time'] ?? 0 ) ),
				'can_decide' => self::may_decide( (int) $request['id'] ),
			)
		);
	}

	/**
	 * `POST posts/{id}/held`: publish or discard.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function decide( \WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$done = 'publish' === $request->get_param( 'action' ) ? self::release( $id ) : self::discard( $id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}

		return new \WP_REST_Response(
			array(
				'id'     => $id,
				'status' => (string) get_post_status( $id ),
			)
		);
	}

	/**
	 * The words a visitor reads now, as one value.
	 *
	 * @param int $target The translation.
	 * @return string
	 */
	private static function fingerprint( int $target ): string {
		$post = get_post( $target );

		return $post instanceof \WP_Post ? md5( $post->post_title . "\n" . $post->post_excerpt . "\n" . $post->post_content ) : '';
	}

	/**
	 * Nothing waits.
	 *
	 * @return \WP_Error
	 */
	private static function nothing(): \WP_Error {
		return new \WP_Error( 'tranzly_nothing_held', __( 'No new translation is waiting for this item.', 'tranzly' ), array( 'status' => 404 ) );
	}
}
