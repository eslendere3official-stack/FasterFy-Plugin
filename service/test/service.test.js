import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';
import service from '../src/index.js';

const SECRET = 'sk_install';
const PROMPT = {
	messages: [
		{ role: 'system', content: 'Describe' },
		{ role: 'user', content: [{ type: 'text', text: 'Now' }, { type: 'image_url', image_url: { url: 'data:image/jpeg;base64,AAAA' } }] },
	],
};

let env, licence, site, calls, answers;

/** Base de datos D1 simulada sobre SQLite, que es lo que usa D1. */
function database() {
	const db = new DatabaseSync(':memory:');
	db.exec(readFileSync(new URL('../schema.sql', import.meta.url), 'utf8'));
	return {
		prepare: (sql) => ({
			bind: (...values) => ({
				first: async () => db.prepare(sql).get(...values) ?? null,
				run: async () => db.prepare(sql).run(...values),
			}),
		}),
	};
}

beforeEach(() => {
	env = {
		DB: database(), FREEMIUS_PRODUCT: '7', FREEMIUS_TOKEN: 't', OPENAI_KEY: 'o', GOOGLE_KEY: 'g',
		OPENAI_MODEL: 'gpt', GOOGLE_MODEL: 'gemini', IMAGES_PER_YEAR: '{"1":2,"default":2}',
	};
	site = { id: 5, license_id: 9, secret_key: SECRET };
	licence = { id: 9, quota: 1, is_cancelled: false, expiration: '2099-01-01 00:00:00' };
	calls = [];
	answers = { gpt: [200, { choices: [{ message: { content: '{"alt":"A cat"}' } }] }] };
	answers.gemini = answers.gpt;
	globalThis.fetch = async (url, options) => {
		if (url.includes('api.freemius.com')) {
			calls.push('freemius');
			return Response.json(url.includes('/installs/') ? site : licence);
		}
		const { model } = JSON.parse(options.body);
		calls.push(model);
		if (answers[model] instanceof Error) {
			throw answers[model];
		}
		return Response.json(answers[model][1], { status: answers[model][0] });
	};
});

async function send(path = '/v1/texts', { body = PROMPT, secret = SECRET, time = Math.floor(Date.now() / 1000), install = '5' } = {}) {
	const method = path === '/v1/usage' ? 'GET' : 'POST';
	const text = method === 'GET' ? '' : JSON.stringify(body);
	const signature = createHmac('sha256', secret).update(`${method}\n${path}\n${time}\n${text}`).digest('hex');
	const response = await service.fetch(new Request(`https://ai.test${path}`, {
		method,
		body: text || undefined,
		headers: { 'X-FasterFy-Install': install, 'X-FasterFy-Time': String(time), 'X-FasterFy-Signature': signature },
	}), env);
	return { status: response.status, ...(await response.json()) };
}

test('writes texts and counts the image', async () => {
	const answer = await send();
	assert.equal(answer.status, 200);
	assert.match(answer.choices[0].message.content, /A cat/);
	assert.deepEqual(answer.usage_year, { used: 1, limit: 2, renews: '2099-01-01' });
	assert.deepEqual((await send('/v1/usage')).usage_year.used, 1);
	assert.equal(calls.filter((call) => call === 'freemius').length, 2, 'the licence is remembered');
});

test('stops at the allowance and starts again on renewal', async () => {
	await send();
	await send();
	const third = await send();
	assert.equal(third.status, 402);
	assert.equal(third.error.code, 'quota_exhausted');
	assert.equal(third.usage_year.used, 2);

	licence.expiration = '2100-01-01 00:00:00';
	env.DB.prepare('UPDATE installs SET checked_at = ?').bind(0).run();
	assert.equal((await send()).usage_year.used, 1);
});

test('simultaneous requests cannot exceed the allowance', async () => {
	await send('/v1/usage');
	const statuses = (await Promise.all(Array.from({ length: 6 }, () => send()))).map((answer) => answer.status);
	assert.equal(statuses.filter((status) => status === 200).length, 2);
});

test('uses the backup model when the first one is down', async () => {
	for (const failure of [[503, { error: { message: 'high demand' } }], [401, { error: { message: 'key' } }], new Error('timeout')]) {
		calls = [];
		answers.gpt = failure;
		await env.DB.prepare('DELETE FROM usage WHERE used > ?').bind(0).run();
		assert.equal((await send()).status, 200);
		assert.equal(calls.at(-1), 'gemini');
	}
});

test('does not charge for images without texts', async () => {
	answers.gpt = answers.gemini = [503, { error: { message: 'busy' } }];
	assert.equal((await send()).error.code, 'busy');
	answers.gpt = answers.gemini = [400, { error: { message: 'bad image' } }];
	assert.equal((await send()).status, 422);
	assert.equal((await send('/v1/usage')).usage_year.used, 0);
});

test('rejects other sites, old requests and licences that are not valid', async () => {
	assert.equal((await send('/v1/texts', { secret: 'other' })).status, 403);
	assert.equal((await send('/v1/texts', { time: 1000 })).status, 403);
	for (const change of [{ is_cancelled: true }, { expiration: '2020-01-01 00:00:00' }]) {
		env.DB = database();
		licence = { ...licence, is_cancelled: false, expiration: null, ...change };
		assert.equal((await send()).status, 403);
	}
	env.DB = database();
	site.license_id = null;
	assert.equal((await send()).status, 403);
	assert.ok(!calls.includes('gpt'));
});

test('only accepts one image with short instructions', async () => {
	const long = structuredClone(PROMPT);
	long.messages[0].content = 'x'.repeat(9000);
	const remote = structuredClone(PROMPT);
	remote.messages[1].content[1].image_url.url = 'https://example.com/a.jpg';
	for (const body of [long, remote, { messages: [] }, {}]) {
		assert.equal((await send('/v1/texts', { body })).status, 400);
	}
	assert.ok(!calls.includes('gpt'));
});
