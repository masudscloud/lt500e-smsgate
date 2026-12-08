/* SMS Gateway dashboard - Copyright (C) 2026 Masud Rana - SPDX-License-Identifier: GPL-2.0-only
 *
 * Pages are rendered by PHP. This script makes them behave like an app:
 *  - a tap switches the tab at once and shows the page from memory (or a
 *    skeleton the first time), then the fresh page is fetched in the
 *    background and swapped in quietly;
 *  - the main pages are loaded ahead of time, and any link is loaded the
 *    moment a finger touches it;
 *  - sending and deleting update the screen before the server answers.
 */
(function () {
	'use strict';
	const $ = (s, r) => (r || document).querySelector(s);
	const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
	const csrf = () => $('meta[name=csrf]')?.content || '';
	const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
	const icon = (n) => `<svg class="ic" aria-hidden="true"><use href="#i-${n}"/></svg>`;
	const inApp = !!$('#view') && !!$('.bar');

	/* ---------- feedback ---------- */
	function toast(msg, kind) {
		const box = $('#toasts');
		if (!box || !msg) return;
		const t = document.createElement('div');
		t.className = 'toast' + (kind === 'err' ? ' err' : '');
		t.innerHTML = icon(kind === 'err' ? 'alert' : 'check') + '<span>' + esc(msg) + '</span>';
		box.appendChild(t);
		setTimeout(() => { t.style.transition = 'opacity .3s'; t.style.opacity = '0'; setTimeout(() => t.remove(), 320); }, kind === 'err' ? 5000 : 2400);
	}

	function ask(question) {
		return new Promise((done) => {
			const w = document.createElement('div');
			w.className = 'dialog-wrap';
			w.innerHTML = `<div class="dialog" role="alertdialog" aria-modal="true"><p>${esc(question)}</p>
				<div class="actions"><button class="btn ghost" data-no>Cancel</button><button class="btn primary" data-yes>Yes</button></div></div>`;
			const close = (v) => { document.removeEventListener('keydown', k); w.remove(); done(v); };
			const k = (e) => { if (e.key === 'Escape') close(false); };
			w.addEventListener('click', (e) => { if (e.target === w || e.target.closest('[data-no]')) close(false); if (e.target.closest('[data-yes]')) close(true); });
			document.addEventListener('keydown', k);
			document.body.appendChild(w);
			$('[data-yes]', w).focus();
		});
	}

	function busy(on) {
		const b = $('#progress'); if (!b) return;
		if (on) { b.className = ''; void b.offsetWidth; b.className = 'run'; }
		else if (b.className === 'run') { b.className = 'done'; setTimeout(() => { b.className = ''; }, 350); }
	}

	/* ---------- page cache ---------- */
	const cache = new Map();      // url -> page
	const inflight = new Map();   // url -> Promise<page>
	const norm = (u) => { const x = new URL(u, location.href); x.hash = ''; return x.href; };
	const sameApp = (url) => url.origin === location.origin && url.pathname === location.pathname;
	const pageOf = (u) => new URL(u, location.href).searchParams.get('p') || 'dashboard';

	function remember(p) {
		cache.delete(p.url);
		cache.set(p.url, p);
		if (cache.size > 40) cache.delete(cache.keys().next().value);
	}

	/* fetch a page; resolves to {url, title, page, bar, view, flash, unread} */
	function fetchPage(url, prefetch) {
		const k = norm(url);
		if (inflight.has(k)) return inflight.get(k);
		const headers = { 'X-SPA': '1' };
		if (prefetch) headers['X-Prefetch'] = '1';
		const p = fetch(k, { credentials: 'same-origin', headers }).then(async (r) => {
			if (r.status >= 500) throw new Error('server error ' + r.status);
			const html = await r.text();
			const doc = new DOMParser().parseFromString(html, 'text/html');
			const view = $('#view', doc);
			if (!view) return { url: r.url, signedOut: true };
			const flash = $$('.flash', view).map((f) => { f.remove(); return [f.textContent, f.dataset.kind]; });
			const page = {
				url: norm(r.url), title: doc.title, page: doc.body.dataset.page,
				bar: $('.bar', doc)?.innerHTML || '', view: view.innerHTML, flash,
				unread: +($('[data-unread]', doc)?.textContent || 0), csrf: $('meta[name=csrf]', doc)?.content, t: Date.now()
			};
			remember(page);
			if (page.url !== k) remember({ ...page, url: k });
			return page;
		}).finally(() => inflight.delete(k));
		inflight.set(k, p);
		return p;
	}

	function prefetch(url) {
		const k = norm(url), c = cache.get(k);
		if (c && Date.now() - c.t < 15000) return;
		fetchPage(k, true).catch(() => {});
	}

	/* ---------- skeletons ---------- */
	const L = (w, cls) => `<i class="sk${cls ? ' ' + cls : ''}" style="width:${w}%"></i>`;
	const row = () => `<div class="sk-row"><i class="sk c"></i><div>${L(30 + Math.random() * 25, 't')}${L(55 + Math.random() * 35)}</div></div>`;
	const rows = (n) => Array.from({ length: n }, row).join('');
	function skeleton(url) {
		const u = new URL(url, location.href), p = pageOf(url), s = u.searchParams;
		if (p === 'inbox' && s.get('peer')) {
			const threads = $('.chat .threads');
			const bub = `<div class="bubbles">${['', 'r', '', '', 'r'].map((c) => `<i class="sk sk-bub ${c}"></i>`).join('')}</div>`;
			return `<div class="chat open"><div class="threads">${threads ? threads.innerHTML : ''}</div><div class="conversation">${bub}</div></div>`;
		}
		switch (p) {
		case 'dashboard':
			return `<div class="sk-hero"><i class="sk blk"></i></div><div class="facts">${Array.from({ length: 4 }, () => `<a>${L(90, 't')}${L(60)}</a>`).join('')}</div><section class="panel">${rows(5)}</section>`;
		case 'inbox':
			return `<div class="chat"><div class="threads"><div class="threads-top"><div class="search">${L(100, 't')}</div></div>${rows(8)}</div><div class="conversation"></div></div>`;
		case 'devices':
			return `<div class="grid-cards">${'<div class="sk-card"><i class="sk blk"></i></div>'.repeat(3)}</div>`;
		case 'ussd':
			return `<div class="cols"><section class="panel ussd-panel"><div class="sk-hero"><i class="sk blk"></i></div>${L(100, 't')}</section><section class="panel">${rows(4)}</section></div>`;
		default:
			return `<section class="panel">${rows(7)}</section>`;
		}
	}

	function backFor(url) {
		const u = new URL(url, location.href), p = pageOf(url);
		if (p === 'inbox' && u.searchParams.get('peer')) {
			const q = new URLSearchParams({ p: 'inbox' });
			['dev', 'q'].forEach((k) => u.searchParams.get(k) && q.set(k, u.searchParams.get(k)));
			return '?' + q;
		}
		if (p === 'devices' && (u.searchParams.has('edit') || u.searchParams.has('add'))) return '?p=devices';
		return '';
	}

	/* ---------- painting ---------- */
	let dirty = false;   // the person has started using the page that is on screen
	function setPage(page) {
		document.body.dataset.page = page;
		$$('[data-nav]').forEach((a) => {
			const on = a.dataset.nav === page;
			a.classList.toggle('on', on);
			on ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current');
		});
		$('.tabbar .more')?.classList.toggle('on', !!$(`.sheet [data-nav="${page}"]`));
	}

	function paint(p, o = {}) {
		const view = $('#view');
		const tScroll = $('.threads')?.scrollTop;
		view.innerHTML = p.view;
		$('.bar').innerHTML = p.bar;
		document.title = p.title;
		setPage(p.page);
		if (p.csrf) $('meta[name=csrf]').content = p.csrf;
		if (p.unread !== undefined) setUnread(p.unread);
		if (o.push) history.pushState({}, '', p.url);
		else if (o.replace) history.replaceState({}, '', p.url);
		closeSheet();
		if (o.quiet) { if (tScroll && $('.threads')) $('.threads').scrollTop = tScroll; }
		else {
			view.classList.remove('enter'); void view.offsetWidth; view.classList.add('enter');
			if (!o.keepScroll) window.scrollTo(0, 0);
			if (o.keepThreads && tScroll && $('.threads')) $('.threads').scrollTop = tScroll;
		}
		dirty = false;
		if (!o.skeleton) {
			(p.flash || []).forEach(([m, k]) => toast(m, k));
			init(view);
		}
	}

	const titles = {};
	$$('[data-nav]').forEach((a) => { titles[a.dataset.nav] = a.dataset.title; });

	let navId = 0;
	async function go(url, o = {}) {
		const id = ++navId;
		const k = norm(url);
		if (!o.title) o.title = titles[pageOf(k)] || '';
		const hit = cache.get(k);
		const sameChat = pageOf(k) === 'inbox' && document.body.dataset.page === 'inbox';
		if (hit) {
			paint(hit, { push: o.push !== false, keepThreads: sameChat });
			if (Date.now() - hit.t < 3000) return;          // just loaded: nothing to refresh
		} else {
			paint({ url: k, title: document.title, page: pageOf(k), view: skeleton(k),
				bar: (backFor(k) ? `<a class="icon-btn back" href="${esc(backFor(k))}" aria-label="Back">${icon('back')}</a>` : '')
					+ `<h1>${esc(o.title || '')}</h1><div class="bar-actions"></div>` },
			{ push: o.push !== false, skeleton: true, keepThreads: sameChat });
			busy(true);
		}
		try {
			const p = await fetchPage(k);
			if (id !== navId) return;                        // the person moved on
			if (p.signedOut) { location.href = p.url; return; }
			if (hit && p.view === hit.view && p.bar === hit.bar) { setUnread(p.unread); return; }
			if (hit && dirty) return;                        // do not disturb typing; the cache is fresh now
			paint(p, { replace: p.url !== k || !hit, quiet: !!hit, keepScroll: !!hit, keepThreads: sameChat });
		} catch (e) {
			if (id !== navId) return;
			if (!hit) $('#view').innerHTML = `<div class="empty"><span class="empty-ic">${icon('alert')}</span><h3>Could not load this page</h3><p>${navigator.onLine ? 'The server did not answer.' : 'You are offline.'}</p><a class="btn primary" href="${esc(k)}">Try again</a></div>`;
			toast(navigator.onLine ? 'Could not reach the server.' : 'You are offline.', 'err');
		} finally {
			if (id === navId) busy(false);
		}
	}

	/* reload what is on screen without moving anything */
	async function refresh() {
		const k = norm(location.href);
		try {
			const p = await fetchPage(k);
			if (norm(location.href) !== k || p.signedOut || dirty) return;
			if ($('#view').innerHTML !== p.view) paint(p, { quiet: true, keepScroll: true });
		} catch (e) { /* stay quiet */ }
	}

	function linkTitle(a) {
		return a.dataset.title || $('.nav-label', a)?.textContent || '';
	}

	if (inApp) {
		document.addEventListener('click', (e) => {
			const a = e.target.closest('a[href]');
			if (!a || a.hasAttribute('data-native') || a.target || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
			const url = new URL(a.href, location.href);
			if (!sameApp(url)) return;
			e.preventDefault();
			if (url.searchParams.get('p') === 'logout') { location.href = url.href; return; }
			go(url.href, { title: linkTitle(a) });
		});

		/* load a link as soon as it is touched or hovered */
		const warm = (e) => {
			const a = e.target.closest?.('a[href]');
			if (!a || a.hasAttribute('data-native')) return;
			const url = new URL(a.href, location.href);
			if (sameApp(url) && url.searchParams.get('p') !== 'logout') prefetch(url.href);
		};
		document.addEventListener('touchstart', warm, { passive: true });
		document.addEventListener('mousedown', warm);
		let hoverT;
		document.addEventListener('mouseover', (e) => { clearTimeout(hoverT); hoverT = setTimeout(() => warm(e), 70); });

		window.addEventListener('popstate', () => go(location.href, { push: false }));

		const view = $('#view');
		view.addEventListener('input', () => { dirty = true; });
		view.addEventListener('focusin', (e) => { if (e.target.matches('input,textarea,select')) dirty = true; });
	}

	/* ---------- forms ---------- */
	document.addEventListener('submit', async (e) => {
		const f = e.target;
		if (!inApp || f.hasAttribute('data-native') || f.id === 'ussd-form' || f.hasAttribute('data-autosave')) return;
		e.preventDefault();
		if (f.dataset.confirm && !(await ask(f.dataset.confirm))) return;

		if (f.hasAttribute('data-optimistic')) return sendOptimistic(f);
		if (f.dataset.remove) return removeOptimistic(f);

		const method = (f.getAttribute('method') || 'get').toUpperCase();
		if (method === 'GET') {
			const u = new URL(f.action || location.href);
			u.search = new URLSearchParams(new FormData(f)).toString();
			return go(u.href, { title: $('.bar h1')?.textContent });
		}
		const btn = $('button:not([type=button])', f);
		if (btn) { btn.disabled = true; btn.classList.add('busy'); }
		busy(true);
		try {
			const r = await fetch(f.action || location.href, { method: 'POST', body: new FormData(f), credentials: 'same-origin', headers: { 'X-SPA': '1' } });
			cache.clear();
			if (r.status >= 500) { toast(`The server could not save this (error ${r.status}). Check the PHP error log.`, 'err'); return; }
			const ctype = r.headers.get('content-type') || '';
			if (ctype.includes('application/json')) {
				const d = await r.json();
				toast(d.ok ? 'Done' : (d.error || 'Something went wrong'), d.ok ? 'ok' : 'err');
				return;
			}
			const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
			const view = $('#view', doc);
			if (!view) { location.href = r.url; return; }
			const flash = $$('.flash', view).map((x) => { x.remove(); return [x.textContent, x.dataset.kind]; });
			const p = { url: norm(r.url), title: doc.title, page: doc.body.dataset.page, bar: $('.bar', doc).innerHTML,
				view: view.innerHTML, flash, unread: +($('[data-unread]', doc)?.textContent || 0), csrf: $('meta[name=csrf]', doc)?.content, t: Date.now() };
			remember({ ...p, flash: [] });
			navId++;
			paint(p, { push: p.url !== norm(location.href) });
		} catch (err) {
			toast(navigator.onLine ? 'Could not reach the server. Try again.' : 'You are offline.', 'err');
		} finally {
			busy(false);
			if (btn && btn.isConnected) { btn.disabled = false; btn.classList.remove('busy'); }
		}
	});

	async function postAjax(f, data) {
		const fd = data || new FormData(f); fd.set('ajax', '1');
		const r = await fetch(f.action || location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-SPA': '1' } });
		const d = await r.json().catch(() => ({ ok: false, error: r.status >= 500 ? `server error ${r.status}` : 'Unexpected answer from the server' }));
		cache.clear();
		if (!d.ok) throw new Error(d.error || 'Not sent');
		return d;
	}

	/* a reply appears in the conversation immediately */
	async function sendOptimistic(f) {
		const ta = $('textarea', f), text = ta.value.trim();
		if (!text) return;
		const list = $('.bubbles');
		const b = document.createElement('div');
		b.className = 'bubble out new';
		const now = new Date();
		b.innerHTML = `<div class="text">${esc(text)}</div><div class="meta"><time>${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}</time><span class="pill wait">Sending</span></div>`;
		list?.appendChild(b);
		if (list) list.scrollTop = list.scrollHeight;
		const keep = ta.value, data = new FormData(f);
		ta.value = ''; ta.dispatchEvent(new Event('input'));
		dirty = false;
		try {
			await postAjax(f, data);
			$('.pill', b).textContent = 'Queued';
			setTimeout(refresh, 700);
		} catch (err) {
			$('.pill', b).className = 'pill err'; $('.pill', b).textContent = 'Not sent';
			if (!ta.value) { ta.value = keep; ta.dispatchEvent(new Event('input')); }
			toast(err.message, 'err');
		}
	}

	async function removeOptimistic(f) {
		const el = f.closest(f.dataset.remove);
		el?.classList.add('gone');
		try {
			await postAjax(f);
			setTimeout(() => el?.remove(), 200);
			toast('Deleted');
		} catch (err) {
			el?.classList.remove('gone');
			toast(err.message, 'err');
		}
	}

	/* notes on the router cards save themselves */
	function autosave(root) {
		$$('form[data-autosave]', root).forEach((f) => {
			const ta = $('textarea', f), state = $('[data-save-state]', f);
			let t, last = ta.value;
			const save = async () => {
				clearTimeout(t);
				if (ta.value === last) return;
				const v = ta.value;
				state.textContent = 'Saving';
				try { await postAjax(f); last = v; state.textContent = 'Saved'; setTimeout(() => { if (state.textContent === 'Saved') state.textContent = ''; }, 1600); }
				catch (err) { state.textContent = ''; toast('Notes not saved: ' + err.message, 'err'); }
			};
			ta.addEventListener('input', () => { clearTimeout(t); t = setTimeout(save, 900); });
			ta.addEventListener('blur', save);
		});
	}

	/* ---------- paged lists: "Load more" fills in place when it comes into view ---------- */
	async function loadMore(a) {
		if (a.classList.contains('loading')) return;
		a.classList.add('loading');
		const list = a.closest('[data-list]');
		try {
			const p = await fetchPage(a.href, true);
			const doc = new DOMParser().parseFromString(`<div>${p.view}</div>`, 'text/html');
			const fresh = $(`[data-list="${list.dataset.list}"]`, doc);
			if (!fresh) throw new Error('no list');
			const nodes = Array.from(fresh.childNodes);
			dirty = true;
			if (a.classList.contains('top')) {                       // older messages go above
				const h = list.scrollHeight, top = list.scrollTop;
				a.remove();
				const firstDay = $('.day', list), lastNewDay = $$('.day', fresh).pop();
				if (firstDay && lastNewDay && firstDay.textContent === lastNewDay.textContent) firstDay.remove();
				list.prepend(...nodes);
				list.scrollTop = top + (list.scrollHeight - h);
			} else {
				const lastDay = $$('.day', list).pop(), firstNewDay = $('.day', fresh);
				if (lastDay && firstNewDay && lastDay.textContent === firstNewDay.textContent) firstNewDay.remove();
				a.replaceWith(...Array.from(fresh.childNodes));
			}
			init(list, true);
		} catch (e) {
			a.classList.remove('loading');
			toast('Could not load more. Tap to try again.', 'err');
		}
	}
	const io = 'IntersectionObserver' in window ? new IntersectionObserver((es) => es.forEach((e) => {
		if (e.isIntersecting) { io.unobserve(e.target); loadMore(e.target); }
	}), { rootMargin: '300px 0px' }) : null;
	document.addEventListener('click', (e) => {
		const a = e.target.closest('a[data-more]');
		if (!a || !inApp) return;
		e.preventDefault(); e.stopImmediatePropagation();
		loadMore(a);
	}, true);

	/* ---------- generated ids and secrets ---------- */
	const hex = (n) => Array.from(crypto.getRandomValues(new Uint8Array(n)), (b) => b.toString(16).padStart(2, '0')).join('');
	document.addEventListener('click', (e) => {
		const b = e.target.closest('[data-gen]');
		if (!b) return;
		const input = $('input', b.closest('.input-row'));
		const type = $('input[name=type]:checked')?.value || 'device';
		input.value = b.dataset.gen === 'id' ? `${type}-${hex(4)}` : hex(20);
		input.dispatchEvent(new Event('input', { bubbles: true }));
	});

	/* ---------- More sheet ---------- */
	function closeSheet() { $$('.sheet').forEach((s) => (s.hidden = true)); }
	document.addEventListener('click', (e) => {
		const b = e.target.closest('[data-sheet]');
		if (b) { $('#sheet-' + b.dataset.sheet).hidden = false; return; }
		if (e.target.classList?.contains('sheet')) closeSheet();
	});
	document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeSheet(); });

	/* ---------- theme ---------- */
	function themeColor() {
		const t = document.documentElement.dataset.theme;
		const dark = t === 'dark' || (t === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
		$('meta[name=theme-color]')?.setAttribute('content', dark ? '#0e1412' : '#f5f7f6');
	}
	document.addEventListener('click', (e) => {
		const b = e.target.closest('[data-theme-set]');
		if (!b) return;
		const t = b.dataset.themeSet;
		document.documentElement.dataset.theme = t;
		document.cookie = 'sg_theme=' + t + '; path=/; max-age=31536000; SameSite=Lax';
		$$('[data-theme-set]').forEach((x) => x.classList.toggle('on', x.dataset.themeSet === t));
		themeColor();
		cache.clear();
	});
	themeColor();

	/* ---------- copy ---------- */
	document.addEventListener('click', (e) => {
		const c = e.target.closest('[data-copy]');
		if (!c) return;
		navigator.clipboard?.writeText(c.dataset.copy).then(() => {
			c.classList.add('done'); toast('Copied');
			setTimeout(() => c.classList.remove('done'), 1200);
		});
	});

	/* ---------- unread badge and live refresh ---------- */
	function setUnread(n) {
		$$('[data-unread]').forEach((b) => { b.textContent = n; b.hidden = !n; });
	}
	let lastId = null;
	function checkNew() {
		if (!inApp || document.hidden) return;
		fetch('?ajax=unread', { credentials: 'same-origin' }).then((r) => r.json()).then((d) => {
			setUnread(d.unread);
			if (lastId !== null && d.last_id > lastId) {
				cache.forEach((v, k) => { if (['inbox', 'dashboard'].includes(v.page)) cache.delete(k); });
				if (['inbox', 'dashboard'].includes(document.body.dataset.page)) refresh();
			}
			lastId = d.last_id;
		}).catch(() => {});
	}
	if (inApp) {
		setInterval(checkNew, 8000);
		document.addEventListener('visibilitychange', checkNew);
	}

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
	function init(root, partial) {
		$$('.flash', root).forEach((f) => { toast(f.textContent, f.dataset.kind); f.remove(); });
		if (io) $$('a[data-more]', root).forEach((a) => {
			/* older messages load on tap; lists further down load on their own */
			if (!a.classList.contains('top')) io.observe(a);
		});
		if (partial) return;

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
		if (head?.dataset.peer && $('.threads .row-link.sel.unread', root)) {
			const fd = new FormData(); fd.append('a', 'read_peer'); fd.append('peer', head.dataset.peer); fd.append('d', head.dataset.dev || ''); fd.append('csrf', csrf());
			$('.threads .row-link.sel', root).classList.remove('unread');
			$('.threads .row-link.sel .badge', root)?.remove();
			fetch('?', { method: 'POST', body: fd, credentials: 'same-origin' }).then(() => { cache.clear(); checkNew(); }).catch(() => {});
		}

		autosave(root);
		ussd(root);
		installUi();
	}

	/* ---------- USSD console ---------- */
	function ussd(root) {
		const uf = $('#ussd-form', root);
		if (!uf) return;
		const log = $('#ussd-log', root), code = $('#ussd-code', root), btn = $('button:not([type=button])', uf);
		const sel = $('select[name=device]', uf);
		const multi = !!sel;
		const devName = () => sel ? sel.options[sel.selectedIndex].text : 'the device';
		let session = null;   // device of an open USSD menu: replies must go to the same SIM
		const lock = (dev) => {
			session = dev;
			if (!sel) return;
			if (dev) sel.value = dev;
			sel.disabled = !!dev;
		};
		const add = (cls, text) => {
			const d = document.createElement('div'); d.className = cls; d.textContent = text;
			log.appendChild(d); log.scrollTop = log.scrollHeight; return d;
		};
		const run = (value) => {
			if (!value) return;
			dirty = true;
			$('.hint', log)?.remove();
			const dev = session || sel?.value || '';
			const name = devName();
			if (value !== '__cancel') add('q', multi ? `${value}  (${name})` : value);
			const wait = add('a wait', multi ? `Waiting for ${name}` : 'Waiting for the device');
			wait.dataset.dev = dev;
			const fd = new FormData(); fd.set('a', 'ussd'); fd.set('code', value); fd.set('csrf', csrf());
			if (dev) fd.set('device', dev);
			if (value === '__cancel') lock(null);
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
					lock(asks ? el.dataset.dev : null);
					el.className = 'a' + (asks ? ' ask' : '');
					el.textContent = (j.result?.text || (j.type === 'ussd_cancel' ? 'Session ended.' : 'No text in the answer.')) + (asks ? '\n\nType your answer and press Dial.' : '');
					btn.disabled = false;
					cache.clear();
				} else if (j.status === 'failed') {
					lock(null);
					el.className = 'a err'; el.textContent = j.error || 'Failed'; btn.disabled = false;
				} else if (Date.now() - start > 120000) {
					el.className = 'a err'; el.textContent = 'The router has not picked this up yet. It runs it on its next check.'; btn.disabled = false;
				} else {
					el.textContent = j.status === 'queued' ? (multi ? `Waiting for ${devName()}` : 'Waiting for the device') : 'Dialling';
					setTimeout(() => poll(id, el, start), 1000);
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

	/* load the other main pages while the phone is idle, so the first tap is instant too */
	if (inApp) {
		remember({ url: norm(location.href), title: document.title, page: document.body.dataset.page, bar: $('.bar').innerHTML,
			view: $('#view').innerHTML, flash: [], unread: +($('[data-unread]')?.textContent || 0), csrf: csrf(), t: Date.now() });
		const idle = window.requestIdleCallback || ((f) => setTimeout(f, 600));
		idle(() => {
			const pages = ['dashboard', 'inbox', 'ussd', 'jobs', 'devices', 'settings'].filter((p) => p !== document.body.dataset.page);
			let i = 0;
			const next = () => { if (i < pages.length) fetchPage('?p=' + pages[i++], true).catch(() => {}).finally(() => setTimeout(next, 120)); };
			next();
		});
	}
})();
