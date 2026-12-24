/**
 * Servicio de IA incluida de FasterFy Pro (Cloudflare Worker).
 *
 * Recibe la copia reducida de una imagen desde el plugin, comprueba la licencia
 * en Freemius, descuenta una imagen del cupo anual y pide los textos a OpenAI,
 * con Google como respaldo. Las imágenes no se guardan ni se registran.
 */

const MAX_BODY = 4_000_000;
const MAX_TEXT = 8_000;
const MAX_CLOCK_SKEW = 15 * 60;
const LICENCE_TTL = 60 * 60;
const UPSTREAM_TIMEOUT = 25_000;

export default {
	async fetch(request, env) {
		try {
			return await handle(request, env);
		} catch (error) {
			console.error(error.message);
			return fail(503, 'unavailable', 'Service unavailable.');
		}
	},
};

async function handle(request, env) {
	const path = new URL(request.url).pathname;
	const route = `${request.method} ${path}`;
	if (route !== 'POST /v1/texts' && route !== 'GET /v1/usage') {
		return fail(404, 'not_found', 'Not found.');
	}

	const body = await request.text();
	if (body.length > MAX_BODY) {
		return fail(413, 'invalid_request', 'The image is too large.');
	}

	const licence = await authenticate(request, path, body, env);
	if (!licence) {
		return fail(403, 'invalid_licence', 'The licence could not be confirmed.');
	}

	if (path === '/v1/usage') {
		return json(200, { usage_year: await usage(licence, env) });
	}

	const prompt = readPrompt(body);
	if (!prompt) {
		return fail(400, 'invalid_request', 'One image and its instructions are required.');
	}

	const used = await reserve(licence, env);
	if (used === null) {
		return json(402, {
			error: { code: 'quota_exhausted', message: 'The yearly allowance is used up.' },
			usage_year: await usage(licence, env),
		});
	}

	const answer = await write(prompt, env);
	if (!answer.ok) {
		await refund(licence, env);
		return answer.rejected
			? fail(422, 'invalid_request', answer.message)
			: fail(503, 'busy', 'The AI is busy.');
	}
	return json(200, { ...answer.data, usage_year: summary(licence, used) });
}

/* ---- Licencia ---- */

/** Devuelve la licencia de la instalación que firma la petición, o null. */
async function authenticate(request, path, body, env) {
	const install = request.headers.get('X-FasterFy-Install') || '';
	const time = request.headers.get('X-FasterFy-Time') || '';
	const signature = request.headers.get('X-FasterFy-Signature') || '';
	if (!/^\d{1,18}$/.test(install) || !/^\d{1,12}$/.test(time) || Math.abs(now() - Number(time)) > MAX_CLOCK_SKEW) {
		return null;
	}

	const message = `${request.method}\n${path}\n${time}\n${body}`;
	const cached = await env.DB.prepare('SELECT * FROM installs WHERE id = ?').bind(install).first();
	const age = cached ? now() - cached.checked_at : Infinity;

	if (age < LICENCE_TTL && (await verify(cached.secret, message, signature))) {
		if (isActive(cached)) {
			return cached;
		}
	}
	// Una firma o licencia que no vale puede deberse a un cambio reciente, pero
	// no se pregunta a Freemius más de una vez por minuto y sitio.
	if (age < 60) {
		return null;
	}

	const fresh = await fetchLicence(install, env);
	await env.DB.prepare(
		`INSERT INTO installs (id, secret, licence, expires, sites, checked_at) VALUES (?, ?, ?, ?, ?, ?)
		ON CONFLICT (id) DO UPDATE SET secret = excluded.secret, licence = excluded.licence,
			expires = excluded.expires, sites = excluded.sites, checked_at = excluded.checked_at`
	).bind(install, fresh.secret, fresh.licence, fresh.expires, fresh.sites, now()).run();

	return isActive(fresh) && (await verify(fresh.secret, message, signature)) ? fresh : null;
}

/** `licence` vacío indica que la instalación no tiene una licencia de pago válida. */
function isActive(install) {
	return install.licence !== '' && (install.expires === '' || Date.parse(install.expires) > Date.now());
}

async function fetchLicence(install, env) {
	const none = { secret: '', licence: '', expires: '', sites: 0 };
	const site = await freemius(`installs/${install}`, env);
	if (!site || !site.license_id || !site.secret_key) {
		return none;
	}
	const licence = await freemius(`licenses/${site.license_id}`, env);
	if (!licence || licence.is_cancelled) {
		return { ...none, secret: site.secret_key };
	}
	return {
		secret: site.secret_key,
		licence: String(licence.id),
		// Freemius usa UTC sin indicarlo: «2027-12-23 10:00:00».
		expires: licence.expiration ? licence.expiration.replace(' ', 'T') + 'Z' : '',
		sites: licence.quota || 0,
	};
}

