import { __ } from '@wordpress/i18n';

/*
 * The pure half of the "Addresses and SEO" tab: kept apart so a unit test runs the same rules the
 * screen uses. The server (Seo\Url_Settings) is the authority; these only stop an obviously bad
 * value before a round trip.
 */

const RESERVED = [
	'wp-admin',
	'wp-content',
	'wp-includes',
	'wp-json',
	'feed',
	'page',
	'comments',
	'search',
	'author',
	'embed',
	'trackback',
];

/**
 * Is this a usable address word for a language (same rule as Url_Settings::is_valid_segment)?
 *
 * @param {string} segment Candidate.
 * @return {boolean} Whether it is valid.
 */
export function isValidSegment( segment ) {
	return (
		/^[a-z][a-z0-9-]{1,11}$/.test( segment ) &&
		! RESERVED.includes( segment )
	);
}

/**
 * Keep an example address in one piece inside a right-to-left sentence. Without the isolate the
 * last slash of `example.com/de/` is drawn on the wrong side in Arabic, Hebrew, Persian and Urdu.
 *
 * @param {string} label A translated label.
 * @return {string} The label, each example address between U+2066 and U+2069.
 */
export function isolateAddresses( label ) {
	return label.replace(
		/(?:de\.)?example\.(?:com|de)(?:\/[a-z?=/]*)?/g,
		'\u2066$&\u2069'
	);
}

/**
 * The URL modes. The Pro ones (subdomain, separate domain) are offered only with Pro: the free
 * edition shows no locked option (WordPress.org guideline 5, closure item T-2); the plan
 * comparison is where a free user reads what Pro adds.
 *
 * @param {boolean} pro Whether Pro is active.
 * @return {Array<Object>} RadioControl options.
 */
export function modeOptions( pro ) {
	return [
		{
			value: 'directory',
			label: __( 'A folder per language: example.com/de/', 'tranzly' ),
		},
		...( pro
			? [
					{
						value: 'subdomain',
						label: __(
							'A subdomain per language: de.example.com',
							'tranzly'
						),
					},
					{
						value: 'domain',
						label: __(
							'A separate domain per language: example.de',
							'tranzly'
						),
					},
				]
			: [] ),
		{
			value: 'query',
			label: __(
				'A query parameter: example.com/?lang=de (older sites)',
				'tranzly'
			),
		},
	].map( ( option ) => ( {
		...option,
		label: isolateAddresses( option.label ),
	} ) );
}

/**
 * Plain names for the address words that can be translated.
 *
 * @return {Object<string,string>} Base key => label.
 */
export function BASE_LABELS() {
	return {
		category: __( 'Category', 'tranzly' ),
		post_tag: __( 'Tag', 'tranzly' ),
		product: __( 'Product', 'tranzly' ),
		product_cat: __( 'Product category', 'tranzly' ),
		product_tag: __( 'Product tag', 'tranzly' ),
	};
}
