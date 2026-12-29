import { __ } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner } from '@wordpress/components';

import { stripTags } from '../admin/strip-tags';

/*
 * A new translation of a page that is already online waits beside it (includes/core/class-held.php).
 * This block says so in plain words, shows the new text, and publishes or discards it. The editor's
 * panel and the side-by-side screen both use it, in every edition.
 */

/**
 * The new text that waits for one translation.
 *
 * @param {Object}   props
 * @param {number}   props.id     The translation.
 * @param {Function} props.onDone Called with 'publish' or 'discard' after it was done.
 * @param {boolean}  props.open   Show the new text at once.
 * @return {Element} The block.
 */
export function HeldText( { id, onDone, open = false } ) {
	const [ held, setHeld ] = useState( null );
	const [ shown, setShown ] = useState( open );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let current = true;
		setHeld( null );
		setError( '' );
		apiFetch( { path: `/tranzly/v1/posts/${ id }/held` } )
			.then( ( result ) => current && setHeld( result ) )
			.catch( ( e ) => current && setError( e.message ) );
		return () => {
			current = false;
		};
	}, [ id ] );

	const decide = ( action ) => {
		setBusy( action );
		setError( '' );
		apiFetch( {
			path: `/tranzly/v1/posts/${ id }/held`,
			method: 'POST',
			data: { action },
		} )
			.then( () => onDone( action ) )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setBusy( '' ) );
	};

	const texts = ( held?.texts || [] )
		.map( ( piece ) => ( { ...piece, text: stripTags( piece.text ) } ) )
		.filter( ( piece ) => piece.text.trim() );

	return (
		<div className="tranzly-held">
			{ /* ⛔ Without `spokenMessage` the notice renders its children to a string to read them
			     aloud, and a Button in there uses hooks: the whole panel crashed. */ }
			<Notice
				status="warning"
				isDismissible={ false }
				spokenMessage={ __(
					'A new translation is waiting.',
					'tranzly'
				) }
			>
				<p>
					<strong>
						{ __( 'A new translation is waiting.', 'tranzly' ) }
					</strong>{ ' ' }
					{ __(
						'Visitors keep reading the current text until the new one is published.',
						'tranzly'
					) }
				</p>
				{ ! held && ! error && <Spinner /> }
				{ held && (
					<>
						{ shown && (
							<div
								className="tranzly-held__text"
								lang={ ( held.lang || '' ).replace( '_', '-' ) }
								dir="auto"
								style={ {
									maxBlockSize: '20rem',
									overflowY: 'auto',
								} }
							>
								{ texts.map( ( piece ) => (
									<p key={ piece.key } dir="auto">
										{ piece.text }
									</p>
								) ) }
							</div>
						) }
						<p>
							<Button
								variant="link"
								aria-expanded={ shown }
								onClick={ () => setShown( ! shown ) }
							>
								{ shown
									? __( 'Hide the new text', 'tranzly' )
									: __( 'Read the new text', 'tranzly' ) }
							</Button>
						</p>
						{ held.can_decide ? (
							<p>
								<Button
									variant="primary"
									isBusy={ 'publish' === busy }
									disabled={ !! busy }
									onClick={ () => decide( 'publish' ) }
								>
									{ __( 'Publish the new text', 'tranzly' ) }
								</Button>{ ' ' }
								<Button
									variant="secondary"
									isDestructive
									isBusy={ 'discard' === busy }
									disabled={ !! busy }
									onClick={ () => decide( 'discard' ) }
								>
									{ __( 'Discard the new text', 'tranzly' ) }
								</Button>
							</p>
						) : (
							<p>
								{ __(
									'Somebody who may publish this page has to publish the new text.',
									'tranzly'
								) }
							</p>
						) }
					</>
				) }
			</Notice>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
		</div>
	);
}
