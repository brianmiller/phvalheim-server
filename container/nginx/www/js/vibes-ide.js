'use strict';

window.createVibesIDE = function (Vibes) {
	const { $, h, clear, S, api, post, toast, fail } = Vibes;
	const limit = 512 * 1024;
	const files = new Map();
	const wide = { files: true, ai: true };
	let overlay = '';
	let root, editor, empty, assist, explorer;
	let active = null, loading = '', pending = 0, problems = [], projectId;

	const current = () => active;
	const buffer = path => files.get(path)?.dirty ? files.get(path).session.getValue() : null;
	const unsaved = () => Array.from(files.values()).some(f => f.dirty || f.saving);

	function canLeave() {
		return !unsaved() || window.confirm('Leave this Vibe and discard unsaved changes?');
	}

	function status() {
		const f = active;
		$('viSave').disabled = !f || f.readOnly || !f.dirty || f.saving;
		$('viFind').disabled = !f;
		$('viReplace').disabled = !f || f.readOnly;
		const parts = [];
		if (loading) parts.push('Loading ' + loading + '…');
		if (f) {
			const pos = editor.getCursorPosition();
			parts.push(f.path, f.lang, 'Ln ' + (pos.row + 1) + ', Col ' + (pos.column + 1));
			if (f.readOnly) parts.push('Read only · ' + f.reason);
			if (f.dirty) parts.push('Unsaved');
			if (f.saving) parts.push('Saving…');
		}
		$('viStatus').textContent = parts.join(' · ') || 'No file open';
	}

	function changed(f) {
		const dirty = f.session.getValue() !== f.saved;
		if (dirty !== f.dirty) {
			f.dirty = dirty;
			f.label.textContent = f.path.split('/').pop() + (dirty ? ' ●' : '');
		}
		if (f === active) { status(); assist.refresh(); }
	}

	function loadContent(f, data) {
		const { session } = f;
		const text = data.binary ? '' : data.content;
		f.reason = data.binary ? 'Binary file' : data.truncated || data.size > limit ? 'Over 512 KiB' : '';
		f.readOnly = !!f.reason;
		f.revision = data.revision;
		if (f.saved === undefined) {
			session.setValue(text);
		} else {
			// A replacement keeps undo history when Hugin or Git updates a clean file.
			const selection = session.selection.toJSON(), top = session.getScrollTop();
			const last = session.getLength() - 1;
			session.markUndoGroup();
			session.replace(new window.ace.Range(0, 0, last, session.getLine(last).length), text);
			session.markUndoGroup();
			session.selection.fromJSON(selection);
			session.setScrollTop(top);
		}
		f.saved = session.getValue();
		if (active === f) editor.setReadOnly(f.readOnly);
	}

	async function refreshFile(f) {
		if (f.dirty || f.saving) return;
		const id = S.project.id, path = f.path, request = ++f.read;
		const valid = () => S.project?.id === id && files.get(path) === f && request === f.read && !f.dirty;
		try {
			const data = await api('file', { id, path });
			if (!valid() || data.revision === f.revision) return;
			loadContent(f, data);
			changed(f);
		} catch (e) {
			if (valid()) fail(e, 'Could not refresh ' + path);
		}
	}

	function createFile(path, data) {
		const session = window.ace.createEditSession('');
		session.setUseWorker(false);
		const lang = data.lang === 'shell' ? 'sh' : /\.ini$/i.test(path) ? 'ini' : data.lang;
		const mode = ['csharp', 'json', 'xml', 'markdown', 'ini', 'yaml', 'sh'].includes(lang) ? lang : 'text';
		session.setMode('ace/mode/' + mode);
		const f = { path, session, lang: mode, read: 0, dirty: false, saving: false };
		loadContent(f, data);
		annotate(f);
		f.label = h('button', { type: 'button', title: path, onclick: () => openFile(path) }, path.split('/').pop());
		f.tab = h('div.vi-tab', f.label, h('button', { type: 'button', title: 'Close ' + path,
			'aria-label': 'Close ' + path, onclick: () => closeFile(f) }, '×'));
		$('viTabs').appendChild(f.tab);
		files.set(path, f);
		session.on('change', () => changed(f));
		return f;
	}

	function activate(f, line, col) {
		if (f !== active && editor.searchBox?.active) editor.searchBox.hide();
		active?.tab.classList.remove('active');
		active = f;
		editor.setSession(f ? f.session : empty);
		editor.setReadOnly(!f || f.readOnly);
		$('viEditor').hidden = !f;
		$('viEmpty').hidden = !!f;
		if (f) {
			f.tab.classList.add('active');
			f.tab.scrollIntoView({ block: 'nearest', inline: 'nearest' });
			resize();
			if (line > 0) {
				editor.gotoLine(Number(line), Math.max(0, (col || 1) - 1));
				// Ace's visible rows can still describe the previous session until the next frame.
				const request = pending, id = projectId, target = editor.getCursorPosition();
				requestAnimationFrame(() => {
					if (request !== pending || S.project?.id !== id || active !== f ||
						editor.session !== f.session || Vibes.tabs.current() !== 'code') return;
					const pos = editor.getCursorPosition();
					if (pos.row === target.row && pos.column === target.column) {
						editor.renderer.scrollCursorIntoView(pos, 0.5);
					}
				});
			}
			if (Vibes.tabs.current() === 'code') editor.focus();
		}
		status();
		explorer.render();
		assist.refresh();
	}

	async function openFile(path, line, col) {
		if (!path || !S.project || S.project.loading) return;
		selectProject();
		const id = S.project.id, request = ++pending;
		Vibes.tabs.show('code');
		let f = files.get(path);
		loading = f ? '' : path;
		status();
		try {
			if (!f) {
				const data = await api('file', { id, path });
				if (request !== pending || S.project?.id !== id) return;
				f = createFile(path, data);
			}
			loading = '';
			overlay = '';
			activate(f, line, col);
		} catch (e) {
			if (request !== pending || S.project?.id !== id) return;
			loading = '';
			status();
			fail(e, 'Could not open ' + path);
		}
	}

	function closeFile(f) {
		if ((f.dirty || f.saving) && !window.confirm('Discard unsaved changes to ' + f.path + '?')) return;
		files.delete(f.path);
		f.tab.remove();
		if (f === active) activate(Array.from(files.values()).pop() || null);
		f.session.destroy();
	}

	async function save() {
		const f = active;
		if (!f || f.readOnly || f.saving || !f.dirty || S.project?.id !== projectId) return;
		const id = projectId, { path, revision } = f, content = f.session.getValue();
		if (!revision) return toast('err', 'Missing file revision. Reopen the file before saving.');
		if (new TextEncoder().encode(content).length > limit || content.includes('\0')) {
			toast('err', 'Only text files up to 512 KiB can be saved.');
			return;
		}
		++f.read;
		f.saving = true;
		status();
		try {
			const r = await post('saveFile', { id, path, content, revision });
			if (S.project?.id !== id || files.get(path) !== f) return;
			f.revision = r.revision;
			f.saved = content;
			changed(f);
			const c = r.commit;
			if (c && !c.ok) toast('err', path + ' saved but the commit failed: ' + c.error);
			else toast('ok', path + ' saved' + (c?.hash ? ' and committed (' + c.hash.slice(0, 7) + ')' : c ? ', nothing to commit' : '') + '.');
			Vibes.historyTab.render(true);
		} catch (e) {
			if (S.project?.id === id && files.get(path) === f) fail(e, 'Not saved');
		} finally {
			f.saving = false;
			if (active === f) status();
		}
	}

	function reset() {
		++pending;
		projectId = undefined;
		loading = '';
		overlay = '';
		root.classList.remove('vi-focus');
		$('viIssues').hidden = true;
		activate(null);
		if (editor.searchBox) {
			editor.searchBox.searchInput.value = '';
			editor.searchBox.replaceInput.value = '';
		}
		for (const f of files.values()) f.session.destroy();
		files.clear();
		clear($('viTabs'));
		diagnostics(null);
		explorer.reset();
		assist.reset();
		resize();
	}

	function pane(name, show) {
		if (root.classList.contains('vi-narrow')) overlay = show ? name : '';
		else wide[name] = show;
		resize();
	}

	function resize() {
		const width = root.clientWidth;
		if (!width) return;
		const narrow = width < 800;
		if (!narrow) overlay = '';
		root.classList.toggle('vi-narrow', narrow);
		for (const name of ['files', 'ai']) {
			const visible = narrow ? overlay === name : wide[name];
			root.classList.toggle('vi-no-' + name, !visible);
			$(name === 'files' ? 'viFiles' : 'viHugin').setAttribute('aria-expanded', visible);
		}
		$('viFocus').setAttribute('aria-pressed', root.classList.contains('vi-focus'));
		$('viProblems').setAttribute('aria-expanded', !$('viIssues').hidden);
		editor.resize();
	}

	function splitter(id, panel, variable, direction) {
		const bar = $(id), side = $(panel);
		let start, width;
		function move(size) {
			const value = Math.round(Math.max(140, Math.min(root.clientWidth * 0.5, size)));
			root.style.setProperty(variable, value + 'px');
			resize();
		}
		bar.onpointerdown = e => {
			if (e.button !== 0) return;
			start = e.clientX;
			width = side.offsetWidth;
			bar.setPointerCapture(e.pointerId);
		};
		bar.onpointermove = e => {
			if (bar.hasPointerCapture(e.pointerId)) move(width + direction * (e.clientX - start));
		};
		bar.onkeydown = e => {
			if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
			e.preventDefault();
			move(side.offsetWidth + direction * (e.key === 'ArrowRight' ? 16 : -16));
		};
		new ResizeObserver(() => {
			if (!side.offsetWidth) return;
			bar.setAttribute('aria-valuemin', 140);
			bar.setAttribute('aria-valuemax', Math.round(root.clientWidth * 0.5));
			bar.setAttribute('aria-valuenow', side.offsetWidth);
		}).observe(side);
	}

	function shortcuts(e) {
		if (e.isComposing || Vibes.tabs.current() !== 'code' || !root.clientWidth || document.querySelector('.mods-modal-overlay.show')) return;
		if (e.key === 'Escape' && root.classList.contains('vi-focus')) {
			root.classList.remove('vi-focus');
			resize();
		} else if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey) {
			const key = e.key.toLowerCase();
			if (key === 's') save();
			else if (key === 'k') assist.focus();
			else if (key === 'p') explorer.quick();
			else return;
		} else return;
		e.preventDefault();
		e.stopPropagation();
	}

	function selectProject() {
		if (projectId !== undefined && projectId !== S.project.id) reset();
		projectId = S.project.id;
	}

	function render() {
		if (!S.project || S.project.loading) return;
		selectProject();
		explorer.render();
		diagnostics(S.project.lastBuild);
		for (const f of files.values()) refreshFile(f);
		resize();
	}

	function forFile(path) { return problems.filter(d => d.file === path); }

	function annotate(f) {
		f.session.setAnnotations(forFile(f.path).filter(d => d.line > 0).map(d => ({
			row: d.line - 1, column: Math.max(0, (d.col || 1) - 1), type: d.severity,
			text: [d.code, d.message].filter(Boolean).join(' ')
		})));
	}

	function diagnostics(build) {
		const list = clear($('viIssues')), seen = new Set();
		problems = [];
		for (const d of [...(build?.errors || []), ...(build?.diagnostics || [])]) {
			const severity = d.severity === 'warning' ? 'warning' : 'error';
			const key = JSON.stringify([d.file, d.line, d.col, d.code, d.message, severity]);
			if (seen.has(key)) continue;
			seen.add(key);
			problems.push({ ...d, severity });
			const location = [d.file, d.line, d.col].filter(Boolean).join(':');
			list.appendChild(h('button.vi-issue.' + severity, { type: 'button', disabled: !d.file,
				onclick: () => openFile(d.file, d.line, d.col) },
				h('span.code', d.code || severity), ' ', h('span.loc', location), ' ', h('span.msg', d.message || '')));
		}
		if (!problems.length) list.appendChild(h('div.vi-note', build ? 'No build problems.' : 'No build yet.'));
		$('viProblems').textContent = 'Problems' + (problems.length ? ' (' + problems.length + ')' : '');
		for (const f of files.values()) annotate(f);
		assist.refresh();
	}

	function wire() {
		root = $('vbIde');
		window.ace.config.set('basePath', '/js/ace');
		editor = window.ace.edit($('viEditor'));
		empty = editor.session;
		const tools = window.ace.require('ace/ext/language_tools');
		editor.completers = [tools.textCompleter, tools.keyWordCompleter];
		editor.setOptions({ useWorker: false, enableSnippets: false, enableBasicAutocompletion: true,
			enableLiveAutocompletion: true, showFoldWidgets: true, showLineNumbers: true });
		editor.setTheme('ace/theme/tomorrow_night');
		assist = window.createVibesAssist(Vibes, { editor, current,
			diagnostics: () => active ? forFile(active.path) : [], show: () => pane('ai', true) });
		explorer = window.createVibesExplorer(Vibes, { openFile, current, buffer, show: () => pane('files', true) });
		$('viSave').onclick = save;
		$('viQuick').onclick = explorer.quick;
		$('viFind').onclick = () => editor.execCommand('find');
		$('viReplace').onclick = () => editor.execCommand('replace');
		$('viFiles').onclick = () => pane('files', root.classList.contains('vi-no-files'));
		$('viHugin').onclick = () => {
			if (root.classList.contains('vi-no-ai')) assist.focus();
			else pane('ai', false);
		};
		$('viFocus').onclick = () => { root.classList.toggle('vi-focus'); resize(); };
		$('viProblems').onclick = () => { $('viIssues').hidden = !$('viIssues').hidden; resize(); };
		splitter('viLeft', 'viExplorer', '--vi-left', 1);
		splitter('viRight', 'viAssist', '--vi-right', -1);
		const observer = new ResizeObserver(resize);
		observer.observe(root);
		observer.observe($('viEditor'));
		document.addEventListener('keydown', shortcuts, true);
		editor.on('changeSelection', () => { status(); assist.refresh(); });
		window.addEventListener('beforeunload', e => {
			if (unsaved()) { e.preventDefault(); e.returnValue = ''; }
		});
		activate(null);
		resize();
	}

	return { wire, render, openFile, diagnostics, canLeave, reset, resize };
};
