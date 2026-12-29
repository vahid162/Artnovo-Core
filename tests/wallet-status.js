'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const poll = new vm.Script(fs.readFileSync(path.join(__dirname, '../modules/wallet/wallet.js'), 'utf8'));

async function status(state, revision, statusCode = 200) {
	const target = 'https://example.test/my-account/wallet/?order=17&key=sample';
	const actions = [];
	const card = {
		isConnected: true, after() {}, contains: () => false,
		dataset: {
			artnovoWalletTopupStatusUrl: '/status', artnovoWalletTopupStatusOrder: '17',
			artnovoWalletTopupStatusKey: 'sample', artnovoWalletTopupStatusNonce: 'fixture',
			artnovoWalletTopupView: 'pending', artnovoWalletTopupRevision: 'first'
		},
		querySelector: () => ({ removeAttribute: () => actions.push('manual') }),
		replaceWith: () => actions.push('replace card')
	};
	const next = {
		dataset: { state, artnovoWalletTopupView: state, artnovoWalletTopupRevision: revision },
		matches: () => true, querySelector: () => null, hasAttribute: () => false
	};
	let timer;
	const document = {
		querySelector: () => ({ querySelector: selector => selector.includes('status-url') ? card : null }),
		createElement: () => ({ setAttribute() {}, content: { childElementCount: 1, firstElementChild: next } }),
		addEventListener() {}, removeEventListener() {}
	};
	const location = Object.assign(new URL(target + '#statement'), { replace: url => actions.push(url === target ? 'reload via GET' : 'wrong target') });
	poll.runInNewContext({
		document, window: { location }, URL, URLSearchParams, AbortSignal, performance,
		setTimeout: callback => { timer = callback; }, clearTimeout() {},
		fetch: async (url, options) => {
			actions.push(options.method + ' ' + url.pathname);
			return { ok: statusCode === 200, status: statusCode, json: async () => ({ success: true, data: { html: '<section></section>' } }) };
		}
	});
	await timer();
	return actions;
}

(async () => {
	assert.deepEqual(await status('pending', 'first'), ['POST /status']);
	assert.deepEqual(await status('pending', 'rotated'), ['POST /status', 'replace card']);
	assert.deepEqual(await status('credited', 'second'), ['POST /status', 'reload via GET']);
	assert.deepEqual(await status('credited', 'second', 403), ['POST /status', 'manual']);
	console.log('PASS wallet result, resumed attempt, ledger refresh and expired session');
})().catch(error => { console.error(error); process.exitCode = 1; });
