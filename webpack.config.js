/**
 * Bundles: the admin screen, the block editor script and the side-by-side editor. All are for
 * people editing the site; a visitor's page loads nothing built here (front-end CSS/JS is
 * published from assets/, ADR 0033).
 */
// dotorg-omit:begin
const fs = require( 'fs' );
// dotorg-omit:end
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaultConfig,
	entry: {
		settings: path.resolve( __dirname, 'src/admin/index.js' ),
		editor: path.resolve( __dirname, 'src/editor/index.js' ),
		compare: path.resolve( __dirname, 'src/compare/index.js' ),
	},
};
// dotorg-omit:begin

/*
 * The Pro bundles: the editor's image-per-language panel, the Pro settings editors and the visual
 * front-end editor. An entry whose source is not in this copy is skipped.
 */
const proEntries = {
	editor__premium_only: 'src/pro__premium_only/editor/index.js',
	settings__premium_only: 'src/pro__premium_only/settings/index.js',
	visual__premium_only: 'src/pro__premium_only/visual/index.js',
};
Object.entries( proEntries ).forEach( ( [ name, file ] ) => {
	if ( fs.existsSync( path.resolve( __dirname, file ) ) ) {
		module.exports.entry[ name ] = path.resolve( __dirname, file );
	}
} );
// dotorg-omit:end
