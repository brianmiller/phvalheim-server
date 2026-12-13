'use strict';

window.createVibesExplorer = function (Vibes, { openFile, current, buffer, show }) {
	const { $, h, clear, S, api } = Vibes;
	const pane = clear($('viExplorer'));
	const names = h('button.vb-btn.vb-btn-sm', { type: 'button', onclick: () => focusFilter(false) }, 'Filename');
	const contents = h('button.vb-btn.vb-btn-sm', { type: 'button', onclick: () => focusFilter(true) }, 'Contents');
	const input = h('input.vb-input.vb-input-sm', {
		type: 'search', autocomplete: 'off', 'aria-describedby': 'viSearchNote', 'aria-controls': 'viFileList'
	});
	const note = h('div.vi-note#viSearchNote', { role: 'status' });
	const list = h('div.vi-list#viFileList');
	pane.append(h('div.vi-heading', 'Explorer'),
		h('div.vi-actions', { role: 'group', 'aria-label': 'Search by' }, names, contents), input, note, list);

	const folded = new Set();
	const icons = new Map(Object.entries({ cs: 'C#', json: '{}', md: 'M↓', csproj: '<>', props: '<>', png: '▣', txt: '≡' }));
	const maxFiles = 80, maxBytes = 4 * 1024 * 1024, maxHits = 100;
	const limits = `Up to ${maxFiles} files, ${maxBytes / 1048576} MiB and ${maxHits} matches.`;
	let projectId, tree, selected, byContent, quickOpen;
	let generation = 0, pending = Promise.resolve();

	function setMode(content, quick = false) {
		byContent = content;
		quickOpen = quick;
		for (const button of [names, contents]) {
			const pressed = button === (content ? contents : names);
			button.setAttribute('aria-pressed', String(pressed));
			button.classList.toggle('vb-btn-accent', pressed);
		}
		input.placeholder = content ? 'Search project text…' : 'Find a file…';
		input.setAttribute('aria-label', content ? 'Search project contents' : 'Find a file by name');
	}

	function focusFilter(content, quick) {
		setMode(content, quick);
		draw();
		input.focus();
		input.select();
	}

	function reset() {
		projectId = S.project?.id;
		tree = null;
		folded.clear();
		input.value = '';
		setMode(false);
		draw();
	}

	function select(row) {
		if (selected) {
			selected.style.outline = '';
			selected.setAttribute('aria-selected', 'false');
		}
		selected = row;
		if (row) {
			row.style.outline = '2px solid var(--vb-violet)';
			row.style.outlineOffset = '-2px';
			row.setAttribute('aria-selected', 'true');
			input.setAttribute('aria-activedescendant', row.id);
			row.scrollIntoView({ block: 'nearest' });
		} else input.removeAttribute('aria-activedescendant');
	}

	function highlight() {
		const active = current()?.path;
		for (const row of list.children) {
			const match = row.dataset.path === active;
			row.classList.toggle('active', match);
			if (match) row.setAttribute('aria-current', 'true');
			else row.removeAttribute('aria-current');
		}
	}

	function addOption(row) {
		row.id = 'viOption' + list.childElementCount;
		row.setAttribute('role', 'option');
		row.setAttribute('aria-selected', 'false');
		row.tabIndex = -1;
		list.appendChild(row);
	}

	function draw() {
		++generation;
		clear(list);
		select(null);
		const query = input.value.toLowerCase();
		const flat = quickOpen || byContent || !!query;
		if (flat) {
			input.setAttribute('role', 'combobox');
			input.setAttribute('aria-expanded', 'true');
			input.setAttribute('aria-autocomplete', 'list');
			list.setAttribute('role', 'listbox');
			list.setAttribute('aria-label', byContent ? 'Content matches' : 'Matching filenames');
		} else {
			for (const attr of ['role', 'aria-expanded', 'aria-autocomplete']) input.removeAttribute(attr);
			list.removeAttribute('role');
			list.removeAttribute('aria-label');
		}
		if (byContent) {
			note.textContent = 'Press Enter to search. ' + limits;
			return;
		}
		// The project API returns a depth-first tree, so each folded subtree is contiguous.
		let hidden = '';
		for (const { kind, path } of tree || []) {
			const dir = kind === 'dir';
			if (flat && (dir || !path.toLowerCase().includes(query))) continue;
			if (hidden && path.startsWith(hidden)) continue;
			hidden = '';
			const parts = path.split('/'), name = parts.pop();
			const icon = dir ? (folded.has(path) ? '▸' : '▾') : icons.get(name.split('.').pop().toLowerCase()) || '·';
			const row = h('button.vi-file', {
				type: 'button', title: path, dataset: { path },
				style: { paddingLeft: (0.5 + (flat ? 0 : parts.length) * 0.9) + 'rem' }
			}, h('span', { 'aria-hidden': 'true' }, icon), h('span', flat ? path : name));
			if (dir) {
				if (folded.has(path)) hidden = path + '/';
				row.setAttribute('aria-expanded', String(!folded.has(path)));
				row.onclick = () => {
					if (!folded.delete(path)) folded.add(path);
					const index = Array.from(list.children).indexOf(row);
					draw();
					list.children[index].focus();
				};
			} else row.onclick = () => openFile(path);
			if (flat) addOption(row);
			else list.appendChild(row);
		}
		note.textContent = !list.childElementCount ? (query ? 'No matching files.' : 'No files.') :
			flat ? '↑ ↓ to select · Enter to open' : '';
		highlight();
		if (flat) select(list.firstElementChild);
	}

	// Lowercasing can expand a character. Ace needs the original UTF-16 offset.
	function column(line, lower, at) {
		if (line.length === lower.length) return at + 1;
		let col = 1;
		for (const ch of line) {
			at -= ch.toLowerCase().length;
			if (at < 0) break;
			col += ch.length;
		}
		return col;
	}

	function addMatches(path, text, query) {
		const lines = text.split(/\r\n?|\n/);
		for (let i = 0; i < lines.length; i++) {
			const line = lines[i], lower = line.toLowerCase();
			for (let at = lower.indexOf(query); at !== -1; at = lower.indexOf(query, at + query.length)) {
				const number = i + 1, col = column(line, lower, at);
				const snippet = line.slice(Math.max(0, col - 12), col + 68).trim();
				const location = path + ':' + number + ':' + col;
				addOption(h('button.vi-file', {
					type: 'button', title: location + ' · ' + snippet, dataset: { path },
					style: { flexDirection: 'column', alignItems: 'stretch', gap: '0' },
					onclick: () => openFile(path, number, col)
				}, h('span', { style: { overflow: 'hidden', textOverflow: 'ellipsis' } }, location), h('span', snippet)));
				if (list.childElementCount >= maxHits) return;
			}
		}
	}

	async function search(token, id, query) {
		const stale = () => token !== generation || id !== S.project?.id;
		if (stale()) return;
		const active = current()?.path;
		const files = (tree || []).filter(f => f.kind === 'file').map(f => ({
			...f, priority: (buffer(f.path) !== null ? 2 : 0) + (f.path === active ? 1 : 0)
		})).sort((a, b) => b.priority - a.priority);
		const encoder = new TextEncoder();
		let checked = 0, bytes = 0, binary = 0, large = 0, failed = 0, partial = 0;
		for (const { path, size } of files) {
			if (checked === maxFiles || bytes === maxBytes || list.childElementCount === maxHits) break;
			checked++;
			let text = buffer(path);
			if (text === null) {
				if (size > maxBytes - bytes) { large++; continue; }
				let file;
				try { file = await api('file', { id, path }); }
				catch (e) { if (stale()) return; failed++; continue; }
				if (stale()) return;
				if (file.binary) { binary++; continue; }
				if (file.truncated) partial++;
				text = buffer(path) ?? file.content;
			}
			if (typeof text !== 'string') { failed++; continue; }
			const length = text.length > maxBytes - bytes ? text.length : encoder.encode(text).length;
			if (length > maxBytes - bytes) { large++; continue; }
			bytes += length;
			addMatches(path, text, query);
		}
		const count = list.childElementCount;
		const summary = [count === maxHits ? 'First ' + maxHits + ' matches' : count + (count === 1 ? ' match' : ' matches')];
		if (binary) summary.push(binary + ' binary skipped');
		if (large) summary.push(large + ' over size limit skipped');
		if (failed) summary.push(failed + ' unreadable skipped');
		if (partial) summary.push(partial + ' truncated');
		if (checked < files.length) summary.push((files.length - checked) + ' skipped at limit');
		note.textContent = summary.join(' · ') + '. ' + limits;
		highlight();
	}

	function render() {
		if (projectId !== S.project?.id) reset();
		const changed = tree !== S.project?.tree;
		tree = S.project?.tree;
		if (changed && !byContent) draw();
		else highlight();
	}

	function quick() {
		show();
		render();
		focusFilter(false, true);
	}

	input.oninput = () => { quickOpen = false; draw(); };
	input.onkeydown = e => {
		if (e.isComposing) return;
		if (e.key === 'Escape') {
			input.value = '';
			focusFilter(false);
		} else if (e.key === 'Enter') {
			if (byContent && !selected && input.value && S.project) {
				draw();
				note.textContent = 'Searching…';
				const token = generation, id = projectId, query = input.value.toLowerCase();
				// Serialize submissions too, since the file API cannot abort an in-flight read.
				pending = pending.then(() => search(token, id, query));
			} else selected?.click();
		} else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
			if (!byContent && !input.value && !quickOpen) focusFilter(false, true);
			else select(e.key === 'ArrowDown' ? selected?.nextElementSibling || list.firstElementChild :
				selected?.previousElementSibling || list.lastElementChild);
		} else return;
		e.preventDefault();
	};

	reset();
	return { render, quick, reset };
};
