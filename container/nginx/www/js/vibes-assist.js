'use strict';

window.createVibesAssist = function (Vibes, { editor, current, diagnostics, show }) {
	const { $, h, clear, S, post } = Vibes;
	const pane = clear($('viAssist'));
	const context = h('div.vi-context');
	const disclosure = h('div.vi-note');
	const mode = h('select.vb-input', { 'aria-label': 'Hugin mode', onchange: refresh },
		['Explain', 'Fix', 'Refactor', 'Edit'].map(label => h('option', { value: label.toLowerCase() }, label)));
	const instruction = h('textarea.vb-input', {
		rows: 3, maxlength: 2000, 'aria-label': 'Instructions for Hugin', placeholder: 'Optional instructions (Ctrl+Enter to send)'
	});
	const send = h('button.vb-btn.vb-btn-sm.vb-btn-accent', { type: 'button', onclick: submit }, 'Ask Hugin');
	const accept = h('button.vb-btn.vb-btn-sm.vb-btn-accent', { type: 'button', onclick: apply }, 'Accept');
	const discard = h('button.vb-btn.vb-btn-sm', { type: 'button', onclick: () => finish('') });
	const status = h('div.vi-note', { role: 'status' });
	const result = h('div.vi-result', { tabindex: 0, role: 'region', 'aria-label': 'Hugin response' });
	pane.append(h('div.vi-heading', 'Hugin'), context, disclosure, mode, instruction,
		h('div.vi-actions', send, accept, discard), status, result);

	const encoder = new TextEncoder();
	let active = null;
	let displayedFile = null;

	function target() {
		const file = current();
		if (!S.project?.id || !file || editor.session !== file.session) return null;
		const { path, session } = file;
		const range = editor.getSelectionRange().clone();
		const selected = !range.isEmpty();
		if (!selected) {
			const last = session.getLength() - 1;
			range.setStart(0, 0);
			range.setEnd(last, session.getLine(last).length);
		}
		const startLine = range.start.row + 1;
		const endLine = Math.max(startLine, range.end.row + (range.end.column ? 1 : 0));
		const location = path + ':' + startLine + (endLine > startLine ? '–' + endLine : '');
		return { id: S.project.id, file, path, session, range, selected, startLine, location, mode: mode.value };
	}

	function blockedReason(t) {
		if (!t) return 'Open a file to ask Hugin.';
		if (t.file.readOnly || editor.getReadOnly()) return 'Hugin needs an editable text file.';
		if (t.range.isEmpty()) return 'This file is empty.';
		const ai = S.state?.ai;
		const projectProvider = S.project.provider_id && S.project.effectiveModel;
		if (S.project.effectiveModel === '' || (!projectProvider && !ai?.ok)) {
			return ai?.reason || 'Choose an enabled AI provider and model for this Vibe.';
		}
		return '';
	}

	function valid(t) {
		return S.project?.id === t.id && current() === t.file && t.file.path === t.path &&
			t.file.session === t.session && editor.session === t.session &&
			!t.file.readOnly && !editor.getReadOnly();
	}

	function refresh() {
		if (active && !valid(active)) return changed();
		const t = active || target();
		if (displayedFile !== current()) {
			displayedFile = current();
			clearResponse('');
		}
		const model = S.project?.model || S.project?.effectiveModel || S.state?.ai?.model || 'Provider default';
		context.textContent = t ? t.location + ' · ' + model : model;
		const reason = blockedReason(t);
		disclosure.textContent = reason || 'Sends ' + (t.selected ? 'the selected text' : 'the entire file') +
			' and this file’s build diagnostics to the project’s AI provider.';
		const reviewing = typeof active?.replacement === 'string';
		send.disabled = !!active || !!reason;
		send.hidden = !!active;
		mode.disabled = !!active;
		accept.hidden = !reviewing;
		discard.hidden = !active;
		discard.textContent = reviewing ? 'Discard' : 'Cancel';
	}

	function clearResponse(message) {
		clear(result);
		result.hidden = true;
		status.textContent = message;
	}

	function finish(message) {
		if (active) active.session.off('change', changed);
		active = null;
		clearResponse(message);
		refresh();
	}

	function changed() {
		finish('The file or project changed. Ask Hugin again.');
	}

	function buildMessages() {
		const text = diagnostics().map(d => [d.line && (d.line + (d.col ? ':' + d.col : '')),
			d.severity, d.code, d.message].filter(Boolean).join(' ')).join('\n');
		const { read } = encoder.encodeInto(text, new Uint8Array(4000));
		return text.slice(0, read);
	}

	function preview(t, source, replacement) {
		const before = source.split(/\r\n?|\n/);
		const after = replacement.split(/\r\n?|\n/);
		let first = 0;
		while (first < before.length && before[first] === after[first]) first++;
		while (before.length > first && after.length > first && before.at(-1) === after.at(-1)) {
			before.pop();
			after.pop();
		}
		if (first === before.length && first === after.length) return finish('Hugin suggested no changes.');
		const line = t.startLine + first;
		const diff = ['@@ -' + line + ',' + (before.length - first) + ' +' + line + ',' + (after.length - first) + ' @@',
			...before.slice(first).map(s => '-' + s), ...after.slice(first).map(s => '+' + s)];
		Vibes.diff.render(diff.join('\n'), result);
		t.replacement = replacement;
		status.textContent = 'Review the change. Accepted edits stay unsaved.';
		refresh();
	}

	async function submit() {
		if (active) return;
		const t = target();
		if (blockedReason(t)) return refresh();
		const source = t.session.getTextRange(t.range);
		if (!source || source.length > 32768 || encoder.encode(source).length > 32768) {
			return finish('Select a non-empty passage of at most 32,768 bytes.');
		}
		active = t;
		t.session.on('change', changed);
		clearResponse('Waiting for Hugin…');
		refresh();
		try {
			const reply = await post('ideAssist', {
				id: t.id, path: t.path, mode: t.mode, instruction: instruction.value.slice(0, 2000),
				source, startLine: t.startLine, diagnostics: buildMessages()
			});
			if (active !== t) return;
			if (!valid(t)) return changed();
			if (t.mode === 'explain') {
				if (typeof reply.text !== 'string' || !reply.text.trim()) return finish('Hugin returned no explanation.');
				finish('Explanation for ' + t.location);
				result.textContent = reply.text;
			} else {
				if (typeof reply.replacement !== 'string' || !reply.replacement.trim()) return finish('Hugin returned no replacement.');
				preview(t, source, reply.replacement);
			}
			result.hidden = !result.firstChild;
			result.scrollTop = result.scrollLeft = 0;
		} catch (e) {
			if (active === t) finish(valid(t) ? e.message : 'The file or project changed.');
		}
	}

	function apply() {
		const t = active;
		if (typeof t?.replacement !== 'string') return;
		if (!valid(t)) return changed();
		// Detach the stale-response guard before our own change fires synchronously.
		finish('Applied to the buffer. Use Undo to revert or Save & commit to keep it.');
		t.session.markUndoGroup();
		t.session.replace(t.range, t.replacement);
		t.session.markUndoGroup();
		refresh();
	}

	instruction.addEventListener('keydown', e => {
		if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !e.isComposing) {
			e.preventDefault();
			e.stopPropagation();
			submit();
		}
	});

	function reset() {
		mode.value = 'explain';
		instruction.value = '';
		finish('');
	}

	function focus() {
		show();
		refresh();
		instruction.focus();
	}

	reset();
	return { refresh, reset, focus };
};
