/**
 * FasterFy Pro — Parte Pro del panel. No se incluye en la versión gratuita.
 *
 * Se carga antes que fasterfy-admin.js y le añade campos, tarjetas y botones
 * mediante wp.hooks. `ui` son las utilidades que comparte el panel.
 */
( function () {
	'use strict';

	var hooks = window.wp.hooks;
	var __ = window.wp.i18n.__;
	var _n = window.wp.i18n._n;
	var sprintf = window.wp.i18n.sprintf;

	function add( name, callback ) {
		hooks.addFilter( 'fasterfy.' + name, 'fasterfy/pro', callback );
	}

	/* ---- Textos en toda la biblioteca ---- */

	add( 'libraryMode', function ( mode, ui ) {
		return ui.aiOn() ? 'both' : mode;
	} );

	add( 'textsMode', function () { return 'ai'; } );

	add( 'easyExtras', function ( html, ui ) {
		if ( ! ui.aiOn() ) { return html; }
		var on = ( ui.State.settings.automation || {} ).ai_on_upload;
		return html + '<label class="ff-easy__auto"><input type="checkbox" data-action="easy-auto"' + ( on ? ' checked' : '' ) + '> ' + __( 'Also write the texts of the images I upload from now on', 'fasterfy' ) + '</label>';
	} );

	add( 'bulkButtons', function ( html, ui ) {
		if ( ! ui.aiOn() ) { return html; }
		return html +
			'<button class="ff-btn ff-btn--accent" data-action="start-queue" data-mode="ai">🧠 ' + __( 'Write texts for all', 'fasterfy' ) + '</button>' +
			'<button class="ff-btn ff-btn--ghost" data-action="ai-reset-failed" title="' + ui.attr( __( 'Retry the images whose SEO text failed', 'fasterfy' ) ) + '">🔁 ' + __( 'Retry failed', 'fasterfy' ) + '</button>';
	} );

	hooks.addAction( 'fasterfy.action', 'fasterfy/pro', function ( action, ui ) {
		if ( 'easy-auto' === action ) {
			var auto = ui.State.settings.automation;
			auto.ai_on_upload = ! auto.ai_on_upload;
			ui.Api.post( '/settings', { settings: { automation: { ai_on_upload: auto.ai_on_upload } } } ).catch( function ( e ) { ui.toast( e.message, 'error' ); } );
			return;
		}
		if ( 'ai-reset-failed' !== action ) { return; }
		ui.Api.post( '/ai/reset-failed' ).then( function ( res ) {
			var n = res.reset || 0;
			if ( ! n ) {
				ui.toast( __( 'No images with failed texts.', 'fasterfy' ), 'info' );
				return;
			}
			ui.toast( sprintf( /* translators: %d: number of images */ _n( '%d image queued again. Retrying…', '%d images queued again. Retrying…', n, 'fasterfy' ), n ), 'success' );
			ui.startQueue( 'ai' );
		} ).catch( function ( e ) { ui.toast( e.message, 'error' ); } );
	} );

	add( 'uploadFields', function ( html, ui ) {
		var a = ui.State.settings.automation || {};
		return html + ui.toggleField( 'automation.ai_on_upload', __( 'Write SEO texts on upload', 'fasterfy' ), a.ai_on_upload, __( 'Writes the alt text, title and description of every new image. Uses requests from your text provider.', 'fasterfy' ) );
	} );

	/* ---- Ajustes de los textos ---- */

	add( 'modelFields', function ( html, ui ) {
		if ( ! ui.isAdvanced() ) { return html; }
		return html + ui.rangeField( 'ai.temperature', __( 'Temperature (avoids made-up details)', 'fasterfy' ), ui.State.settings.ai.temperature, 0, 1, 0.05, __( 'Low values give more literal and reliable texts. 0.2–0.4 is recommended.', 'fasterfy' ) );
	} );

	add( 'textFields', function ( html, ui ) {
		return html + ui.toggleField( 'ai.semantic_rename', __( 'Rename files for SEO', 'fasterfy' ), ui.State.settings.ai.semantic_rename, __( 'Renames the file using keywords and updates its links in the database.', 'fasterfy' ) );
	} );

	add( 'textCards', function ( cards, ui ) {
		var mod = ui.State.settings.moderation || {};
		return cards.concat( '<div class="ff-card ff-bento__12">' +
			ui.cardHead( __( 'Content moderation', 'fasterfy' ), {
				ico: '🛡️',
				eyebrow: 'Pro',
				sub: __( 'Checks each image before sending it to the AI model and protects your account from sensitive content.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-fields">' +
				ui.toggleField( 'moderation.enabled', __( 'NSFW moderation on', 'fasterfy' ), mod.enabled, __( 'Checks each image before the AI sees it.', 'fasterfy' ) ) +
				ui.toggleField( 'moderation.block_generative', __( 'Block AI on sensitive content', 'fasterfy' ), mod.block_generative, __( 'Optimizes the image but skips writing its texts.', 'fasterfy' ) ) +
				ui.rangeField( 'moderation.nsfw_threshold', __( 'Blocking threshold', 'fasterfy' ), mod.nsfw_threshold, 0, 1, 0.05, __( 'The lower the value, the stricter the filter.', 'fasterfy' ) ) +
				ui.field( 'moderation.fallback_alt', __( 'Fallback alt text', 'fasterfy' ), ui.textInput( 'moderation.fallback_alt', mod.fallback_alt ), __( 'Generic text given to images marked as sensitive.', 'fasterfy' ) ) +
			'</div></div>' +
		'</div>' );
	} );

	/* ---- Exclusiones ---- */

	add( 'settingsCards', function ( cards, ui ) {
		var ex = ui.State.settings.exclusions || {};
		return cards.concat( '<div class="ff-card ff-bento__' + ( ui.isAdvanced() ? '6' : '12' ) + '">' +
			ui.cardHead( __( 'Exclusions', 'fasterfy' ), {
				ico: '🚫',
				eyebrow: 'Pro',
				sub: __( 'Content FasterFy must leave untouched.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-fields ff-fields--1">' +
				ui.field( 'exclusions.directories', __( 'Excluded folders (one per line)', 'fasterfy' ), ui.textareaInput( 'exclusions.directories', ( ex.directories || [] ).join( '\n' ) ), __( 'Folders inside /uploads you do not want to touch, one per line. E.g. 2023/12.', 'fasterfy' ) ) +
				ui.field( 'exclusions.attachment_ids', __( 'Excluded IDs (separated by commas)', 'fasterfy' ), ui.textInput( 'exclusions.attachment_ids', ( ex.attachment_ids || [] ).join( ',' ) ), __( 'IDs of specific images to exclude. The ID is shown in the details of each image (#123).', 'fasterfy' ) ) +
			'</div></div>' +
		'</div>' );
	} );

	add( 'faq', function ( items ) {
		return items.concat( [
			[ __( 'Can I keep FasterFy away from some images?', 'fasterfy' ),
				'<p>' + __( 'Yes. List the folders or image IDs in <b>Settings → Exclusions</b>. It is useful when another plugin already optimizes a specific folder.', 'fasterfy' ) + '</p>' ]
		] );
	} );
} )();
