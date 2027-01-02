(() => {
	'use strict';
	// One recent query per screen and user, scoped to this tab. Never include it in a result URL.
	function resultText(id, query, {remember = false, recent = false} = {}) {
		if (!id || !window.userSettings?.uid) return '';
		const key = 'npcink:search:' + location.pathname + ':' + window.userSettings.uid;
		try {
			if (query) {
				window.sessionStorage.setItem(key, JSON.stringify({id, query, expires:Date.now() + 600000, reuseUntil:remember ? Date.now() + 30000 : 0}));
				return query;
			}
			const saved = JSON.parse(window.sessionStorage.getItem(key));
			if (saved?.expires < Date.now()) window.sessionStorage.removeItem(key);
			else if (recent && !(Number.isFinite(saved?.reuseUntil) && saved.reuseUntil > Date.now() && saved.reuseUntil <= saved.expires)) return '';
			else if (saved?.id === id && typeof saved.query === 'string') return saved.query;
		} catch { /* Storage may be unavailable. Native navigation must still work. */ }
		return '';
	}
	function initPosts(field, labels, url, status) {
		const token = url.searchParams.get('npcink_results');
		const legacy = url.searchParams.get('npcink_matches');
		const current = token || legacy;
		if (field && token && !labels.stale && !field.value) field.value = resultText(token);
		if (current) {
			if (labels.stale) status.textContent = labels.expired + ' ';
			else if (url.searchParams.get('npcink_fallback') === '1') status.textContent = labels.fallback + ' ';
			else if (url.searchParams.get('npcink_degraded') === '1') status.textContent = labels.degraded + ' ';
			if (url.searchParams.has('npcink_limited')) status.textContent += labels.limited + ' ';
			const reset = document.createElement('a');
			reset.href = location.pathname + '?post_type=post';
			reset.textContent = '← ' + labels.reset;
			status.after(reset);
		}
		const form = field?.form || document.getElementById('posts-filter');
		if (!form) return;
		// Page numbers are not a search intent, even with unsent text in the search box.
		form.addEventListener('keydown', event => {
			if (event.target.id !== 'current-page-selector' || event.key !== 'Enter') return;
			event.preventDefault();
			event.stopPropagation();
			const page = Number(event.target.value);
			if (!Number.isSafeInteger(page) || page < 1 || event.isComposing) return;
			const next = new URL(url);
			next.searchParams.set('paged', String(page));
			location.assign(next.href);
		}, true);
		// WordPress omits the search box on empty filtered lists.
		if (current) form.addEventListener('submit', event => {
			if (event.submitter?.id !== 'post-query-submit') return;
			form.addEventListener('formdata', e => {
				e.formData.delete('s');
				for (const key of ['npcink_matches', 'npcink_results', 'npcink_degraded', 'npcink_fallback', 'npcink_limited']) {
					if (url.searchParams.has(key)) e.formData.set(key, url.searchParams.get(key));
				}
				if (!e.formData.get('orderby')) e.formData.set('orderby', url.searchParams.get('orderby') || 'post__in');
			}, {once: true});
		});
		if (!field || url.searchParams.get('show_sticky') === '1' || form.elements.namedItem('show_sticky')?.value === '1') return;
		const button = form?.querySelector('#search-submit');
		if (!button || !['', 'all', 'publish'].includes(form.elements.namedItem('post_status')?.value || url.searchParams.get('post_status') || '')) return;
		if (current) form.querySelector('input[name=orderby][value=post__in]')?.remove();
		if (token) {
			// Keep native navigation: delegated AJAX pagination can drop the result scope.
			form.addEventListener('click', event => {
				const link = event.target.closest('.tablenav-pages a[href], th.sortable a[href], th.sorted a[href]');
				if (!link) return;
				const target = new URL(link.href, url);
				if (target.origin === url.origin && target.pathname === url.pathname && target.searchParams.get('npcink_results') === token) {
					event.stopPropagation();
				}
			}, true);
		}
		const idle = button.value;
		const placeholder = field.placeholder;
		const box = document.createElement('label');
		const local = document.createElement('input');
		local.type = 'checkbox';
		local.checked = Boolean(url.searchParams.get('s'));
		box.append(local, ' ' + labels.local);
		box.style.marginInlineStart = '8px';
		const note = document.createElement('small');
		note.style.display = 'block';
		note.style.textAlign = 'end';
		note.title = labels.hint;
		const spinner = document.createElement('span');
		spinner.className = 'spinner is-active';
		const cancel = document.createElement('button');
		cancel.type = 'button';
		cancel.className = 'button-link';
		cancel.textContent = labels.cancel;
		cancel.hidden = true;
		const progress = document.createElement('span');
		progress.setAttribute('role', 'status');
		box.id = labels.action;
		button.after(box, note);
		note.append(spinner, progress, ' ', cancel);
		let active;
		function reset(message) {
			active?.abort();
			active = null;
			button.disabled = false;
			button.value = idle;
			spinner.style.display = 'none';
			cancel.hidden = true;
			if (token) field.name = local.checked ? 's' : '';
			field.placeholder = local.checked ? placeholder : labels.placeholder;
			progress.textContent = message || (local.checked ? '' : labels.notice);
		}
		reset();
		for (const [node, event] of [[cancel, 'click'], [field, 'input'], [local, 'change']]) node.addEventListener(event, () => reset());
		window.addEventListener('pageshow', event => { if (event.persisted) reset(); });
		field.addEventListener('keydown', event => {
			if (event.key !== 'Enter' || event.isComposing) return;
			event.preventDefault();
			if (!active) button.click();
		});
		function showResults(data, query) {
			const params = new URLSearchParams({post_type:'post', npcink_results:data.token, orderby:'post__in'});
			if (data.degraded) params.set('npcink_degraded', '1');
			if (data.fallback) params.set('npcink_fallback', '1');
			if (data.limited) params.set('npcink_limited', '1');
			const filters = new FormData(form);
			for (const key of ['m', 'author', 'cat', 'post_status', 'tag', 'post_format']) {
				const value = filters.get(key) || url.searchParams.get(key);
				if (value) params.set(key, value);
			}
			if (query) resultText(data.token, query, {remember: !data.degraded && !data.fallback});
			progress.textContent = labels.loading;
			cancel.hidden = true;
			location.assign(location.pathname + '?' + params);
		}
		form.addEventListener('submit', async event => {
			if (event.submitter !== button) return;
			const query = field.value.trim();
			if (local.checked || !query) return;
			event.preventDefault();
			if (active) return;
			const request = new AbortController();
			active = request;
			button.disabled = true;
			button.value = labels.busy;
			progress.textContent = labels.busy;
			spinner.style.display = 'inline-block';
			// Reopen the current WP snapshot without extending its lifetime or skipping WP visibility checks.
			if (!labels.stale && !url.searchParams.has('npcink_fallback') && !url.searchParams.has('npcink_degraded') &&
				/^[a-zA-Z0-9]{32}$/.test(token) && resultText(token, null, {recent:true}) === query) {
				try { showResults({token, limited:url.searchParams.has('npcink_limited')}); }
				catch { reset(labels.error); }
				return;
			}
			const slow = setTimeout(() => {
				if (active !== request) return;
				progress.textContent = labels.waiting;
				cancel.hidden = false;
			}, 5000);
			const timer = setTimeout(() => request.abort(), 25000);
			try {
				const response = await fetch(window.ajaxurl, {
					method: 'POST', signal: request.signal, credentials: 'same-origin',
					body: new URLSearchParams({action: labels.action, nonce: labels.nonce, query, hybrid: '1'})
				});
				if (active !== request) return;
				if (response.status === 422) { reset(labels.blocked); return; }
				if (!response.ok) throw new Error();
				const {success, data} = await response.json();
				if (active !== request) return;
				if (success !== true || typeof data?.fallback !== 'boolean' || typeof data.degraded !== 'boolean' || typeof data.token !== 'string') throw new Error();
				if (!data.token) { reset(data.fallback ? labels.error : labels.empty); return; }
				if (!/^[a-zA-Z0-9]{32}$/.test(data.token)) throw new Error();
				showResults(data, query);
			} catch {
				if (active === request) reset(labels.error);
			} finally {
				clearTimeout(timer);
				clearTimeout(slow);
			}
		});
	}

	function init() {
		const article = window.npcinkArticleSearch;
		const labels = article || window.npcinkMediaSearch;
		const field = article ? document.querySelector('#posts-filter .search-box input[name=s]') : document.getElementById('media-search-input');
		const frame = window.wp?.media?.frames?.browse;
		const props = frame?.state()?.get('library')?.props;
		const list = field?.form?.id === 'posts-filter';
		if (!labels || document.getElementById(labels.action)) return true;
		if (!article && (!field || (!list && (!props || !frame.browserView?.toolbar?.get('search'))))) return false;
		const url = new URL(location.href);
		const header = document.querySelector('.wrap .wp-header-end');
		const status = document.createElement('span');
		status.setAttribute('role', 'status');
		status.className = 'description';
		if (article) {
			header?.after(status);
			return initPosts(field, labels, url, status);
		}
		if (!['0', '1'].includes(labels.defaultDescription)) return; // A cached, older localization must not enable paid Enter.
		const current = list && url.searchParams.get('npcink_matches');
		const restored = current && !field.value ? resultText(current) : '';
		if (restored) { field.value = restored; field.name = ''; }
		if (current) {
			field.form.querySelector('input[name=orderby][value=post__in]')?.remove();
			field.form.addEventListener('submit', event => {
				if (nativeOnly() || field.value.trim() !== restored || event.submitter?.id !== 'post-query-submit') return;
				field.form.addEventListener('formdata', e => e.formData.set('npcink_matches', url.searchParams.get('npcink_matches')), {once: true});
			});
		}
		const button = list ? field.form.querySelector('#search-submit') : document.createElement('button');
		if (!button) return;
		const box = document.createElement('label');
		const description = document.createElement('input');
		description.type = 'checkbox';
		description.checked = Boolean(restored) || (!field.value && labels.defaultDescription === '1');
		box.append(description, ' ' + labels.describe);
		box.title = labels.hint;
		box.className = 'npcink-description-mode';
		field.parentElement.classList.add('npcink-media-search');
		if (list) box.id = labels.action;
		else {
			button.type = 'button';
			button.id = labels.action;
			button.className = 'button button-compact';
			button.style.marginInlineStart = '4px';
			field.after(button);
		}
		const note = document.createElement('small');
		const spinner = document.createElement('span');
		spinner.className = 'spinner is-active';
		const cancel = document.createElement('button');
		cancel.type = 'button';
		cancel.className = 'button-link';
		cancel.textContent = labels.cancel;
		cancel.hidden = true;
		note.append(spinner, status, ' ', cancel);
		button.after(box, note);
		const placeholder = field.placeholder;
		let active, originalOrder, retry;
		let completed = restored;
		const buttonLabel = list ? button.value : labels.label;
		const preference = document.querySelector('#npcink-media-default');
		const filter = document.querySelector(list ? '#attachment-filter' : '#media-attachment-filters');
		function imagesAllowed() {
			const type = (filter?.value || (list && url.searchParams.get('post_mime_type')) || '').replace(/^post_mime_type:/, '');
			return ['', 'all', 'image', 'mine', 'unattached', 'detached'].includes(type) || type.startsWith('image/');
		}
		function nativeOnly() { return !description.checked || !imagesAllowed(); }
		function paint(message = '') {
			button.disabled = Boolean(active);
			button[list ? 'value' : 'textContent'] = active ? labels.working + '…' : buttonLabel;
			if (!list) button.hidden = nativeOnly();
			spinner.style.display = active ? 'inline-block' : 'none';
			cancel.hidden = true;
			description.disabled = !imagesAllowed();
			box.hidden = description.disabled;
			field.placeholder = nativeOnly() ? placeholder : labels.describe;
			const text = message || (nativeOnly() ? '' : labels.notice || '');
			status.textContent = text;
			note.hidden = !text;
			note.className = active ? 'screen-reader-text' : '';
			if (list) {
				// A MIME filter is not consent to turn a description into a GET keyword.
				if (description.disabled && description.checked && field.name === '') field.value = '';
				field.name = nativeOnly() ? 's' : '';
			}
		}
		paint();
		function render(ids, query) {
			// An empty post__in means unrestricted in WordPress. Zero matches nothing.
			if (!ids.length) ids = [0];
			if (list) {
				const params = new URLSearchParams({mode:'list',npcink_matches:ids.join(','),orderby:'post__in'});
				const filters = new FormData(field.form);
				for (const key of ['m', 'author', 'attachment-filter', 'post_mime_type', 'detached', 'mine']) {
					const value = filters.get(key) || url.searchParams.get(key);
					if (value) params.set(key, value);
				}
				resultText(ids.join(','), query);
				location.assign(location.pathname + '?' + params);
				return;
			}
			frame.browserView.toolbar.get('search').search.cancel?.();
			originalOrder ||= props.get('orderby') || 'date';
			props.unset('search', {silent:true});
			props.set({include:ids, orderby:'post__in'});
			field.closest('.attachments-browser')?.classList.add('npcink-image-results');
			field.value = query;
		}
		// Ask the native attachment endpoint for keyword hits. Never send these records to Cloud.
		function keywords(query, request) {
			const body = new URLSearchParams({action:'query-attachments','query[s]':query,'query[post_mime_type]':'image','query[posts_per_page]':'10'});
			return fetch(window.ajaxurl, {method:'POST', body, signal:request.signal})
				.then(r => r.ok ? r.json() : null).then(r => {
					if (r?.success !== true || !Array.isArray(r.data) || r.data.some(item => !Number.isSafeInteger(item?.id) || item.id < 1)) return null;
					return r.data.map(item => item.id);
				}).catch(() => null);
		}
		function stop() {
			active?.abort();
			active = null;
			completed = null;
			retry = null;
			paint();
		}
		function restore() {
			if (!originalOrder) return;
			props.unset('include', {silent:true});
			props.set({orderby:originalOrder, search:''});
			originalOrder = null;
			field.closest('.attachments-browser')?.classList.remove('npcink-image-results');
		}
		field.addEventListener('input', event => {
			stop();
			const query = field.value.trim();
			if (list) return;
			if (nativeOnly()) return;
			event.stopImmediatePropagation();
			frame.browserView.toolbar.get('search').search.cancel?.();
			if (!query) restore();
		}, true);
		description.addEventListener('input', event => event.stopPropagation());
		function modeChanged() {
			stop();
			if (list) return;
			const typed = field.value;
			restore();
			field.value = typed;
			if (!nativeOnly() && props.get('search')) {
				const value = field.value;
				props.set('search', '');
				field.value = value;
			}
			field.dispatchEvent(new Event('input', {bubbles:true}));
		}
		description.addEventListener('change', modeChanged);
		preference?.addEventListener('change', () => {
			window.setUserSetting('npcinkMediaDesc', preference.checked ? '1' : '0');
			description.checked = preference.checked;
			modeChanged();
		});
		filter?.addEventListener('change', modeChanged);
		cancel.addEventListener('click', () => {
			stop();
			if (list) { field.value = restored; completed = restored; return; }
			field.value = '';
			restore();
			field.focus();
		});
		field.addEventListener('keydown', event => {
			if (nativeOnly() || event.key !== 'Enter' || event.isComposing || event.keyCode === 229) return;
			event.preventDefault();
			if (!active) button.click();
		});
		async function submit(event) {
			if (list && event.submitter !== button) return;
			const query = field.value.trim();
			if (nativeOnly() || !query) return;
			event.preventDefault();
			if (active || completed === query) return;
			const request = new AbortController();
			active = request;
			paint(labels.busy);
			const slow = setTimeout(() => {
				if (active !== request) return;
				note.className = '';
				status.textContent = labels.waiting;
				cancel.hidden = false;
			}, 5000);
			let verified = retry?.query === query ? retry.data : null;
			function localFailure() {
				stop();
				restore();
				retry = {query, data:verified};
				paint(labels.keywords + ' · ' + labels.failed);
			}
			const timer = setTimeout(() => {
				if (active !== request) return;
				if (verified) { localFailure(); return; }
				stop();
				paint(labels.error);
			}, 25000);
			try {
				const hits = labels.managed ? [] : keywords(query, request);
				if (!verified) {
					const response = await fetch(window.ajaxurl, {
						method:'POST', signal:request.signal, credentials:'same-origin',
						body:new URLSearchParams({action:labels.action, nonce:labels.nonce, query, managed:labels.managed ? '1' : '0'})
					});
					if (active !== request) return;
					if (response.status === 422) { stop(); paint(labels.blocked); return; }
					if (!response.ok) throw new Error();
					const {success, data} = await response.json();
					if (success !== true || !Array.isArray(data) || data.length > 10 || data.some(id => !Number.isSafeInteger(id) || id < 1)) throw new Error();
					verified = data;
				}
				const localIds = await hits;
				if (active !== request) return;
				if (!localIds) { localFailure(); return; }
				// Interleave so neither source crowds the other out of the existing ten slots.
				const ids = new Set();
				for (let i = 0; i < 10; i++) {
					if (verified[i]) ids.add(verified[i]);
					if (localIds[i]) ids.add(localIds[i]);
				}
				render([...ids].slice(0,10), query);
				if (list) return; // Keep the submit button locked until navigation.
				completed = query;
				active = null;
				paint();
			} catch {
				if (active === request) { stop(); paint(labels.error); }
			} finally {
				clearTimeout(timer);
				clearTimeout(slow);
			}
		}
		if (list) field.form.addEventListener('submit', submit);
		else button.addEventListener('click', submit);
		if (list) window.addEventListener('pageshow', event => { if (event.persisted) stop(); });
	}
	function start() {
		// The media grid can mount after window.load. Observe only until its toolbar exists.
		if (init() !== false) return;
		const observer = new MutationObserver(() => {
			if (init() !== false) {
				observer.disconnect();
				clearTimeout(timeout);
			}
		});
		const timeout = setTimeout(() => observer.disconnect(), 15000);
		observer.observe(document.body, {childList: true, subtree: true});
	}
	function ready() {
		// List extensions restore the native keyword during jQuery ready. Recall the description afterwards.
		if (window.jQuery && document.getElementById('posts-filter')) window.jQuery(start);
		else start();
	}
	if (document.readyState === 'complete') ready();
	else if (document.getElementById('posts-filter') && new URL(location.href).searchParams.get(window.npcinkArticleSearch ? 'npcink_results' : 'npcink_matches')) {
		// Restore list results after DOM ready without waiting for unrelated images.
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready, {once: true});
		else ready();
	} else window.addEventListener('load', ready, {once: true});
})();
