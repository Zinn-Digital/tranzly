import { useCallback, useRef } from '@wordpress/element';

/**
 * Keeps the answer to an older question off the screen.
 *
 * A list that is loaded again when a person picks another language or another kind of text has two
 * requests on the way at once, and the server may answer the older one last. Without this check
 * the older list then stands under the newer choice, and "Save" would store it there.
 *
 * @param {string} key What the screen shows now, for example language and scope.
 * @return {Function} `begin( wanted, restart = true )`, called when a request starts with the key
 *                    it is for. Gives a function that says whether its answer may still be shown.
 *                    `restart` false adds to the list on the screen (the next page).
 */
export default function useLatest( key ) {
	const shown = useRef( key );
	const round = useRef( 0 );
	shown.current = key;

	return useCallback( ( wanted, restart = true ) => {
		if ( restart && shown.current === wanted ) {
			round.current++;
		}
		const mine = round.current;
		return () => shown.current === wanted && round.current === mine;
	}, [] );
}
