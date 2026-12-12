#!/usr/bin/env node
// #171: the library and workspace must agree after a fresh project reply.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

class Node {
	children = [];
	dataset = {};
	classList = new Set();
	style = { setProperty() {} };
	get firstChild() { return this.children[0]; }
	appendChild(child) { this.children.push(child); return child; }
	removeChild(child) { this.children.splice(this.children.indexOf(child), 1); }
	get textContent() { return this.children.map(child => child.textContent).join(''); }
	set textContent(value) { this.children = [{ textContent: value }]; }
	setAttribute() {}
	addEventListener() {}
	constructor() {
		this.classList.toggle = (name, on) => on ? this.classList.add(name) : this.classList.delete(name);
	}
}

const elements = new Map();
function element(id) {
	if (!elements.has(id)) elements.set(id, new Node());
	return elements.get(id);
}
const document = {
	readyState: 'loading', addEventListener() {},
	getElementById: element, createElement: () => new Node(),
	createTextNode: textContent => ({ textContent }),
	querySelector: () => null, querySelectorAll: () => [],
};

const session = { id: 71, project_id: 2, title: 'Existing conversation' };
const other = { id: 1, name: 'Other', namespace: 'Test', version: '9.8.7' };
const selected = { id: 2, name: 'Selected', namespace: 'Test', version: '1.0.0', openJob: null };
const project = { ...selected, sessions: [session] };

async function fetch({ searchParams }) {
	let body;
	switch (searchParams.get('action')) {
		case 'projects': body = { projects: [other, { ...selected, lastSession: session }] }; break;
		case 'project':
			assert.equal(searchParams.get('id'), String(selected.id));
			body = { project };
			break;
		case 'notes': body = { content: '' }; break;
		case 'transcript':
			assert.equal(searchParams.get('session'), String(session.id));
			body = { events: [{ seq: 1, type: 'user', text: 'Keep this message' }] };
			break;
		default: assert.fail('Unexpected request ' + searchParams);
	}
	return { ok: true, text: () => JSON.stringify(body) };
}

const filename = process.env.PHV_CARD_JS || path.join(__dirname, '../container/nginx/www/js/vibes.js');
const context = vm.createContext({
	Node, document, URL, fetch, console,
	location: { href: 'http://localhost/hugins_vibes.php' },
	EventSource: class { close() {} }, requestAnimationFrame() {},
});
vm.runInContext(fs.readFileSync(filename, 'utf8'), context, { filename });
const Vibes = vm.runInContext('Vibes', context);
for (const tab of [Vibes.codeTab, Vibes.buildTab, Vibes.packageTab, Vibes.historyTab]) tab.render = () => {};

function cardField(id, name) {
	const row = element('vbLibList').children.find(el => Number(el.dataset.id) === id);
	assert.ok(row, 'Missing card ' + id);
	return row.children.find(child => child.classList.has(name));
}

async function main() {
	Vibes.S.state = { installed: true, libs: { present: true }, ai: { ok: true }, runner: { ok: true }, jobs: [] };
	await Vibes.library.load();
	await Vibes.workspace.select(selected.id);
	assert.equal(cardField(selected.id, 'vb-lib-card-ver').textContent, '1.0.0');
	assert.equal(cardField(other.id, 'vb-lib-card-ver').textContent, other.version);
	const message = element('vbTranscript').firstChild;
	assert.match(message.textContent, /Keep this message/);

	async function reload() {
		await Vibes.workspace.reload({ keepSession: true });
		assert.equal(element('vbPVer').textContent, 'v' + project.version);
		assert.equal(cardField(other.id, 'vb-lib-card-ver').textContent, other.version);
		assert.ok(Vibes.vibeTab.isAttached(session.id), 'Original session stays attached');
		assert.equal(element('vbTranscript').firstChild, message, 'Transcript stays in place');
	}

	project.version = '1.0.1';
	await reload();
	assert.equal(cardField(selected.id, 'vb-lib-card-ver').textContent, '1.0.1', 'Card version with unchanged job');

	project.openJob = { id: 42, project_id: selected.id, kind: 'turn', progress: 50 };
	await reload();
	assert.ok(cardField(selected.id, 'vb-ring'), 'Running turn shows a progress ring');
	assert.equal(cardField(selected.id, 'vb-lib-card-ver'), undefined);
	assert.equal(element('vbComposerSend').disabled, true);

	project.openJob = null;
	project.version = '1.0.2';
	await reload();
	assert.equal(cardField(selected.id, 'vb-ring'), undefined, 'Completed turn clears the ring');
	assert.equal(cardField(selected.id, 'vb-lib-card-ver').textContent, '1.0.2', 'Card version after turn');
	assert.equal(element('vbComposerSend').disabled, false);
	console.log('PASS #171 Vibes card follows project versions and clears the job ring without replacing the session');
}

main().catch(error => { console.error(error); process.exitCode = 1; });
