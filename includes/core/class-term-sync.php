<?php
/**
 * Keeps translated posts on the translated version of their terms.
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

namespace ZinnDigital\Tranzly\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one bounded read over WordPress's and the plugin's own tables; the replacement list is array_merge()d to match its placeholders, which the sniff cannot count; writes go through the WordPress term API.

/**
 * A post translation is created with its original's terms mapped to their translations — but only
 * the translations that exist at that moment. Reported in a published review (wpleaders.com,
 * 2026-12): a category translated AFTER its posts left the Spanish and Arabic posts on the English
 * category for ever, and re-translating the post did not move them either.
 *
 * Two triggers put them right:
 *  - a term's translation links change (created, linked by hand, imported): every translated post
 *    holding another language's member of that term group moves to the member in its own language;
 *  - a post is (re-)translated: its terms are mapped to their translations in its language.
 *
 * Bounded and idempotent: one query selects at most BATCH posts that are still WRONG (a post that
 * was moved no longer matches, so a re-run finds nothing), and the rest continue in the background.
 */
final class Term_Sync {

	/**
	 * The background continuation of a large remap.
	 */
	public const HOOK = 'tranzly_term_sync_run';

	/**
	 * Posts moved per pass.
	 */
	public const BATCH = 100;

	/**
	 * Hook it up.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'tranzly_relations_changed', array( self::class, 'relations_changed' ), 10, 2 );
		add_action( 'tranzly_post_translated', array( self::class, 'post_translated' ), 10, 3 );
		add_action( self::HOOK, array( self::class, 'run' ), 10, 1 );
	}

	/**
	 * `tranzly_relations_changed`: a term group changed, so its posts follow.
	 *
	 * @param string     $type `post` or `term`.
	 * @param array<int> $ids  The objects whose links changed.
	 * @return void
	 */
	public static function relations_changed( $type, $ids ): void {
		if ( 'term' !== $type || ! is_array( $ids ) ) {
			return;
		}
		$done = array();
		foreach ( array_map( 'intval', $ids ) as $term_id ) {
			if ( $term_id <= 0 || isset( $done[ $term_id ] ) ) {
				continue;
			}
			foreach ( Relations::translations( 'term', $term_id ) as $member ) {
				$done[ (int) $member ] = true;
			}
			$done[ $term_id ] = true;
			self::run( $term_id );
		}
	}

	/**
	 * `tranzly_post_translated`: a (re-)translated post moves onto its language's terms.
	 *
	 * @param int    $target    The translation.
	 * @param int    $source_id The original.
	 * @param string $code      The language.
	 * @return void
	 */
	public static function post_translated( $target, $source_id, $code ): void {
		self::remap_post( (int) $target, (string) $code );
	}

