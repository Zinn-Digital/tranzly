/**
 * Plain text from a string that may carry inline markup (a RichText value, a REST `rendered` title).
 *
 * The tag pattern is applied until nothing changes, so a nested or broken tag (`<<b>b>`,
 * `<scr<script>ipt>`) cannot reassemble into markup after one pass (CodeQL
 * js/incomplete-multi-character-sanitization). Whitespace and a lone `<` or `>` in prose
 * ("a > b") are kept, so a controlled input stays editable and saved block HTML does not change.
 * The result is text: render it as a React child or `textContent`, never as HTML.
 *
 * @param {string|number|null|undefined} value Any value; anything that is not a string or a number gives ''.
 * @return {string} The value with every tag removed.
 */
export function stripTags( value ) {
	if ( typeof value !== 'string' && typeof value !== 'number' ) {
		return '';
	}
	let text = String( value );
	let previous;
	do {
		previous = text;
		text = text.replace( /<[^>]*>/g, '' );
	} while ( text !== previous );
	return text;
}
