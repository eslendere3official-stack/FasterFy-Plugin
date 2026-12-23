/* =====================================================================
   FasterFy — Landing scripts (progressive enhancement)
   - Bilingual i18n (English base, Spanish secondary)
   - Language toggle
   - Hardened AJAX waitlist submit (client validation + honeypot)
   - Reveal-on-scroll + count-up (respect reduced motion)
   ===================================================================== */
(function () {
	'use strict';

	/* --------------------------- i18n --------------------------- */
	var I18N = {
		en: {
			'skip': 'Skip to the waitlist',
			'nav.features': 'Features',
			'nav.how': 'How it works',
			'nav.faq': 'FAQ',
			'nav.cta': 'Join waitlist',
			'hero.badge': 'Pre-launch · Founding access',
			'hero.title': 'Your WordPress images are quietly killing your speed and your SEO.',
			'hero.lead': 'Every heavy image slows your pages, buries you in Google and steals hours of manual work. FasterFy converts, compresses and writes SEO alt text across your whole library — automatically. Join the waitlist and be first in line when we launch.',
			'form.email.label': 'Work email',
			'form.email.placeholder': 'you@yourcompany.com',
			'form.submit': 'Reserve my spot',
			'form.consent': 'I agree to receive launch updates. No spam — unsubscribe anytime.',
			'form.note': 'Founding members get a special launch price, before we open to everyone.',
			'hero.scarcity': 'Founding pricing ends when we launch — join before then.',
			'hero.trust.1': 'No credit card',
			'hero.trust.2': 'Non-destructive · 1-click rollback',
			'hero.trust.3': 'Built for WordPress',
			'float.saved': 'Time saved (example)',
			'hero.card.live': 'Example',
			'hero.card.stat1': 'Weight reduction',
			'hero.card.stat2': 'Images optimized',
			'hero.card.stat3': '+ AVIF output',
			'hero.card.stat4': 'Alt text coverage',
			'hero.card.stat5': 'Originals lost',
			'strip.1': 'WebP & AVIF',
			'strip.2': 'AI Alt Text & SEO',
			'strip.3': 'Bulk gallery processing',
			'strip.4': 'Smart compression',
			'strip.5': 'Auto semantic rename',
			'strip.6': 'SVG sanitization',
			'features.eyebrow': 'What you get',
			'features.title': 'Real work, done for you',
			'features.sub': 'Every feature is built to save time and lift performance — measurable wins, not busywork.',
			'feat.1.t': 'Next-gen formats',
			'feat.1.d': 'Convert JPG to WebP or AVIF and crush PNGs without visible quality loss — the core lever for Core Web Vitals.',
			'feat.2.t': 'AI alt text & SEO',
			'feat.2.d': 'Multimodal vision writes accurate alt text, titles and descriptions — boosting accessibility and search rankings.',
			'feat.3.t': 'Bulk gallery management',
			'feat.3.d': 'Process your whole library in batches. Select, optimize, generate AI text or revert — hundreds of images at once.',
			'feat.4.t': 'Automatic semantic rename',
			'feat.4.d': 'Turn "IMG_4821.jpg" into descriptive, keyword-rich filenames that search engines actually read.',
			'feat.5.t': 'Non-destructive rollback',
			'feat.5.d': 'Every original is backed up before any change. Restore any asset with a single click — zero risk.',
			'feat.6.t': 'Security built in',
			'feat.6.d': 'SVG sanitization strips malicious scripts, and optional NSFW moderation protects your AI usage and brand.',
			'how.eyebrow': 'How it works',
			'how.title': 'Live in minutes, not days',
			'how.1.t': 'Install & connect',
			'how.1.d': 'Activate the plugin on WordPress. No build tools, no servers to manage.',
			'how.2.t': 'Scan your library',
			'how.2.d': 'FasterFy finds every image and shows exactly what can be optimized — retroactively.',
			'how.3.t': 'Optimize in bulk',
			'how.3.d': 'Run a batch and watch weight drop and SEO coverage climb. Roll back anytime.',
			'roi.1v': 'Lighter',
			'roi.1': 'Images, converted to WebP or AVIF',
			'roi.2v': 'Hours',
			'roi.2': 'Of manual work you no longer do',
			'roi.3v': 'All',
			'roi.3': 'Your images can get their own alt text',
			'roi.4v': 'Zero',
			'roi.4': 'Originals ever lost',
			'faq.eyebrow': 'FAQ',
			'faq.title': 'Questions, answered',
			'faq.1.q': 'Will it touch my original files?',
			'faq.1.a': 'Never destructively. FasterFy backs up every original before any change, and you can restore any image with one click.',
			'faq.2.q': 'Do I need AI to use it?',
			'faq.2.a': 'No. Technical optimization (WebP/AVIF, compression, SVG) works on its own. Paid plans include the AI for the texts, with nothing to set up. In the free version, the texts are optional and use your own key from a provider such as OpenAI or Google.',
			'faq.3.q': 'Will it work on my host?',
			'faq.3.a': 'Yes. Bulk processing runs in safe, browser-driven batches, so it works reliably even on shared hosting.',
			'faq.4.q': 'When does it launch?',
			'faq.4.a': "We're in pre-launch. Join the waitlist and you'll be first to get access — plus founding-member pricing.",
			'faq.5.q': 'Is my data safe?',
			'faq.5.a': 'API keys are encrypted at rest and SVGs are sanitized. FasterFy Pro can also check images for sensitive content before they reach the AI.',
			'cta.title': 'Be first when FasterFy launches',
			'cta.sub': 'Join the waitlist for early access and founding-member pricing.',
			'cta.btn': 'Join the waitlist',
			'footer.tag': 'AI media optimization for WordPress.',
			'footer.rights': 'All rights reserved.',
			'msg.invalidEmail': 'Please enter a valid email address.',
			'msg.consent': 'Please accept to continue.',
			'msg.sending': 'Sending…',
			'msg.success': 'You\'re on the list! We\'ll email you the moment early access opens.',
			'msg.error': 'Something went wrong. Please try again.',
			'msg.throttled': 'Too many attempts. Please try again later.'
		},
		es: {
			'skip': 'Saltar a la lista de espera',
			'nav.features': 'Funciones',
			'nav.how': 'Cómo funciona',
			'nav.faq': 'Preguntas',
			'nav.cta': 'Unirme a la lista',
			'hero.badge': 'Prelanzamiento · Acceso fundador',
			'hero.title': 'Tus imágenes de WordPress están frenando tu velocidad y tu SEO en silencio.',
			'hero.lead': 'Cada imagen pesada ralentiza tus páginas, te hunde en Google y te roba horas de trabajo manual. FasterFy convierte, comprime y redacta el alt text SEO de toda tu biblioteca — automáticamente. Únete a la lista y sé de los primeros cuando lancemos.',
			'form.email.label': 'Correo de trabajo',
			'form.email.placeholder': 'tu@tuempresa.com',
			'form.submit': 'Reservar mi lugar',
			'form.consent': 'Acepto recibir novedades del lanzamiento. Sin spam — cancela cuando quieras.',
			'form.note': 'Los miembros fundadores tienen un precio especial de lanzamiento, antes de abrir a todo el mundo.',
			'hero.scarcity': 'El precio de fundador termina con el lanzamiento — únete antes.',
			'hero.trust.1': 'Sin tarjeta de crédito',
			'hero.trust.2': 'No destructivo · reversión en 1 clic',
			'hero.trust.3': 'Hecho para WordPress',
			'float.saved': 'Tiempo ahorrado (ejemplo)',
			'hero.card.live': 'Ejemplo',
			'hero.card.stat1': 'Reducción de peso',
			'hero.card.stat2': 'Imágenes optimizadas',
			'hero.card.stat3': '+ salida AVIF',
			'hero.card.stat4': 'Cobertura de alt text',
			'hero.card.stat5': 'Originales perdidos',
			'strip.1': 'WebP y AVIF',
			'strip.2': 'Alt Text con IA y SEO',
			'strip.3': 'Procesamiento masivo',
			'strip.4': 'Compresión inteligente',
			'strip.5': 'Renombrado semántico',
			'strip.6': 'Sanitización de SVG',
			'features.eyebrow': 'Lo que obtienes',
			'features.title': 'Trabajo real, hecho por ti',
			'features.sub': 'Cada función está pensada para ahorrar tiempo y mejorar el rendimiento — resultados medibles, no tareas tediosas.',
			'feat.1.t': 'Formatos de nueva generación',
			'feat.1.d': 'Convierte JPG a WebP o AVIF y comprime PNG sin pérdida visible de calidad — la palanca clave para los Core Web Vitals.',
			'feat.2.t': 'Alt text con IA y SEO',
			'feat.2.d': 'La visión multimodal redacta alt text, títulos y descripciones precisos — mejorando la accesibilidad y el posicionamiento.',
			'feat.3.t': 'Gestión masiva de galerías',
			'feat.3.d': 'Procesa toda tu biblioteca por lotes. Selecciona, optimiza, genera textos con IA o revierte — cientos de imágenes a la vez.',
			'feat.4.t': 'Renombrado semántico automático',
			'feat.4.d': 'Convierte "IMG_4821.jpg" en nombres descriptivos y ricos en palabras clave que los buscadores sí leen.',
			'feat.5.t': 'Reversión no destructiva',
			'feat.5.d': 'Cada original se respalda antes de cualquier cambio. Restaura cualquier archivo con un clic — sin riesgos.',
			'feat.6.t': 'Seguridad incorporada',
			'feat.6.d': 'La sanitización de SVG elimina scripts maliciosos y la moderación NSFW opcional protege tu uso de IA y tu marca.',
			'how.eyebrow': 'Cómo funciona',
			'how.title': 'Operativo en minutos, no en días',
			'how.1.t': 'Instala y conecta',
			'how.1.d': 'Activa el plugin en WordPress. Sin herramientas de compilación ni servidores que administrar.',
			'how.2.t': 'Escanea tu biblioteca',
			'how.2.d': 'FasterFy encuentra cada imagen y muestra exactamente qué se puede optimizar — de forma retroactiva.',
			'how.3.t': 'Optimiza en masa',
			'how.3.d': 'Ejecuta un lote y mira cómo baja el peso y sube la cobertura SEO. Revierte cuando quieras.',
			'roi.1v': 'Más ligeras',
			'roi.1': 'Imágenes, convertidas a WebP o AVIF',
			'roi.2v': 'Horas',
			'roi.2': 'De trabajo manual que ya no haces',
			'roi.3v': 'Todas',
			'roi.3': 'Tus imágenes pueden tener su propio alt text',
			'roi.4v': 'Cero',
			'roi.4': 'Originales perdidos, nunca',
			'faq.eyebrow': 'Preguntas',
			'faq.title': 'Preguntas, respondidas',
			'faq.1.q': '¿Toca mis archivos originales?',
			'faq.1.a': 'Nunca de forma destructiva. FasterFy respalda cada original antes de cualquier cambio y puedes restaurar cualquier imagen con un clic.',
			'faq.2.q': '¿Necesito IA para usarlo?',
			'faq.2.a': 'No. La optimización técnica (WebP/AVIF, compresión, SVG) funciona por sí sola. Los planes de pago incluyen la IA para los textos, sin configurar nada. En la versión gratuita los textos son opcionales y usan tu propia clave de un proveedor como OpenAI o Google.',
			'faq.3.q': '¿Funcionará en mi hosting?',
			'faq.3.a': 'Sí. El procesamiento masivo se ejecuta en lotes seguros conducidos por el navegador, así que funciona de forma fiable incluso en hosting compartido.',
			'faq.4.q': '¿Cuándo se lanza?',
			'faq.4.a': 'Estamos en prelanzamiento. Únete a la lista y serás de los primeros en obtener acceso — además del precio de miembro fundador.',
			'faq.5.q': '¿Están seguros mis datos?',
			'faq.5.a': 'Las claves de API se cifran en reposo y los SVG se sanitizan. FasterFy Pro también puede revisar si hay contenido sensible antes de que una imagen llegue a la IA.',
			'cta.title': 'Sé el primero cuando FasterFy se lance',
			'cta.sub': 'Únete a la lista para acceso anticipado y precio de miembro fundador.',
			'cta.btn': 'Unirme a la lista',
			'footer.tag': 'Optimización de medios con IA para WordPress.',
			'footer.rights': 'Todos los derechos reservados.',
			'msg.invalidEmail': 'Introduce una dirección de correo válida.',
			'msg.consent': 'Acepta para continuar.',
			'msg.sending': 'Enviando…',
			'msg.success': '¡Estás en la lista! Te avisaremos por correo en cuanto abra el acceso anticipado.',
			'msg.error': 'Algo salió mal. Inténtalo de nuevo.',
			'msg.throttled': 'Demasiados intentos. Inténtalo más tarde.'
		}
	};

	var STORAGE_KEY = 'fasterfy_lang';
	var currentLang = 'en';

	function t(key) {
		var dict = I18N[currentLang] || I18N.en;
		return dict[key] || I18N.en[key] || '';
	}

	function applyLanguage(lang) {
		if (!I18N[lang]) { lang = 'en'; }
		currentLang = lang;
		document.documentElement.lang = lang;

		// Text nodes.
		document.querySelectorAll('[data-i18n]').forEach(function (el) {
			var key = el.getAttribute('data-i18n');
			var attr = el.getAttribute('data-i18n-attr');
			var val = t(key);
			if (!val) { return; }
			if (attr) {
				el.setAttribute(attr, val);
			} else {
				el.textContent = val;
			}
		});

		// Toggle buttons state.
		document.querySelectorAll('.lang-btn').forEach(function (btn) {
			var active = btn.getAttribute('data-lang') === lang;
			btn.classList.toggle('is-active', active);
			btn.setAttribute('aria-pressed', active ? 'true' : 'false');
		});

		try { localStorage.setItem(STORAGE_KEY, lang); } catch (e) {}
	}

	function initLanguage() {
		var saved = null;
		try { saved = localStorage.getItem(STORAGE_KEY); } catch (e) {}
		if (!saved) {
			var nav = (navigator.language || 'en').toLowerCase();
			saved = nav.indexOf('es') === 0 ? 'es' : 'en';
		}
		applyLanguage(saved);

		document.querySelectorAll('.lang-btn').forEach(function (btn) {
			btn.addEventListener('click', function () {
				applyLanguage(btn.getAttribute('data-lang'));
			});
		});
	}

	/* ------------------------ Reveal on scroll ------------------- */
	var REDUCE = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	function observe(els, onShow, opts) {
		if (!els.length) { return; }
		if (!('IntersectionObserver' in window)) {
			els.forEach(onShow);
			return;
		}
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (entry.isIntersecting) {
					onShow(entry.target);
					io.unobserve(entry.target);
				}
			});
		}, opts || { threshold: 0.16, rootMargin: '0px 0px -8% 0px' });
		els.forEach(function (el) { io.observe(el); });
	}

	function initReveal() {
		if (REDUCE) { return; }

		// Soft reveal-up for headers and the final CTA.
		var reveals = document.querySelectorAll('.section__head, .cta-final__inner');
		reveals.forEach(function (el) { el.classList.add('reveal-init'); });
		observe(reveals, function (el) { el.classList.add('is-visible'); });

		// Staggered reveal for card grids.
		var grids = document.querySelectorAll('.cards, .steps, .roi__grid');
		grids.forEach(function (el) { el.classList.add('stagger-init'); });
		observe(grids, function (el) { el.classList.add('is-visible'); });

		// Animate the hero progress bar when it enters the viewport.
		var bars = document.querySelectorAll('.bar');
		observe(bars, function (el) { el.classList.add('is-filled'); }, { threshold: 0.4 });
	}

	/* --------------------- Active-section nav -------------------- */
	function initScrollSpy() {
		var links = Array.prototype.slice.call(document.querySelectorAll('.nav a[href^="#"]'));
		if (!links.length || !('IntersectionObserver' in window)) { return; }

		var map = {};
		links.forEach(function (a) {
			var id = a.getAttribute('href').slice(1);
			var sec = document.getElementById(id);
			if (sec) { map[id] = a; }
		});

		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (entry.isIntersecting) {
					links.forEach(function (a) { a.classList.remove('is-active'); });
					var active = map[entry.target.id];
					if (active) { active.classList.add('is-active'); }
				}
			});
		}, { rootMargin: '-45% 0px -50% 0px' });

		Object.keys(map).forEach(function (id) {
			io.observe(document.getElementById(id));
		});
	}

	/* --------------------- Scroll progress bar ------------------- */
	function initProgress() {
		var bar = document.getElementById('scroll-progress');
		if (!bar) { return; }
		var ticking = false;
		function update() {
			var doc = document.documentElement;
			var max = doc.scrollHeight - doc.clientHeight;
			var pct = max > 0 ? (doc.scrollTop / max) * 100 : 0;
			bar.style.width = pct + '%';
			ticking = false;
		}
		window.addEventListener('scroll', function () {
			if (!ticking) { window.requestAnimationFrame(update); ticking = true; }
		}, { passive: true });
		update();
	}

	/* ----------------------- Header on scroll -------------------- */
	function initHeader() {
		var header = document.querySelector('.site-header');
		if (!header) { return; }
		var ticking = false;
		function update() {
			header.classList.toggle('is-scrolled', window.scrollY > 12);
			ticking = false;
		}
		window.addEventListener('scroll', function () {
			if (!ticking) { window.requestAnimationFrame(update); ticking = true; }
		}, { passive: true });
		update();
	}

	/* -------------------------- Count up ------------------------- */
	function initCounters() {
		var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		var els = document.querySelectorAll('[data-count]');
		if (!els.length) { return; }

		function run(el) {
			var target = parseInt(el.getAttribute('data-count'), 10) || 0;
			var suffix = (el.textContent.match(/[^0-9.,]+$/) || [''])[0];
			if (reduce || !('IntersectionObserver' in window)) {
				el.textContent = target.toLocaleString() + suffix;
				return;
			}
			var start = null, dur = 1200;
			function step(ts) {
				if (!start) { start = ts; }
				var p = Math.min((ts - start) / dur, 1);
				var eased = 1 - Math.pow(1 - p, 3);
				el.textContent = Math.round(target * eased).toLocaleString() + suffix;
				if (p < 1) { requestAnimationFrame(step); }
			}
			requestAnimationFrame(step);
		}

		if (!('IntersectionObserver' in window)) {
			els.forEach(run);
			return;
		}
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (entry.isIntersecting) {
					run(entry.target);
					io.unobserve(entry.target);
				}
			});
		}, { threshold: 0.5 });
		els.forEach(function (el) { io.observe(el); });
	}

	/* ----------------------- Waitlist submit --------------------- */
	function isValidEmail(value) {
		// Pragmatic RFC-ish check; server performs authoritative validation.
		return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value);
	}

	function initForm() {
		var form = document.getElementById('waitlist-form');
		if (!form) { return; }

		var email = document.getElementById('email');
		var errorEl = document.getElementById('email-error');
		var feedback = document.getElementById('form-feedback');
		var consent = document.getElementById('consent');
		var submitBtn = form.querySelector('button[type="submit"]');

		function showError(msg) {
			if (!errorEl) { return; }
			errorEl.textContent = msg;
			errorEl.hidden = false;
			email.setAttribute('aria-invalid', 'true');
		}
		function clearError() {
			if (!errorEl) { return; }
			errorEl.hidden = true;
			errorEl.textContent = '';
			email.removeAttribute('aria-invalid');
		}
		function showFeedback(msg, kind) {
			if (!feedback) { return; }
			feedback.textContent = msg;
			feedback.hidden = false;
			feedback.classList.remove('is-success', 'is-error');
			feedback.classList.add(kind === 'success' ? 'is-success' : 'is-error');
		}

		email.addEventListener('input', clearError);

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			clearError();
			if (feedback) { feedback.hidden = true; }

			if (!isValidEmail((email.value || '').trim())) {
				showError(t('msg.invalidEmail'));
				email.focus();
				return;
			}
			if (consent && !consent.checked) {
				showFeedback(t('msg.consent'), 'error');
				consent.focus();
				return;
			}

			var original = submitBtn.textContent;
			submitBtn.disabled = true;
			submitBtn.textContent = t('msg.sending');

			var data = new FormData(form);
			data.append('lang', currentLang);

			fetch(form.action, {
				method: 'POST',
				body: data,
				headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
				credentials: 'same-origin'
			})
				.then(function (res) {
					return res.json().then(function (json) {
						return { ok: res.ok, status: res.status, body: json };
					});
				})
				.then(function (r) {
					if (r.ok && r.body && r.body.success) {
						showFeedback(r.body.message || t('msg.success'), 'success');
						form.reset();
					} else if (r.status === 429) {
						showFeedback(t('msg.throttled'), 'error');
					} else {
						var m = (r.body && r.body.message) ? r.body.message : t('msg.error');
						showFeedback(m, 'error');
					}
				})
				.catch(function () {
					showFeedback(t('msg.error'), 'error');
				})
				.finally(function () {
					submitBtn.disabled = false;
					submitBtn.textContent = original;
				});
		});
	}

	/* ----------------------------- Init -------------------------- */
	function init() {
		initLanguage();
		initReveal();
		initScrollSpy();
		initHeader();
		initCounters();
		initProgress();
		initForm();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
