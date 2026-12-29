import { __, _n, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { useSelect } from '@wordpress/data';
import { useCallback, useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	ExternalLink,
	Notice,
	PanelRow,
	Spinner,
	ToggleControl,
} from '@wordpress/components';

import {
	SITE_EDITOR_TYPES,
	canStartByHand,
	languagesPath,
	stateLabel,
	textsLabel,
	translatable,
} from './translations-model';
import { HeldText } from '../held/HeldText';

/*
 * The editor's "Translations" panel (tz-w1, tz-r1, tz-r3): every language of this post, its
 * state, and one click to translate the ones you tick. A translation a person edited is
 * protected and cannot be ticked until someone unlocks it on purpose.
 */

function TranslationsPanel() {
	const { postId, postType, isNew } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType(),
			isNew: editor.isEditedPostNew(),
		};
	}, [] );
	const siteEditor = SITE_EDITOR_TYPES.includes( postType );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ picked, setPicked ] = useState( [] );
	const [ publish, setPublish ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const [ results, setResults ] = useState( [] );

	const load = useCallback( () => {
		if ( ! postId || isNew ) {
			return;
		}
		// The rows belong to what is edited NOW: switching from a page to its Header must never
		// leave the page's rows (and their "Edit" links) under the Header (ZT-STB8XM).
		setData( null );
		apiFetch( { path: languagesPath( postType, postId ) } )
			.then( ( result ) => {
				setData( result );
				setError( null );
			} )
			.catch( ( e ) => setError( e.message ) );
	}, [ postId, postType, isNew ] );

	useEffect( load, [ load ] );

	if ( isNew ) {
		return (
			<PluginDocumentSettingPanel
				name="tranzly-translations"
				title={ __( 'Translations', 'tranzly' ) }
			>
				<p>
					{ __(
						'Save this post first, then translate it here.',
						'tranzly'
					) }
				</p>
			</PluginDocumentSettingPanel>
		);
	}

	// A result names the language as the list above does ("Deutsch"), never by its code.
	const nameOf = ( code ) =>
		( ( data && data.languages ) || [] ).find( ( l ) => l.code === code )
			?.name || code;

	const translate = async () => {
		const out = [];
		for ( const code of picked ) {
			setBusy( code );
			try {
				const done = await apiFetch( {
					path: `/tranzly/v1/posts/${ data.source }/translate`,
					method: 'POST',
					data: { lang: code, status: publish ? 'publish' : 'draft' },
				} );
				// The provider's own count, when it gives one (DeepL): "DeepL billed 1,234 characters."
				out.push( {
					code,
					ok: true,
					billed: done?.billed?.message || '',
					held: !! done?.held,
				} );
			} catch ( e ) {
				out.push( { code, ok: false, message: e.message } );
			}
		}
		setBusy( '' );
		setPicked( [] );
		setResults( out );
		load();
	};

	// A person writes this one: make the copy, then open it. No engine is asked for anything.
	const byHand = async ( code ) => {
		setBusy( code );
		setResults( [] );
		try {
			await apiFetch( {
				path: `/tranzly/v1/posts/${ data.source }/translations`,
				method: 'POST',
				data: { lang: code },
			} );
			const fresh = await apiFetch( {
				path: languagesPath( postType, postId ),
			} );
			setData( fresh );
			const made = fresh.languages.find( ( l ) => l.code === code );
			if ( made?.edit ) {
				window.location.assign( made.edit );
			}
		} catch ( e ) {
			setResults( [ { code, ok: false, message: e.message } ] );
		}
		setBusy( '' );
	};

	const protect = ( id, on ) =>
		apiFetch( {
			path: `/tranzly/v1/posts/${ id }/protection`,
			method: 'POST',
			data: { protected: on },
		} )
			.then( load )
			.catch( ( e ) => setError( e.message ) );

	if ( siteEditor ) {
		return (
			<PluginDocumentSettingPanel
				name="tranzly-translations"
				title={ __( 'Translations', 'tranzly' ) }
				className="tranzly-editor__translations"
			>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ ! data && ! error && <Spinner /> }
				{ data && (
					<ul className="tranzly-editor__languages">
						{ data.languages.map( ( row ) => (
							<li key={ row.code }>
								<strong>{ row.name }</strong>{ ' ' }
								<span className="tranzly-editor__state">
									{ textsLabel( row ) }
								</span>{ ' ' }
								{ row.edit && (
									<a href={ row.edit }>
										{ __( 'Edit', 'tranzly' ) }
									</a>
								) }
							</li>
						) ) }
					</ul>
				) }
			</PluginDocumentSettingPanel>
		);
	}

	return (
		<PluginDocumentSettingPanel
			name="tranzly-translations"
			title={ __( 'Translations', 'tranzly' ) }
			className="tranzly-editor__translations"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ! data && ! error && <Spinner /> }
			{ data && (
				<>
					<ul className="tranzly-editor__languages">
						{ data.languages.map( ( row ) => (
							<li key={ row.code }>
								{ translatable( row ) ? (
									<CheckboxControl
										__nextHasNoMarginBottom
										label={ row.name }
										checked={ picked.includes( row.code ) }
										onChange={ ( on ) =>
											setPicked(
												on
													? [ ...picked, row.code ]
													: picked.filter(
															( c ) =>
																c !== row.code
														)
											)
										}
									/>
								) : (
									<strong>{ row.name }</strong>
								) }{ ' ' }
								<span className="tranzly-editor__state">
									{ busy === row.code ? (
										<Spinner />
									) : (
										stateLabel( row )
									) }
								</span>{ ' ' }
								{ canStartByHand( row ) && (
									<Button
										variant="link"
										disabled={ !! busy }
										aria-label={ `${ __(
											'Translate by hand',
											'tranzly'
										) }: ${ row.name }` }
										onClick={ () => byHand( row.code ) }
									>
										{ __( 'Translate by hand', 'tranzly' ) }
									</Button>
								) }{ ' ' }
								{ row.edit && ! row.is_self && (
									<a href={ row.edit }>
										{ __( 'Edit', 'tranzly' ) }
									</a>
								) }{ ' ' }
								{ row.compare && (
									<a href={ row.compare }>
										{ __( 'Side by side', 'tranzly' ) }
									</a>
								) }{ ' ' }
								{ row.id && 'publish' === row.status && (
									<ExternalLink href={ row.view }>
										{ __( 'View', 'tranzly' ) }
									</ExternalLink>
								) }{ ' ' }
								{ row.protected && ! row.is_source && (
									<Button
										variant="link"
										onClick={ () =>
											protect( row.id, false )
										}
									>
										{ __(
											'Unlock so it can be translated again',
											'tranzly'
										) }
									</Button>
								) }
								{ row.id &&
									! row.protected &&
									! row.is_source && (
										<Button
											variant="link"
											onClick={ () =>
												protect( row.id, true )
											}
										>
											{ __( 'Protect', 'tranzly' ) }
										</Button>
									) }
								{ row.held && (
									<HeldText id={ row.id } onDone={ load } />
								) }
							</li>
						) ) }
					</ul>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Publish the translations', 'tranzly' ) }
						help={ __(
							'When this is off, a translation that is already online stays as it is and the new text waits until you publish it.',
							'tranzly'
						) }
						checked={ publish }
						onChange={ setPublish }
					/>
					<PanelRow>
						<Button
							variant="primary"
							disabled={ ! picked.length || !! busy }
							isBusy={ !! busy }
							onClick={ translate }
						>
							{ sprintf(
								/* translators: %d: how many languages are ticked. */
								_n(
									'Translate into %d language',
									'Translate into %d languages',
									picked.length,
									'tranzly'
								),
								picked.length
							) }
						</Button>
					</PanelRow>
					{ results.map( ( r ) => (
						<Notice
							key={ r.code }
							status={ r.ok ? 'success' : 'error' }
							isDismissible={ false }
						>
							{ r.ok
								? [
										sprintf(
											/* translators: %s: a language's name, e.g. Deutsch. */
											__( '%s: translated.', 'tranzly' ),
											nameOf( r.code )
										),
										r.held &&
											__(
												'The page stays online with its current text, and the new text waits for you above.',
												'tranzly'
											),
										r.billed,
									]
										.filter( Boolean )
										.join( ' ' )
								: `${ nameOf( r.code ) }: ${ r.message }` }
						</Notice>
					) ) }
				</>
			) }
		</PluginDocumentSettingPanel>
	);
}

registerPlugin( 'tranzly-translations', { render: TranslationsPanel } );
