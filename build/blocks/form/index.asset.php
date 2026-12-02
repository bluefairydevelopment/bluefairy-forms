<?php
/**
 * Dependencies for build/blocks/form/index.js (WPMAP-470).
 *
 * WordPress core looks for a file named exactly like the registered script
 * with .asset.php in place of .js, next to it, and merges 'dependencies'
 * and 'version' into the wp_register_script() call block.json's
 * "editorScript": "file:./index.js" makes. Without this file the script
 * registers with an EMPTY dependency list, and index.js only happened to
 * work because wp.blocks/wp.element/wp.blockEditor/wp.components/
 * wp.serverSideRender/wp.i18n were already loaded and attached to window
 * by whatever the editor loaded before this script — true in the standard
 * block editor screen, not guaranteed anywhere else a plugin might enqueue
 * it or if core's own load order ever changes.
 *
 * Hand-written to match this plugin's hand-written index.js (no
 * @wordpress/scripts build step produces this automatically here); keep it
 * in step by hand if index.js's window.wp.* usage ever changes.
 *
 * @package BlueFairy\Forms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array(
		'wp-blocks',
		'wp-element',
		'wp-block-editor',
		'wp-components',
		'wp-server-side-render',
		'wp-i18n',
	),
	'version'      => defined( 'BFFRM_VERSION' ) ? BFFRM_VERSION : '1.0.0',
);
