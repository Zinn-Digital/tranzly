/*
 * Doofinder search in the visitor's language. On a translated page with Doofinder's JS layer
 * on, the `query` the layer sends to `*.doofinder.com` through `fetch` is rewritten to the
 * site's main language by the `tranzly/v1/search-query` route. Data comes from the page
 * (window.__PREFIX__Ldf); `__PREFIX__` is the neutral class prefix.
 */
( function () {
	'use strict';
	// The class prefix: written into the copy published under uploads, or read from this
	// script's own URL when it is served from the plugin folder (uploads not writable).
	const PFX =
		'__PREFIX__'.indexOf( '__' ) === 0
			? ( document.currentScript &&
					new URL( document.currentScript.src ).searchParams.get(
						'pfx'
					) ) ||
				''
			: '__PREFIX__';
	const c = window[ PFX + 'Ldf' ];
	const F = window.fetch && window.fetch.bind( window );
	if ( ! c || ! c.url || ! F ) {
		return;
	}
	const memo = {};
	const doofinder = function ( u ) {
		try {
			const x = new URL( u, window.location.href );
			return /(^|\.)doofinder\.com$/.test( x.hostname ) &&
				/search/.test( x.pathname ) &&
				x.searchParams.has( 'query' )
				? x
				: null;
		} catch {
			return null;
		}
	};
	const translate = function ( q ) {
		if ( ! q ) {
			return Promise.resolve( q );
		}
		if ( memo[ q ] ) {
			return memo[ q ];
		}
		const r = new URL( c.url, window.location.href );
		r.searchParams.set( 'lang', c.lang );
		r.searchParams.set( 'q', q );
		memo[ q ] = F( r.toString(), { credentials: 'omit' } )
			.then( function ( s ) {
				return s.json();
			} )
			.then( function ( j ) {
				return ( j && j.q ) || q;
			} )
			.catch( function () {
				return q;
			} );
		return memo[ q ];
	};
	window.fetch = function ( i, o ) {
		const u = typeof i === 'string' ? i : i && i.url;
		const x = u && doofinder( u );
		if ( ! x ) {
			return F( i, o );
		}
		return translate( x.searchParams.get( 'query' ) ).then( function ( t ) {
			x.searchParams.set( 'query', t );
			return F(
				typeof i === 'string' ? x.toString() : new Request( x.toString(), i ),
				o
			);
		} );
	};
} )();
