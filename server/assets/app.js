/* SMS Gateway dashboard - Copyright (C) 2026 Masud Rana */
(function () {
	'use strict';
	const csrf = document.querySelector('meta[name=csrf]')?.content || '';
	const $ = (s, r) => (r || document).querySelector(s);
	const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
	/* theme switch: light / dark / auto, kept for a year in a cookie */
	$$('[data-theme-set]').forEach((b) => b.addEventListener('click', () => {
		const t = b.dataset.themeSet;
		document.documentElement.dataset.theme = t;
		document.cookie = 'sg_theme=' + t + '; path=/; max-age=31536000; SameSite=Lax';
		$$('[data-theme-set]').forEach((x) => x.classList.toggle('on', x === b));
	}));

	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

	/* SMS length counter (GSM-7 vs Unicode) */
	const GSM = '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
	const EXT = '^{}\\[~]|€\f';
	function count(text) {
		let gsm = true, sept = 0, units = 0;
		for (const ch of text) {
			units += ch.length;
			if (EXT.includes(ch)) sept += 2;
			else if (GSM.includes(ch)) sept += 1;
			else gsm = false;
		}
		const n = gsm ? sept : units, one = gsm ? 160 : 70, multi = gsm ? 153 : 67;
		const parts = n <= one ? 1 : Math.ceil(n / multi);
		return { n, parts, gsm, left: parts === 1 ? one - n : parts * multi - n };
	}
	$$('form[data-counter]').forEach((f) => {
		const ta = $('textarea', f), out = $('.counter', f);
		const upd = () => {
			const c = count(ta.value);
			out.textContent = `${c.n} chars · ${c.parts} SMS · ${c.left} left${c.gsm ? '' : ' · Unicode'}`;
			out.classList.toggle('red', c.parts > 3);
		};
		ta.addEventListener('input', upd); upd();
		ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) f.requestSubmit(); });
		f.addEventListener('submit', () => { const b = $('button', f); if (b) { b.disabled = true; b.textContent = 'Sending…'; } });
	});

	/* copy on click */
	$$('code.copy').forEach((c) => c.addEventListener('click', () => {
		navigator.clipboard?.writeText(c.textContent).then(() => { const o = c.textContent; c.textContent = '✓ copied'; setTimeout(() => (c.textContent = o), 900); });
	}));

	/* conversation: scroll to the newest message and mark as read */
	const bubbles = $('.bubbles');
	if (bubbles) bubbles.scrollTop = bubbles.scrollHeight;
	const head = $('.thread-head');
	if (head?.dataset.peer) {
		const fd = new FormData(); fd.append('a', 'read_peer'); fd.append('peer', head.dataset.peer); fd.append('csrf', csrf);
		fetch('?', { method: 'POST', body: fd });
	}

	/* unread badge + gentle refresh of the inbox */
	let lastId = null;
	if (csrf) setInterval(() => {
		fetch('?ajax=unread').then((r) => r.json()).then((d) => {
			const b = $('#unread');
			if (b) { b.textContent = d.unread; b.classList.toggle('hide', !d.unread); }
			if (lastId !== null && d.last_id > lastId && location.search.includes('p=inbox') && !document.activeElement?.matches('textarea,input'))
				location.reload();
			lastId = d.last_id;
		}).catch(() => {});
	}, 15000);

	/* USSD console */
	const uf = $('#ussd-form');
	if (uf) {
		const log = $('#ussd-log'), code = $('#ussd-code');
		const add = (cls, text) => { const d = document.createElement('div'); d.className = cls; d.innerHTML = esc(text); log.appendChild(d); log.scrollTop = log.scrollHeight; return d; };
		const run = (value) => {
			if (!value) return;
			if (log.querySelector('.muted')) log.innerHTML = '';
			if (value !== '__cancel') add('q', value);
			const wait = add('a', 'Waiting for the network'); wait.classList.add('dots');
			const fd = new FormData(uf); fd.set('a', 'ussd'); fd.set('code', value); fd.set('csrf', csrf);
			const btn = $('button', uf); btn.disabled = true;
			fetch('?', { method: 'POST', body: fd }).then((r) => r.json()).then((d) => {
				if (!d.ok) throw new Error(d.error || 'failed');
				poll(d.job.id, wait, Date.now());
			}).catch((e) => { wait.className = 'a err'; wait.textContent = e.message; btn.disabled = false; });
			code.value = ''; code.focus();
		};
		const poll = (id, el, start) => {
			fetch('?ajax=job&id=' + id).then((r) => r.json()).then((d) => {
				const j = d.job;
				if (j.status === 'done') {
					el.className = 'a' + (j.result?.session === 1 ? ' ask' : '');
					el.textContent = (j.result?.text || (j.type === 'ussd_cancel' ? 'Session ended.' : '(empty)')) + (j.result?.session === 1 ? '\n\n↩ Type your answer above' : '');
					$('button', uf).disabled = false;
				} else if (j.status === 'failed') {
					el.className = 'a err'; el.textContent = j.error || 'failed'; $('button', uf).disabled = false;
				} else if (Date.now() - start > 120000) {
					el.className = 'a err'; el.textContent = 'Still waiting for the router - it will run the job on its next check.'; $('button', uf).disabled = false;
				} else {
					el.textContent = j.status === 'queued' ? 'Waiting for the router to pick it up' : 'Router is dialling';
					setTimeout(() => poll(id, el, start), 1500);
				}
			}).catch(() => setTimeout(() => poll(id, el, start), 3000));
		};
		uf.addEventListener('submit', (e) => { e.preventDefault(); run(code.value.trim()); });
		$$('.chip').forEach((c) => c.addEventListener('click', () => run(c.dataset.code)));
		$('#ussd-cancel')?.addEventListener('click', () => run('__cancel'));
	}
})();
