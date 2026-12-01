<?php
/**
 * Server-side render callback for the bluefairy/forms block.
 *
 * WordPress passes $attributes, $content, $block to this file.
 *
 * @var array<string, mixed> $attributes Block attributes.
 * @var string               $content    Inner block content (unused).
 * @var \WP_Block            $block      Block instance.
 *
 * @package BlueFairy\Forms
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WPMAP-477: a slug attribute is preferred over an ID — an ID is only
// numeric within one environment, so content migrated between
// dev/staging/production (or restored from a backup) can end up pointing
// at the wrong form, or none, under its old numeric ID.
$bffrm_form_id = \BlueFairy\Forms\FormRepository::resolve_id(
	isset( $attributes['formId'] ) ? (int) $attributes['formId'] : 0,
	isset( $attributes['formSlug'] ) ? sanitize_key( (string) $attributes['formSlug'] ) : ''
);

if ( $bffrm_form_id < 1 ) {
	if ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		echo '<p class="bffrm-placeholder">' . esc_html__( 'BlueFairy Form: select a form ID in the block settings panel.', 'bluefairy-forms' ) . '</p>';
	}
	return;
}

// Enqueue form styles only when this block is actually rendered on the page.
wp_enqueue_style( 'bffrm-form', BFFRM_URL . 'build/blocks/form/style.css', [], BFFRM_VERSION );

echo \BlueFairy\Forms\Renderer::render_form( $bffrm_form_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_form() returns sanitized HTML
