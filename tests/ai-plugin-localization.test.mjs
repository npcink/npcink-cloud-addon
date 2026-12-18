import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const asset = readFileSync(new URL('../assets/ai-plugin-localization.js', import.meta.url), 'utf8');
const root = fileURLToPath(new URL('..', import.meta.url));
const translations = JSON.parse(execFileSync('php', ['-r',
	`define('ABSPATH', '/'); require $argv[1]; echo json_encode(Npcink_Cloud_AI_Plugin_Localization::translations());`,
	`${root}includes/class-ai-plugin-localization.php`], { encoding: 'utf8' }));
const bundled = JSON.parse(execFileSync('php', ['-r',
	`define('ABSPATH', '/'); require $argv[1]; echo json_encode(Npcink_Cloud_AI_Plugin_Localization::bundled_ui_fallback());`,
	`${root}includes/class-ai-plugin-localization.php`], { encoding: 'utf8' }));

function run(exceptions = bundled) {
	const hooks = new Map();
	const registrations = [];
	vm.runInNewContext(asset, { window: {
		NpcinkCloudAiPluginLocalization: {
			localeData: Object.fromEntries(Object.entries(translations).map(([key, value]) => [key, [value]])),
			bundledUiFallback: exceptions,
		},
		wp: {
			i18n: {
				getLocaleData: () => ({ 'Generate Image': ['官方图片译文'] }),
				setLocaleData: (data, domain) => registrations.push({ data, domain }),
			},
			hooks: { addFilter: (name, namespace, callback) => hooks.set(name, callback) },
		},
	} });
	return { hooks, registrations };
}

test('shipped JS registers AI 1.6 settings copy without widening default-domain exceptions', () => {
	const { hooks, registrations } = run();
	const { data, domain } = registrations[0];
	assert.equal(domain, 'ai');
	for (const [source, translated] of [
		['AI Workspace', 'AI 工作区'],
		['Current', '当前值'],
		['Use cases', '使用场景'],
		['%d items selected', '已选择 %d 项'],
		['Block Container Label Generation', '容器区块标签生成'],
		['Revision Change Summary', '修订变更摘要'],
		['Runs automatically', '自动运行'],
		['When %s runs and what it sends', '%s何时运行、发送哪些内容'],
		['When you click Apply Editorial Updates, which also saves the post', '点击“应用编辑更新”时，同时会保存文章'],
	]) {
		assert.deepEqual(Array.from(data[source]), [translated]);
		assert.equal(hooks.get('i18n.gettext')(source, source, 'default'), source);
	}
	assert.equal(Object.keys(bundled).length, 17);
});

test('shipped JS translates exact bundled plurals and contexts', () => {
	const { hooks, registrations } = run();
	assert.equal(Object.keys(bundled).length, 17);
	for (const [single, plural] of [
		['%d field needs attention', '%d fields need attention'],
	]) {
		for (const count of [1, 4]) {
			const result = hooks.get('i18n.ngettext')(count === 1 ? single : plural, single, plural, count, 'default');
			assert.equal(result.replace('%d', count), bundled[single].replace('%d', count));
		}
	}
	for (const [source, context] of [
		['Comfortable', 'Density option for DataView layout'],
		['Balanced', 'Density option for DataView layout'],
		['Compact', 'Density option for DataView layout'],
		['View options', 'View is used as a noun'],
		['Edit %s (has errors)', 'field'],
		['Filter', 'verb'],
		['<div>Page</div>%1$s<div>of %2$d</div>', 'paging'],
	]) {
		assert.equal(hooks.get('i18n.gettext_with_context')(source, source, context), bundled[source]);
	}
	for (const source of ['Sort by', 'Order', 'Density', 'Items per page', 'Properties', 'Add filter', 'No results', 'Actions']) {
		assert.equal(hooks.get('i18n.gettext')(source, source, 'default'), bundled[source]);
	}
	assert.equal(registrations.length, 1);
	assert.equal(registrations[0].domain, 'ai');
	assert.equal(registrations[0].data['Generate Image'], undefined);
});

test('exceptions preserve official translations, foreign domains, contexts and unrelated strings', () => {
	const { hooks } = run();
	const plural = hooks.get('i18n.ngettext');
	assert.equal(plural('官方译文', '%d field needs attention', '%d fields need attention', 3), '官方译文');
	assert.equal(plural('%d fields need attention', '%d field needs attention', '%d fields need attention', 3, 'other'), '%d fields need attention');
	assert.equal(plural('Items', 'Item', 'Items', 3), 'Items');
	assert.equal(plural('%d field needs attention', '%d field needs attention', 'Unexpected plural', 3), '%d field needs attention');
	const plain = hooks.get('i18n.gettext');
	assert.equal(plain('官方译文', 'Order'), '官方译文');
	assert.equal(plain('Order', 'Order', 'other'), 'Order');
	assert.equal(plain('Unrelated', 'Unrelated'), 'Unrelated');
	const contextual = hooks.get('i18n.gettext_with_context');
	assert.equal(contextual('官方译文', 'Comfortable', 'Density option for DataView layout'), '官方译文');
	assert.equal(contextual('Comfortable', 'Comfortable', 'other'), 'Comfortable');
	assert.equal(contextual('Comfortable', 'Comfortable', 'Density option for DataView layout', 'other'), 'Comfortable');
	assert.equal(contextual('Edit %s', 'Edit %s', 'field'), 'Edit %s');
	assert.equal(contextual('Filter', 'Filter', 'noun'), 'Filter');
	const paging = '<div>Page</div>%1$s<div>of %2$d</div>';
	assert.equal(contextual(paging, paging, 'other'), paging);
	assert.equal(contextual(paging, paging, 'paging', 'other'), paging);
	assert.equal(contextual('官方分页译文', paging, 'paging'), '官方分页译文');
	assert.equal(plain('Filter', 'Filter'), 'Filter');
	assert.equal(run({}).hooks.size, 0);
});


test('AI 1.6 editor and operator notices run through the shipped asset with placeholders intact', () => {
 const { registrations } = run();
 const data = registrations[0].data;
 for (const [source, translated] of [
  ["Content", "内容"],
  ["Refining block (%1$d of %2$d)…", "正在优化区块（%1$d/%2$d）…"],
  ["The assistant is waiting for your decision.", "助手正在等待你的决定。"],
  ["Delete “%s” for good? This cannot be undone.", "永久删除“%s”？此操作无法撤销。"],
  ["Embeddings", "向量嵌入"],
  ["Success", "成功"],
  ["Timeout", "超时"],
  ['Generate Block Labels', '生成区块标签'],
  ['Change summary', '变更摘要'],
  ['Generated by AI. Check the changes before relying on this summary.', '此摘要由 AI 生成，使用前请核对实际变更。'],
  ['%d blocks were not translated because the editor changed while translating.', '翻译期间编辑器内容发生变化，已跳过 %d 个区块，保留你的修改。'],
  ['Successfully deleted %s log entries.', '已成功删除 %s 条日志。'],
  ['Choose which abilities are exposed to AI agents through the MCP server. Abilities keep their default visibility unless changed here.', '选择通过 MCP 服务器向 AI 代理开放的能力；未在此修改的能力保留默认可见性。'],
 ]) {
  assert.deepEqual(Array.from(data[source]), [translated]);
 }
 const tokens = (text) => (text.match(/%(?:[0-9]+\$)?[sdl]/g) || []).sort();
 for (const [source, translated] of Object.entries(translations)) {
  assert.deepEqual(tokens(translated), tokens(source), `Placeholder contract: ${source}`);
 }
});
