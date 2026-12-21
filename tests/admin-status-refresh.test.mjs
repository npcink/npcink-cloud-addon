import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

// Minimal DOM seams for the shipped controllers; PHP tests cover escaped markup.
function node(textContent = '') {
	const classes = new Set();
	const element = {
		textContent, hidden: false, disabled: false, dataset: {}, listeners: {},
		classes, className: '',
		classList: {
			toggle(name, enabled) { enabled ? classes.add(name) : classes.delete(name); },
			remove(...names) { names.forEach((name) => classes.delete(name)); },
			add(...names) { names.forEach((name) => classes.add(name)); },
		},
		setAttribute() {}, querySelector() { return null; },
		closest() { return null; }, addEventListener(type, listener) { this.listeners[type] = listener; },
	};
	element.classList.remove = (...names) => { names.forEach((name) => classes.delete(name)); element.className = [ 'npcink-cloud-overview-service', ...classes ].join(' '); };
	element.classList.add = (...names) => { names.forEach((name) => classes.add(name)); element.className = [ 'npcink-cloud-overview-service', ...classes ].join(' '); };
	return element;
}
const settle = () => new Promise((resolve) => setImmediate(resolve));
function run(asset, nodes, config, responses, DOMParser) {
	let calls = 0;
	const requests = [];
	const document = { querySelector: (selector) => nodes[selector] || null, querySelectorAll: () => [] };
	const window = { ...config, fetch: async (url, options) => {
		calls++;
		requests.push({ url, options });
		const response = responses.shift();
		if (response instanceof Error) throw response;
		return { ok: true, json: async () => response };
	} };
	const context = { window, document, URLSearchParams, DOMParser };
	vm.runInNewContext(readFileSync(new URL('../assets/admin-status-fragments.js', import.meta.url), 'utf8'), context);
	vm.runInNewContext(readFileSync(new URL('../assets/' + asset, import.meta.url), 'utf8'), context);
	return { calls: () => calls, requests };
}
const config = { ajaxUrl: '/admin-ajax.php', action: 'read', nonce: 'test', failedLabel: '暂时无法读取。', updateFailedLabel: '更新失败' };

test('entitlement refresh clears stale banner and retains the latest successful value on a later failure', async () => {
	const container = node();
	container.dataset.npcinkEntitlementState = 'stale';
	const summary = node('Old plan');
	const retry = node();
	container.querySelector = (selector) => ({ '[data-npcink-entitlement-summary]': summary, '[data-npcink-entitlement-retry]': retry }[selector] || null);
	const connection = node();
	connection.innerHTML = 'Old stale warning';
	const service = node('Old status');
	const nodes = { '[data-npcink-entitlement-state]': container, '[data-npcink-connection-summary]': connection, '.npcink-cloud-overview-service': service };
	const result = run('admin-entitlement.js', nodes, { npcinkCloudEntitlement: config }, [
		{ success: true, data: { label: 'New plan', state: 'fresh', status_fragments: { connection: '', service: { label: 'Recently reachable', severity: 'ok' } } } },
		new Error('Failed to fetch'),
	]);
	await settle();
	assert.equal(connection.innerHTML, '');
	assert.equal(service.textContent, 'Recently reachable');
	assert.equal(service.className, 'npcink-cloud-overview-service npcink-cloud-overview-service--ok');
	assert.equal(retry.hidden, true);
	retry.listeners.click();
	await settle();
	assert.equal(summary.textContent, 'New plan · 更新失败');
	assert.equal(retry.hidden, false);
	assert.equal(result.calls(), 2);
	assert.match(result.requests[1].options.body, /mode=retry/);
});