	/**
	 * Map one post's terms to their `$code` translations. Changes nothing when they already are.
	 *
	 * @param int    $post_id The post.
	 * @param string $code    Its language.
	 * @return int Terms moved.
	 */
	public static function remap_post( int $post_id, string $code ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || '' === $code ) {
			return 0;
		}
		$moved = 0;
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			if ( ! Content::is_translatable_taxonomy( $taxonomy ) ) {
				continue;
			}
			$terms = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $terms ) || array() === $terms ) {
				continue;
			}
			$terms = array_map( 'intval', $terms );
			Relations::prime( 'term', $terms );
			$mapped = array_values( array_unique( array_map( static fn( int $t ): int => (int) ( Relations::translations( 'term', $t )[ $code ] ?? $t ), $terms ) ) );
			$before = $terms;
			sort( $before );
			$after = $mapped;
			sort( $after );
			if ( $before !== $after ) {
				wp_set_object_terms( $post_id, $mapped, $taxonomy );
				$moved += count( array_diff( $after, $before ) );
			}
		}

		return $moved;
	}

	/**
	 * One pass for the group of `$term_id`: move up to BATCH wrong posts, and queue the next pass
	 * when there may be more.
	 *
	 * @param int $term_id Any member of the term group.
	 * @return int Posts moved.
	 */
	public static function run( $term_id ): int {
		$term_id = (int) $term_id;
		$term    = get_term( $term_id );
		if ( ! $term instanceof \WP_Term || ! Schema::live() || ! Content::is_translatable_taxonomy( $term->taxonomy ) ) {
			return 0;
		}
		$members = Relations::translations( 'term', $term_id );
		if ( count( $members ) < 2 ) {
			return 0;
		}

		// lang => term_taxonomy_id of that language's member.
		$tt_of = array();
		foreach ( $members as $lang => $member ) {
			$t = get_term( (int) $member, $term->taxonomy );
			if ( $t instanceof \WP_Term ) {
				$tt_of[ (string) $lang ] = (int) $t->term_taxonomy_id;
			}
		}
		if ( count( $tt_of ) < 2 ) {
			return 0;
		}

		$rows     = self::wrong( $tt_of );
		$by_post  = array();
		$id_of_tt = array();
		foreach ( $tt_of as $lang => $tt ) {
			$id_of_tt[ $tt ] = (int) $members[ $lang ];
		}
		foreach ( $rows as $row ) {
			$by_post[ (int) $row['object_id'] ]['lang']     = (string) $row['lang'];
			$by_post[ (int) $row['object_id'] ]['remove'][] = $id_of_tt[ (int) $row['term_taxonomy_id'] ] ?? 0;
		}
		foreach ( $by_post as $post_id => $change ) {
			$remove = array_values( array_filter( $change['remove'] ) );
			if ( array() !== $remove ) {
				wp_remove_object_terms( $post_id, $remove, $term->taxonomy );
			}
			wp_add_object_terms( $post_id, (int) $members[ $change['lang'] ], $term->taxonomy );
		}

		if ( count( $rows ) >= self::BATCH ) {
			self::queue( $term_id );
		}

		return count( $by_post );
	}

	/**
	 * Translated posts holding a member of the group that is NOT the member in their own language.
	 *
	 * @param array<string, int> $tt_of lang => term_taxonomy_id.
	 * @return array<int, array<string, string>> Rows of object_id, term_taxonomy_id, lang.
	 */
	private static function wrong( array $tt_of ): array {
		global $wpdb;
		$tts   = array_values( $tt_of );
		$langs = array_keys( $tt_of );
		$case  = implode( ' ', array_fill( 0, count( $tt_of ), 'WHEN %s THEN %d' ) );
		$args  = array( $wpdb->term_relationships, Schema::tables()['relations'] );
		$args  = array_merge( $args, $tts, $langs );
		foreach ( $tt_of as $lang => $tt ) {
			$args[] = (string) $lang;
			$args[] = (int) $tt;
		}
		$args[]  = self::BATCH;
		$in_tt   = implode( ',', array_fill( 0, count( $tts ), '%d' ) );
		$in_lang = implode( ',', array_fill( 0, count( $langs ), '%s' ) );

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in_tt, $in_lang and $case are runs of placeholders built above.
				"SELECT tr.object_id, tr.term_taxonomy_id, r.lang FROM %i tr INNER JOIN %i r ON r.object_type = 'post' AND r.object_id = tr.object_id WHERE tr.term_taxonomy_id IN ({$in_tt}) AND r.lang IN ({$in_lang}) AND tr.term_taxonomy_id <> CASE r.lang {$case} END ORDER BY tr.object_id LIMIT %d",
				$args
			),
			ARRAY_A
		);
	}

	/**
	 * Queue the next pass (Action Scheduler when present, WP-Cron otherwise).
	 *
	 * @param int $term_id The group member.
	 * @return void
	 */
	private static function queue( int $term_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( 'term_id' => $term_id ), Queue::GROUP );
		} elseif ( ! wp_next_scheduled( self::HOOK, array( $term_id ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( $term_id ) );
		}
	}
}