async function freemius(path, env) {
	const response = await fetch(`https://api.freemius.com/v1/products/${env.FREEMIUS_PRODUCT}/${path}.json`, {
		headers: { Authorization: `Bearer ${env.FREEMIUS_TOKEN}` },
		signal: AbortSignal.timeout(10_000),
	});
	if (response.status === 404) {
		return null;
	}
	if (!response.ok) {
		throw new Error(`Freemius HTTP ${response.status}`);
	}
	return response.json();
}

async function verify(secret, message, signature) {
	if (!secret || !/^[0-9a-f]{64}$/.test(signature)) {
		return false;
	}
	const encoder = new TextEncoder();
	const key = await crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']);
	const bytes = Uint8Array.from(signature.match(/../g), (pair) => parseInt(pair, 16));
	return crypto.subtle.verify('HMAC', key, bytes, encoder.encode(message));
}

/* ---- Cupo anual, compartido por todos los sitios de la licencia ---- */

function limitOf(licence, env) {
	const plans = JSON.parse(env.IMAGES_PER_YEAR);
	return plans[licence.sites] ?? plans.default;
}

/** Al renovar cambia la fecha de vencimiento y empieza un cupo nuevo. */
function periodOf(licence) {
	return licence.expires || String(new Date().getUTCFullYear());
}

/** Descuenta una imagen y devuelve cuántas van, o null si no quedan. */
async function reserve(licence, env) {
	licence.limit = limitOf(licence, env);
	const row = await env.DB.prepare(
		`INSERT INTO usage (licence, period, used) SELECT ?1, ?2, 1 WHERE ?3 > 0
		ON CONFLICT (licence, period) DO UPDATE SET used = used + 1 WHERE used < ?3
		RETURNING used`
	).bind(licence.licence, periodOf(licence), licence.limit).first();
	return row ? row.used : null;
}

async function refund(licence, env) {
	await env.DB.prepare('UPDATE usage SET used = used - 1 WHERE licence = ? AND period = ? AND used > 0')
		.bind(licence.licence, periodOf(licence)).run();
}

async function usage(licence, env) {
	licence.limit = limitOf(licence, env);
	const row = await env.DB.prepare('SELECT used FROM usage WHERE licence = ? AND period = ?')
		.bind(licence.licence, periodOf(licence)).first();
	return summary(licence, row ? row.used : 0);
}

function summary(licence, used) {
	return { used, limit: licence.limit, renews: licence.expires.slice(0, 10) };
}

/* ---- Textos ---- */

/** Extrae solo lo necesario: así la licencia no sirve para otros usos de la IA. */
function readPrompt(body) {
	let messages;
	try {
		messages = JSON.parse(body).messages;
	} catch {
		return null;
	}
	const [system, user] = Array.isArray(messages) ? messages : [];
	if (typeof system?.content !== 'string' || !Array.isArray(user?.content)) {
		return null;
	}
	const text = user.content.find((part) => part?.type === 'text')?.text;
	const image = user.content.find((part) => part?.type === 'image_url')?.image_url?.url;
	if (typeof text !== 'string' || typeof image !== 'string' || system.content.length + text.length > MAX_TEXT
		|| !/^data:image\/(jpeg|png|webp|gif);base64,/.test(image)) {
		return null;
	}
	return [
		{ role: 'system', content: system.content },
		{ role: 'user', content: [{ type: 'text', text }, { type: 'image_url', image_url: { url: image } }] },
	];
}

async function write(messages, env) {
	const providers = [
		{ url: 'https://api.openai.com/v1/chat/completions', key: env.OPENAI_KEY, model: env.OPENAI_MODEL, limit: 'max_completion_tokens' },
		{ url: 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', key: env.GOOGLE_KEY, model: env.GOOGLE_MODEL, limit: 'max_tokens' },
	].filter((provider) => provider.key);

	let rejected = '';
	for (const provider of providers) {
		try {
			const response = await fetch(provider.url, {
				method: 'POST',
				headers: { Authorization: `Bearer ${provider.key}`, 'Content-Type': 'application/json' },
				body: JSON.stringify({
					model: provider.model,
					messages,
					reasoning_effort: 'none',
					[provider.limit]: 1500,
					response_format: { type: 'json_object' },
				}),
				signal: AbortSignal.timeout(UPSTREAM_TIMEOUT),
			});
			const data = await response.json();
			if (response.ok && data.choices?.[0]?.message?.content) {
				return { ok: true, data: { choices: data.choices } };
			}
			const message = (Array.isArray(data) ? data[0] : data)?.error?.message || 'Empty answer';
			console.warn(`${provider.model} HTTP ${response.status}: ${message}`);
			if (response.status === 400 || response.ok) {
				rejected = message;
			}
		} catch (error) {
			console.warn(`${provider.model}: ${error.message}`);
			rejected = '';
		}
	}
	return { ok: false, rejected: rejected !== '', message: rejected };
}

/* ---- Respuestas ---- */

function now() {
	return Math.floor(Date.now() / 1000);
}

function json(status, data) {
	return new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' } });
}

function fail(status, code, message) {
	return json(status, { error: { code, message } });
}