test('knowledge read failure offers a Chinese retry; retry replaces the whole old status and hides recovery controls', async () => {
	const controller = node();
	controller.dataset.npcinkSiteKnowledgeState = 'stale';
	const waiting = node('Updates waiting: 1000');
	const retry = node();
	retry.hidden = true;
	const readStatus = node();
	readStatus.hidden = true;
	const connection = node();
	connection.innerHTML = 'Old warning';
	const knowledge = node('Updating and old recovery controls');
	const timeDetail = node();
	timeDetail.open = true;
	knowledge.querySelector = (selector) => '.npcink-cloud-delivery-time' === selector ? timeDetail : null;
	const newRetry = node();
	newRetry.hidden = true;
	const replacement = node('All public content is up to date');
	const nextTimeDetail = node();
	nextTimeDetail.open = false;
	const replacementReadStatus = node();
	replacementReadStatus.hidden = true;
	const replacementWaiting = node('Updates waiting: 0');
	replacementWaiting.hidden = true;
	replacement.querySelector = (selector) => {
		if ( '.npcink-cloud-delivery-time' === selector ) { return nextTimeDetail; }
		if ( '[data-npcink-site-knowledge-status-retry]' === selector ) { return newRetry; }
		if ( '[data-npcink-site-knowledge-read-status]' === selector ) { return replacementReadStatus; }
		if ( '[data-npcink-site-knowledge-waiting]' === selector ) { return replacementWaiting; }
		return null;
	};
	const nodes = {
		'[data-npcink-site-knowledge-refresh]': controller,
		'[data-npcink-site-knowledge-waiting]': waiting,
		'[data-npcink-site-knowledge-status-retry]': retry,
		'[data-npcink-site-knowledge-read-status]': readStatus,
		'[data-npcink-connection-summary]': connection,
		'.npcink-cloud-site-knowledge-summary': knowledge,
	};
	let replaced = false;
	knowledge.replaceWith = (value) => {
		replaced = true;
		nodes['.npcink-cloud-site-knowledge-summary'] = value;
		nodes['[data-npcink-site-knowledge-status-retry]'] = newRetry;
		nodes['[data-npcink-site-knowledge-read-status]'] = replacementReadStatus;
		nodes['[data-npcink-site-knowledge-waiting]'] = replacementWaiting;
	};
	class Parser {
		parseFromString(html, type) {
			assert.equal(html, 'Escaped current server markup');
			assert.equal(type, 'text/html');
			return { querySelector: () => replacement };
		}
	}
	const result = run('admin-site-knowledge.js', nodes, { npcinkCloudSiteKnowledge: config }, [
		new Error('Failed to fetch'),
		{ success: true, data: { available: true, state: 'fresh', waiting_count: 0, waiting_label: '', status_fragments: { connection: '', knowledge: 'Escaped current server markup' } } },
	], Parser);
	await settle();
	assert.equal(readStatus.textContent, '暂时无法读取。');
	assert.equal(retry.hidden, false);
	assert.equal(waiting.hidden, true);
	assert.equal(connection.innerHTML, 'Old warning');
	retry.listeners.click();
	await settle();
	assert.equal(replaced, true);
	assert.equal(nextTimeDetail.open, true, 'an asynchronous read preserves the expanded full timestamp');
	assert.equal(connection.innerHTML, '');
	assert.equal(newRetry.hidden, true);
	assert.equal(replacementReadStatus.hidden, true);
	assert.equal(replacementReadStatus.textContent, '');
	assert.equal(replacementWaiting.hidden, true);
	assert.equal(newRetry.disabled, false);
	assert.equal(typeof newRetry.listeners.click, 'function');
	assert.equal(result.calls(), 2);
	assert.match(result.requests[1].options.body, /action=read/);
});

test('knowledge usage labels stale numbers and keeps the failure code only in collapsed diagnostics', async () => {
	const usage = node();
	usage.dataset.npcinkSiteKnowledgeState = 'stale';
	const value = node('99 / 100');
	const staleLabel = node();
	usage.querySelector = selector => ({
		'[data-npcink-site-knowledge-usage-value]': value,
		'[data-npcink-site-knowledge-usage-status]': staleLabel,
	}[selector] || null);
	const retry = node();
	retry.hidden = true;
	const readStatus = node();
	const diagnostics = node();
	diagnostics.open = false;
	const code = node();
	diagnostics.querySelector = selector => 'code' === selector ? code : null;
	const result = run('admin-site-knowledge.js', {
		'[data-npcink-site-knowledge-usage]': usage,
		'[data-npcink-site-knowledge-status-retry]': retry,
		'[data-npcink-site-knowledge-read-status]': readStatus,
		'[data-npcink-site-knowledge-read-diagnostics]': diagnostics,
	}, { npcinkCloudSiteKnowledge: { ...config, usageFailedLabel: '显示上次数据' } }, [
		{ success: false, data: { message: '暂时无法读取。', error_code: 'cloud_runtime_request_failed' } },
		{ success: true, data: { available: true, state: 'fresh', value_label: '98 / 100' } },
	]);
	await settle();
	assert.equal(value.textContent, '99 / 100');
	assert.equal(staleLabel.textContent, '显示上次数据');
	assert.equal(readStatus.textContent, '暂时无法读取。');
	assert.equal(code.textContent, 'cloud_runtime_request_failed');
	assert.equal(diagnostics.open, false);
	assert.equal(diagnostics.hidden, false);
	assert.equal(retry.hidden, false);
	retry.listeners.click();
	assert.equal(retry.disabled, true);
	await settle();
	assert.equal(value.textContent, '98 / 100');
	assert.equal(staleLabel.hidden, true);
	assert.equal(readStatus.hidden, true);
	assert.equal(code.textContent, '');
	assert.equal(diagnostics.hidden, true);
	assert.equal(retry.hidden, true);
	assert.equal(result.calls(), 2);
});

test('monitoring prompt uses native modal where supported and Escape submits only the existing decline action', () => {
	let declined = 0;
	let shown = 0;
	const no = { click() { declined++; } };
	const dialog = node();
	dialog.querySelector = selector => '[data-npcink-monitoring-decline]' === selector ? no : null;
	dialog.removeAttribute = name => assert.equal(name, 'open');
	const nodes = { '.npcink-cloud-monitoring-consent': dialog };
	run('admin-permissions.js', nodes, {}, []);
	assert.equal(dialog.listeners.cancel, undefined, 'without showModal the two server-rendered forms stay available inline');
	dialog.showModal = () => { shown++; };
	run('admin-permissions.js', nodes, {}, []);
	assert.equal(shown, 1);
	assert.equal(declined, 0);
	let prevented = false;
	dialog.listeners.cancel({ preventDefault() { prevented = true; } });
	assert.equal(prevented, true);
	assert.equal(declined, 1);
});

