/* SMS Gateway dashboard - Copyright (C) 2026 Masud Rana - SPDX-License-Identifier: GPL-2.0-only
 *
 * Pages are rendered by PHP. This script makes them feel like an app:
 * links and forms load in the background and only the content area is
 * swapped, so the shell never reloads.
 */
(function () {
	'use strict';
	const $ = (s, r) => (r || document).querySelector(s);
	const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
	const csrf = () => $('meta[name=csrf]')?.content || '';
	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
	const icon = (n) => `<svg class="ic" aria-hidden="true"><use href="#i-${n}"/></svg>`;

	/* ---------- feedback ---------- */
	function toast(msg, kind) {
		const box = $('#toasts');
		if (!box || !msg) return;
		const t = document.createElement('div');
		t.className = 'toast' + (kind === 'err' ? ' err' : '');
		t.innerHTML = icon(kind === 'err' ? 'x' : 'check') + '<span>' + esc(msg) + '</span>';
		box.appendChild(t);
		setTimeout(() => { t.style.transition = 'opacity .3s'; t.style.opacity = '0'; setTimeout(() => t.remove(), 320); }, kind === 'err' ? 5000 : 2600);
	}

	function ask(question) {
		return new Promise((done) => {
			const w = document.createElement('div');
			w.className = 'dialog-wrap';
			w.innerHTML = `<div class="dialog" role="alertdialog" aria-modal="true"><p>${esc(question)}</p>
				<div class="actions"><button class="btn ghost" data-no>Cancel</button><button class="btn primary" data-yes>Yes</button></div></div>`;
			const close = (v) => { w.remove(); done(v); };
			w.addEventListener('click', (e) => { if (e.target === w || e.target.closest('[data-no]')) close(false); if (e.target.closest('[data-yes]')) close(true); });
			document.addEventListener('keydown', function k(e) { if (e.key === 'Escape') { document.removeEventListener('keydown', k); close(false); } });
			document.body.appendChild(w);
			$('[data-yes]', w).focus();
		});
	}

	const bar = () => $('#progress');
	function busy(on) {
		const b = bar(); if (!b) return;
		if (on) { b.className = ''; void b.offsetWidth; b.className = 'run'; }
		else { b.className = 'done'; setTimeout(() => { b.className = ''; }, 350); }
	}

	/* ---------- navigation without page loads ---------- */
	const sameApp = (url) => url.origin === location.origin && url.pathname === location.pathname;

	async function load(url, opts = {}) {
		busy(true);
		try {
			const r = await fetch(url, { method: opts.method || 'GET', body: opts.body, credentials: 'same-origin', headers: { 'X-SPA': '1' } });
			const ctype = r.headers.get('content-type') || '';
			if (ctype.includes('application/json')) {
				const d = await r.json();
				toast(d.ok ? 'Done' : (d.error || 'Something went wrong'), d.ok ? 'ok' : 'err');
				return;
			}
			const html = await r.text();
			const doc = new DOMParser().parseFromString(html, 'text/html');
			/* signed out, or a page without the app shell: load it for real */
			if (!$('#view', doc) || !$('#view')) { location.href = r.url; return; }
			swap(doc, r.url, opts);
		} catch (e) {
			toast(navigator.onLine ? 'Could not reach the server. Try again.' : 'You are offline.', 'err');
		} finally {
			busy(false);
		}
	}

	function swap(doc, finalUrl, opts) {
		const view = $('#view'), next = $('#view', doc);
		const keepScroll = opts.keepScroll;
		const y = window.scrollY;
		view.innerHTML = next.innerHTML;
		view.classList.remove('swap'); void view.offsetWidth;
		if (!keepScroll) view.classList.add('swap');
		document.title = doc.title;
		$('.bar').innerHTML = $('.bar', doc).innerHTML;
		const page = doc.body.dataset.page;
		document.body.dataset.page = page;
		$$('[data-nav]').forEach((a) => {
			const on = a.dataset.nav === page;
			a.classList.toggle('on', on);
			on ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current');
		});
		$('.tabbar .more')?.classList.toggle('on', !!$(`.sheet [data-nav="${page}"]`));
		const n = $('[data-unread]', doc)?.textContent || '0';
		setUnread(+n);
		const m = $('meta[name=csrf]', doc);
		if (m) $('meta[name=csrf]').content = m.content;
		if (opts.push !== false && finalUrl !== location.href) history.pushState({}, '', finalUrl);
		else if (opts.replace) history.replaceState({}, '', finalUrl);
		closeSheet();
		window.scrollTo(0, keepScroll ? y : 0);
		init(view);
	}

	document.addEventListener('click', (e) => {
		const a = e.target.closest('a[href]');
		if (!a || a.hasAttribute('data-native') || a.target || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
		const url = new URL(a.href, location.href);
		if (!sameApp(url)) return;
		e.preventDefault();
		load(url.href);
	});

	document.addEventListener('submit', async (e) => {
		const f = e.target;
		if (f.hasAttribute('data-native') || f.id === 'ussd-form') return;
		e.preventDefault();
		if (f.dataset.confirm && !(await ask(f.dataset.confirm))) return;
		const btn = $('button:not([type=button])', f);
		if (btn) btn.disabled = true;
		const method = (f.getAttribute('method') || 'get').toUpperCase();
		if (method === 'GET') {
			const u = new URL(f.action || location.href);
			u.search = new URLSearchParams(new FormData(f)).toString();
			await load(u.href);
		} else {
			await load(f.action || location.href, { method: 'POST', body: new FormData(f) });
		}
		if (btn && btn.isConnected) btn.disabled = false;
	});

	window.addEventListener('popstate', () => load(location.href, { push: false }));

	/* ---------- More sheet ---------- */
	function closeSheet() { $$('.sheet').forEach((s) => (s.hidden = true)); }
	document.addEventListener('click', (e) => {
		const b = e.target.closest('[data-sheet]');
		if (b) { $('#sheet-' + b.dataset.sheet).hidden = false; return; }
		if (e.target.classList?.contains('sheet')) closeSheet();
	});
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeSheet(); });

	/* ---------- theme ---------- */
	document.addEventListener('click', (e) => {
		const b = e.target.closest('[data-theme-set]');
		if (!b) return;
		const t = b.dataset.themeSet;
		document.documentElement.dataset.theme = t;
		document.cookie = 'sg_theme=' + t + '; path=/; max-age=31536000; SameSite=Lax';
		$$('[data-theme-set]').forEach((x) => x.classList.toggle('on', x.dataset.themeSet === t));
		const dark = t === 'dark' || (t === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
		$('meta[name=theme-color]')?.setAttribute('content', dark ? '#15201d' : '#0f7b6c');
	});

	/* ---------- copy ---------- */
	document.addEventListener('click', (e) => {
		const c = e.target.closest('[data-copy]');
		if (!c) return;
		navigator.clipboard?.writeText(c.dataset.copy).then(() => {
			c.classList.add('done'); toast('Copied');
			setTimeout(() => c.classList.remove('done'), 1200);
		});
	});

	/* ---------- unread badge ---------- */
	function setUnread(n) {
		$$('[data-unread]').forEach((b) => { b.textContent = n; b.hidden = !n; });
	}
	let lastId = null;
	function checkNew() {
		if (!csrf() || document.hidden) return;
		fetch('?ajax=unread', { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
			setUnread(d.unread);
			const typing = document.activeElement?.matches('textarea,input');
			if (lastId !== null && d.last_id > lastId && !typing && ['inbox', 'dashboard'].includes(document.body.dataset.page))
				load(location.href, { push: false, keepScroll: true });
			lastId = d.last_id;
		}).catch(() => {});
	}
	setInterval(checkNew, 10000);
	document.addEventListener('visibilitychange', checkNew);

	/* ---------- SMS length ---------- */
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

	/* ---------- per-page setup, run after every swap ---------- */
	function init(root) {
		$$('.flash', root).forEach((f) => { toast(f.textContent, f.dataset.kind); f.remove(); });

		$$('form[data-counter]', root).forEach((f) => {
			const ta = $('textarea', f), out = $('.counter', f);
			const grow = () => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight + 2, 180) + 'px'; };
			const upd = () => {
				const c = count(ta.value);
				out.textContent = ta.value ? `${c.left} left, ${c.parts} SMS${c.gsm ? '' : ', Unicode'}` : '0 characters';
				out.classList.toggle('warn', c.parts > 3);
				grow();
			};
			ta.addEventListener('input', upd); upd();
			ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) f.requestSubmit(); });
		});

		const bubbles = $('.bubbles', root);
		if (bubbles) bubbles.scrollTop = bubbles.scrollHeight;
		const head = $('.conv-head', root);
		if (head?.dataset.peer) {
			const fd = new FormData(); fd.append('a', 'read_peer'); fd.append('peer', head.dataset.peer); fd.append('csrf', csrf());
			fetch('?', { method: 'POST', body: fd, credentials: 'same-origin' }).then(() => checkNew()).catch(() => {});
		}

		ussd(root);
		installUi();
	}

	/* ---------- USSD console ---------- */
	function ussd(root) {
		const uf = $('#ussd-form', root);
		if (!uf) return;
		const log = $('#ussd-log', root), code = $('#ussd-code', root), btn = $('button', uf);
		const add = (cls, text) => {
			const d = document.createElement('div'); d.className = cls; d.textContent = text;
			log.appendChild(d); log.scrollTop = log.scrollHeight; return d;
		};
		const run = (value) => {
			if (!value) return;
			$('.hint', log)?.remove();
			if (value !== '__cancel') add('q', value);
			const wait = add('a wait', 'Waiting for the router');
			const fd = new FormData(uf); fd.set('a', 'ussd'); fd.set('code', value); fd.set('csrf', csrf());
			btn.disabled = true;
			fetch('?', { method: 'POST', body: fd, credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
				if (!d.ok) throw new Error(d.error || 'Not sent');
				poll(d.job.id, wait, Date.now());
			}).catch((e) => { wait.className = 'a err'; wait.textContent = e.message; btn.disabled = false; });
			code.value = ''; code.focus();
		};
		const poll = (id, el, start) => {
			fetch('?ajax=job&id=' + id, { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
				const j = d.job;
				if (!el.isConnected) return;
				if (j.status === 'done') {
					const asks = j.result?.session === 1;
					el.className = 'a' + (asks ? ' ask' : '');
					el.textContent = (j.result?.text || (j.type === 'ussd_cancel' ? 'Session ended.' : 'No text in the answer.')) + (asks ? '\n\nType your answer and press Dial.' : '');
					btn.disabled = false;
				} else if (j.status === 'failed') {
					el.className = 'a err'; el.textContent = j.error || 'Failed'; btn.disabled = false;
				} else if (Date.now() - start > 120000) {
					el.className = 'a err'; el.textContent = 'The router has not picked this up yet. It runs it on its next check.'; btn.disabled = false;
				} else {
					el.textContent = j.status === 'queued' ? 'Waiting for the router' : 'Dialling';
					setTimeout(() => poll(id, el, start), 1200);
				}
			}).catch(() => setTimeout(() => poll(id, el, start), 3000));
		};
		uf.addEventListener('submit', (e) => { e.preventDefault(); run(code.value.trim()); });
		$$('.chip[data-code]', root).forEach((c) => c.addEventListener('click', () => run(c.dataset.code)));
		$('#ussd-cancel', root)?.addEventListener('click', () => run('__cancel'));
	}

	/* ---------- installable app ---------- */
	let installEvt = null;
	window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installEvt = e; installUi(); });
	window.addEventListener('appinstalled', () => { installEvt = null; installUi(); toast('Installed'); });
	function installUi() {
		$$('[data-install]').forEach((b) => (b.hidden = !installEvt));
		$$('[data-install-panel]').forEach((p) => (p.hidden = !installEvt));
	}
	document.addEventListener('click', async (e) => {
		if (!e.target.closest('[data-install]') || !installEvt) return;
		installEvt.prompt();
		await installEvt.userChoice;
		installEvt = null; installUi();
	});
	if ('serviceWorker' in navigator && location.protocol === 'https:')
		navigator.serviceWorker.register('sw.js').catch(() => {});

	init(document);
})();
