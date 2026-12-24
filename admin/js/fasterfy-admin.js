/**
 * FasterFy — Panel SPA (JavaScript vanilla, sin dependencias de build).
 *
 * Consume la API REST fasterfy/v1 y renderiza un panel de control de nivel
 * SaaS: dashboard, biblioteca, ajustes, rendimiento y logs.
 */
( function () {
	'use strict';

	if ( typeof window.FasterFyData === 'undefined' ) {
		return;
	}

	var DATA = window.FasterFyData;

	// Traducciones: el inglés es el idioma base y wp.i18n carga las demás.
	var __ = window.wp.i18n.__;
	var _n = window.wp.i18n._n;
	var _x = window.wp.i18n._x;
	var sprintf = window.wp.i18n.sprintf;

	/* ============================================================
	 * Cliente API
	 * ============================================================ */
	var Api = {
		request: function ( path, options ) {
			options = options || {};
			var base = DATA.restUrl.replace( /\/$/, '' );
			// Con enlaces permanentes simples la base ya lleva "?rest_route=".
			var url = base + ( base.indexOf( '?' ) >= 0 ? path.replace( '?', '&' ) : path );
			var opts = {
				method: options.method || 'GET',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': DATA.nonce
				}
			};
			if ( options.body ) {
				opts.body = JSON.stringify( options.body );
			}
			return fetch( url, opts ).then( function ( res ) {
				return res.json().then( function ( json ) {
					if ( ! res.ok || ( json && json.ok === false ) ) {
						var error = new Error( ( json && json.message ) || ( 'HTTP ' + res.status ) );
						error.retryAfter = ( json && json.retry_after ) || 0;
						throw error;
					}
					return json;
				} );
			} );
		},
		get: function ( p ) { return this.request( p, { method: 'GET' } ); },
		post: function ( p, body ) { return this.request( p, { method: 'POST', body: body } ); },
		put: function ( p, body ) { return this.request( p, { method: 'PUT', body: body } ); },
		del: function ( p ) { return this.request( p, { method: 'DELETE' } ); }
	};

	/* ============================================================
	 * Estado global
	 * ============================================================ */
	var State = {
		route: 'panel' === localStorage.getItem( 'fasterfy_home' ) ? 'dashboard' : 'easy',
		theme: localStorage.getItem( 'fasterfy_theme' ) || 'dark',
		settings: DATA.settings || {},
		caps: DATA.capabilities || {},
		summary: null,
		queue: null,
		media: { items: [], total: 0, page: 1, status: 'all', search: '', orderby: 'recent', date: '', selected: [], view: ( ( function () { try { return localStorage.getItem( 'fasterfy_media_view' ) || 'list'; } catch ( e ) { return 'list'; } } )() ), loading: false },
		logs: { items: [], total: 0, page: 1, loading: false },
		polling: null,
		driving: false,
		driveErrors: 0,
		notifications: [],
		notifOpen: false,
		notifUnread: 0,
		accountOpen: false
	};

	/* ============================================================
	 * Utilidades
	 * ============================================================ */
	function h( str ) {
		var d = document.createElement( 'div' );
		d.textContent = str == null ? '' : String( str );
		return d.innerHTML;
	}
	/** Escapa un texto para usarlo dentro de un atributo HTML. */
	function attr( str ) {
		return h( str ).replace( /"/g, '&quot;' );
	}
	function bytes( n ) {
		n = Number( n ) || 0;
		if ( n < 1024 ) { return n + ' B'; }
		var u = [ 'KB', 'MB', 'GB', 'TB' ], i = -1;
		do { n /= 1024; i++; } while ( n >= 1024 && i < u.length - 1 );
		return n.toFixed( n < 10 ? 1 : 0 ) + ' ' + u[ i ];
	}
	function pct( a, b ) { return b > 0 ? Math.round( ( a / b ) * 100 ) : 0; }
	/** Interfaz avanzada. El valor guardado sigue siendo 'pro' por compatibilidad. */
	function isAdvanced() { return State.settings.mode === 'pro'; }
	/** ¿Se pueden generar textos? La clave propia manda sobre la IA incluida en la licencia. */
	function aiOn() {
		var ai = State.settings.ai || {};
		return !! ( ai.has_api_key ? ai.enabled : ai.included );
	}

	var LICENSE = DATA.license || {};
	/** Nombre de la edición instalada. */
	function editionName() { return LICENSE.pro ? 'FasterFy Pro' : __( 'FasterFy Free', 'fasterfy' ); }

	/**
	 * Punto de extensión: otros scripts añaden campos, tarjetas y botones con
	 * wp.hooks.addFilter( 'fasterfy.<nombre>', … ). Reciben el valor y las
	 * utilidades del panel.
	 */
	function extend( name, value ) {
		return window.wp.hooks.applyFilters( 'fasterfy.' + name, value, UI );
	}
	/** Trabajo que lanza el botón principal: 'optimize' u otro añadido. */
	function libraryMode() { return extend( 'libraryMode', 'optimize' ); }

	function toast( msg, type ) {
		type = type || 'info';
		pushNotif( msg, type ); // Guarda en el historial (campana).
		var wrap = document.querySelector( '.ff-toasts' );
		if ( ! wrap ) {
			wrap = document.createElement( 'div' );
			wrap.className = 'ff-toasts';
			document.body.appendChild( wrap );
		}
		var icons = { success: '✓', error: '✕', info: 'ℹ' };
		var t = document.createElement( 'div' );
		t.className = 'ff-toast ff-toast--' + type;
		t.innerHTML = '<span class="ff-toast__ico">' + ( icons[ type ] || 'ℹ' ) + '</span><span class="ff-toast__msg"></span>';
		t.querySelector( '.ff-toast__msg' ).textContent = msg;
		wrap.appendChild( t );
		// Duración según longitud del mensaje (mín. 5 s, máx. 9 s) para dar
		// tiempo a leer; además queda guardado en la campana.
		var dur = Math.min( 9000, Math.max( 5000, String( msg ).length * 90 ) );
		setTimeout( function () {
			t.style.opacity = '0';
			t.style.transform = 'translateY(-8px)';
			setTimeout( function () { t.remove(); }, 300 );
		}, dur );
	}

	/* ---- Centro de notificaciones (campana) ---- */
	function pushNotif( msg, type ) {
		State.notifications.unshift( { msg: String( msg ), type: type || 'info', time: Date.now() } );
		if ( State.notifications.length > 40 ) { State.notifications.pop(); }
		if ( ! State.notifOpen ) { State.notifUnread++; }
		refreshBellBadge();
	}

	function refreshBellBadge() {
		var b = document.querySelector( '[data-action="notif-toggle"]' );
		if ( ! b ) { return; }
		var badge = b.querySelector( '.ff-iconbtn__badge' );
		if ( State.notifUnread > 0 ) {
			if ( ! badge ) { badge = document.createElement( 'span' ); badge.className = 'ff-iconbtn__badge'; b.appendChild( badge ); }
			badge.textContent = State.notifUnread > 9 ? '9+' : String( State.notifUnread );
		} else if ( badge ) {
			badge.remove();
		}
	}

	function timeAgo( ts ) {
		var s = Math.round( ( Date.now() - ts ) / 1000 );
		if ( s < 60 ) { return sprintf( /* translators: %s: seconds */ __( '%s s ago', 'fasterfy' ), s ); }
		var m = Math.round( s / 60 );
		if ( m < 60 ) { return sprintf( /* translators: %s: minutes */ __( '%s min ago', 'fasterfy' ), m ); }
		var hr = Math.round( m / 60 );
		return sprintf( /* translators: %s: hours */ __( '%s h ago', 'fasterfy' ), hr );
	}

	function renderNotifPanel() {
		var panel = document.getElementById( 'ff-notifpanel' );
		if ( ! panel ) { return; }
		panel.classList.toggle( 'is-open', !! State.notifOpen );
		if ( ! State.notifOpen ) { return; }
		var icons = { success: '✓', error: '✕', info: 'ℹ' };
		var list = State.notifications.length
			? State.notifications.map( function ( n ) {
				return '<div class="ff-notif ff-notif--' + n.type + '">' +
					'<span class="ff-notif__ico">' + ( icons[ n.type ] || 'ℹ' ) + '</span>' +
					'<div class="ff-notif__body"><span class="ff-notif__msg"></span>' +
					'<span class="ff-notif__time">' + timeAgo( n.time ) + '</span></div></div>';
			} ).join( '' )
			: '<div class="ff-notif__empty">' + __( 'No notifications yet.', 'fasterfy' ) + '</div>';
		panel.innerHTML =
			'<div class="ff-notif__head"><b>' + __( 'Notifications', 'fasterfy' ) + '</b>' +
				( State.notifications.length ? '<button class="ff-btn ff-btn--sm ff-btn--ghost" data-action="notif-clear">' + __( 'Clear', 'fasterfy' ) + '</button>' : '' ) +
			'</div><div class="ff-notif__list">' + list + '</div>';
		// Rellena los mensajes como texto (evita inyección de HTML).
		var msgs = panel.querySelectorAll( '.ff-notif__msg' );
		State.notifications.forEach( function ( n, i ) { if ( msgs[ i ] ) { msgs[ i ].textContent = n.msg; } } );
	}

	/* ============================================================
	 * Iconos (SVG inline)
	 * ============================================================ */
	var ICONS = {
		easy: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M13 2 4 14h7l-1 8 9-12h-7z"/></svg>',
		dashboard: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>',
		media: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="m21 16-5-5L5 20"/></svg>',
		settings: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.6 1.6 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.6 1.6 0 0 0-2.7 1.1V21a2 2 0 1 1-4 0v-.1A1.6 1.6 0 0 0 7 19.4a1.6 1.6 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1A1.6 1.6 0 0 0 2.6 14H2.5a2 2 0 1 1 0-4h.1A1.6 1.6 0 0 0 4.6 7l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.6 1.6 0 0 0 2.7-1.1V2.5a2 2 0 1 1 4 0v.1A1.6 1.6 0 0 0 17 4.6a1.6 1.6 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.6 1.6 0 0 0-.3 1.8v.1a1.6 1.6 0 0 0 1.5 1H22a2 2 0 1 1 0 4h-.1a1.6 1.6 0 0 0-1.5 1z"/></svg>',
		perf: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="m7 14 3-3 3 3 5-6"/></svg>',
		logs: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h6"/></svg>',
		ai: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v4M12 18v4M4.9 4.9l2.8 2.8M16.3 16.3l2.8 2.8M2 12h4M18 12h4M4.9 19.1l2.8-2.8M16.3 7.7l2.8-2.8"/><circle cx="12" cy="12" r="3"/></svg>',
		help: '<svg class="ff-nav__ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M9.2 9a2.9 2.9 0 0 1 5.6 1c0 2-2.8 2.4-2.8 4"/><path d="M12 17.5h.01"/></svg>'
	};

	/* ============================================================
	 * Layout
	 * ============================================================ */
	var NAV = [
		{ id: 'easy', label: __( 'Easy mode', 'fasterfy' ), icon: 'easy', simple: true },
		{ id: 'dashboard', label: __( 'Overview', 'fasterfy' ), icon: 'dashboard', simple: true },
		{ id: 'media', label: __( 'Library', 'fasterfy' ), icon: 'media', simple: true },
		{ id: 'performance', label: __( 'Performance', 'fasterfy' ), icon: 'perf', simple: true },
		{ id: 'ai', label: __( 'SEO & Texts', 'fasterfy' ), icon: 'ai', simple: true },
		{ id: 'settings', label: __( 'Settings', 'fasterfy' ), icon: 'settings', simple: true },
		{ id: 'logs', label: __( 'Logs', 'fasterfy' ), icon: 'logs', simple: false },
		{ id: 'help', label: __( 'Help', 'fasterfy' ), icon: 'help', simple: true }
	];

	/** Escudo de marca FasterFy (hexágono verde + rayo + chispa). */
	function brandMark( size ) {
		size = size || 32;
		return '<svg width="' + size + '" height="' + size + '" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">' +
			'<path d="M24 2 44 13 44 35 24 46 4 35 4 13Z" fill="#33EE33"/>' +
			'<path d="M26 10 L15 27 L22 27 L19 39 L33 21 L25 21 Z" fill="#1F1F1F"/>' +
			'<path d="M33 20.5 L34.5 24.4 L38.4 25.9 L34.5 27.4 L33 31.3 L31.5 27.4 L27.6 25.9 L31.5 24.4 Z" fill="#ffffff"/>' +
		'</svg>';
	}

	function renderShell() {
		var app = document.getElementById( 'fasterfy-app' );
		app.removeAttribute( 'data-loading' );
		app.setAttribute( 'data-theme', State.theme );

		if ( 'easy' === State.route ) {
			app.innerHTML = '<div>' +
				'<header class="ff-easybar">' +
					'<div class="ff-brand">' + brandMark( 30 ) + '<span class="ff-brand__name">Faster<i>Fy</i></span></div>' +
					'<div class="ff-row">' + themeButton() +
						'<button class="ff-btn ff-btn--sm" data-route="dashboard">' + __( 'Full panel', 'fasterfy' ) + '</button>' +
					'</div>' +
				'</header>' +
				'<main id="ff-view"></main>' +
			'</div>';
			renderRoute();
			return;
		}

		// La interfaz simple oculta secciones técnicas.
		var navItems = NAV.filter( function ( n ) { return isAdvanced() || n.simple !== false; } );
		if ( ! isAdvanced() && State.route === 'logs' ) { State.route = 'dashboard'; }

		var nav = navItems.map( function ( n ) {
			return '<div class="ff-nav__item' + ( State.route === n.id ? ' is-active' : '' ) + '" data-route="' + n.id + '">' +
				ICONS[ n.icon ] + '<span>' + n.label + '</span></div>';
		} ).join( '' );

		app.innerHTML =
			'<div class="ff-shell">' +
				'<aside class="ff-sidebar">' +
					'<div class="ff-sidebar__head">' +
						'<div class="ff-brand">' + brandMark( 32 ) + '<span class="ff-brand__name">Faster<i>Fy</i></span></div>' +
						'<div class="ff-brand__tag">Pro Media Optimizer</div>' +
					'</div>' +
					'<nav class="ff-nav">' + nav + '</nav>' +
					'<div class="ff-sidebar__foot">' +
						'<p class="ff-sidebar__version">' + sprintf( /* translators: %s: plugin version */ __( 'Version <b>%s</b>', 'fasterfy' ), h( DATA.version || '—' ) ) + '</p>' +
						'<p class="ff-mode-hint">' + ( isAdvanced() ? __( 'Advanced interface: full control.', 'fasterfy' ) : __( 'Simple interface: everything in one click.', 'fasterfy' ) ) + '</p>' +
					'</div>' +
				'</aside>' +
				appbar() +
				'<main class="ff-main" id="ff-view"></main>' +
			'</div>';

		renderRoute();
		renderNotifPanel();
		renderAccountMenu();
		revealActiveNav();
	}

	/**
	 * En móvil la navegación es una tira horizontal deslizable: si la pestaña
	 * activa queda fuera de vista, la traemos al viewport para que el usuario
	 * siempre sepa dónde está.
	 */
	function revealActiveNav() {
		var active = document.querySelector( '.ff-nav__item.is-active' );
		var strip = document.querySelector( '.ff-nav' );
		if ( ! active || ! strip || strip.scrollWidth <= strip.clientWidth ) { return; }
		strip.scrollLeft = Math.max( 0, active.offsetLeft - ( strip.clientWidth - active.offsetWidth ) / 2 );
	}

	/**
	 * Barra superior. Aloja la marca (solo en móvil, donde el sidebar la oculta)
	 * y, a la derecha, el clúster de cuenta: notificaciones, tema y el menú de
	 * cuenta con el plan y el conmutador de interfaz.
	 */
	function appbar() {
		return '<header class="ff-appbar">' +
			'<div class="ff-appbar__brand">' + brandMark( 26 ) + '<span>Faster<i>Fy</i></span></div>' +
			'<div class="ff-appbar__right">' +
				'<button class="ff-iconbtn" data-action="notif-toggle" title="' + attr( __( 'Notifications', 'fasterfy' ) ) + '" aria-label="' + attr( __( 'Notifications', 'fasterfy' ) ) + '">🔔' +
					( State.notifUnread > 0 ? '<span class="ff-iconbtn__badge">' + ( State.notifUnread > 9 ? '9+' : State.notifUnread ) + '</span>' : '' ) +
				'</button>' +
				themeButton() +
				accountChip() +
				'<div class="ff-menu ff-notifpanel" id="ff-notifpanel"></div>' +
				'<div class="ff-menu" id="ff-accountmenu"></div>' +
			'</div>' +
		'</header>';
	}

	function themeButton() {
		return '<button class="ff-iconbtn" data-action="theme" title="' + attr( __( 'Switch theme', 'fasterfy' ) ) + '" aria-label="' + attr( __( 'Switch theme', 'fasterfy' ) ) + '">' + ( 'dark' === State.theme ? '☀' : '🌙' ) + '</button>';
	}

	/** Chip de cuenta del appbar (equivalente al avatar de un dashboard SaaS). */
	function accountChip() {
		return '<button class="ff-account' + ( State.accountOpen ? ' is-open' : '' ) + '" data-action="account-toggle" title="' + attr( __( 'Your account', 'fasterfy' ) ) + '">' +
			'<span class="ff-account__avatar">FF</span>' +
			'<span class="ff-account__meta"><b>' + __( 'Account', 'fasterfy' ) + '</b><span>' + ( LICENSE.pro ? 'Pro' : __( 'Free', 'fasterfy' ) ) + '</span></span>' +
			'<span class="ff-account__chev">▾</span>' +
		'</button>';
	}

	/** Contenido del menú de cuenta (plan, modo de interfaz y accesos rápidos). */
	function renderAccountMenu() {
		var panel = document.getElementById( 'ff-accountmenu' );
		if ( ! panel ) { return; }
		panel.classList.toggle( 'is-open', !! State.accountOpen );
		if ( ! State.accountOpen ) { return; }

		panel.innerHTML =
			'<div class="ff-menu__head">' +
				'<div class="ff-row" style="gap:12px;flex-wrap:nowrap">' +
					'<span class="ff-account__avatar" style="width:36px;height:36px;font-size:13px">FF</span>' +
					'<div style="min-width:0">' +
						'<b style="display:block;font-size:var(--ff-fs-sm)">' + __( 'Your FasterFy account', 'fasterfy' ) + '</b>' +
						'<span class="ff-muted" style="font-size:var(--ff-fs-xs)">' + editionName() + '</span>' +
					'</div>' +
				'</div>' +
			'</div>' +
			'<div class="ff-menu__body">' +
				'<span class="ff-menu__label">' + __( 'Interface', 'fasterfy' ) + '</span>' +
				'<div class="ff-modeswitch" data-action="mode">' +
					'<button data-mode="lite" class="' + ( ! isAdvanced() ? 'is-active' : '' ) + '">' + __( 'Simple', 'fasterfy' ) + '</button>' +
					'<button data-mode="pro" class="' + ( isAdvanced() ? 'is-active' : '' ) + '">' + _x( 'Advanced', 'interface', 'fasterfy' ) + '</button>' +
				'</div>' +
				'<p class="ff-mode-hint">' + ( isAdvanced() ? __( 'Shows advanced settings, logs and separate actions.', 'fasterfy' ) : __( 'Hides the technical side: optimize your whole library in one click.', 'fasterfy' ) ) + '</p>' +
				'<div class="ff-menu__sep"></div>' +
				'<button class="ff-menu__item" data-route="settings">⚙️ ' + __( 'Settings and plan', 'fasterfy' ) + '</button>' +
				'<button class="ff-menu__item" data-route="help">💬 ' + __( 'Help center', 'fasterfy' ) + '</button>' +
			'</div>';
	}

	function renderRoute() {
		var view = document.getElementById( 'ff-view' );
		if ( ! view ) { return; }
		switch ( State.route ) {
			case 'easy': return viewEasy( view );
			case 'dashboard': return viewDashboard( view );
			case 'media': return viewMedia( view );
			case 'performance': return viewPerformance( view );
			case 'ai': return viewAI( view );
			case 'settings': return viewSettings( view );
			case 'logs': return viewLogs( view );
			case 'help': return viewHelp( view );
		}
	}

	/** Encabezado de página: H1 + descripción + acciones. */
	function topbar( title, subtitle, actions ) {
		return '<div class="ff-topbar">' +
			'<div class="ff-topbar__text"><h1 class="ff-h1">' + h( title ) + '</h1>' +
				( subtitle ? '<p>' + h( subtitle ) + '</p>' : '' ) +
			'</div>' +
			'<div class="ff-topbar__actions">' + ( actions || '' ) + '</div>' +
		'</div>';
	}

	/**
	 * Encabezado de tarjeta. Único componente para TODOS los titulares de
	 * bloque del panel, así que "Tu plan", "Almacenamiento" o "Preguntas
	 * frecuentes" comparten tamaño (H2), peso y espaciado.
	 *
	 * @param {string} title Titular (H2).
	 * @param {Object} opts  { sub, aside, ico, eyebrow, row }.
	 */
	function cardHead( title, opts ) {
		opts = opts || {};
		var ico = opts.ico ? '<span class="ff-cardhead__ico">' + opts.ico + '</span>' : '';
		return '<div class="ff-cardhead' + ( opts.row ? ' ff-cardhead--row' : '' ) + '">' +
			'<div class="ff-row" style="gap:12px;flex-wrap:nowrap;flex:1 1 220px;min-width:0;align-items:flex-start">' +
				ico +
				'<div class="ff-cardhead__text">' +
					( opts.eyebrow ? '<span class="ff-eyebrow ff-eyebrow--accent" style="margin-bottom:6px">' + h( opts.eyebrow ) + '</span>' : '' ) +
					'<h2 class="ff-h2">' + h( title ) + '</h2>' +
					( opts.sub ? '<p class="ff-cardhead__sub">' + h( opts.sub ) + '</p>' : '' ) +
				'</div>' +
			'</div>' +
			( opts.aside ? '<div class="ff-cardhead__aside">' + opts.aside + '</div>' : '' ) +
		'</div>';
	}

	/** Barra de guardado adherida al fondo del contenido. */
	function saveBar( note ) {
		return '<div class="ff-savebar">' +
			'<span class="ff-savebar__text">' + h( note || __( 'Changes apply from the next run onwards.', 'fasterfy' ) ) + '</span>' +
			'<button class="ff-btn ff-btn--primary ff-btn--lg" data-action="save-settings">' + __( 'Save changes', 'fasterfy' ) + '</button>' +
		'</div>';
	}

	function queuePill( status ) {
		var labels = { idle: __( 'Idle', 'fasterfy' ), running: __( 'Running', 'fasterfy' ), paused: __( 'Paused', 'fasterfy' ), completed: __( 'Completed', 'fasterfy' ) };
		return '<span class="ff-pill ff-pill--' + status + '"><span class="ff-pill__dot"></span>' + ( labels[ status ] || status ) + '</span>';
	}

	/* ============================================================
	 * Modo fácil: la primera pantalla. Dos pasos (optimizar y escribir los
	 * textos) sin menús ni ajustes. El panel completo queda a un clic.
	 * ============================================================ */
	var Easy = {
		connecting: false, // Formulario de la clave a la vista.
		next: false,       // Escribir los textos cuando termine la optimización.
		items: [],         // Versión gratuita: imágenes para elegir una a una.
		working: {},       // Imágenes elegidas que están en marcha.
		error: ''
	};

	/** Trabajo que escribe los textos de toda la biblioteca, si la edición lo tiene. */
	function textsMode() { return extend( 'textsMode', '' ); }

	function viewEasy( view ) {
		view.innerHTML = '<div class="ff-easy">' +
			'<div id="ff-easy-head"></div>' +
			'<div id="ff-easy-optimize"></div>' +
			'<div id="ff-easy-texts"></div>' +
			'<div id="ff-easy-next"></div>' +
			'<div id="ff-easy-results"></div>' +
			'<div id="ff-easy-foot"></div>' +
		'</div>';
		renderEasy();
		loadSummary().then( refreshEasy );
	}

	/** Pinta un bloque solo si cambió: así no se pierde lo que el usuario escribe. */
	function paint( id, html ) {
		var el = document.getElementById( id );
		if ( el && el.ffHtml !== html ) {
			el.ffHtml = html;
			el.innerHTML = html;
		}
	}

	function renderEasy() {
		if ( ! document.getElementById( 'ff-easy-head' ) ) { return; }
		var lib = State.summary && State.summary.library;
		if ( ! lib ) {
			paint( 'ff-easy-head', easyHead( __( 'Looking at your images…', 'fasterfy' ), '<span class="ff-spinner"></span>' ) );
			return;
		}
		if ( ! lib.total ) {
			paint( 'ff-easy-head', easyHead( __( 'You have no images yet', 'fasterfy' ), h( __( 'Upload your first images to WordPress and come back here to optimize them.', 'fasterfy' ) ) ) +
				'<p class="ff-easy__center"><a class="ff-btn ff-btn--primary ff-btn--lg" href="' + attr( DATA.adminUrl + 'media-new.php' ) + '">' + __( 'Upload images', 'fasterfy' ) + '</a></p>' );
			return;
		}

		var finished = ! lib.pending && ! lib.ai_pending && ! easyJob();
		paint( 'ff-easy-head', easyHead(
			finished
				? __( 'All done! Your images are ready', 'fasterfy' ) + ' 🎉'
				: sprintf( /* translators: %s: number of images */ _n( 'We found %s image in your WordPress', 'We found %s images in your WordPress', lib.total, 'fasterfy' ), number( lib.total ) ),
			h( finished
				? __( 'Your site is lighter, and Google and people who use screen readers can understand your images.', 'fasterfy' )
				: __( 'Get them ready in two steps. We keep a copy of every original, so you can always go back.', 'fasterfy' ) )
		) );
		paint( 'ff-easy-optimize', easyOptimize( lib ) );
		paint( 'ff-easy-texts', easyTexts( lib ) );
		paint( 'ff-easy-next', easyNext( lib, finished ) );
		paint( 'ff-easy-foot', easyFoot( lib ) );
	}

	/** Vuelve a pedir lo que se muestra: imágenes para elegir y textos escritos. */
	function refreshEasy() {
		renderEasy();
		if ( 'easy' !== State.route || ! State.summary ) { return; }
		if ( ! textsMode() && aiOn() ) {
			Api.get( '/media?status=undescribed&per_page=12' ).then( function ( res ) {
				Easy.items = res.items;
				renderEasy();
			} ).catch( function () {} );
		}
		Api.get( '/media?status=described&per_page=12' ).then( function ( res ) {
			if ( 'easy' !== State.route ) { return; }
			State.media.items = res.items; // La ficha navega por esta lista.
			paint( 'ff-easy-results', res.items.length
				? '<h2 class="ff-h2">' + __( 'Latest texts', 'fasterfy' ) + '</h2><p class="ff-easy__hint">' + __( 'Tap an image to read all its texts or write them again.', 'fasterfy' ) + '</p>' +
					'<div class="ff-easy__grid">' + res.items.map( function ( it ) {
						return '<button class="ff-easy__item" data-action="detail" data-id="' + it.id + '">' +
							'<img src="' + attr( it.thumb || '' ) + '" alt="" loading="lazy"><span>' + h( it.alt || it.title ) + '</span></button>';
					} ).join( '' ) + '</div>'
				: '' );
		} ).catch( function () {} );
	}

	/** Trabajo en marcha o en pausa, o null. */
	function easyJob() {
		var q = State.queue;
		return q && ( 'running' === q.status || 'paused' === q.status ) ? q : null;
	}

	function number( n ) { return Number( n || 0 ).toLocaleString( document.documentElement.lang || undefined ); }

	function easyHead( title, text ) {
		return '<header class="ff-easy__head"><h1>' + h( title ) + '</h1><p>' + text + '</p></header>';
	}

	/** Tarjeta de un paso. `state`: '', 'done' o 'active'. */
	function easyStep( num, state, title, text, body ) {
		return '<section class="ff-card ff-easy__step' + ( state ? ' is-' + state : '' ) + '">' +
			'<span class="ff-easy__num" aria-hidden="true">' + ( 'done' === state ? '✓' : num ) + '</span>' +
			'<div class="ff-easy__body"><h2>' + h( title ) + '</h2><p>' + h( text ) + '</p>' + ( body || '' ) + '</div>' +
		'</section>';
	}

	function easyButton( action, label, extra ) {
		return '<button class="ff-btn ff-btn--primary ff-btn--lg ff-easy__cta" data-action="' + action + '"' + ( extra || '' ) + '>' + h( label ) + '</button>';
	}

	/** Progreso del trabajo actual, o el motivo de la pausa. */
	function easyProgress( q ) {
		var p = pct( q.processed, q.total );
		var paused = 'paused' === q.status;
		var note = paused
			? h( q.notice || __( 'Paused.', 'fasterfy' ) )
			: ( q.retry_after > 0
				? h( __( 'The AI service is busy. We keep trying, you do not have to do anything.', 'fasterfy' ) )
				: h( Easy.next ? __( 'Keep this page open: the texts start as soon as this ends.', 'fasterfy' ) : __( 'You can close this page: it continues on its own.', 'fasterfy' ) ) );
		return '<div class="ff-progress' + ( paused ? '' : ' is-active' ) + '" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + p + '"><span style="width:' + p + '%"></span></div>' +
			'<div class="ff-easy__count"><b>' + sprintf( /* translators: 1: processed images, 2: total images */ __( '%1$s of %2$s', 'fasterfy' ), number( q.processed ), number( q.total ) ) + '</b>' +
				'<button class="ff-easy__link" data-action="cancel-queue">' + __( 'Stop', 'fasterfy' ) + '</button></div>' +
			'<p class="ff-easy__hint' + ( paused ? ' is-warning' : '' ) + '" role="status">' + note + '</p>' +
			( paused ? easyButton( 'resume-queue', __( 'Continue', 'fasterfy' ) ) : '' );
	}

	function easyOptimize( lib ) {
		var q = easyJob();
		var title = __( 'Optimize the images', 'fasterfy' );
		if ( q && 'rollback' === q.mode ) {
			return easyStep( 1, 'active', __( 'Going back to the originals', 'fasterfy' ), __( 'We are putting your original images and texts back.', 'fasterfy' ), easyProgress( q ) );
		}
		if ( q && 'ai' !== q.mode ) {
			return easyStep( 1, 'active', title, __( 'Making your images lighter…', 'fasterfy' ), easyProgress( q ) );
		}
		if ( ! lib.pending ) {
			return easyStep( 1, 'done', __( 'Images optimized', 'fasterfy' ), lib.total_saved
				? sprintf( /* translators: %s: size, e.g. "12 MB" */ __( 'Your images now weigh %s less.', 'fasterfy' ), bytes( lib.total_saved ) )
				: __( 'All your images were already light.', 'fasterfy' ) );
		}
		var last = State.queue || {};
		if ( 'completed' === last.status && 'optimize' === last.mode && last.failed ) {
			return easyStep( 1, '', title,
				sprintf( /* translators: %s: number of images */ _n( '%s image could not be optimized. The original has not been touched.', '%s images could not be optimized. The originals have not been touched.', lib.pending, 'fasterfy' ), number( lib.pending ) ),
				easyButton( 'easy-optimize', __( 'Try again', 'fasterfy' ) ) );
		}
		return easyStep( 1, '', title, __( 'Makes them much lighter, with no visible change, so your site loads faster.', 'fasterfy' ) +
			( lib.optimized ? ' ' + sprintf( /* translators: 1: optimized images, 2: total images */ __( '%1$s of %2$s are already done.', 'fasterfy' ), number( lib.optimized ), number( lib.total ) ) : '' ),
			easyButton( 'easy-optimize', sprintf( /* translators: %s: number of images */ _n( 'Optimize %s image', 'Optimize %s images', lib.pending, 'fasterfy' ), number( lib.pending ) ), q && 'running' === q.status ? ' disabled' : '' ) );
	}

	function easyTexts( lib ) {
		var q = easyJob();
		var mode = textsMode();
		var title = __( 'Write the texts', 'fasterfy' );
		var about = __( 'The AI looks at each image and writes its alternative text, title and description. It does not change the ones you wrote.', 'fasterfy' );
		var error = Easy.error ? '<p class="ff-easy__hint is-warning" role="alert">' + h( Easy.error ) + '</p>' : '';

		if ( q && 'ai' === q.mode ) {
			return easyStep( 2, 'active', title, 'paused' === q.status ? about : __( 'The AI is looking at your images…', 'fasterfy' ), easyProgress( q ) + easyKeyLink() );
		}
		if ( ! lib.ai_pending && ! lib.ai_error ) {
			return easyStep( 2, 'done', __( 'Texts written', 'fasterfy' ), __( 'Your images have alternative text, title and description.', 'fasterfy' ) );
		}
		if ( Easy.next ) {
			return easyStep( 2, 'active', title, __( 'Ready: it starts as soon as the images are optimized.', 'fasterfy' ) );
		}
		if ( Easy.connecting ) {
			return easyStep( 2, 'active', title, about, easyKeyForm() );
		}
		if ( ! aiOn() ) {
			return easyStep( 2, '', title, about, easyButton( 'easy-connect', mode
				? sprintf( /* translators: %s: number of images */ _n( 'Write the texts of %s image', 'Write the texts of %s images', lib.ai_pending, 'fasterfy' ), number( lib.ai_pending ) )
				: __( 'Write texts', 'fasterfy' ) ) );
		}
		if ( ! mode ) {
			return easyStep( 2, 'active', title, __( 'Tap an image and the AI writes its alternative text, title and description.', 'fasterfy' ), error + easyPicker() + easyKeyLink() );
		}
		if ( ! lib.ai_pending ) {
			return easyStep( 2, '', title,
				sprintf( /* translators: %s: number of images */ _n( 'The AI could not write the texts of %s image.', 'The AI could not write the texts of %s images.', lib.ai_error, 'fasterfy' ), number( lib.ai_error ) ),
				easyButton( 'easy-retry', __( 'Try again', 'fasterfy' ) ) );
		}
		return easyStep( 2, '', title, about, error + easyButton( 'easy-texts',
			sprintf( /* translators: %s: number of images */ _n( 'Write the texts of %s image', 'Write the texts of %s images', lib.ai_pending, 'fasterfy' ), number( lib.ai_pending ) ),
			q && 'rollback' === q.mode ? ' disabled' : '' ) + easyUsage( lib ) + easyKeyLink() );
	}

	/** Cupo de la IA incluida en la licencia. */
	function easyUsage( lib ) {
		var usage = State.summary.ai_usage;
		if ( ! usage ) { return ''; }
		var left = Math.max( 0, usage.limit - usage.used );
		return '<p class="ff-easy__hint">' + h( left < lib.ai_pending
			? sprintf( /* translators: %s: number of images */ _n( 'Your plan covers %s more image this year.', 'Your plan covers %s more images this year.', left, 'fasterfy' ), number( left ) )
			: sprintf( /* translators: 1: images used, 2: images in the plan */ __( 'The AI is included in your plan: you have used %1$s of %2$s images this year.', 'fasterfy' ), number( usage.used ), number( usage.limit ) ) ) + '</p>';
	}

	function easyKeyLink() {
		return State.settings.ai && State.settings.ai.has_api_key
			? '<p class="ff-easy__hint"><button class="ff-easy__link" data-action="easy-connect">' + __( 'Change the AI key', 'fasterfy' ) + '</button></p>'
			: '';
	}

	/** Imágenes para elegir una a una (sin trabajos masivos). */
	function easyPicker() {
		if ( ! Easy.items.length ) { return ''; }
		return '<div class="ff-easy__grid">' + Easy.items.map( function ( it ) {
			var working = Easy.working[ it.id ];
			return '<button class="ff-easy__item" data-action="easy-pick" data-id="' + it.id + '"' + ( working ? ' disabled' : '' ) + '>' +
				'<img src="' + attr( it.thumb || '' ) + '" alt="" loading="lazy"><span>' + ( working ? '<i class="ff-spinner"></i> ' + __( 'Writing…', 'fasterfy' ) : '✍️ ' + __( 'Write text', 'fasterfy' ) ) + '</span></button>';
		} ).join( '' ) + '</div>' +
			( LICENSE.upgrade_url ? '<p class="ff-easy__hint">' + __( 'Do you have many images?', 'fasterfy' ) + ' <a href="' + attr( LICENSE.upgrade_url ) + '">' + __( 'FasterFy Pro writes all the texts at once', 'fasterfy' ) + '</a></p>' : '' );
	}

	/** Conectar la IA: un enlace para obtener la clave y un campo para pegarla. */
	function easyKeyForm() {
		return '<ol class="ff-easy__key">' +
				'<li><a class="ff-btn" href="https://aistudio.google.com/apikey" target="_blank" rel="noopener">' + __( 'Get a free Google key', 'fasterfy' ) + ' ↗</a>' +
					'<span class="ff-easy__hint">' + __( 'Sign in with your Gmail, create the key and copy it.', 'fasterfy' ) + '</span></li>' +
				'<li><label for="ff-easy-key">' + ( State.settings.ai.has_api_key ? __( 'Paste the new key (the current one stays saved until then)', 'fasterfy' ) : __( 'Paste it here', 'fasterfy' ) ) + '</label>' +
					'<div class="ff-easy__paste"><input type="password" class="ff-input" id="ff-easy-key" autocomplete="off" spellcheck="false" placeholder="AIza…">' +
					'<button class="ff-btn ff-btn--primary" data-action="easy-key">' + __( 'Start writing', 'fasterfy' ) + '</button></div></li>' +
			'</ol>' +
			'<p class="ff-easy__hint is-warning" id="ff-easy-keyerror" role="alert"></p>' +
			'<p class="ff-easy__hint">' + __( 'A small copy of each image is sent to Google to write its texts. With a free key, Google may use it to improve its products. OpenAI keys also work.', 'fasterfy' ) + '</p>' +
			'<button class="ff-easy__link" data-action="easy-connect">' + __( 'Not now', 'fasterfy' ) + '</button>';
	}

	/**
	 * Siguiente parada al terminar los pasos: el panel completo. Sin textos en
	 * bloque basta con haber escrito alguno, porque se generan uno a uno.
	 */
	function easyNext( lib, finished ) {
		if ( ! finished && ( textsMode() || lib.pending || ! lib.ai_done || easyJob() ) ) { return ''; }
		return '<button class="ff-btn ff-btn--lg' + ( finished ? ' ff-btn--primary' : '' ) + '" data-route="dashboard">' + __( 'Go to the full panel', 'fasterfy' ) + '</button>' +
			'<p class="ff-easy__hint">' + __( 'See how much you saved, each image and all the settings.', 'fasterfy' ) + '</p>';
	}

	function easyFoot( lib ) {
		var auto = State.settings.automation || {};
		return extend( 'easyExtras', '' ) +
			'<p class="ff-easy__hint">' +
				( auto.optimize_on_upload ? h( __( 'New images you upload are optimized on their own.', 'fasterfy' ) ) + ' ' : '' ) +
				( ! easyJob() && ( lib.optimized || lib.ai_done ) ? '<button class="ff-easy__link" data-action="start-queue" data-mode="rollback">' + __( 'Undo everything', 'fasterfy' ) + '</button>' : '' ) +
			'</p>';
	}

	/**
	 * Lanza un trabajo y lo muestra en marcha al instante: un segundo clic, en el
	 * mismo botón o en el del otro paso, ya no encuentra nada libre que lanzar.
	 */
	function easyStart( mode, total ) {
		State.queue = { status: 'running', mode: mode, processed: 0, total: total, retry_after: 0 };
		renderEasy();
		startQueue( mode );
	}

	function easyWriteAll() {
		Easy.error = '';
		var q = easyJob();
		if ( q ) {
			Easy.next = 'ai' !== q.mode;
			renderEasy();
			return;
		}
		easyStart( textsMode(), State.summary.library.ai_pending );
	}

	/** Escribe los textos de una imagen elegida en la versión gratuita. */
	function easyPick( id ) {
		Easy.working[ id ] = true;
		Easy.error = '';
		renderEasy();
		writeTexts( id ).catch( function ( e ) { Easy.error = e.message; } ).then( function () {
			delete Easy.working[ id ];
			return loadSummary();
		} ).then( refreshEasy );
	}

	function easyConnect( btn ) {
		var input = document.getElementById( 'ff-easy-key' );
		var error = document.getElementById( 'ff-easy-keyerror' );
		if ( ! input.value.trim() ) { input.focus(); return; }
		btn.disabled = true;
		btn.innerHTML = '<span class="ff-spinner"></span> ' + __( 'Checking, one moment…', 'fasterfy' );
		error.textContent = '';
		Api.post( '/ai/connect', { key: input.value.trim() } ).then( function ( res ) {
			State.settings = res.settings;
			Easy.connecting = false;
			return loadSummary();
		} ).then( function () {
			refreshEasy();
			if ( textsMode() ) { easyWriteAll(); }
		} ).catch( function ( e ) {
			btn.disabled = false;
			btn.textContent = __( 'Start writing', 'fasterfy' );
			error.textContent = e.message;
		} );
	}

	/** Acciones propias del modo fácil. */
	function easyAction( action, el ) {
		switch ( action ) {
			case 'easy-optimize': easyStart( 'optimize', State.summary.library.pending ); break;
			case 'easy-texts': easyWriteAll(); break;
			case 'easy-retry': Api.post( '/ai/reset-failed' ).then( loadSummary ).then( easyWriteAll ).catch( function ( e ) { toast( e.message, 'error' ); } ); break;
			case 'easy-connect': Easy.connecting = ! Easy.connecting; renderEasy(); break;
			case 'easy-key': easyConnect( el ); break;
			case 'easy-pick': easyPick( +el.getAttribute( 'data-id' ) ); break;
		}
	}

	/* ============================================================
	 * Vista: Dashboard
	 * ============================================================ */
	function viewDashboard( view ) {
		view.innerHTML = topbar( __( 'Overview', 'fasterfy' ), __( 'The current state of your library, plus quick actions.', 'fasterfy' ),
			'<button class="ff-btn ff-btn--primary" data-action="start-queue" data-mode="' + libraryMode() + '">⚡ ' + __( 'Optimize all', 'fasterfy' ) + '</button>' ) +
			dashboardBanner() +
			'<div id="ff-dash-body"><div class="ff-empty"><span class="ff-spinner"></span> ' + __( 'Loading data…', 'fasterfy' ) + '</div></div>';

		State.heroIndex = 0;
		startHero();
		loadSummary().then( renderDashboardBody );
	}

	/* Banner/hero con slider de beneficios. */
	var HERO_SLIDES = [
		{ icon: '⚡', title: __( 'Up to 80% lighter', 'fasterfy' ), text: __( 'Converts to WebP/AVIF and compresses automatically, with no visible quality loss.', 'fasterfy' ) },
		{ icon: '🧠', title: __( 'Automatic SEO texts', 'fasterfy' ), text: __( 'Writes alt text, titles and descriptions so your images rank better.', 'fasterfy' ) },
		{ icon: '📦', title: __( 'Bulk processing', 'fasterfy' ), text: __( 'Optimizes your whole library in batches, in the background, without slowing down your site.', 'fasterfy' ) },
		{ icon: '↩', title: __( 'Non-destructive', 'fasterfy' ), text: __( 'We keep the original: restore any image to its first version in one click.', 'fasterfy' ) }
	];

	function dashboardBanner() {
		var slides = HERO_SLIDES.map( function ( s, i ) {
			return '<div class="ff-hero__slide' + ( 0 === i ? ' is-active' : '' ) + '">' +
				'<span class="ff-hero__ico">' + s.icon + '</span>' +
				'<div><b>' + h( s.title ) + '</b><span>' + h( s.text ) + '</span></div></div>';
		} ).join( '' );
		var dots = HERO_SLIDES.map( function ( s, i ) {
			return '<button class="ff-hero__dot' + ( 0 === i ? ' is-active' : '' ) + '" data-action="hero-dot" data-i="' + i + '"></button>';
		} ).join( '' );
		return '<div class="ff-hero" id="ff-hero">' +
			'<div class="ff-hero__left">' +
				'<div class="ff-hero__brand">' + brandMark( 44 ) + '<div class="ff-hero__name">Faster<i>Fy</i><span>Pro Media Optimizer</span></div></div>' +
			'</div>' +
			'<div class="ff-hero__right">' +
				'<div class="ff-hero__slides">' + slides + '</div>' +
				'<div class="ff-hero__dots">' + dots + '</div>' +
			'</div>' +
		'</div>';
	}

	function heroGo( i ) {
		var hero = document.getElementById( 'ff-hero' );
		if ( ! hero ) { return; }
		var slides = hero.querySelectorAll( '.ff-hero__slide' );
		var dots = hero.querySelectorAll( '.ff-hero__dot' );
		if ( ! slides.length ) { return; }
		State.heroIndex = ( i + slides.length ) % slides.length;
		slides.forEach( function ( el, n ) { el.classList.toggle( 'is-active', n === State.heroIndex ); } );
		dots.forEach( function ( el, n ) { el.classList.toggle( 'is-active', n === State.heroIndex ); } );
	}

	function startHero() {
		if ( State.heroTimer ) { clearInterval( State.heroTimer ); }
		State.heroTimer = setInterval( function () {
			if ( ! document.getElementById( 'ff-hero' ) ) { clearInterval( State.heroTimer ); State.heroTimer = null; return; }
			heroGo( ( State.heroIndex || 0 ) + 1 );
		}, 4500 );
	}

	function renderDashboardBody() {
		var body = document.getElementById( 'ff-dash-body' );
		if ( ! body || ! State.summary ) { return; }
		var lib = State.summary.library;
		var q = State.queue || State.summary.queue;
		var saved = lib.total_saved || 0;
		var ratio = pct( lib.optimized, lib.total );

		// Resumen = OPERACIÓN: cuántos activos hay, qué falta y el estado de la
		// cola en vivo + acciones rápidas. (El impacto/beneficio vive en "Rendimiento".)
		body.innerHTML =
			'<div class="ff-grid ff-grid--stats ff-mt">' +
				statCard( __( 'Total images', 'fasterfy' ), lib.total, __( 'In your media library', 'fasterfy' ), '🖼️' ) +
				statCard( __( 'Optimized images', 'fasterfy' ), lib.optimized, sprintf( /* translators: %s: percentage */ __( '%s%% of the total', 'fasterfy' ), ratio ), '✅' ) +
				statCard( __( 'Not optimized', 'fasterfy' ), lib.pending, __( 'Ready to process', 'fasterfy' ), '⏳' ) +
				( aiOn()
					? statCard( __( 'Without SEO text', 'fasterfy' ), ( null != lib.ai_pending ? lib.ai_pending : 0 ), __( 'Waiting for text', 'fasterfy' ), '🏷️' )
					: statCard( __( 'Space saved', 'fasterfy' ), bytes( saved ), __( 'All-time total', 'fasterfy' ), '💾' ) ) +
			'</div>' +
			'<div class="ff-card ff-card--pad-lg ff-mt-lg">' +
				cardHead( __( 'Processing status', 'fasterfy' ), {
					sub: __( 'Live queue progress. It keeps running in the background even if you close this tab.', 'fasterfy' ),
					aside: queuePill( q.status ),
					row: true
				} ) +
				queuePanel( q ) +
			'</div>' +
			'<div class="ff-grid ff-grid--2 ff-mt-lg">' +
				dashboardQuickActions() +
				capabilitiesCard() +
			'</div>';
	}

	/** Tarjeta de acciones rápidas del Resumen (centro de operación). */
	function dashboardQuickActions() {
		var mode = libraryMode();
		var b = '<button class="ff-btn ff-btn--primary" data-action="start-queue" data-mode="' + mode + '">⚡ ' + ( 'both' === mode ? __( 'Optimize + texts', 'fasterfy' ) : __( 'Optimize all', 'fasterfy' ) ) + '</button>';
		b += extend( 'bulkButtons', '' );
		b += '<button class="ff-btn" data-route="media">🖼️ ' + __( 'Go to the library', 'fasterfy' ) + '</button>';
		b += '<button class="ff-btn ff-btn--danger" data-action="start-queue" data-mode="rollback">↩ ' + __( 'Restore all', 'fasterfy' ) + '</button>';
		return '<div class="ff-card ff-card--pad-lg">' +
			cardHead( __( 'Quick actions', 'fasterfy' ), { sub: __( 'Process your whole library. Progress is shown above.', 'fasterfy' ) } ) +
			'<div class="ff-cardbody"><div class="ff-row">' + b + '</div></div>' +
		'</div>';
	}

	function statCard( label, value, sub, ico ) {
		return '<div class="ff-card"><div class="ff-card__ico">' + ico + '</div>' +
			'<div class="ff-card__label">' + h( label ) + '</div>' +
			'<div class="ff-card__value">' + h( value ) + '</div>' +
			'<div class="ff-card__sub">' + h( sub ) + '</div>' +
			'<div class="ff-spark"></div></div>';
	}

	function queuePanel( q ) {
		var total = q.total || 0;
		var done = q.processed || 0;
		var p = pct( done, total );
		var running = q.status === 'running';
		var controls = '';
		if ( running ) {
			controls = '<button class="ff-btn ff-btn--sm" data-action="pause-queue">⏸ ' + __( 'Pause', 'fasterfy' ) + '</button>' +
				'<button class="ff-btn ff-btn--sm ff-btn--danger" data-action="cancel-queue">✕ ' + __( 'Stop', 'fasterfy' ) + '</button>';
		} else if ( q.status === 'paused' ) {
			controls = '<button class="ff-btn ff-btn--sm ff-btn--accent" data-action="resume-queue">▶ ' + __( 'Resume', 'fasterfy' ) + '</button>' +
				'<button class="ff-btn ff-btn--sm ff-btn--danger" data-action="cancel-queue">✕ ' + __( 'Stop', 'fasterfy' ) + '</button>';
		} else {
			controls = '<button class="ff-btn ff-btn--sm ff-btn--primary" data-action="start-queue" data-mode="' + libraryMode() + '">⚡ ' + __( 'Start', 'fasterfy' ) + '</button>';
		}

		var throttle = ( running && ( q.retry_after || 0 ) > 0 )
			? '<div class="ff-throttle">⏳ ' + sprintf( /* translators: %s: seconds left */ __( 'Slowed down to your AI provider\'s limit. Resuming in %s…', 'fasterfy' ), '<b id="ff-throttle">' + q.retry_after + 's</b>' ) + ' <span class="ff-muted">' + __( 'It continues on its own.', 'fasterfy' ) + '</span></div>'
			: '';

		return '<div class="ff-progress' + ( running ? ' is-active' : '' ) + '"><span style="width:' + p + '%"></span></div>' +
			throttle +
			'<div class="ff-queue-meta">' +
				'<div><b>' + done + ' / ' + total + '</b>' + __( 'Processed', 'fasterfy' ) + '</div>' +
				'<div><b>' + ( q.succeeded || 0 ) + '</b>' + __( 'Successful', 'fasterfy' ) + '</div>' +
				'<div><b>' + ( q.skipped || 0 ) + '</b>' + __( 'Skipped', 'fasterfy' ) + '</div>' +
				'<div><b>' + ( q.failed || 0 ) + '</b>' + __( 'Errors', 'fasterfy' ) + '</div>' +
			'</div>' +
			'<div class="ff-row ff-mt">' + controls +
				'<span class="ff-muted" style="font-size:12px">' + sprintf( /* translators: %s: queue engine name */ __( 'Engine: %s', 'fasterfy' ), h( q.engine || '—' ) ) + '</span></div>';
	}

	function byTypeList( byType ) {
		byType = byType || {};
		var names = { 'image/jpeg': 'JPEG → WebP/AVIF', 'image/jpg': 'JPG → WebP/AVIF', 'image/png': __( 'PNG (compression)', 'fasterfy' ), 'image/svg+xml': __( 'SVG (sanitized)', 'fasterfy' ) };
		var rows = Object.keys( byType ).map( function ( k ) {
			return '<div class="ff-row" style="justify-content:space-between;padding:7px 0;border-bottom:1px solid var(--ff-border)">' +
				'<span class="ff-muted">' + h( names[ k ] || k ) + '</span><b>' + byType[ k ] + '</b></div>';
		} ).join( '' );
		return '<div class="ff-mt">' + ( rows || '<p class="ff-muted">' + __( 'No images.', 'fasterfy' ) + '</p>' ) + '</div>';
	}

	function capabilitiesCard() {
		var c = State.caps.image || {};
		function cap( on, label ) {
			return '<div class="ff-cap"><span class="ff-cap__dot ' + ( on ? 'on' : 'off' ) + '"></span>' + label + '</div>';
		}
		return '<div class="ff-card ff-card--pad-lg">' +
			cardHead( __( 'Server capabilities', 'fasterfy' ), { sub: __( 'Image engines and formats available on your hosting.', 'fasterfy' ) } ) +
			'<div class="ff-cardbody"><div class="ff-caps">' +
				cap( c.imagick, 'Imagick' ) + cap( c.gd, 'GD' ) +
				cap( c.webp, 'WebP' ) + cap( c.avif, 'AVIF' ) +
				cap( c.png_quantize, __( 'PNG quantization', 'fasterfy' ) ) +
				cap( 'action_scheduler' === State.caps.queue_engine, 'Action Scheduler' ) +
			'</div>' +
			'<p class="ff-muted ff-mt" style="font-size:var(--ff-fs-xs)">' + sprintf( /* translators: %s: queue engine name */ __( 'Queue engine: <b>%s</b>', 'fasterfy' ), h( State.caps.queue_engine ) ) + '</p></div>' +
		'</div>';
	}

	/* ============================================================
	 * Vista: Biblioteca (medios)
	 * ============================================================ */
	function viewMedia( view ) {
		view.innerHTML = topbar( __( 'Library', 'fasterfy' ), __( 'Optimize the images you already have, one by one or all at once.', 'fasterfy' ), '' ) +
			bulkActionsCard() +
			'<div class="ff-toolbar" style="justify-content:space-between;flex-wrap:wrap;gap:10px">' +
				'<div class="ff-tabs" data-action="media-tab" style="flex-wrap:wrap">' +
					tabBtn( 'all', __( 'All', 'fasterfy' ) ) + tabBtn( 'pending', __( 'Not optimized', 'fasterfy' ) ) + tabBtn( 'optimized', __( 'Optimized images', 'fasterfy' ) ) +
					( aiOn()
						? ( tabBtn( 'ai_done', __( 'With SEO text', 'fasterfy' ) ) + tabBtn( 'ai_pending', __( 'Without text', 'fasterfy' ) ) + ( isAdvanced() ? tabBtn( 'ai_error', __( 'Text failed', 'fasterfy' ) ) : '' ) )
						: '' ) +
				'</div>' +
				'<div class="ff-tabs" data-action="media-view">' +
					'<button data-view="list" class="' + ( 'grid' !== State.media.view ? 'is-active' : '' ) + '">☰ ' + __( 'List', 'fasterfy' ) + '</button>' +
					'<button data-view="grid" class="' + ( 'grid' === State.media.view ? 'is-active' : '' ) + '">▦ ' + __( 'Grid', 'fasterfy' ) + '</button>' +
				'</div>' +
			'</div>' +
			'<div class="ff-filterbar">' +
				'<input type="search" class="ff-input ff-filterbar__search" id="ff-search" placeholder="🔍 ' + attr( __( 'Search by name…', 'fasterfy' ) ) + '" value="' + h( State.media.search ) + '">' +
				'<div class="ff-filterbar__group">' +
					'<label class="ff-filterbar__field"><span>' + __( 'Show', 'fasterfy' ) + '</span>' +
						'<select class="ff-select" id="ff-datefilter" title="' + attr( __( 'Only show recently uploaded images', 'fasterfy' ) ) + '">' +
							dateOpt( '', __( 'All dates', 'fasterfy' ) ) + dateOpt( '24h', __( 'Uploaded today (24 h)', 'fasterfy' ) ) +
							dateOpt( '7d', __( 'Last 7 days', 'fasterfy' ) ) + dateOpt( '30d', __( 'Last 30 days', 'fasterfy' ) ) +
						'</select>' +
					'</label>' +
					'<label class="ff-filterbar__field"><span>' + __( 'Sort by', 'fasterfy' ) + '</span>' +
						'<select class="ff-select" id="ff-orderby">' +
							sortOpt( 'recent', __( 'Newest first', 'fasterfy' ) ) + sortOpt( 'oldest', __( 'Oldest first', 'fasterfy' ) ) +
							sortOpt( 'savings', __( 'Biggest savings', 'fasterfy' ) ) + sortOpt( 'title', __( 'Name (A-Z)', 'fasterfy' ) ) + sortOpt( 'type', __( 'File type', 'fasterfy' ) ) +
						'</select>' +
					'</label>' +
				'</div>' +
			'</div>' +
			'<div class="ff-card"><div id="ff-media-table"></div></div>';
		loadMedia();
		refreshQueueStatus();
	}

	/**
	 * Tarjeta de acciones masivas. La interfaz simple muestra un único botón
	 * "todo en uno"; la avanzada, las acciones por separado.
	 */
	function bulkActionsCard() {
		var both = 'both' === libraryMode();
		var btns, hint;

		if ( ! isAdvanced() ) {
			btns = '<button class="ff-btn ff-btn--primary ff-btn--lg" data-action="start-queue" data-mode="' + libraryMode() + '">✨ ' + ( both ? __( 'Optimize all + texts', 'fasterfy' ) : __( 'Optimize all', 'fasterfy' ) ) + '</button>';
			hint = both
				? __( 'One click optimizes your whole library and writes the SEO texts.', 'fasterfy' )
				: __( 'One click optimizes your whole library.', 'fasterfy' );
		} else {
			btns = '<button class="ff-btn ff-btn--primary" data-action="start-queue" data-mode="optimize">⚡ ' + __( 'Optimize all', 'fasterfy' ) + '</button>' +
				extend( 'bulkButtons', '' );
			hint = __( 'Run each action separately on your whole library, in batches.', 'fasterfy' );
		}
		btns += '<button class="ff-btn ff-btn--danger" data-action="start-queue" data-mode="rollback">↩ ' + __( 'Restore all', 'fasterfy' ) + '</button>';
		hint += ' ' + __( 'It keeps running in the background even if you close this tab.', 'fasterfy' );

		var tip = '';
		if ( ! aiOn() ) {
			tip = __( 'Turn on text generation in the <b>SEO &amp; Texts</b> tab.', 'fasterfy' );
		} else if ( ! LICENSE.pro ) {
			tip = __( 'To write SEO texts, select the images below and click <b>Write SEO text</b>.', 'fasterfy' );
		}

		return '<div class="ff-card ff-card--pad-lg" style="margin-bottom:var(--ff-gap)">' +
			'<div class="ff-cardhead ff-cardhead--row">' +
				'<div class="ff-cardhead__text">' +
					'<h2 class="ff-h2">' + __( 'Bulk actions', 'fasterfy' ) + '</h2>' +
					'<p class="ff-cardhead__sub">' + hint + '</p>' +
				'</div>' +
			'</div>' +
			'<div class="ff-row" id="ff-bulk-buttons">' + btns + '</div>' +
			( tip ? '<p class="ff-muted ff-mt" style="font-size:var(--ff-fs-xs)">💡 ' + tip + '</p>' : '' ) +
			'<div id="ff-media-queue" class="ff-mt"></div>' +
		'</div>';
	}

	function sortOpt( v, label ) {
		return '<option value="' + v + '"' + ( State.media.orderby === v ? ' selected' : '' ) + '>' + label + '</option>';
	}
	function dateOpt( v, label ) {
		return '<option value="' + v + '"' + ( State.media.date === v ? ' selected' : '' ) + '>' + label + '</option>';
	}

	/** Consulta el estado de la cola y pinta la barra de progreso de la Biblioteca. */
	function refreshQueueStatus() {
		return Api.get( '/queue/status' ).then( function ( res ) {
			State.queue = res.queue;
			if ( State.summary ) { State.summary.library = res.library; State.summary.queue = res.queue; }
			renderMediaQueueBar();
			if ( res.queue.status === 'running' ) { startDriving(); }
		} ).catch( function () {} );
	}

	/** Título del progreso según el modo de cola. */
	function queueModeLabel( mode ) {
		if ( 'ai' === mode ) { return __( 'Progress (SEO texts)', 'fasterfy' ); }
		if ( 'both' === mode ) { return __( 'Progress (optimization + texts)', 'fasterfy' ); }
		if ( 'rollback' === mode ) { return __( 'Progress (restoring originals)', 'fasterfy' ); }
		return __( 'Progress (optimization)', 'fasterfy' );
	}

	/** Estado de una imagen en palabras. */
	function statusLabel( status ) {
		var labels = {
			pending: __( 'Pending', 'fasterfy' ),
			optimized: __( 'Optimized', 'fasterfy' ),
			error: __( 'Error', 'fasterfy' )
		};
		return labels[ status ] || status;
	}

	/** Pinta la barra de progreso de la cola dentro de la Biblioteca. */
	function renderMediaQueueBar() {
		var el = document.getElementById( 'ff-media-queue' );
		if ( ! el ) { return; }
		var q = State.queue;
		if ( ! q || 'idle' === q.status ) { el.innerHTML = ''; return; }
		el.innerHTML = '<div style="border-top:1px solid var(--ff-border);padding-top:16px;margin-top:6px">' +
			'<div class="ff-row" style="justify-content:space-between;margin-bottom:10px">' +
				'<b>' + queueModeLabel( q.mode ) + '</b>' + queuePill( q.status ) +
			'</div>' + queuePanel( q ) + '</div>';
	}

	/** Refresca cualquier vista de cola visible (dashboard y/o biblioteca). */
	function updateQueueViews() {
		if ( document.getElementById( 'ff-dash-body' ) ) { renderDashboardBody(); }
		if ( document.getElementById( 'ff-media-queue' ) ) { renderMediaQueueBar(); }
		renderEasy();
		updateProcessingModal();
	}

	function tabBtn( id, label ) {
		return '<button data-status="' + id + '" class="' + ( State.media.status === id ? 'is-active' : '' ) + '">' + label + '</button>';
	}

	/** ¿Está seleccionado este id? */
	function isSelected( id ) { return State.media.selected.indexOf( id ) >= 0; }

	/** Casilla de selección de un elemento. */
	function selCheck( it ) {
		return '<input type="checkbox" class="ff-check" data-action="select" data-id="' + it.id + '"' + ( isSelected( it.id ) ? ' checked' : '' ) + ' title="' + attr( __( 'Select', 'fasterfy' ) ) + '">';
	}

	/** ¿Están seleccionados todos los de la página actual? */
	function allPageSelected() {
		return State.media.items.length > 0 && State.media.items.every( function ( it ) { return isSelected( it.id ); } );
	}

	/** Barra superior de la galería: "Seleccionar todo" + acciones sobre la selección. */
	function mediaTopBar() {
		var n = State.media.selected.length;
		var left = '<label class="ff-selall"><input type="checkbox" class="ff-check" data-action="select-all"' + ( allPageSelected() ? ' checked' : '' ) + '> ' + __( 'Select all', 'fasterfy' ) + ( n ? ' · ' + sprintf( /* translators: %d: number of images */ _n( '%d selected', '%d selected', n, 'fasterfy' ), n ) : '' ) + '</label>' +
			'<span class="ff-muted" style="font-size:12px">' + __( 'Click the <b>thumbnail</b> to select · click the <b>details</b> to open the image', 'fasterfy' ) + '</span>';
		var right = '';
		if ( n ) {
			right = '<button class="ff-btn ff-btn--sm ff-btn--primary" data-action="sel-optimize">⚡ ' + __( 'Optimize', 'fasterfy' ) + '</button>';
			if ( aiOn() ) { right += '<button class="ff-btn ff-btn--sm ff-btn--accent" data-action="sel-ai">🧠 ' + __( 'Write SEO text', 'fasterfy' ) + '</button>'; }
			right += '<button class="ff-btn ff-btn--sm ff-btn--danger" data-action="sel-rollback">↩ ' + __( 'Restore', 'fasterfy' ) + '</button>';
			right += '<button class="ff-btn ff-btn--sm ff-btn--ghost" data-action="sel-clear">' + __( 'Clear', 'fasterfy' ) + '</button>';
		}
		return '<div class="ff-selbar' + ( n ? ' is-active' : '' ) + '"><div class="ff-row" style="gap:10px">' + left + '</div>' +
			'<div class="ff-row" style="gap:8px;flex-wrap:wrap">' + right + '</div></div>';
	}

	/** Botones de acción de un elemento (compartidos por lista y cuadrícula). */
	function mediaItemActions( it ) {
		var a = '<button class="ff-btn ff-btn--sm ff-btn--ghost" data-action="detail" data-id="' + it.id + '">' + __( 'Details', 'fasterfy' ) + '</button>';
		a += '<button class="ff-btn ff-btn--sm" data-action="optimize-one" data-id="' + it.id + '">' + __( 'Optimize', 'fasterfy' ) + '</button>';
		if ( aiOn() ) {
			a += '<button class="ff-btn ff-btn--sm" data-action="ai-one" data-id="' + it.id + '">' + __( 'SEO text', 'fasterfy' ) + '</button>';
		}
		if ( it.has_backup ) {
			a += '<button class="ff-btn ff-btn--sm ff-btn--danger" data-action="rollback-one" data-id="' + it.id + '">' + __( 'Restore', 'fasterfy' ) + '</button>';
		}
		return a;
	}

	/* ============================================================
	 * Vista de detalle (ficha completa de una imagen)
	 * ============================================================ */
	function openDetail( id ) {
		State.detailId = id;
		showDetailOverlay( '<div class="ff-empty"><span class="ff-spinner"></span> ' + __( 'Loading image…', 'fasterfy' ) + '</div>' );
		Api.get( '/media/detail?id=' + id ).then( function ( res ) {
			renderDetailModal( res.detail );
		} ).catch( function ( e ) { toast( e.message, 'error' ); closeDetail(); } );
	}

	/** Índice del elemento actualmente abierto dentro de la página cargada. */
	function detailIndex() {
		var items = State.media.items || [];
		for ( var i = 0; i < items.length; i++ ) {
			if ( items[ i ].id === State.detailId ) { return i; }
		}
		return -1;
	}

	/** Navega a la imagen anterior/siguiente (dir = -1 | +1) dentro de la galería. */
	function detailNav( dir ) {
		var items = State.media.items || [];
		var idx = detailIndex();
		if ( idx < 0 ) { return; }
		var ni = idx + dir;
		if ( ni < 0 || ni >= items.length ) {
			toast( dir < 0 ? __( 'First image on this page.', 'fasterfy' ) : __( 'Last image on this page.', 'fasterfy' ), 'info' );
			return;
		}
		openDetail( items[ ni ].id );
	}

	function showDetailOverlay( inner ) {
		var ov = document.getElementById( 'ff-detail' );
		if ( ! ov ) {
			ov = document.createElement( 'div' );
			ov.id = 'ff-detail';
			ov.className = 'ff-modal';
			document.getElementById( 'fasterfy-app' ).appendChild( ov );
		}
		ov.innerHTML = '<div class="ff-modal__overlay" data-action="detail-close"></div><div class="ff-modal__panel">' + inner + '</div>';
	}

	function closeDetail() {
		var ov = document.getElementById( 'ff-detail' );
		if ( ov ) { ov.remove(); }
		State.detailId = null;
	}

	/* ============================================================
	 * Modal amigable de "procesando en segundo plano"
	 * ============================================================ */
	var PROC_TIPS = [
		__( 'We convert your images to ultra-light formats (WebP/AVIF) with no visible quality loss.', 'fasterfy' ),
		__( 'Every optimized image makes your site faster and helps you rank better on Google.', 'fasterfy' ),
		__( 'We keep the original of every image: you can undo any change in one click.', 'fasterfy' ),
		__( 'Lighter images = a better mobile experience and better Core Web Vitals.', 'fasterfy' ),
		__( 'Alt texts improve accessibility and image SEO.', 'fasterfy' )
	];

	function showProcessingModal( mode ) {
		closeProcessingModal();
		var label = 'ai' === mode ? __( 'Writing SEO texts…', 'fasterfy' )
			: ( 'rollback' === mode ? __( 'Restoring images…', 'fasterfy' ) : __( 'Optimizing your library…', 'fasterfy' ) );
		var ov = document.createElement( 'div' );
		ov.id = 'ff-procmodal';
		ov.className = 'ff-modal';
		ov.innerHTML =
			'<div class="ff-modal__overlay" data-action="proc-close"></div>' +
			'<div class="ff-modal__panel ff-procmodal">' +
				'<div class="ff-procmodal__ico">' + brandMark( 54 ) + '</div>' +
				'<h2>' + label + '</h2>' +
				'<p class="ff-procmodal__lead">' + __( 'This can take a few minutes. <b>You can keep using WordPress as usual</b>, go to another page or even close this tab: it keeps running in the background.', 'fasterfy' ) + ' ☕</p>' +
				'<div class="ff-procmodal__bar"><span id="ff-procbar" style="width:0%"></span></div>' +
				'<div class="ff-procmodal__meta" id="ff-procmeta">' + __( 'Getting ready…', 'fasterfy' ) + '</div>' +
				'<div class="ff-procmodal__tip">💡 <span id="ff-proctip">' + h( PROC_TIPS[ 0 ] ) + '</span></div>' +
				'<button class="ff-btn ff-btn--primary ff-btn--lg" data-action="proc-close">' + __( 'Got it, keep going in the background', 'fasterfy' ) + '</button>' +
			'</div>';
		document.getElementById( 'fasterfy-app' ).appendChild( ov );

		var i = 0;
		State.procTipTimer = setInterval( function () {
			var el = document.getElementById( 'ff-proctip' );
			if ( ! el ) { clearInterval( State.procTipTimer ); State.procTipTimer = null; return; }
			i = ( i + 1 ) % PROC_TIPS.length;
			el.style.opacity = '0';
			setTimeout( function () { if ( el ) { el.textContent = PROC_TIPS[ i ]; el.style.opacity = '1'; } }, 250 );
		}, 4000 );

		updateProcessingModal();
	}

	function updateProcessingModal() {
		var q = State.queue;
		var bar = document.getElementById( 'ff-procbar' );
		if ( ! bar || ! q ) { return; }
		var p = q.total > 0 ? Math.round( ( q.processed / q.total ) * 100 ) : 0;
		bar.style.width = p + '%';
		var meta = document.getElementById( 'ff-procmeta' );
		if ( meta ) {
			var txt = sprintf( /* translators: 1: processed images, 2: total images */ __( '%1$s of %2$s processed', 'fasterfy' ), q.processed || 0, q.total || 0 );
			if ( ( q.retry_after || 0 ) > 0 ) { txt += ' · ' + __( 'waiting for the provider…', 'fasterfy' ); }
			meta.textContent = txt;
		}
	}

	function closeProcessingModal() {
		var ov = document.getElementById( 'ff-procmodal' );
		if ( ov ) { ov.remove(); }
		if ( State.procTipTimer ) { clearInterval( State.procTipTimer ); State.procTipTimer = null; }
	}

	function detailRow( label, value ) {
		return '<div class="ff-drow"><span>' + h( label ) + '</span><b>' + value + '</b></div>';
	}

	function renderDetailModal( d ) {
		var statusBadge = '<span class="ff-badge ff-badge--' + d.status + '">' + h( statusLabel( d.status ) ) + '</span>';
		var aiB = aiBadge( d );
		var conv = ( d.format_from && d.format_to && d.format_from !== d.format_to )
			? ( h( d.format_from ) + ' → ' + h( d.format_to ) )
			: h( d.mime );
		var savings = d.original_size
			? ( '<b style="color:var(--ff-primary)">' + bytes( d.saved_bytes ) + '</b> (' + d.savings_percent + '%)' )
			: '<span class="ff-muted">—</span>';

		var info = detailRow( __( 'Status', 'fasterfy' ), statusBadge + ' ' + ( aiB || '' ) ) +
			detailRow( __( 'Format', 'fasterfy' ), conv ) +
			detailRow( __( 'Dimensions', 'fasterfy' ), d.width && d.height ? ( d.width + ' × ' + d.height + ' px' ) : '—' ) +
			detailRow( __( 'Current size', 'fasterfy' ), d.filesize ? bytes( d.filesize ) : '—' ) +
			( d.original_size ? detailRow( __( 'Original size', 'fasterfy' ), bytes( d.original_size ) ) : '' ) +
			( d.optimized_size ? detailRow( __( 'Optimized size', 'fasterfy' ), bytes( d.optimized_size ) ) : '' ) +
			detailRow( __( 'Savings', 'fasterfy' ), savings ) +
			( d.renamed_to ? detailRow( __( 'Renamed to', 'fasterfy' ), h( d.renamed_to ) ) : '' ) +
			( d.optimized_at ? detailRow( __( 'Optimized on', 'fasterfy' ), h( d.optimized_at ) + ' UTC' ) : '' ) +
			detailRow( __( 'Backup', 'fasterfy' ), d.has_backup ? __( 'Yes', 'fasterfy' ) + ' ✓' : __( 'No', 'fasterfy' ) );

		function textBlock( label, val ) {
			return '<div class="ff-dtext"><label>' + h( label ) + '</label><p>' + ( val ? h( val ) : '<i class="ff-muted">— ' + __( 'empty', 'fasterfy' ) + ' —</i>' ) + '</p></div>';
		}

		var actions = '<button class="ff-btn ff-btn--sm" data-action="optimize-one" data-id="' + d.id + '">⚡ ' + __( 'Optimize', 'fasterfy' ) + '</button>';
		if ( aiOn() ) { actions += '<button class="ff-btn ff-btn--sm ff-btn--accent" data-action="ai-one" data-id="' + d.id + '">🧠 ' + __( 'Write SEO text', 'fasterfy' ) + '</button>'; }
		if ( d.has_backup ) { actions += '<button class="ff-btn ff-btn--sm ff-btn--danger" data-action="rollback-one" data-id="' + d.id + '">↩ ' + __( 'Restore', 'fasterfy' ) + '</button>'; }
		if ( d.edit_link ) { actions += '<a class="ff-btn ff-btn--sm ff-btn--ghost" href="' + d.edit_link + '" target="_blank" rel="noopener">' + __( 'Open in WordPress', 'fasterfy' ) + ' ↗</a>'; }

		var idx = detailIndex();
		var hasPrev = idx > 0;
		var hasNext = idx >= 0 && idx < ( State.media.items.length - 1 );
		var navBtns =
			'<button class="ff-modal__nav ff-modal__nav--prev" data-action="detail-prev" title="' + attr( __( 'Previous (←)', 'fasterfy' ) ) + '"' + ( hasPrev ? '' : ' disabled' ) + '>‹</button>' +
			'<button class="ff-modal__nav ff-modal__nav--next" data-action="detail-next" title="' + attr( __( 'Next (→)', 'fasterfy' ) ) + '"' + ( hasNext ? '' : ' disabled' ) + '>›</button>';

		var html =
			'<button class="ff-modal__close" data-action="detail-close" title="' + attr( __( 'Close (Esc)', 'fasterfy' ) ) + '">✕</button>' +
			navBtns +
			'<div class="ff-detail">' +
				'<div class="ff-detail__media"><img src="' + ( d.preview || d.url || '' ) + '" alt=""><div class="ff-detail__file">' + h( d.filename ) + ' · #' + d.id + '</div></div>' +
				'<div class="ff-detail__info">' +
					'<h2 class="ff-h2">' + ( d.title ? h( d.title ) : sprintf( /* translators: %s: image ID */ __( 'Image #%s', 'fasterfy' ), d.id ) ) + '</h2>' +
					'<div class="ff-dgrid ff-mt">' + info + '</div>' +
					'<div class="ff-section-title" style="margin:20px 0 10px">' + __( 'Texts (SEO)', 'fasterfy' ) + '</div>' +
					textBlock( __( 'Alternative text (alt)', 'fasterfy' ), d.alt ) +
					textBlock( __( 'Title', 'fasterfy' ), d.title ) +
					textBlock( __( 'Caption', 'fasterfy' ), d.caption ) +
					textBlock( __( 'Description', 'fasterfy' ), d.description ) +
					'<div class="ff-row ff-mt" style="gap:8px;flex-wrap:wrap">' + actions + '</div>' +
				'</div>' +
			'</div>';
		showDetailOverlay( html );
	}

	/** Etiqueta del estado de IA. */
	function aiBadge( it ) {
		if ( 'error' === it.ai_status ) { return '<span class="ff-badge ff-badge--error">SEO ✕</span>'; }
		if ( 'done' === it.ai_status ) { return '<span class="ff-badge ff-badge--optimized">SEO ✓</span>'; }
		if ( 'blocked' === it.ai_status ) { return '<span class="ff-badge ff-badge--blocked">' + __( 'blocked', 'fasterfy' ) + '</span>'; }
		return '';
	}

	/** Tarjeta de un elemento para la vista en cuadrícula. */
	function mediaCard( it ) {
		// Toda la tarjeta es seleccionable (data-action="card-select"). Los botones
		// internos tienen su propia acción, así que no interfieren. Para abrir la
		// ficha se usa el botón "Detalles".
		// Miniatura = seleccionar (check); área de datos = abrir ficha detallada.
		// Los botones internos y el checkbox tienen su propia acción y mandan.
		return '<div class="ff-mcard ff-mcard--pick' + ( isSelected( it.id ) ? ' is-selected' : '' ) + '" data-action="card-detail" data-id="' + it.id + '">' +
			'<div class="ff-mcard__thumb" data-action="card-select" data-id="' + it.id + '" title="' + attr( __( 'Click to select', 'fasterfy' ) ) + '">' +
				'<span class="ff-mcard__check">' + selCheck( it ) + '</span>' +
				'<img src="' + ( it.thumb || '' ) + '" alt="" loading="lazy">' +
				'<span class="ff-mcard__pickhint">✓ ' + __( 'Select', 'fasterfy' ) + '</span>' +
			'</div>' +
			'<div class="ff-mcard__body">' +
				'<div class="ff-row" style="gap:6px;flex-wrap:wrap">' +
					'<span class="ff-badge ff-badge--' + it.status + '">' + h( statusLabel( it.status ) ) + '</span>' + aiBadge( it ) +
				'</div>' +
				'<div class="ff-mcard__alt">' + ( it.alt ? h( it.alt ) : '<i class="ff-muted">' + __( 'no alt text', 'fasterfy' ) + '</i>' ) + '</div>' +
				( it.saved_bytes ? '<div class="ff-muted" style="font-size:11px">' + __( 'Saved', 'fasterfy' ) + ': <b style="color:var(--ff-accent)">' + bytes( it.saved_bytes ) + '</b></div>' : '' ) +
				'<div class="ff-row-actions" style="justify-content:flex-start;flex-wrap:wrap;margin-top:auto">' + mediaItemActions( it ) + '</div>' +
			'</div>' +
		'</div>';
	}

	function renderMediaTable() {
		var el = document.getElementById( 'ff-media-table' );
		if ( ! el ) { return; }
		if ( State.media.loading ) {
			el.innerHTML = '<div class="ff-empty"><span class="ff-spinner"></span> ' + __( 'Loading…', 'fasterfy' ) + '</div>';
			return;
		}
		if ( ! State.media.items.length ) {
			el.innerHTML = '<div class="ff-empty">' + __( 'No images in this view.', 'fasterfy' ) + '</div>';
			return;
		}

		var pages = Math.ceil( State.media.total / 24 );
		var pager = pagination( State.media.page, pages, 'media-page' );
		var bar   = mediaTopBar();

		// Vista en cuadrícula (ideal para pantallas pequeñas).
		if ( 'grid' === State.media.view ) {
			el.innerHTML = bar + '<div class="ff-mediagrid">' + State.media.items.map( mediaCard ).join( '' ) + '</div>' + pager;
			return;
		}

		// Vista en lista (tabla).
		var rows = State.media.items.map( function ( it ) {
			var badge = '<span class="ff-badge ff-badge--' + it.status + '">' + h( statusLabel( it.status ) ) + '</span>';
			return '<tr data-action="card-detail" data-id="' + it.id + '" class="ff-row-pick' + ( isSelected( it.id ) ? ' is-selected' : '' ) + '">' +
				'<td>' + selCheck( it ) + '</td>' +
				'<td><img class="ff-thumb" data-action="card-select" data-id="' + it.id + '" title="' + attr( __( 'Click to select', 'fasterfy' ) ) + '" src="' + ( it.thumb || '' ) + '" alt="" loading="lazy"></td>' +
				'<td><b>#' + it.id + '</b><br><span class="ff-muted">' + h( it.mime ) + '</span></td>' +
				'<td>' + badge + ( it.format_to ? '<br><span class="ff-muted" style="font-size:11px">' + h( it.format_to ) + '</span>' : '' ) + '</td>' +
				'<td>' + ( it.saved_bytes ? '<b style="color:var(--ff-accent)">' + bytes( it.saved_bytes ) + '</b>' : '<span class="ff-muted">—</span>' ) + '</td>' +
				'<td class="ff-muted" style="max-width:280px">' + ( it.alt ? h( it.alt ) : '<i>' + __( 'no alt text', 'fasterfy' ) + '</i>' ) + ' ' + aiBadge( it ) + '</td>' +
				'<td><div class="ff-row-actions">' + mediaItemActions( it ) + '</div></td>' +
			'</tr>';
		} ).join( '' );

		// La tabla va envuelta: si no cabe, hace scroll dentro de su contenedor
		// en lugar de desbordar el layout entero en móvil.
		el.innerHTML = bar +
			'<div class="ff-tablewrap"><table class="ff-table"><thead><tr>' +
				'<th style="width:32px"></th><th></th><th>ID</th><th>' + __( 'Status', 'fasterfy' ) + '</th><th>' + __( 'Savings', 'fasterfy' ) + '</th><th>' + __( 'Alt text (SEO)', 'fasterfy' ) + '</th><th></th>' +
			'</tr></thead><tbody>' + rows + '</tbody></table></div>' + pager;
	}

	function pagination( page, pages, action ) {
		if ( pages <= 1 ) { return ''; }
		return '<div class="ff-paging">' +
			'<button class="ff-btn ff-btn--sm" data-action="' + action + '" data-page="' + ( page - 1 ) + '"' + ( page <= 1 ? ' disabled' : '' ) + '>←</button>' +
			'<span class="ff-muted">' + sprintf( /* translators: 1: current page, 2: total pages */ __( 'Page %1$s of %2$s', 'fasterfy' ), page, pages ) + '</span>' +
			'<button class="ff-btn ff-btn--sm" data-action="' + action + '" data-page="' + ( page + 1 ) + '"' + ( page >= pages ? ' disabled' : '' ) + '>→</button>' +
		'</div>';
	}

	/* ============================================================
	 * Vista: Rendimiento (Performance Tracker)
	 * ============================================================ */
	function viewPerformance( view ) {
		view.innerHTML = topbar( __( 'Performance', 'fasterfy' ), __( 'How FasterFy affects your site weight and Core Web Vitals (estimate).', 'fasterfy' ), '' ) +
			'<div id="ff-perf-body"><div class="ff-empty"><span class="ff-spinner"></span> ' + __( 'Calculating…', 'fasterfy' ) + '</div></div>';
		loadSummary().then( renderPerformance );
	}

	function msHuman( ms ) {
		return ms >= 1000 ? ( ms / 1000 ).toFixed( 1 ) + ' s' : ms + ' ms';
	}

	function renderPerformance() {
		var body = document.getElementById( 'ff-perf-body' );
		if ( ! body || ! State.summary ) { return; }
		var lib = State.summary.library;
		var saved = lib.total_saved || 0;
		var optimized = lib.optimized || 0;
		var total = lib.total || 0;
		var ratio = pct( optimized, total );
		var avgConn = 1.5 * 1024 * 1024 / 8; // ~1.5 Mbps en bytes/s.
		var msSaved = Math.round( ( saved / avgConn ) * 1000 );
		var avgPerImg = optimized ? Math.round( saved / optimized ) : 0;
		var afterW = Math.max( 15, 100 - Math.round( ratio * 0.6 ) );
		var lcpGain = Math.min( 60, Math.round( ratio * 0.6 ) );

		body.innerHTML =
			'<div class="ff-grid ff-grid--stats ff-mt">' +
				statCard( __( 'Space saved', 'fasterfy' ), bytes( saved ), __( 'Running total', 'fasterfy' ), '💾' ) +
				statCard( __( 'Optimized images', 'fasterfy' ), optimized, sprintf( /* translators: %s: percentage */ __( '%s%% of your library', 'fasterfy' ), ratio ), '✅' ) +
				statCard( __( 'Loading time saved (est.)', 'fasterfy' ), msHuman( msSaved ), __( 'On a ~1.5 Mbps mobile connection', 'fasterfy' ), '⚡' ) +
				statCard( __( 'Average savings per image', 'fasterfy' ), bytes( avgPerImg ), __( 'Per optimized image', 'fasterfy' ), '📉' ) +
			'</div>' +
			'<div class="ff-grid ff-grid--2 ff-mt-lg">' +
				'<div class="ff-card ff-card--pad-lg">' +
					cardHead( __( 'Optimization progress', 'fasterfy' ), { sub: __( 'How much of your library FasterFy has already processed.', 'fasterfy' ) } ) +
					'<div class="ff-cardbody"><div class="ff-ring">' + perfDonut( ratio ) +
						'<div><div class="ff-card__sub">' + __( 'Optimized images', 'fasterfy' ) + ' <b style="color:var(--ff-text)">' + optimized + '</b></div>' +
						'<div class="ff-card__sub" style="margin-top:6px">' + __( 'Not optimized', 'fasterfy' ) + ' <b style="color:var(--ff-text)">' + ( lib.pending || 0 ) + '</b></div>' +
						'<div class="ff-card__sub" style="margin-top:6px">' + __( 'Total', 'fasterfy' ) + ' <b style="color:var(--ff-text)">' + total + '</b></div></div>' +
					'</div></div>' +
				'</div>' +
				'<div class="ff-card ff-card--pad-lg">' +
					cardHead( __( 'What is in your library', 'fasterfy' ), { sub: __( 'Number of images by file type.', 'fasterfy' ) } ) +
					'<div class="ff-cardbody">' + perfTypeBars( lib.by_type ) + '</div>' +
				'</div>' +
			'</div>' +
			'<div class="ff-card ff-card--pad-lg ff-mt-lg">' +
				cardHead( __( 'Before and after', 'fasterfy' ), { sub: __( 'Relative weight of your images before and after optimizing.', 'fasterfy' ) } ) +
				'<div class="ff-compare"><div class="ff-compare__bar"><i>' + __( 'Before: relative image weight', 'fasterfy' ) + '</i>' +
					'<div class="ff-bar-track ff-bar-before"><span data-grow="100%" style="width:0">100%</span></div></div></div>' +
				'<div class="ff-compare"><div class="ff-compare__bar"><i>' + __( 'After FasterFy', 'fasterfy' ) + ' <span class="ff-badge ff-badge--optimized">−' + ( 100 - afterW ) + '%</span></i>' +
					'<div class="ff-bar-track ff-bar-after"><span data-grow="' + afterW + '%" style="width:0">' + afterW + '%</span></div></div></div>' +
				'<div class="ff-metrics ff-mt-lg">' +
					'<div class="ff-metric"><b>' + bytes( saved ) + '</b><small>' + __( 'less to download', 'fasterfy' ) + '</small></div>' +
					'<div class="ff-metric"><b>' + msHuman( msSaved ) + '</b><small>' + __( 'loading time saved', 'fasterfy' ) + '</small></div>' +
					'<div class="ff-metric"><b>−' + lcpGain + '%</b><small>' + __( 'estimated LCP improvement', 'fasterfy' ) + '</small></div>' +
				'</div>' +
				'<p class="ff-muted ff-mt" style="font-size:12px">' + __( '* Estimates based on the bytes saved. To measure your real Core Web Vitals, use Google PageSpeed Insights.', 'fasterfy' ) + '</p>' +
			'</div>';

		animatePerf();
	}

	function perfDonut( ratio ) {
		var circ = 2 * Math.PI * 54;
		var off = circ - ( circ * ratio / 100 );
		return '<div class="ff-donut">' +
			'<svg width="150" height="150" viewBox="0 0 150 150">' +
				'<defs><linearGradient id="ffgrad" x1="0" y1="0" x2="1" y2="1">' +
					'<stop offset="0%" stop-color="#33ee33"/><stop offset="100%" stop-color="#18c93a"/>' +
				'</linearGradient></defs>' +
				'<circle class="ff-ring__track" cx="75" cy="75" r="54"/>' +
				'<circle class="ff-ring__bar" cx="75" cy="75" r="54" stroke-dasharray="' + circ + '" stroke-dashoffset="' + circ + '" data-doffset="' + off + '"/>' +
			'</svg>' +
			'<div class="ff-donut__label"><b>' + ratio + '%</b><span>' + __( 'optimized', 'fasterfy' ) + '</span></div>' +
		'</div>';
	}

	function perfTypeBars( byType ) {
		byType = byType || {};
		var names = { 'image/jpeg': 'JPEG', 'image/jpg': 'JPG', 'image/png': 'PNG', 'image/webp': 'WebP', 'image/avif': 'AVIF', 'image/svg+xml': 'SVG' };
		var keys = Object.keys( byType );
		if ( ! keys.length ) { return '<p class="ff-muted">' + __( 'No images yet.', 'fasterfy' ) + '</p>'; }
		var max = Math.max.apply( null, keys.map( function ( k ) { return byType[ k ]; } ).concat( [ 1 ] ) );
		return keys.map( function ( k ) {
			var w = Math.round( ( byType[ k ] / max ) * 100 );
			return '<div class="ff-pbar"><i>' + h( names[ k ] || k ) + '</i>' +
				'<div class="ff-pbar__track"><span data-grow="' + w + '%" style="width:0"></span></div>' +
				'<b>' + byType[ k ] + '</b></div>';
		} ).join( '' );
	}

	function animatePerf() {
		setTimeout( function () {
			var body = document.getElementById( 'ff-perf-body' );
			if ( ! body ) { return; }
			body.querySelectorAll( '[data-grow]' ).forEach( function ( el ) { el.style.width = el.getAttribute( 'data-grow' ); } );
			body.querySelectorAll( '[data-doffset]' ).forEach( function ( el ) { el.setAttribute( 'stroke-dashoffset', el.getAttribute( 'data-doffset' ) ); } );
		}, 80 );
	}

	/* ============================================================
	 * Vista: IA & SEO
	 * ============================================================ */
	function viewAI( view ) {
		var ai = State.settings.ai || {};
		var advanced = isAdvanced();
		var cells = [];

		cells.push( '<div class="ff-bento__12"><div class="ff-ai-note">🔎 ' + __( 'FasterFy sends the image to the AI provider you choose to write the text. Results may contain mistakes, so review them: they do not replace human judgment. FasterFy does not keep or reuse your images; how the provider uses them depends on its own terms. Remember to mention your AI provider in your privacy policy.', 'fasterfy' ) + '</div></div>' );

		cells.push( '<div class="ff-card ff-bento__7">' +
			cardHead( __( 'Vision model', 'fasterfy' ), {
				ico: '🧠',
				sub: __( 'The service that "sees" your images and writes the texts.', 'fasterfy' ),
				aside: '<span class="ff-pill ff-pill--' + ( aiOn() ? 'running' : 'idle' ) + '"><span class="ff-pill__dot"></span>' + ( aiOn() ? __( 'On', 'fasterfy' ) : __( 'Off', 'fasterfy' ) ) + '</span>'
			} ) +
			'<div class="ff-cardbody">' +
				( ai.included ? '<p class="ff-hint">' + ( ai.has_api_key
					? __( 'You are using your own key. Your plan includes the AI, so you do not need it.', 'fasterfy' ) + ' <button class="ff-easy__link" data-action="ai-clear-key">' + __( 'Remove my key and use the included AI', 'fasterfy' ) + '</button>'
					: __( 'The AI is included in your plan: you do not need to set up anything here. Add your own key only if you want to use another service.', 'fasterfy' ) ) + '</p>' : '' ) +
				( ai.included && ! ai.has_api_key ? '' : '<div class="ff-fields ff-fields--1">' +
					toggleField( 'ai.enabled', __( 'Turn on text generation', 'fasterfy' ), ai.enabled, __( 'Analyzes the image and writes alt text, titles and descriptions automatically.', 'fasterfy' ) ) +
				'</div>' ) +
				'<div class="ff-fields ff-mt-lg">' +
					field( 'ai.api_base', __( 'AI service address', 'fasterfy' ), textInput( 'ai.api_base', ai.api_base ), __( 'Address of the AI service that writes the texts. OpenAI: https://api.openai.com/v1. Google Gemini: https://generativelanguage.googleapis.com/v1beta/openai. It also works with OpenRouter, Groq and other OpenAI-compatible services.', 'fasterfy' ) ) +
					field( 'ai.api_key', ai.has_api_key ? __( 'API key (saved ✓)', 'fasterfy' ) : __( 'API key', 'fasterfy' ), passwordInput( 'ai.api_key', '', ai.has_api_key ? '•••••••• ' + __( '(leave empty to keep it)', 'fasterfy' ) : 'sk-…' ), __( 'Your private key from the provider. It is stored encrypted and never shown. Leave it empty to keep the current one.', 'fasterfy' ) ) +
					field( 'ai.vision_model', __( 'Model', 'fasterfy' ), textInput( 'ai.vision_model', ai.vision_model ), __( 'Name of the model that "sees" the image. E.g. gpt-6-luna (OpenAI) or gemini-3.8-flash (Google).', 'fasterfy' ) ) +
					field( 'ai.language', __( 'Text language', 'fasterfy' ), textInput( 'ai.language', ai.language ), __( 'Language the texts are written in. Codes: en (English), es (Spanish), fr (French), etc.', 'fasterfy' ) ) +
					extend( 'modelFields', '' ) +
					( advanced ? rangeField( 'ai.alt_max_length', __( 'Maximum alt text length', 'fasterfy' ), ai.alt_max_length, 20, 300, 5, __( 'Maximum number of characters in the alt text.', 'fasterfy' ) ) : '' ) +
				'</div>' +
			'</div>' +
		'</div>' );

		cells.push( '<div class="ff-card ff-bento__5">' +
			cardHead( __( 'What gets written', 'fasterfy' ), {
				ico: '🏷️',
				sub: __( 'Choose which fields the AI fills in for each image.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-fields ff-fields--1">' +
				toggleField( 'ai.generate_alt', __( 'Write alt text', 'fasterfy' ), ai.generate_alt, __( 'Adds the alt text to the image in WordPress.', 'fasterfy' ) ) +
				toggleField( 'ai.generate_title', __( 'Write title', 'fasterfy' ), ai.generate_title, __( 'Fills in the title based on what the image shows.', 'fasterfy' ) ) +
				toggleField( 'ai.generate_caption', __( 'Write caption', 'fasterfy' ), ai.generate_caption, __( 'Some themes and galleries show the caption to your visitors, below the image.', 'fasterfy' ) ) +
				toggleField( 'ai.hyphenate_title', __( 'Title with hyphens (SEO)', 'fasterfy' ), ai.hyphenate_title, __( 'Joins the words of the title with hyphens. E.g. Portrait-of-a-young-man.', 'fasterfy' ) ) +
				toggleField( 'ai.generate_description', __( 'Write description', 'fasterfy' ), ai.generate_description, __( 'Fills in the Description field of the image.', 'fasterfy' ) ) +
				extend( 'textFields', '' ) +
			'</div></div>' +
		'</div>' );

		cells = extend( 'textCards', cells );

		view.innerHTML = topbar( __( 'SEO & Texts', 'fasterfy' ), __( 'Writes alt text, titles and descriptions automatically from the image.', 'fasterfy' ),
			'<button class="ff-btn" data-action="ai-test">🔌 ' + __( 'Test connection', 'fasterfy' ) + '</button>' ) +
			'<div class="ff-bento">' + cells.join( '' ) + '</div>' +
			saveBar( LICENSE.pro ? __( 'Texts are written when you process the library or upload new images.', 'fasterfy' ) : __( 'Texts are written for the images you choose in the Library.', 'fasterfy' ) );
	}

	/* ============================================================
	 * Vista: Ajustes
	 * ============================================================ */
	function viewSettings( view ) {
		var c = State.settings.conversion || {};
		var t = State.settings.throttling || {};
		var a = State.settings.automation || {};
		var adv = State.settings.advanced || {};
		var advanced = isAdvanced();

		/* Cada bloque de ajustes es una celda del bento grid. Al ser hermanos
		 * directos del grid, las tarjetas de una misma fila comparten altura
		 * automáticamente (align-items: stretch), así que no vuelve a pasar que
		 * "Tu plan" quede más bajo que "Almacenamiento". */
		var cells = [];

		// Fila 1: cuenta y almacenamiento (se rellenan al llegar el resumen).
		cells.push( '<div class="ff-card ff-bento__4" id="ff-plan-card">' + planCardSkeleton() + '</div>' );
		cells.push( '<div class="ff-card ff-bento__8" id="ff-storage-card">' + storageCardSkeleton() + '</div>' );

		// Conversión y compresión.
		cells.push( '<div class="ff-card ff-bento__7">' +
			cardHead( __( 'Conversion and compression', 'fasterfy' ), {
				ico: '🗜️',
				sub: __( 'Choose which format your images are converted to and at what quality.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-fields">' +
				field( 'conversion.target_format', __( 'Target format (JPG/PNG)', 'fasterfy' ), selectInput( 'conversion.target_format', c.target_format, [ [ 'webp', 'WebP' ], [ 'avif', 'AVIF' ], [ 'auto', __( 'Automatic (best available)', 'fasterfy' ) ] ] ), __( 'Modern format your JPG and PNG files are converted to. AVIF compresses more than WebP; "Automatic" picks the best one your server supports.', 'fasterfy' ) ) +
				field( 'conversion.png_strategy', __( 'PNG strategy', 'fasterfy' ), selectInput( 'conversion.png_strategy', c.png_strategy, [ [ 'lossy', __( 'Lossy (quantization)', 'fasterfy' ) ], [ 'lossless', __( 'Lossless', 'fasterfy' ) ] ] ), __( 'How to compress PNG files that are not converted: "lossy" reduces the number of colors (lighter); "lossless" keeps them all.', 'fasterfy' ) ) +
				rangeField( 'conversion.webp_quality', __( 'WebP quality', 'fasterfy' ), c.webp_quality, 1, 100, 1, __( 'Lower value = lighter files. 75–82 is a good balance.', 'fasterfy' ) ) +
				rangeField( 'conversion.avif_quality', __( 'AVIF quality', 'fasterfy' ), c.avif_quality, 1, 100, 1, __( 'Lower value = much lighter files. For maximum savings, 30–40. Only raise it if you notice visible loss.', 'fasterfy' ) ) +
				( advanced ? rangeField( 'conversion.png_max_colors', __( 'PNG colors (lossy)', 'fasterfy' ), c.png_max_colors, 2, 256, 2, __( 'Maximum number of colors when compressing a PNG. Fewer colors = lighter file.', 'fasterfy' ) ) : '' ) +
				( advanced ? field( 'conversion.max_width', __( 'Maximum width in pixels', 'fasterfy' ), numberInput( 'conversion.max_width', c.max_width ), __( 'Shrinks images wider than this value. Ideal for huge phone photos. 0 = do not resize.', 'fasterfy' ) ) : '' ) +
			'</div>' +
			'<div class="ff-fields ff-fields--1 ff-mt-lg">' +
				toggleField( 'conversion.png_to_webp', __( 'Convert PNG to WebP/AVIF if it saves more', 'fasterfy' ), c.png_to_webp, __( 'Recommended: uses the target format you chose (both keep transparency). If it saves nothing, the PNG is compressed instead.', 'fasterfy' ) ) +
				toggleField( 'conversion.sanitize_svg', __( 'Sanitize SVG', 'fasterfy' ), c.sanitize_svg, __( 'Removes scripts and design metadata from SVG files.', 'fasterfy' ) ) +
				toggleField( 'conversion.strip_metadata', __( 'Remove EXIF metadata', 'fasterfy' ), c.strip_metadata, __( 'Removes embedded data such as camera model, GPS location and date. Makes files lighter and protects privacy.', 'fasterfy' ) ) +
			'</div></div>' +
		'</div>' );

		// Automatización.
		cells.push( '<div class="ff-card ff-bento__5">' +
			cardHead( __( 'Automation', 'fasterfy' ), {
				ico: '⚡',
				sub: __( 'What should happen automatically when you upload a new image.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-fields ff-fields--1">' +
				toggleField( 'automation.optimize_on_upload', __( 'Optimize on upload', 'fasterfy' ), a.optimize_on_upload, __( 'Compresses and converts every new image you upload to the library.', 'fasterfy' ) ) +
				extend( 'uploadFields', '' ) +
			'</div></div>' +
		'</div>' );

		// Ritmo y tarjetas añadidas.
		var extra = extend( 'settingsCards', [] );
		if ( advanced ) {
			cells.push( '<div class="ff-card ff-bento__' + ( extra.length ? '6' : '12' ) + '">' +
				cardHead( __( 'Pace', 'fasterfy' ), {
					ico: '🎚️',
					sub: __( 'Adjust the pace if your AI provider limits requests.', 'fasterfy' )
				} ) +
				'<div class="ff-cardbody"><div class="ff-fields ff-fields--1">' +
					rangeField( 'throttling.batch_size', __( 'Batch size', 'fasterfy' ), t.batch_size, 1, 100, 1, __( 'How many images are processed at a time. If your text provider limits you (free plan), lower this to 1–2.', 'fasterfy' ) ) +
					rangeField( 'throttling.cooldown_seconds', __( 'Pause between batches (seconds)', 'fasterfy' ), t.cooldown_seconds, 0, 300, 1, __( 'Seconds to wait between batches. Raise it if your text provider limits you often.', 'fasterfy' ) ) +
				'</div></div>' +
			'</div>' );
		}
		cells = cells.concat( extra );

		// Avanzado.
		cells.push( '<div class="ff-card ff-bento__' + ( advanced ? '6' : '7' ) + '">' +
			cardHead( __( 'Advanced', 'fasterfy' ), {
				ico: '🛠️',
				sub: __( 'Activity log, queue engine and uninstall.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-fields ff-fields--1">' +
				field( 'advanced.log_level', __( 'Log level', 'fasterfy' ), selectInput( 'advanced.log_level', adv.log_level, [ [ 'debug', __( 'Debug (everything)', 'fasterfy' ) ], [ 'info', __( 'Info (normal)', 'fasterfy' ) ], [ 'warning', __( 'Warning (warnings)', 'fasterfy' ) ], [ 'error', __( 'Error (failures only)', 'fasterfy' ) ] ] ), __( 'How much detail is kept in the Logs tab. "Info" is the usual choice; "Debug" is for troubleshooting; "Error" keeps failures only.', 'fasterfy' ) ) +
				toggleField( 'advanced.prefer_action_scheduler', __( 'Prefer Action Scheduler', 'fasterfy' ), adv.prefer_action_scheduler, __( 'If you have WooCommerce or Action Scheduler installed, use that queue engine (more reliable in the background).', 'fasterfy' ) ) +
				toggleField( 'advanced.delete_data_on_uninstall', __( 'Delete data on uninstall', 'fasterfy' ), adv.delete_data_on_uninstall, __( 'Deleting the plugin also deletes its settings and logs. Leave this off if you might reinstall it.', 'fasterfy' ) ) +
			'</div></div>' +
		'</div>' );

		// Copia de seguridad de la configuración.
		cells.push( '<div class="ff-card ff-bento__' + ( advanced ? '6' : '5' ) + '">' +
			cardHead( __( 'Settings backup', 'fasterfy' ), {
				ico: '💾',
				sub: __( 'Save your settings to a file or restore them on another site.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody"><div class="ff-backup">' +
				'<button class="ff-btn" data-action="export-settings">⬇ ' + __( 'Export', 'fasterfy' ) + '</button>' +
				'<label class="ff-btn" for="ff-import" style="cursor:pointer">⬆ ' + __( 'Import', 'fasterfy' ) + '</label>' +
				'<input type="file" id="ff-import" accept="application/json,.json" hidden>' +
				'<span class="ff-muted" style="font-size:var(--ff-fs-xs);flex:1 1 180px">' + __( 'For security, the API key is not included in the file.', 'fasterfy' ) + '</span>' +
			'</div></div>' +
		'</div>' );

		view.innerHTML = topbar( __( 'Settings', 'fasterfy' ), __( 'Set up optimization, automation and your plan.', 'fasterfy' ), '' ) +
			'<div class="ff-bento">' + cells.join( '' ) + '</div>' +
			saveBar( advanced ? __( 'Changes apply from the next run.', 'fasterfy' ) : __( 'Switch to the Advanced interface in the account menu to see more options.', 'fasterfy' ) );

		loadSummary().then( renderAccountCards );
	}

	/* ---- Tarjetas de cuenta dentro de Ajustes ---- */

	function planCardSkeleton() {
		return cardHead( __( 'Your plan', 'fasterfy' ), { ico: '👤', sub: __( 'Your FasterFy edition and interface.', 'fasterfy' ) } ) +
			'<div class="ff-cardbody"><div class="ff-empty" style="padding:24px 0"><span class="ff-spinner"></span></div></div>';
	}
	function storageCardSkeleton() {
		return cardHead( __( 'Storage', 'fasterfy' ), { ico: '💽', sub: __( 'Space saved and size of the backups.', 'fasterfy' ) } ) +
			'<div class="ff-cardbody"><div class="ff-empty" style="padding:24px 0"><span class="ff-spinner"></span></div></div>';
	}

	/** Rellena "Tu plan" y "Almacenamiento" con los datos del resumen. */
	function renderAccountCards() {
		var plan = document.getElementById( 'ff-plan-card' );
		var store = document.getElementById( 'ff-storage-card' );
		if ( ! plan || ! store || ! State.summary ) { return; }

		var advanced = isAdvanced();
		var licenseUrl = LICENSE.manage_url || LICENSE.upgrade_url;

		plan.innerHTML =
			cardHead( __( 'Your plan', 'fasterfy' ), {
				ico: '👤',
				sub: __( 'Your FasterFy edition and interface.', 'fasterfy' ),
				aside: '<span class="ff-modebadge ff-modebadge--' + ( LICENSE.pro ? 'pro">PRO' : 'lite">' + __( 'FREE', 'fasterfy' ) ) + '</span>'
			} ) +
			'<div class="ff-cardbody">' +
				'<div class="ff-kv">' +
					'<div class="ff-kv__row"><span>' + __( 'Edition', 'fasterfy' ) + '</span><b>' + editionName() + '</b></div>' +
					( LICENSE.plan ? '<div class="ff-kv__row"><span>' + __( 'Plan', 'fasterfy' ) + '</span><b>' + h( LICENSE.plan ) + '</b></div>' : '' ) +
					'<div class="ff-kv__row"><span>' + __( 'Interface', 'fasterfy' ) + '</span><b>' + ( advanced ? _x( 'Advanced', 'interface', 'fasterfy' ) : __( 'Simple', 'fasterfy' ) ) + '</b></div>' +
				'</div>' +
				'<p class="ff-hint ff-mt">' + ( LICENSE.upgrade_url
					? __( 'FasterFy Pro writes the texts of your whole library and of every new image, renames files for SEO, checks for sensitive content and lets you exclude folders.', 'fasterfy' )
					: __( 'There is no monthly limit in FasterFy: your AI provider bills the texts you write with your own key.', 'fasterfy' ) ) + '</p>' +
			'</div>' +
			'<div class="ff-cardfoot">' +
				( licenseUrl ? '<a class="ff-btn ff-btn--sm' + ( LICENSE.pro ? '' : ' ff-btn--primary' ) + '" href="' + attr( licenseUrl ) + '">' + ( LICENSE.pro ? __( 'Manage license', 'fasterfy' ) : __( 'Get FasterFy Pro', 'fasterfy' ) ) + '</a>' : '' ) +
				'<button class="ff-btn ff-btn--sm" data-action="mode" data-mode="' + ( advanced ? 'lite' : 'pro' ) + '">' + ( advanced ? __( 'Use the Simple interface', 'fasterfy' ) : __( 'Use the Advanced interface', 'fasterfy' ) ) + '</button>' +
				'<button class="ff-btn ff-btn--sm ff-btn--ghost" data-route="help">' + __( 'See help', 'fasterfy' ) + '</button>' +
			'</div>';

		var lib = State.summary.library || {};
		var saved = lib.total_saved || 0;
		var backups = State.summary.backups_size || 0;
		var net = saved - backups;

		store.innerHTML =
			cardHead( __( 'Storage', 'fasterfy' ), {
				ico: '💽',
				sub: __( 'Space saved on your server and size of the backups that let you restore.', 'fasterfy' )
			} ) +
			'<div class="ff-cardbody">' +
				'<div class="ff-metrics">' +
					'<div class="ff-metric"><b style="color:var(--ff-primary)">' + bytes( saved ) + '</b><small>' + __( 'saved by optimizing', 'fasterfy' ) + '</small></div>' +
					'<div class="ff-metric"><b>' + bytes( backups ) + '</b><small>' + __( 'used by backups', 'fasterfy' ) + '</small></div>' +
					'<div class="ff-metric"><b>' + bytes( Math.abs( net ) ) + '</b><small>' + ( net >= 0 ? __( 'less weight on disk', 'fasterfy' ) : __( 'more weight on disk', 'fasterfy' ) ) + '</small></div>' +
				'</div>' +
				'<div class="ff-kv ff-mt-lg">' +
					'<div class="ff-kv__row"><span>' + __( 'Optimized images', 'fasterfy' ) + '</span><b>' + sprintf( /* translators: 1: optimized images, 2: total images */ __( '%1$s of %2$s', 'fasterfy' ), lib.optimized || 0, lib.total || 0 ) + '</b></div>' +
					'<div class="ff-kv__row"><span>' + __( 'Backups', 'fasterfy' ) + '</span><b>' + __( 'Always on', 'fasterfy' ) + '</b></div>' +
				'</div>' +
			'</div>' +
			'<div class="ff-cardfoot">' +
				'<button class="ff-btn ff-btn--sm" data-route="media">' + __( 'Go to the library', 'fasterfy' ) + '</button>' +
				'<span class="ff-muted" style="font-size:var(--ff-fs-xs)">' + __( 'Backups are what make it possible to restore any image.', 'fasterfy' ) + '</span>' +
			'</div>';
	}

	/* ============================================================
	 * Vista: Ayuda
	 * ============================================================ */

	/**
	 * Ítem de acordeón. Usa <details>/<summary> nativos: el navegador calcula la
	 * altura, así que el bloque crece hacia abajo sin desplazar nada. Da igual
	 * si el usuario abre uno o todos: el layout no cambia de forma.
	 *
	 * @param {string} q Pregunta.
	 * @param {string} a Respuesta (HTML permitido y controlado por nosotros).
	 */
	function accItem( q, a ) {
		return '<details class="ff-acc__item">' +
			'<summary class="ff-acc__sum">' + h( q ) + '</summary>' +
			'<div class="ff-acc__body">' + a + '</div>' +
		'</details>';
	}

	function step( title, text ) {
		return '<div class="ff-step"><span class="ff-step__num"></span>' +
			'<div class="ff-step__text"><b>' + h( title ) + '</b><span>' + text + '</span></div></div>';
	}

	var FAQ = [
		[ __( 'What exactly does FasterFy do with my images?', 'fasterfy' ),
			'<p>' + __( 'It converts your JPG and PNG files to modern formats (<b>WebP</b> or <b>AVIF</b>), compresses the PNG files that are not worth converting and cleans up SVG files. It can also write the SEO texts with AI.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'Before touching any file it saves a copy of the original, so you can always go back.', 'fasterfy' ) + '</p>' ],
		[ __( 'Can my images lose quality?', 'fasterfy' ),
			'<p>' + __( 'With the default values the compression cannot be noticed. You can control it in <b>Settings → Conversion and compression</b>: lower quality values give lighter files.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'If you do not like a result, use <b>Restore</b> in the image details to get the original back.', 'fasterfy' ) + '</p>' ],
		[ __( 'What happens if I close the tab while it is optimizing?', 'fasterfy' ),
			'<p>' + __( 'Nothing: the work happens on the server and moves forward in batches in the background. You can close the tab, go to another part of WordPress or turn off your computer.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'When you come back to the panel you will see the updated progress in <b>Overview</b>.', 'fasterfy' ) + '</p>' ],
		[ __( 'How do I restore one image or the whole library?', 'fasterfy' ),
			'<p>' + __( 'For one image: open it in <b>Library</b> and click <b>Restore</b>. For all of them: use <b>Restore all</b> in the bulk actions.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'FasterFy always saves the original before changing an image.', 'fasterfy' ) + '</p>' ],
		[ __( 'Do I need an API key for the SEO texts?', 'fasterfy' ),
			'<p>' + __( 'If your plan includes the AI, no: it works from the first moment. Otherwise, yes. Texts are written by an AI provider with vision (OpenAI, Google Gemini, OpenRouter, Groq or another compatible one). Paste your key in <b>SEO &amp; Texts</b> and click <b>Test connection</b>.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'The key is stored <b>encrypted</b> in your database. It is never shown again and is not included when you export the settings.', 'fasterfy' ) + '</p>' ],
		[ __( 'Why does it pause or say it has "slowed down"?', 'fasterfy' ),
			'<p>' + __( 'Your AI provider is limiting requests (common on free plans). FasterFy detects it, waits as long as the provider asks and continues on its own.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'To see it less often, in the Advanced interface lower the <b>batch size</b> to 1–2 and raise the <b>pause between batches</b>.', 'fasterfy' ) + '</p>' ],
		[ __( 'What is the difference between the Simple and Advanced interfaces?', 'fasterfy' ),
			'<p>' + __( '<b>Simple</b> hides everything technical: one button optimizes the whole library. <b>Advanced</b> adds separate actions, more quality and pace settings, and the Logs tab.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'You can switch in the <b>account</b> menu, at the top right. It does not affect your images, only what you see.', 'fasterfy' ) + '</p>' ],
		[ __( 'Does FasterFy work with my theme and my other plugins?', 'fasterfy' ),
			'<p>' + __( 'Yes. It works on the WordPress media library and updates the links in the database, so your theme and page builders keep finding the images.', 'fasterfy' ) + '</p>' ],
		[ __( 'Are my images sent to an external service?', 'fasterfy' ),
			'<p>' + __( 'Only if you turn on text generation: the image is then sent to the AI provider you set up, so it can describe it. The optimization itself happens entirely on your server.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'Remember to mention your AI provider in your privacy policy.', 'fasterfy' ) + '</p>' ]
	];

	var TROUBLE = [
		[ __( 'Changes to the panel do not show up', 'fasterfy' ),
			'<p>' + __( 'It is almost always your browser cache or a cache plugin. Force a reload (<code>Ctrl+Shift+R</code> or <code>Cmd+Shift+R</code>) and clear the cache of your performance plugin.', 'fasterfy' ) + '</p>' ],
		[ __( 'AVIF or WebP show as not available', 'fasterfy' ),
			'<p>' + __( 'Your server does not support that format in Imagick/GD. Check it in <b>Overview → Server capabilities</b>.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'To fix it, set the target format to <b>Automatic</b> so FasterFy uses the best one available, or ask your hosting to update Imagick.', 'fasterfy' ) + '</p>' ],
		[ __( 'Processing is very slow', 'fasterfy' ),
			'<p>' + __( 'It is usually the AI provider\'s limit, not the optimization. Try running only <b>Optimize</b> (without texts) to check.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'If you have WooCommerce or Action Scheduler, turn on <b>Prefer Action Scheduler</b> in Settings: it is a more reliable queue engine.', 'fasterfy' ) + '</p>' ],
		[ __( 'Some images end up with an error', 'fasterfy' ),
			'<p>' + __( 'Open <b>Logs</b> (Advanced interface) to see the exact reason for each failure. Typical causes are damaged files, write permissions in <code>/uploads</code> or not enough PHP memory.', 'fasterfy' ) + '</p>' +
			'<p>' + __( 'If a SEO text failed, open the image in <b>Library</b> and click <b>Write SEO text</b> again.', 'fasterfy' ) + '</p>' ]
	];

	function viewHelp( view ) {
		var faq = extend( 'faq', FAQ ).map( function ( r ) { return accItem( r[ 0 ], r[ 1 ] ); } ).join( '' );
		var trouble = TROUBLE.map( function ( r ) { return accItem( r[ 0 ], r[ 1 ] ); } ).join( '' );

		view.innerHTML = topbar( __( 'Help', 'fasterfy' ), __( 'Get the most out of FasterFy, find answers and fix problems.', 'fasterfy' ), '' ) +
			'<div class="ff-bento">' +

				'<div class="ff-card ff-bento__5">' +
					cardHead( __( 'Getting started', 'fasterfy' ), {
						ico: '🚀',
						sub: __( 'Four steps to an optimized library.', 'fasterfy' )
					} ) +
					'<div class="ff-cardbody"><div class="ff-steps">' +
						step( __( 'Check the capabilities', 'fasterfy' ), __( 'In <b>Overview</b>, check that your server supports WebP or AVIF.', 'fasterfy' ) ) +
						step( __( 'Choose the format', 'fasterfy' ), __( 'In <b>Settings</b>, leave the target format on <b>Automatic</b> if you are not sure.', 'fasterfy' ) ) +
						step( __( 'Connect the AI (optional)', 'fasterfy' ), __( 'In <b>SEO &amp; Texts</b>, paste your API key and click <b>Test connection</b>.', 'fasterfy' ) ) +
						step( __( 'Start optimizing', 'fasterfy' ), __( 'Click <b>Optimize all</b>. You can close the tab: it continues in the background.', 'fasterfy' ) ) +
					'</div></div>' +
					'<div class="ff-cardfoot">' +
						'<button class="ff-btn ff-btn--sm ff-btn--primary" data-route="dashboard">' + __( 'Go to the overview', 'fasterfy' ) + '</button>' +
						'<button class="ff-btn ff-btn--sm" data-route="settings">' + __( 'Open settings', 'fasterfy' ) + '</button>' +
					'</div>' +
				'</div>' +

				'<div class="ff-card ff-bento__7">' +
					cardHead( __( 'Frequently asked questions', 'fasterfy' ), {
						ico: '💬',
						sub: __( 'The most common questions about optimization, backups and AI.', 'fasterfy' )
					} ) +
					'<div class="ff-cardbody"><div class="ff-acc ff-prose">' + faq + '</div></div>' +
				'</div>' +

				'<div class="ff-card ff-bento__7">' +
					cardHead( __( 'Troubleshooting', 'fasterfy' ), {
						ico: '🧭',
						sub: __( 'What to do when something does not go as expected.', 'fasterfy' )
					} ) +
					'<div class="ff-cardbody"><div class="ff-acc ff-prose">' + trouble + '</div></div>' +
				'</div>' +

				'<div class="ff-card ff-bento__5">' +
					cardHead( __( 'Resources and support', 'fasterfy' ), {
						ico: '📚',
						sub: __( 'Documentation, system status and contact.', 'fasterfy' )
					} ) +
					'<div class="ff-cardbody"><div class="ff-linklist">' +
						'<a class="ff-linkcard" href="https://fasterfy.app" target="_blank" rel="noopener">' +
							'<span class="ff-linkcard__ico">🌐</span><span><b>' + __( 'Website', 'fasterfy' ) + ' ↗</b><span>' + __( 'Documentation and news', 'fasterfy' ) + '</span></span></a>' +
						'<button class="ff-linkcard" data-route="performance">' +
							'<span class="ff-linkcard__ico">📈</span><span><b>' + __( 'See your impact', 'fasterfy' ) + '</b><span>' + __( 'Savings and Core Web Vitals', 'fasterfy' ) + '</span></span></button>' +
						( isAdvanced()
							? '<button class="ff-linkcard" data-route="logs"><span class="ff-linkcard__ico">📋</span><span><b>' + __( 'Logs', 'fasterfy' ) + '</b><span>' + __( 'Record of errors and processes', 'fasterfy' ) + '</span></span></button>'
							: '<button class="ff-linkcard" data-action="account-toggle"><span class="ff-linkcard__ico">🔓</span><span><b>' + __( 'Use the Advanced interface', 'fasterfy' ) + '</b><span>' + __( 'Logs and advanced settings', 'fasterfy' ) + '</span></span></button>' ) +
						'<button class="ff-linkcard" data-action="export-settings">' +
							'<span class="ff-linkcard__ico">💾</span><span><b>' + __( 'Export settings', 'fasterfy' ) + '</b><span>' + __( 'Useful before asking for support', 'fasterfy' ) + '</span></span></button>' +
					'</div>' +
					'<p class="ff-hint ff-mt-lg">' + sprintf( /* translators: 1: plugin version, 2: queue engine name */ __( 'Installed version: <b>%1$s</b> · Queue engine: <b>%2$s</b>', 'fasterfy' ), h( DATA.version || '—' ), h( State.caps.queue_engine || '—' ) ) + '</p>' +
					'</div>' +
				'</div>' +

			'</div>';
	}

	/* ============================================================
	 * Vista: Logs
	 * ============================================================ */
	function viewLogs( view ) {
		view.innerHTML = topbar( __( 'Logs', 'fasterfy' ), __( 'A record of processing, AI and errors.', 'fasterfy' ),
			'<button class="ff-btn ff-btn--danger" data-action="clear-logs">🗑 ' + __( 'Clear logs', 'fasterfy' ) + '</button>' ) +
			'<div class="ff-card ff-card--pad-lg">' +
				cardHead( __( 'Recent activity', 'fasterfy' ), {
					ico: '📋',
					sub: __( 'Newest first. You can change the level of detail in Settings → Advanced.', 'fasterfy' )
				} ) +
				'<div class="ff-cardbody" id="ff-logs-body"></div>' +
			'</div>';
		loadLogs();
	}

	function renderLogs() {
		var el = document.getElementById( 'ff-logs-body' );
		if ( ! el ) { return; }
		if ( State.logs.loading ) {
			el.innerHTML = '<div class="ff-empty"><span class="ff-spinner"></span> ' + __( 'Loading…', 'fasterfy' ) + '</div>';
			return;
		}
		if ( ! State.logs.items.length ) {
			el.innerHTML = '<div class="ff-empty">' + __( 'No logs yet.', 'fasterfy' ) + '</div>';
			return;
		}
		// Cada entrada usa clases semánticas por columna. En escritorio se pinta
		// como una rejilla de 4 columnas; en móvil el CSS la apila y reordena sin
		// scroll horizontal (antes las columnas fijas rompían el layout).
		var rows = State.logs.items.map( function ( r ) {
			return '<div class="ff-log__row">' +
				'<span class="ff-log__time">' + h( r.created_at ) + '</span>' +
				'<span class="ff-log__lvl ' + h( r.level ) + '">' + h( r.level ) + '</span>' +
				'<span class="ff-log__ctx">' + h( r.context ) + ( r.attachment_id ? ' #' + r.attachment_id : '' ) + '</span>' +
				'<span class="ff-log__msg">' + h( r.message ) + '</span>' +
			'</div>';
		} ).join( '' );

		var head = '<div class="ff-log__row ff-log__head">' +
			'<span>' + __( 'Date (UTC)', 'fasterfy' ) + '</span><span>' + __( 'Level', 'fasterfy' ) + '</span><span>' + __( 'Context', 'fasterfy' ) + '</span><span>' + __( 'Message', 'fasterfy' ) + '</span></div>';

		var pages = Math.ceil( State.logs.total / 50 );
		el.innerHTML = '<div class="ff-logs">' + head + rows + '</div>' +
			pagination( State.logs.page, pages, 'logs-page' );
	}

	/* ============================================================
	 * Campos de formulario (helpers)
	 * ============================================================ */
	/**
	 * Campo de formulario. La explicación se muestra siempre como texto de
	 * apoyo bajo el control (antes se duplicaba en un tooltip "i" redundante).
	 */
	function field( key, label, input, hint ) {
		return '<div class="ff-field"><label>' + h( label ) + '</label>' + input +
			( hint ? '<div class="ff-hint">' + h( hint ) + '</div>' : '' ) + '</div>';
	}
	function textInput( key, val ) {
		return '<input type="text" class="ff-input" data-setting="' + key + '" value="' + h( val || '' ) + '">';
	}
	function passwordInput( key, val, ph ) {
		return '<input type="password" class="ff-input" data-setting="' + key + '" value="' + h( val || '' ) + '" placeholder="' + h( ph || '' ) + '" autocomplete="new-password">';
	}
	function numberInput( key, val ) {
		return '<input type="number" class="ff-input" data-setting="' + key + '" value="' + h( val != null ? val : 0 ) + '">';
	}
	function textareaInput( key, val ) {
		return '<textarea class="ff-input" rows="3" data-setting="' + key + '" data-type="lines">' + h( val || '' ) + '</textarea>';
	}
	function selectInput( key, val, options ) {
		var opts = options.map( function ( o ) {
			return '<option value="' + o[ 0 ] + '"' + ( String( val ) === o[ 0 ] ? ' selected' : '' ) + '>' + h( o[ 1 ] ) + '</option>';
		} ).join( '' );
		return '<select class="ff-select" data-setting="' + key + '">' + opts + '</select>';
	}
	function rangeField( key, label, val, min, max, step, hint ) {
		return '<div class="ff-field">' +
			'<label class="ff-rangelabel"><span>' + h( label ) + '</span>' +
				'<b data-rangeval="' + key + '">' + ( val != null ? val : '' ) + '</b></label>' +
			'<input type="range" class="ff-range" data-setting="' + key + '" data-type="number" min="' + min + '" max="' + max + '" step="' + step + '" value="' + ( val != null ? val : min ) + '">' +
			( hint ? '<div class="ff-hint">' + h( hint ) + '</div>' : '' ) + '</div>';
	}
	function toggleField( key, label, checked, hint ) {
		return '<div class="ff-field"><label class="ff-toggle">' +
			'<input type="checkbox" data-setting="' + key + '" data-type="bool"' + ( checked ? ' checked' : '' ) + '>' +
			'<span class="ff-toggle__track"></span><span>' + h( label ) + '</span></label>' +
			( hint ? '<div class="ff-hint">' + h( hint ) + '</div>' : '' ) + '</div>';
	}

	/* ============================================================
	 * Recolección y guardado de ajustes
	 * ============================================================ */
	function collectSettings() {
		var out = {};
		document.querySelectorAll( '[data-setting]' ).forEach( function ( el ) {
			var key = el.getAttribute( 'data-setting' );
			var type = el.getAttribute( 'data-type' );
			var val;
			if ( type === 'bool' ) { val = el.checked; }
			else if ( type === 'number' ) { val = parseFloat( el.value ); }
			else if ( type === 'lines' ) { val = el.value.split( '\n' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ); }
			else { val = el.value; }

			// API key vacía => no la enviamos (se conserva la existente).
			if ( key === 'ai.api_key' && val === '' ) { return; }
			// IDs excluidos como array.
			if ( key === 'exclusions.attachment_ids' && typeof val === 'string' ) {
				val = val.split( ',' ).map( function ( s ) { return parseInt( s, 10 ); } ).filter( function ( n ) { return ! isNaN( n ); } );
			}
			setDeep( out, key, val );
		} );
		return out;
	}
	function setDeep( obj, path, val ) {
		var parts = path.split( '.' );
		var cur = obj;
		for ( var i = 0; i < parts.length - 1; i++ ) {
			cur[ parts[ i ] ] = cur[ parts[ i ] ] || {};
			cur = cur[ parts[ i ] ];
		}
		cur[ parts[ parts.length - 1 ] ] = val;
	}

	function saveSettings() {
		var payload = collectSettings();
		Api.post( '/settings', { settings: payload } ).then( function ( res ) {
			State.settings = res.settings;
			toast( __( 'Settings saved.', 'fasterfy' ), 'success' );
		} ).catch( function ( e ) { toast( sprintf( /* translators: %s: error message */ __( 'Could not save: %s', 'fasterfy' ), e.message ), 'error' ); } );
	}

	/** Exporta la configuración actual (sin secretos) a un archivo JSON. */
	function exportSettings() {
		try {
			var copy = JSON.parse( JSON.stringify( State.settings || {} ) );
			if ( copy.ai ) { delete copy.ai.api_key; delete copy.ai.has_api_key; }
			copy._fasterfy_export = { version: DATA.version || '', date: new Date().toISOString() };
			var blob = new Blob( [ JSON.stringify( copy, null, 2 ) ], { type: 'application/json' } );
			var url = URL.createObjectURL( blob );
			var a = document.createElement( 'a' );
			a.href = url;
			a.download = 'fasterfy-config.json';
			document.body.appendChild( a );
			a.click();
			a.remove();
			URL.revokeObjectURL( url );
			toast( __( 'Settings exported.', 'fasterfy' ), 'success' );
		} catch ( e ) {
			toast( sprintf( /* translators: %s: error message */ __( 'Could not export: %s', 'fasterfy' ), e.message ), 'error' );
		}
	}

	/** Importa una configuración desde un archivo JSON y la aplica. */
	function importSettings( file ) {
		var reader = new FileReader();
		reader.onload = function () {
			var obj;
			try {
				obj = JSON.parse( String( reader.result ) );
			} catch ( e ) {
				toast( __( 'The file is not valid JSON.', 'fasterfy' ), 'error' );
				return;
			}
			if ( ! obj || 'object' !== typeof obj ) {
				toast( __( 'The file does not contain valid settings.', 'fasterfy' ), 'error' );
				return;
			}
			if ( ! window.confirm( __( 'Import these settings? Your current settings will be replaced. The API key is kept.', 'fasterfy' ) ) ) {
				return;
			}
			delete obj._fasterfy_export;
			if ( obj.ai ) { delete obj.ai.api_key; delete obj.ai.has_api_key; } // No tocar la clave.
			Api.post( '/settings', { settings: obj } ).then( function ( res ) {
				State.settings = res.settings;
				toast( __( 'Settings imported and applied.', 'fasterfy' ), 'success' );
				renderRoute();
			} ).catch( function ( e ) { toast( sprintf( /* translators: %s: error message */ __( 'Could not import: %s', 'fasterfy' ), e.message ), 'error' ); } );
		};
		reader.readAsText( file );
	}

	/** Eventos "change" (input de archivo para importar configuración). */
	function onChange( e ) {
		if ( 'ff-import' === e.target.id ) {
			var file = e.target.files && e.target.files[ 0 ];
			if ( file ) { importSettings( file ); }
			e.target.value = '';
		}
	}

	/* ============================================================
	 * Cargadores de datos
	 * ============================================================ */
	function loadSummary() {
		return Api.get( '/summary' ).then( function ( res ) {
			State.summary = res;
			State.queue = res.queue;
			return res;
		} ).catch( function ( e ) { toast( e.message, 'error' ); } );
	}
	function loadMedia() {
		State.media.loading = true;
		renderMediaTable();
		return Api.get( '/media?status=' + State.media.status + '&page=' + State.media.page + '&per_page=24&orderby=' + encodeURIComponent( State.media.orderby ) + '&search=' + encodeURIComponent( State.media.search ) + '&date=' + encodeURIComponent( State.media.date ) )
			.then( function ( res ) {
				State.media.items = res.items;
				State.media.total = res.total;
				State.media.loading = false;
				renderMediaTable();
			} ).catch( function ( e ) { State.media.loading = false; toast( e.message, 'error' ); renderMediaTable(); } );
	}
	function loadLogs() {
		State.logs.loading = true;
		renderLogs();
		return Api.get( '/logs?page=' + State.logs.page + '&per_page=50' ).then( function ( res ) {
			State.logs.items = res.items;
			State.logs.total = res.total;
			State.logs.loading = false;
			renderLogs();
		} ).catch( function ( e ) { State.logs.loading = false; toast( e.message, 'error' ); renderLogs(); } );
	}

	/* ============================================================
	 * Polling de la cola
	 * ============================================================ */
	function startDriving() {
		if ( State.driving ) { return; }
		State.driving = true;
		State.driveErrors = 0;
		driveTick();
	}
	function stopDriving() {
		State.driving = false;
		stopThrottleCountdown();
	}

	/* Cuenta regresiva visible mientras se espera por el rate-limit del proveedor. */
	function startThrottleCountdown( seconds ) {
		stopThrottleCountdown();
		State.throttleLeft = seconds;
		State.throttleTimer = setInterval( function () {
			State.throttleLeft = Math.max( 0, ( State.throttleLeft || 0 ) - 1 );
			var el = document.getElementById( 'ff-throttle' );
			if ( el ) { el.textContent = State.throttleLeft + 's'; }
			if ( State.throttleLeft <= 0 ) { stopThrottleCountdown(); }
		}, 1000 );
	}
	function stopThrottleCountdown() {
		if ( State.throttleTimer ) { clearInterval( State.throttleTimer ); State.throttleTimer = null; }
	}
	function driveTick() {
		if ( ! State.driving ) { return; }
		Api.post( '/queue/run' ).then( function ( res ) {
			State.driveErrors = 0;
			State.queue = res.queue;
			if ( State.summary ) { State.summary.library = res.library; State.summary.queue = res.queue; }
			updateQueueViews();
			if ( 'running' === res.queue.status ) {
				// Si el proveedor de IA pidió esperar (rate-limit), respetamos ese
				// tiempo antes del próximo lote. La cola se auto-regula y termina sola.
				var retry = parseInt( res.queue.retry_after, 10 ) || 0;
				if ( retry > 0 ) {
					var wait = Math.min( 60, retry );
					if ( ! State.throttleNotified && 'easy' !== State.route ) {
						State.throttleNotified = true;
						toast( __( 'Slowed down to your AI provider\'s limit. It continues on its own…', 'fasterfy' ), 'info' );
					}
					startThrottleCountdown( wait );
					setTimeout( driveTick, wait * 1000 );
				} else {
					State.throttleNotified = false;
					stopThrottleCountdown();
					setTimeout( driveTick, 500 );
				}
			} else {
				stopDriving();
				if ( 'easy' === State.route ) {
					// El resultado se ve en la propia pantalla.
					var follow = Easy.next && 'completed' === res.queue.status;
					Easy.next = false;
					loadSummary().then( refreshEasy ).then( function () { if ( follow ) { easyWriteAll(); } } );
					return;
				}
				if ( 'completed' === res.queue.status ) { closeProcessingModal(); toast( __( 'Processing completed', 'fasterfy' ) + ' 🎉', 'success' ); }
				if ( 'paused' === res.queue.status && res.queue.notice ) { closeProcessingModal(); toast( res.queue.notice, 'error' ); }
				if ( 'media' === State.route ) { loadMedia(); }
				if ( 'dashboard' === State.route ) { loadSummary().then( renderDashboardBody ); }
			}
		} ).catch( function ( e ) {
			State.driveErrors = ( State.driveErrors || 0 ) + 1;
			if ( State.driveErrors > 3 ) {
				stopDriving();
				toast( sprintf( /* translators: %s: error message */ __( 'Processing stopped after repeated errors: %s', 'fasterfy' ), e.message ), 'error' );
			} else {
				setTimeout( driveTick, 2500 );
			}
		} );
	}

	/* ============================================================
	 * Acciones (event delegation)
	 * ============================================================ */
	/**
	 * Ejecuta una petición por cada id, en secuencia, con aviso de progreso.
	 * `delay` (ms) añade una pausa entre peticiones para no saturar el proveedor
	 * de IA (rate limits en planes gratuitos). Reintenta una vez tras un fallo.
	 */
	function runSequential( ids, makeReq, doneLabel, delay ) {
		delay = delay || 0;
		var total = ids.length;
		var ok = 0;
		var failed = 0;
		function next() {
			if ( ! ids.length ) {
				seqProgress( total, total, doneLabel ); // cierra el indicador.
				var msg = doneLabel + ': ' + ok + '/' + total + ' ✓';
				if ( failed ) { msg += ' · ' + sprintf( /* translators: %d: number of images */ _n( '%d failed; you can try it again', '%d failed; you can try them again', failed, 'fasterfy' ), failed ); }
				toast( msg, failed ? 'info' : 'success' );
				State.media.selected = [];
				loadMedia();
				return;
			}
			seqProgress( ok + failed, total, doneLabel );
			var id = ids.shift();
			makeReq( id )
				.then( function () { ok++; } )
				.catch( function () { failed++; } )
				.then( function () { delay > 0 ? setTimeout( next, delay ) : next(); } );
		}
		next();
	}

	/**
	 * Indicador flotante de progreso para acciones por selección. Muestra
	 * "n / total" con barra, de forma persistente hasta terminar.
	 */
	function seqProgress( done, total, label ) {
		var el = document.getElementById( 'ff-seqprog' );
		if ( done >= total ) { if ( el ) { el.remove(); } return; }
		// Se ubica dentro de la misma pila de notificaciones (arriba-derecha) para
		// mantener consistencia visual con los toasts.
		var wrap = document.querySelector( '.ff-toasts' );
		if ( ! wrap ) {
			wrap = document.createElement( 'div' );
			wrap.className = 'ff-toasts';
			document.body.appendChild( wrap );
		}
		if ( ! el ) {
			el = document.createElement( 'div' );
			el.id = 'ff-seqprog';
			el.className = 'ff-seqprog';
			wrap.insertBefore( el, wrap.firstChild );
		}
		var p = total > 0 ? Math.round( ( done / total ) * 100 ) : 0;
		el.innerHTML =
			'<div class="ff-seqprog__head"><span class="ff-spinner"></span><span>' + h( label || __( 'Running', 'fasterfy' ) ) + '</span><b>' + done + ' / ' + total + '</b></div>' +
			'<div class="ff-seqprog__bar"><span style="width:' + p + '%"></span></div>';
	}

	/** Cierra los desplegables del appbar (cuenta y notificaciones). */
	function closeMenus() {
		if ( State.notifOpen ) { State.notifOpen = false; renderNotifPanel(); }
		if ( State.accountOpen ) {
			State.accountOpen = false;
			renderAccountMenu();
			var chip = document.querySelector( '.ff-account' );
			if ( chip ) { chip.classList.remove( 'is-open' ); }
		}
	}

	function onClick( e ) {
		var nav = e.target.closest( '[data-route]' );
		if ( nav ) {
			State.route = nav.getAttribute( 'data-route' );
			localStorage.setItem( 'fasterfy_home', 'easy' === State.route ? 'easy' : 'panel' );
			State.notifOpen = false;
			State.accountOpen = false;
			renderShell();
			window.scrollTo( 0, 0 );
			return;
		}

		var actionEl = e.target.closest( '[data-action]' );
		var _act = actionEl ? actionEl.getAttribute( 'data-action' ) : '';

		// Clic fuera de un desplegable abierto => se cierra.
		if ( State.notifOpen && ! e.target.closest( '#ff-notifpanel' ) && 'notif-toggle' !== _act ) {
			State.notifOpen = false;
			renderNotifPanel();
		}
		if ( State.accountOpen && ! e.target.closest( '#ff-accountmenu' ) && 'account-toggle' !== _act ) {
			State.accountOpen = false;
			renderAccountMenu();
			var openChip = document.querySelector( '.ff-account' );
			if ( openChip ) { openChip.classList.remove( 'is-open' ); }
		}

		if ( ! actionEl ) { return; }
		var action = _act;

		switch ( action ) {
			case 'account-toggle':
				State.accountOpen = ! State.accountOpen;
				State.notifOpen = false;
				renderNotifPanel();
				renderAccountMenu();
				var chipEl = document.querySelector( '.ff-account' );
				if ( chipEl ) { chipEl.classList.toggle( 'is-open', State.accountOpen ); }
				break;
			case 'mode':
				var modeBtn = e.target.closest( '[data-mode]' );
				if ( modeBtn ) {
					State.settings.mode = modeBtn.getAttribute( 'data-mode' );
					Api.post( '/settings', { settings: { mode: State.settings.mode } } ).then( function ( r ) { State.settings = r.settings; } );
					renderShell();
				}
				break;
			case 'theme':
				State.theme = State.theme === 'dark' ? 'light' : 'dark';
				localStorage.setItem( 'fasterfy_theme', State.theme );
				renderShell();
				break;
			case 'notif-toggle':
				State.notifOpen = ! State.notifOpen;
				if ( State.notifOpen ) {
					State.notifUnread = 0;
					refreshBellBadge();
					State.accountOpen = false;
					renderAccountMenu();
					var chipN = document.querySelector( '.ff-account' );
					if ( chipN ) { chipN.classList.remove( 'is-open' ); }
				}
				renderNotifPanel();
				break;
			case 'notif-clear':
				State.notifications = [];
				State.notifUnread = 0;
				refreshBellBadge();
				renderNotifPanel();
				break;
			case 'start-queue':
				var mode = actionEl.getAttribute( 'data-mode' ) || 'optimize';
				if ( 'rollback' === mode && ! window.confirm( __( 'Restore the WHOLE library to the original images? This undoes the optimization of every image that has a backup.', 'fasterfy' ) ) ) {
					break;
				}
				startQueue( mode );
				break;
			case 'pause-queue':
				Api.post( '/queue/pause' ).then( function ( res ) { State.queue = res.queue; stopDriving(); updateQueueViews(); toast( __( 'Queue paused.', 'fasterfy' ), 'info' ); } );
				break;
			case 'resume-queue':
				Api.post( '/queue/resume' ).then( function ( res ) { State.queue = res.queue; startDriving(); updateQueueViews(); if ( 'easy' !== State.route ) { toast( __( 'Queue resumed.', 'fasterfy' ), 'success' ); } } );
				break;
			case 'cancel-queue':
				Api.post( '/queue/cancel' ).then( function ( res ) { 
					State.queue = res.queue;
					Easy.next = false;
					stopDriving();
					updateQueueViews();
					if ( 'easy' === State.route ) { loadSummary().then( refreshEasy ); } else { toast( __( 'Queue stopped.', 'fasterfy' ), 'info' ); }
				} );
				break;
			case 'media-tab':
				var statusBtn = e.target.closest( '[data-status]' );
				if ( statusBtn ) { State.media.status = statusBtn.getAttribute( 'data-status' ); State.media.page = 1; renderRoute(); }
				break;
			case 'media-view':
				var viewBtn = e.target.closest( '[data-view]' );
				if ( viewBtn ) {
					State.media.view = viewBtn.getAttribute( 'data-view' );
					try { localStorage.setItem( 'fasterfy_media_view', State.media.view ); } catch ( err ) {}
					renderRoute();
				}
				break;
			case 'media-page':
				State.media.page = parseInt( actionEl.getAttribute( 'data-page' ), 10 ); loadMedia();
				break;
			case 'logs-page':
				State.logs.page = parseInt( actionEl.getAttribute( 'data-page' ), 10 ); loadLogs();
				break;
			case 'optimize-one':
				itemAction( actionEl, function ( id ) { return Api.post( '/optimize', { id: id, mode: 'optimize' } ); }, __( 'Image optimized', 'fasterfy' ) );
				break;
			case 'ai-one':
				itemAction( actionEl, writeTexts, __( 'SEO text written', 'fasterfy' ) );
				break;
			case 'rollback-one':
				itemAction( actionEl, function ( id ) { return Api.post( '/rollback', { id: id } ); }, __( 'Original restored', 'fasterfy' ) );
				break;
			case 'card-select':
				var pickId = +actionEl.getAttribute( 'data-id' );
				var pickIdx = State.media.selected.indexOf( pickId );
				if ( pickIdx >= 0 ) { State.media.selected.splice( pickIdx, 1 ); }
				else { State.media.selected.push( pickId ); }
				renderMediaTable();
				break;
			case 'card-detail':
				openDetail( +actionEl.getAttribute( 'data-id' ) );
				break;
			case 'select':
				var cb = e.target.closest( '[data-action="select"]' );
				if ( cb ) {
					var sid = +cb.getAttribute( 'data-id' );
					var idx = State.media.selected.indexOf( sid );
					if ( cb.checked && idx < 0 ) { State.media.selected.push( sid ); }
					else if ( ! cb.checked && idx >= 0 ) { State.media.selected.splice( idx, 1 ); }
					renderMediaTable();
				}
				break;
			case 'sel-clear':
				State.media.selected = [];
				renderMediaTable();
				break;
			case 'detail':
				openDetail( +actionEl.getAttribute( 'data-id' ) );
				break;
			case 'detail-close':
				closeDetail();
				break;
			case 'proc-close':
				closeProcessingModal();
				break;
			case 'detail-prev':
				detailNav( -1 );
				break;
			case 'detail-next':
				detailNav( 1 );
				break;
			case 'hero-dot':
				heroGo( parseInt( actionEl.getAttribute( 'data-i' ), 10 ) );
				if ( State.heroTimer ) { clearInterval( State.heroTimer ); startHero(); }
				break;
			case 'select-all':
				if ( allPageSelected() ) {
					var pidsOff = State.media.items.map( function ( it ) { return it.id; } );
					State.media.selected = State.media.selected.filter( function ( id ) { return pidsOff.indexOf( id ) < 0; } );
				} else {
					State.media.items.forEach( function ( it ) { if ( State.media.selected.indexOf( it.id ) < 0 ) { State.media.selected.push( it.id ); } } );
				}
				renderMediaTable();
				break;
			case 'sel-optimize':
				runSequential( State.media.selected.slice(), function ( id ) { return Api.post( '/optimize', { id: id, mode: 'optimize' } ); }, __( 'Images optimized', 'fasterfy' ) );
				break;
			case 'sel-ai':
				// Pausa de 1.2 s entre imágenes para respetar rate limits de IA.
				runSequential( State.media.selected.slice(), writeTexts, __( 'Texts written', 'fasterfy' ), 1200 );
				break;
			case 'sel-rollback':
				runSequential( State.media.selected.slice(), function ( id ) { return Api.post( '/rollback', { id: id } ); }, __( 'Images restored', 'fasterfy' ) );
				break;
			case 'save-settings':
				saveSettings();
				break;
			case 'export-settings':
				exportSettings();
				break;
			case 'clear-logs':
				Api.del( '/logs' ).then( function () { State.logs.page = 1; loadLogs(); toast( __( 'Logs cleared.', 'fasterfy' ), 'success' ); } );
				break;
			case 'ai-clear-key':
				Api.post( '/settings', { settings: { ai: { api_key: null } } } ).then( function ( r ) { State.settings = r.settings; renderRoute(); } ).catch( function ( er ) { toast( er.message, 'error' ); } );
				break;
			case 'ai-test':
				actionEl.innerHTML = '<span class="ff-spinner"></span> ' + __( 'Testing…', 'fasterfy' );
				Api.post( '/ai/test' ).then( function ( res ) {
					actionEl.innerHTML = '🔌 ' + __( 'Test connection', 'fasterfy' );
					toast( res.health.message, res.health.ok ? 'success' : 'error' );
				} ).catch( function ( er ) { actionEl.innerHTML = '🔌 ' + __( 'Test connection', 'fasterfy' ); toast( er.message, 'error' ); } );
				break;
			case 'easy-optimize':
			case 'easy-texts':
			case 'easy-retry':
			case 'easy-connect':
			case 'easy-key':
			case 'easy-pick':
				easyAction( action, actionEl );
				break;
			default:
				// Acciones añadidas por otros scripts.
				window.wp.hooks.doAction( 'fasterfy.action', action, UI );
		}
	}

	/** Lanza un trabajo sobre toda la biblioteca. */
	function startQueue( mode ) {
		return Api.post( '/queue/start', { mode: mode } ).then( function ( res ) {
			State.queue = res.queue;
			State.driveErrors = 0;
			if ( 'rollback' !== mode && 'easy' !== State.route ) { showProcessingModal( mode ); }
			updateQueueViews();
			startDriving();
		} ).catch( function ( e ) {
			toast( e.message, 'error' );
			if ( 'easy' === State.route ) { loadSummary().then( refreshEasy ); }
		} );
	}

	/**
	 * Escribe los textos de una imagen. Si el servicio de IA está saturado, espera
	 * lo que pide y lo intenta hasta tres veces.
	 */
	function writeTexts( id, attempt ) {
		return Api.post( '/ai/item', { id: id } ).catch( function ( e ) {
			attempt = attempt || 1;
			if ( ! e.retryAfter || attempt >= 3 ) { throw e; }
			if ( 1 === attempt ) { toast( __( 'The AI service is busy. Trying again…', 'fasterfy' ), 'info' ); }
			return new Promise( function ( resolve ) {
				setTimeout( resolve, Math.min( 20, Math.max( 5, e.retryAfter ) ) * 1000 );
			} ).then( function () { return writeTexts( id, attempt + 1 ); } );
		} );
	}

	/** Ejecuta una petición sobre la imagen del botón pulsado. */
	function itemAction( btn, request, okMsg ) {
		var original = btn.innerHTML;
		btn.innerHTML = '<span class="ff-spinner"></span>';
		btn.disabled = true;
		var id = +btn.getAttribute( 'data-id' );
		var detailOpen = !! document.getElementById( 'ff-detail' );
		request( id ).then( function () {
			toast( okMsg, 'success' );
			if ( 'easy' === State.route ) { loadSummary().then( refreshEasy ); }
			if ( 'media' === State.route ) { loadMedia(); }
			// Si la ficha de detalle está abierta, la recargamos para mostrar los
			// textos/estado nuevos y, de paso, liberar el botón (se re-renderiza).
			if ( detailOpen ) {
				openDetail( id );
			} else {
				btn.innerHTML = original;
				btn.disabled = false;
			}
		} ).catch( function ( e ) {
			btn.innerHTML = original; btn.disabled = false;
			toast( e.message, 'error' );
		} );
	}

	function onInput( e ) {
		var el = e.target;
		if ( el.classList.contains( 'ff-range' ) ) {
			var key = el.getAttribute( 'data-setting' );
			var label = document.querySelector( '[data-rangeval="' + key + '"]' );
			if ( label ) { label.textContent = el.value; }
		}
		if ( 'ff-search' === el.id ) {
			clearTimeout( State._searchTimer );
			State._searchTimer = setTimeout( function () {
				State.media.search = el.value.trim();
				State.media.page = 1;
				loadMedia();
			}, 450 );
		}
		if ( 'ff-orderby' === el.id ) {
			State.media.orderby = el.value;
			State.media.page = 1;
			loadMedia();
		}
		if ( 'ff-datefilter' === el.id ) {
			State.media.date = el.value;
			State.media.page = 1;
			loadMedia();
		}
	}

	/** Utilidades que reciben los scripts que amplían el panel. */
	var UI = {
		State: State,
		Api: Api,
		aiOn: aiOn,
		isAdvanced: isAdvanced,
		attr: attr,
		toast: toast,
		startQueue: startQueue,
		cardHead: cardHead,
		field: field,
		textInput: textInput,
		textareaInput: textareaInput,
		rangeField: rangeField,
		toggleField: toggleField
	};

	/* ============================================================
	 * Init
	 * ============================================================ */
	/** Atajos de teclado: flechas para navegar la ficha, Esc para cerrar. */
	function onKeydown( e ) {
		if ( ! document.getElementById( 'ff-detail' ) ) {
			// Sin ficha abierta, Esc cierra los desplegables del appbar.
			if ( 'Escape' === e.key ) { closeMenus(); }
			return;
		}
		if ( 'ArrowLeft' === e.key ) { e.preventDefault(); detailNav( -1 ); }
		else if ( 'ArrowRight' === e.key ) { e.preventDefault(); detailNav( 1 ); }
		else if ( 'Escape' === e.key ) { closeDetail(); }
	}

	function init() {
		var app = document.getElementById( 'fasterfy-app' );
		if ( ! app ) { return; }
		app.addEventListener( 'click', onClick );
		app.addEventListener( 'input', onInput );
		app.addEventListener( 'change', onChange );
		document.addEventListener( 'keydown', onKeydown );
		// Al volver a la pestaña, refresca el estado y reanuda el avance si la
		// cola sigue en marcha (los navegadores "congelan" los timers en pestañas
		// de fondo, así que retomamos al recuperar el foco).
		document.addEventListener( 'visibilitychange', function () {
			if ( document.hidden ) { return; }
			Api.get( '/queue/status' ).then( function ( res ) {
				State.queue = res.queue;
				if ( State.summary ) { State.summary.library = res.library; State.summary.queue = res.queue; }
				updateQueueViews();
				if ( 'running' === res.queue.status ) { startDriving(); }
			} ).catch( function () {} );
		} );
		renderShell();
		// Si hay una cola en marcha al cargar, arranca el polling.
		loadSummary().then( function ( res ) {
			if ( res && res.queue && res.queue.status === 'running' ) { startDriving(); }
			updateQueueViews();
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