test('usage refresh moves quota warnings, dates and image capacity together, and labels retained data on failure', async () => {
	const container = node();
	container.dataset.npcinkEntitlementState = 'stale';
	const summary = node('Agency');
	const retry = node();
	container.querySelector = selector => ({ '[data-npcink-entitlement-summary]': summary, '[data-npcink-entitlement-retry]': retry }[selector] || null);
	const freshness = node();
	const ready = node();
	const credit = node();
	const capability = node();
	credit.innerHTML = '';
	capability.innerHTML = '';
	const dates = node();
	const cycle = node();
	const images = node();
	const nodes = {
		'[data-npcink-entitlement-state]': container,
		'[data-npcink-usage-freshness]': freshness,
		'[data-npcink-overview-ready]': ready,
		'[data-npcink-credit-attention]': credit,
		'[data-npcink-capability-attention]': capability,
		'[data-npcink-account-usage]': dates,
		'[data-npcink-account-cycle]': cycle,
		'[data-npcink-image-capacity-value]': images,
	};
	run('admin-entitlement.js', nodes, { npcinkCloudEntitlement: { ...config, usageFailedLabel: '显示上次数据' } }, [
		{ success: true, data: { label: 'Agency', state: 'fresh', status_fragments: { service: { severity: 'ok' }, credit_attention: 'Credits used up', capability_attention: '', account_usage: 'Reset December 30', account_cycle: 'November 30 to December 30', image_capacity: '90 / 100' } } },
		{ success: true, data: { label: 'Agency', state: 'fresh', status_fragments: { service: { severity: 'ok' }, credit_attention: '', capability_attention: '', account_usage: 'Reset January 30', account_cycle: 'December 30 to January 30', image_capacity: '100 / 100' } } },
		new Error('Failed to fetch'),
		{ success: true, data: { label: 'Agency', state: 'fresh', status_fragments: { service: { severity: 'ok' }, credit_attention: '', capability_attention: 'Vision is unavailable', account_usage: '', account_cycle: '', image_capacity: 'Not available yet' } } },
	]);
	await settle();
	assert.equal(credit.innerHTML, 'Credits used up');
	assert.equal(ready.hidden, true);
	assert.equal(images.innerHTML, '90 / 100');
	assert.equal(dates.innerHTML, 'Reset December 30');
	assert.equal(cycle.innerHTML, 'November 30 to December 30');
	assert.equal(freshness.hidden, true);
	retry.listeners.click();
	await settle();
	assert.equal(credit.innerHTML, '');
	assert.equal(ready.hidden, false);
	assert.equal(images.innerHTML, '100 / 100');
	assert.equal(dates.innerHTML, 'Reset January 30');
	assert.equal(cycle.innerHTML, 'December 30 to January 30');
	retry.listeners.click();
	await settle();
	assert.equal(freshness.textContent, '显示上次数据');
	assert.equal(freshness.hidden, false);
	assert.equal(dates.innerHTML, 'Reset January 30');
	assert.equal(images.innerHTML, '100 / 100');
	assert.equal(retry.hidden, false);
	retry.listeners.click();
	await settle();
	assert.equal(freshness.hidden, true);
	assert.equal(dates.innerHTML, '');
	assert.equal(cycle.innerHTML, '');
	assert.equal(images.innerHTML, 'Not available yet');
	assert.equal(capability.innerHTML, 'Vision is unavailable');
	assert.equal(ready.hidden, true);
});

test('delivery follows visible Core heartbeats only and stops on completion', () => {
	const events = {};
	const fields = { strong: node(), span: node(), p: node(), progress: node() };
	const panel = node();
	const nodes = { '[data-npcink-delivery]': panel };
	panel.querySelector = (key) => fields[key];
	panel.removeAttribute = () => delete nodes['[data-npcink-delivery]'];
	let page;
	const result = run('admin-site-knowledge.js', nodes, { jQuery(doc) {
		page = doc;
		return { on(name, callback) { events[name.split('.')[0]] = callback; return this; } };
	} }, []);
	const data = {};
	page.hidden = true;
	events['heartbeat-send']({}, data);
	assert.deepEqual(data, {});
	page.hidden = false;
	events['heartbeat-send']({}, data);
	assert.equal(data.npcink_delivery, 1);
	events['heartbeat-tick']({}, { npcink_delivery: { label: '12 / 60', percent: 20, note: 'Sending' } });
	assert.equal(fields.progress.value, 20);
	events['heartbeat-tick']({}, { npcink_delivery: { label: '60 / 60', percent: 100, note: 'Delivered', finished: true } });
	assert.equal(fields.p.textContent, 'Delivered');
	const after = {};
	events['heartbeat-send']({}, after);
	assert.deepEqual(after, {});
	assert.equal(result.calls(), 0);
});
