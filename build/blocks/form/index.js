/**
 * BlueFairy Forms — Gutenberg block editor script.
 *
 * Registers the block type with a minimal edit component.
 * The actual form output is server-side rendered (render.php).
 */
(function () {
	'use strict';

	var el              = window.wp.element.createElement;
	var registerBlock   = window.wp.blocks.registerBlockType;
	var InspectorControls = window.wp.blockEditor.InspectorControls;
	var useBlockProps   = window.wp.blockEditor.useBlockProps;
	var PanelBody       = window.wp.components.PanelBody;
	var TextControl     = window.wp.components.TextControl;
	var Placeholder     = window.wp.components.Placeholder;
	var Disabled        = window.wp.components.Disabled;
	var ServerSideRender = window.wp.serverSideRender;
	var __              = window.wp.i18n.__;

	registerBlock( 'bluefairy/forms', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var formId = attributes.formId;
			var formSlug = attributes.formSlug;

			// WPMAP-477: slug is the preferred way to address a form — it
			// stays correct when this content moves between dev, staging
			// and production, where a numeric ID does not.
			var inspector = el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Form Settings', 'bluefairy-forms' ), initialOpen: true },
					el( TextControl, {
						label: __( 'Form Slug', 'bluefairy-forms' ),
						help: __( 'The BlueFairy Form to embed, by its slug. Preferred over an ID: it keeps working if this content is copied to another site. Find slugs at Tools → BlueFairy Forms.', 'bluefairy-forms' ),
						value: formSlug || '',
						onChange: function ( val ) {
							setAttributes( { formSlug: val } );
						},
					} ),
					el( TextControl, {
						label: __( 'Form ID (legacy)', 'bluefairy-forms' ),
						help: __( 'Only used when no slug is set above.', 'bluefairy-forms' ),
						type: 'number',
						value: formId || '',
						min: 1,
						onChange: function ( val ) {
							setAttributes( { formId: parseInt( val, 10 ) || 0 } );
						},
					} )
				)
			);

			var preview;
			if ( formSlug || formId > 0 ) {
				preview = el(
					Disabled,
					null,
					el( ServerSideRender, {
						block: 'bluefairy/forms',
						attributes: attributes,
					} )
				);
			} else {
				preview = el(
					Placeholder,
					{
						icon: 'feedback',
						label: __( 'BlueFairy Form', 'bluefairy-forms' ),
						instructions: __( 'Enter a Form ID in the block settings panel on the right to embed a form.', 'bluefairy-forms' ),
					}
				);
			}

			var blockProps = useBlockProps();

			return el(
				window.wp.element.Fragment,
				null,
				inspector,
				el( 'div', blockProps, preview )
			);
		},
	} );
}());
