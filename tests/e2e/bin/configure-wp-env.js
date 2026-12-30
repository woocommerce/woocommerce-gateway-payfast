#!/usr/bin/env node
/**
 * Sets the PHP, WordPress, and WooCommerce versions of the E2E wp-env environment.
 *
 * Usage: node tests/e2e/bin/configure-wp-env.js <php> <wp> <wc>
 *
 * Pass '' for PHP, or `latest` for WordPress or WooCommerce, to keep the default.
 * WordPress takes a release such as `6.9.1`, or `master`. WooCommerce takes an
 * exact release such as `11.4.0`, `11.4.0-rc.1`, or `11.4.0-beta.1`.
 *
 * The versions are written to `.wp-env.override.json`.
 */

/* eslint-disable no-console */

const fs = require( 'fs' );
const path = require( 'path' );

const rootDir = path.resolve( __dirname, '../../..' );
const basePath = path.join( rootDir, '.wp-env.json' );
const overridePath = path.join( rootDir, '.wp-env.override.json' );

const WC_VERSION = /^\d+\.\d+\.\d+(-(rc|beta)\.\d+)?$/;
const WC_PLUGIN_URL = 'https://downloads.wordpress.org/plugin/woocommerce.';

const args = process.argv.slice( 2 );

if ( args.length !== 3 ) {
	console.error( 'Usage: configure-wp-env.js <php> <wp> <wc>' );
	console.error( 'Example: configure-wp-env.js 7.4 6.9.1 11.4.0-rc.1' );
	console.error(
		"Use '' for PHP, or `latest` for WP or WC, to keep the default."
	);
	process.exit( 1 );
}

const [ phpVersion, wpVersion, wcVersion ] = args;

if ( wcVersion !== 'latest' && ! WC_VERSION.test( wcVersion ) ) {
	console.error(
		`Invalid WooCommerce version: ${ wcVersion }. Use \`latest\` or an exact release such as 11.4.0 or 11.4.0-rc.1.`
	);
	process.exit( 1 );
}

const config = fs.existsSync( overridePath )
	? JSON.parse( fs.readFileSync( overridePath, 'utf8' ) )
	: {};

if ( phpVersion ) {
	config.phpVersion = phpVersion;
} else {
	delete config.phpVersion;
}

if ( wpVersion !== 'latest' ) {
	config.core = `WordPress/WordPress#${ wpVersion }`;
} else {
	delete config.core;
}

if ( wcVersion !== 'latest' ) {
	const wcUrl = `${ WC_PLUGIN_URL }${ wcVersion }.zip`;

	// wp-env replaces, rather than merges, the plugin list from an override file.
	const { plugins } = JSON.parse( fs.readFileSync( basePath, 'utf8' ) );
	config.plugins = plugins.map( ( plugin ) =>
		plugin.startsWith( WC_PLUGIN_URL ) ? wcUrl : plugin
	);
} else {
	delete config.plugins;
}

fs.writeFileSync( overridePath, JSON.stringify( config, null, 2 ) + '\n' );

console.log( 'Wrote .wp-env.override.json with:' );
console.log( `  PHP: ${ phpVersion || 'default' }` );
console.log( `  WordPress: ${ wpVersion }` );
console.log( `  WooCommerce: ${ wcVersion }` );
