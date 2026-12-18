<?php
/**
 * Behavior tests for the AI plugin localization audit command.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

/**
 * Recursively removes a directory and its contents without shelling out.
 *
 * @param string $dir Directory path.
 * @return void
 */
function npcink_cloud_addon_ai_i18n_audit_test_rm_dir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		if ( $item->isDir() && ! $item->isLink() ) {
			rmdir( $item->getPathname() );
		} else {
			unlink( $item->getPathname() );
		}
	}

	rmdir( $dir );
}

$fixture_root = sys_get_temp_dir() . '/npcink-cloud-addon-ai-i18n-audit-' . getmypid();
npcink_cloud_addon_ai_i18n_audit_test_rm_dir( $fixture_root );
mkdir( $fixture_root . '/includes', 0777, true );
mkdir( $fixture_root . '/includes/Abilities/Demo', 0777, true );
mkdir( $fixture_root . '/build-scripts/admin', 0777, true );
mkdir( $fixture_root . '/build-scripts/features', 0777, true );

file_put_contents(
	$fixture_root . '/includes/settings.php',
	<<<'PHP'
<?php
esc_html__( 'Generate Image', 'ai' );
esc_html__( 'New Audit Button', 'ai' );
esc_html_e( 'Echoed Audit Label', 'ai' );
esc_html_e( 'Ignore Default Domain', 'default' );
esc_html__( 'Ignore Default Domain', 'default' );
esc_html__( 'Content Wizard', 'ai' );
esc_html__( 'Content of the demo object.', 'ai' );
_n( 'One audit result', 'Many audit results', $count, 'ai' );
PHP
);

file_put_contents(
	$fixture_root . '/includes/Abilities/Demo/Demo.php',
	<<<'PHP'
<?php
esc_html__( 'Demo ability label', 'ai' );
esc_html__( 'The ID of the demo object.', 'ai' );
esc_html__( 'Demo ability failed. Please ensure it is configured.', 'ai' );
PHP
);

file_put_contents(
	$fixture_root . '/build-scripts/admin/page.js',
	<<<'JS'
(0,wp.i18n.__)("JS Audit Label","ai");
(0,wp.i18n.__)("Unicode ellipsis\u2026","ai");
(0,wp.i18n.__)("\u2014 Unicode default \u2014","ai");
(0,wp.i18n.__)("Ignored JS Label","default");
(0,t._n)("First audit image.","First audit images.",d,"ai");
(0,t._n)("Second audit image.","Second audit images.",d,"ai");
(0,t._n)("%d field needs attention","%d fields need attention",d);
(0,i._x)("Edit %s (has errors)","field");
(0,wp.i18n.__)("Loading suggestions");
(0,t._n)("High","High",d,"other-domain");
JS
);

file_put_contents(
	$fixture_root . '/build-scripts/admin/no-ai-chunk.js',
	<<<'JS'
var who=(0,t.__)("User");
JS
);

mkdir( $fixture_root . '/node_modules/third-party', 0777, true );
file_put_contents(
	$fixture_root . '/node_modules/third-party/index.js',
	<<<'JS'
(0,t.__)("Model");(0,t._n)("High","High",d);
JS
);

file_put_contents(
	$fixture_root . '/build-scripts/features/image-generation.js',
	<<<'JS'
(0,wp.i18n.__)("Outpaint the image to create a wider panoramic view. Expand the scene outward in all directions to fill the empty transparent border while preserving the original style, lighting, colors, and perspective. Continue textures, structures, and environmental elements naturally so the extension blends with the original image.","ai");
JS
);

mkdir( $fixture_root . '/build/routes', 0777, true );
file_put_contents(
	$fixture_root . '/build/routes/content.min.js',
	<<<'JS'
var wpai={density:[["Compact","compact"],["Comfortable","comfortable"]]};
JS
);

require_once MACA_TEST_ROOT . '/scripts/audit-ai-plugin-localization.php';

ob_start();
$status = npcink_cloud_addon_ai_i18n_audit_main(
	array( 'audit-ai-plugin-localization.php', '--path=' . $fixture_root ),
	MACA_TEST_ROOT
);
$report = (string) ob_get_clean();

// Detail section headers start at a line beginning; the summary list at the
// top of the report prefixes the same names with "- ".
$fixed_ui_offset = strpos( $report, "\nfixed_ui_candidates:" );
$ability_offset  = strpos( $report, "\nability_error_notices:" );
$schema_offset   = strpos( $report, "\nschema_or_json_fields:" );
$prompt_offset   = strpos( $report, "\nlong_prompt_copy:" );
$label_offset    = strpos( $report, '"Content Wizard"' );
$prose_offset    = strpos( $report, '"Content of the demo object."' );
$stale_offset      = strpos( $report, "\nstale_review:" );
$domainless_offset = strpos( $report, "\ndomainless_rescue:" );
$literal_offset    = strpos( $report, "\nliteral_only_rescue:" );
$notes_offset      = strpos( $report, "\nReview notes:" );
$stale_region      = substr( $report, (int) $stale_offset, (int) $domainless_offset - (int) $stale_offset );
$domainless_region = substr( $report, (int) $domainless_offset, (int) $literal_offset - (int) $domainless_offset );
$literal_region    = substr( $report, (int) $literal_offset, (int) $notes_offset - (int) $literal_offset );

maca_assert(
	0 === $status
	&& false !== strpos( $report, 'WordPress AI plugin localization audit' )
	&& false !== strpos( $report, 'Missing strings' )
	&& false !== strpos( $report, 'Fixed UI review candidates' )
	&& false !== strpos( $report, 'Missing review groups' )
	&& false !== strpos( $report, 'fixed_ui_candidates:' )
	&& false !== strpos( $report, 'ability_error_notices:' )
	&& false !== strpos( $report, 'dynamic_ability_metadata:' )
	&& false !== strpos( $report, 'schema_or_json_fields:' )
	&& false !== strpos( $report, 'long_prompt_copy:' )
	&& false !== strpos( $report, 'stale_review:' )
	&& false !== strpos( $report, '"New Audit Button"' )
	&& false !== strpos( $report, '"Echoed Audit Label"' )
	&& false !== strpos( $report, '"One audit result"' )
	&& false !== strpos( $report, '"Many audit results"' )
	&& false !== strpos( $report, '"JS Audit Label"' )
	&& false !== strpos( $report, '"First audit image."' )
	&& false !== strpos( $report, '"First audit images."' )
	&& false !== strpos( $report, '"Second audit image."' )
	&& false !== strpos( $report, '"Second audit images."' )
	&& false !== strpos( $report, '"Demo ability label"' )
	&& false !== strpos( $report, '"Demo ability failed. Please ensure it is configured."' )
	&& false !== $fixed_ui_offset
	&& false !== $ability_offset
	&& false !== $schema_offset
	&& false !== $prompt_offset
	&& false !== $label_offset
	&& $label_offset > $fixed_ui_offset
	&& $label_offset < $ability_offset
	&& false !== $prose_offset
	&& $prose_offset > $schema_offset
	&& $prose_offset < $prompt_offset
	&& false !== strpos( $report, '"The ID of the demo object."' )
	&& false !== strpos( $report, '"Outpaint the image to create a wider panoramic view.' )
	&& false !== strpos( $report, '"Unicode ellipsis…"' )
	&& false !== strpos( $report, '"— Unicode default —"' )
	&& false === strpos( $report, 'Unicode ellipsisu2026' )
	&& false === strpos( $report, 'u2014 Unicode default u2014' )
	&& false === strpos( $report, 'Ignore Default Domain' )
	&& false === strpos( $report, 'Ignored JS Label' ),
	'AI plugin localization audit reports missing ai-domain strings, covers echo and minified plural forms, and ignores other domains.'
);

maca_assert(
	0 === $status
		&& false !== $stale_offset
		&& false !== $domainless_offset
		&& false !== $literal_offset
		&& false !== $notes_offset
		&& $stale_offset < $domainless_offset
		&& $domainless_offset < $literal_offset
		&& $literal_offset < $notes_offset
		&& false !== strpos( $report, 'Domain-less bundle rescue:' )
		&& false !== strpos( $report, 'Build literal rescue:' )
	// Domain-less bundled calls rescue their shim strings from stale_review.
	&& false !== strpos( $domainless_region, '"%d field needs attention"' )
	&& false !== strpos( $domainless_region, '"%d fields need attention"' )
	&& false !== strpos( $domainless_region, '"Edit %s (has errors)"' )
	&& false !== strpos( $domainless_region, '"Loading suggestions"' )
	&& false !== strpos( $domainless_region, 'files: build-scripts/admin/page.js' )
	&& false === strpos( $stale_region, '"%d field needs attention"' )
	&& false === strpos( $stale_region, '"%d fields need attention"' )
	&& false === strpos( $stale_region, '"Edit %s (has errors)"' )
	&& false === strpos( $stale_region, '"Loading suggestions"' )
	// A domain-less call in a chunk without any 'ai' substring is still collected.
	&& false !== strpos( $domainless_region, '"User"' )
	&& false === strpos( $stale_region, '"User"' )
	// Bare quoted literals inside build/ output rescue their shim strings separately.
	&& false !== strpos( $literal_region, '"Comfortable"' )
	&& false !== strpos( $literal_region, 'files: build/routes/content.min.js' )
	&& false === strpos( $stale_region, '"Comfortable"' )
	// A shim string whose only occurrence carries a foreign domain stays stale.
	&& false !== strpos( $stale_region, '"High"' )
	&& false === strpos( $domainless_region, '"High"' )
	// Vendor trees never provide rescue evidence.
	&& false !== strpos( $stale_region, '"Model"' )
	&& false === strpos( $domainless_region, '"Model"' )
	// A shim string absent from the fixture entirely is still reported stale.
	&& false !== strpos( $stale_region, '"AI Status"' ),
	'AI plugin localization audit rescues shim strings that only survive as bundled domain-less calls or bare build literals instead of reporting them stale.'
);

$ability_label = 'Content';
$ability_group = npcink_cloud_addon_ai_i18n_audit_classify_missing( $ability_label, array( 'includes/Abilities/Content/Read_Content_Bodies.php' ) );
$workspace_prompt = 'You cannot write to the site yourself.';
$workspace_file = 'includes/Experiments/AI_Workspace/Turn_Runner.php';
$workspace_js = 'build-scripts/experiments/ai-workspace.js';
$review_groups = npcink_cloud_addon_ai_i18n_audit_group_missing(
	array( $workspace_prompt, 'Shared', 'Error', 'Public' ),
	array(
		$workspace_prompt => array( 'files' => array( $workspace_file ) ),
		'Shared' => array( 'files' => array( $workspace_file, $workspace_js ) ),
		'Error' => array( 'files' => array( $workspace_file ), 'error_notice' => true ),
		'Public' => array( 'files' => array( 'build-scripts/experiments/comment-draft-check.js' ) ),
	)
);
maca_assert(
	'dynamic_ability_metadata' === $ability_group
	&& 'fixed_ui_candidates' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'Content', array( 'includes/Abilities/Content/Read_Content_Bodies.php', $workspace_js ) )
	&& array( $workspace_prompt ) === $review_groups['long_prompt_copy']
	&& array( 'Shared' ) === $review_groups['fixed_ui_candidates']
	&& array( 'Error' ) === $review_groups['ability_error_notices']
	&& array( 'Public' ) === $review_groups['public_comment_form'],
	'Workspace model instructions and public forms stay separate from shared admin UI and WP_Error messages.'
);

// UI copy can mention JSON/schemas or exceed the prompt length heuristic.
$ui_audit_cases = array(
	array( 'Current', 'build-scripts/experiments/ai-workspace.js' ),
	array( 'The block was not reviewed because the editor changed while reviewing.', 'build-scripts/experiments/editorial-notes.js' ),
	array( str_repeat( 'Long fixed Markdown description. ', 9 ), 'includes/Experiments/Markdown_Feeds/Markdown_Feeds.php' ),
	array( 'The selected file is not valid JSON.', 'build/routes/ai-home/content.js' ),
	array( 'Current Slug:', 'build-scripts/experiments/slug-generation.js' ),
	array( 'The ability schemas can be inspected here.', 'includes/Experiments/Abilities_Explorer/Admin_Page.php' ),
	array( 'Filter by Value Score', 'includes/Experiments/Comment_Moderation/Comment_Moderation.php' ),
	array( 'Unsupported schema version: %d.', 'includes/REST/Settings_IO_Controller.php' ),
	array( 'Generated by AI. Check the changes before relying on this summary.', 'build-scripts/experiments/revision-change-summary.js' ),
	array( 'There is no earlier revision to compare with.', 'build-scripts/experiments/revision-change-summary-classic.js' ),
	array( 'The <a>MCP Adapter plugin</a> is not active.', 'build-scripts/experiments/mcp-adapter.js' ),
	array( 'This data could not be encoded as JSON.', 'build-scripts/experiments/abilities-explorer.js' ),
	array( 'No label was generated.', 'build-scripts/experiments/block-container-label-generation.js' ),
);
foreach ( $ui_audit_cases as $case ) {
	maca_assert(
		'fixed_ui_candidates' === npcink_cloud_addon_ai_i18n_audit_classify_missing( $case[0], array( $case[1] ) ),
		'AI localization audit surfaces fixed UI despite length or schema vocabulary: ' . $case[1]
	);
}
maca_assert(
	'schema_or_json_fields' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'The ID of the post.', array( 'includes/Abilities/Content/Content.php' ) )
	&& 'dynamic_ability_metadata' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'Query readable users', array( 'includes/Abilities/Users/Users.php' ) )
	&& 'long_prompt_copy' === npcink_cloud_addon_ai_i18n_audit_classify_missing( str_repeat( 'Image generation prompt. ', 12 ), array( 'build-scripts/features/image-generation.js' ) ),
	'AI localization audit keeps dynamic metadata, schema fields, and image prompts separate from fixed UI.'
);
maca_assert(
	'dynamic_ability_metadata' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'WebMCP', array( 'includes/Experiments/WebMCP/WebMCP.php' ) )
	&& 'dynamic_ability_metadata' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'Generates speech audio from text or from a post&#8217;s content.', array( 'includes/Experiments/Text_To_Speech/Text_To_Speech.php' ) )
	&& 'fixed_ui_candidates' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'Voice', array( 'includes/Experiments/Text_To_Speech/Text_To_Speech.php' ) )
	&& 'fixed_ui_candidates' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'WebMCP', array( 'build-scripts/admin/new-page.js' ) ),
	'Reviewed registration metadata stays outside the shim without excluding settings labels or unrelated UI sources.'
);

foreach ( array( 'build-scripts/experiments/mcp-adapter.js', 'build-scripts/experiments/abilities-explorer.js', 'build-scripts/experiments/ai-workspace.js' ) as $bundle ) {
	$entry = array();
	npcink_cloud_addon_ai_i18n_audit_extract_domainless( '(0,t._x)("Filter","verb");(0,t._x)("<div>Page</div>%1$s<div>of %2$d</div>","paging");(0,t.__)("Actions");(0,t._n)("%d field needs attention","%d fields need attention",d);', $bundle, $entry );
	maca_assert(
		npcink_cloud_addon_ai_i18n_audit_bundled_call_covered( 'Filter', $entry['Filter'] )
		&& npcink_cloud_addon_ai_i18n_audit_bundled_call_covered( '%d field needs attention', $entry['%d field needs attention'] )
		&& npcink_cloud_addon_ai_i18n_audit_bundled_call_covered( 'Actions', $entry['Actions'] )
		&& npcink_cloud_addon_ai_i18n_audit_bundled_call_covered( '<div>Page</div>%1$s<div>of %2$d</div>', $entry['<div>Page</div>%1$s<div>of %2$d</div>'] ),
		'AI DataViews exception covers reviewed calls in ' . $bundle
	);
}

$error_source = <<<'PHP'
<?php
// new WP_Error( 'ignored', __( 'Comment is not an error', 'ai' ) );
$schema = array( 'description' => __( 'The current content.', 'ai' ) );
new \WP_Error( 'invalid', sprintf( __( 'The JSON input is invalid: %s', 'ai' ), $value ), array( 'description' => __( 'Error data schema', 'ai' ) ) );
new WP_Error( 'short', esc_html__( 'A minimum of %d characters is required.', 'ai' ) );
PHP;
$error_strings = array();
npcink_cloud_addon_ai_i18n_audit_extract_strings( $error_source, 'includes/Abilities/Demo/Demo.php', $error_strings );
npcink_cloud_addon_ai_i18n_audit_mark_error_messages( $error_source, 'includes/Abilities/Demo/Demo.php', $error_strings );
$error_groups = npcink_cloud_addon_ai_i18n_audit_group_missing( array_keys( $error_strings ), $error_strings );
maca_assert(
	array( 'The JSON input is invalid: %s', 'A minimum of %d characters is required.' ) === $error_groups['ability_error_notices']
	&& empty( $error_strings['Comment is not an error']['error_notice'] )
	&& empty( $error_strings['The current content.']['error_notice'] )
	&& empty( $error_strings['Error data schema']['error_notice'] ),
	'WP_Error message arguments override schema wording without classifying comments, data or adjacent metadata as UI.'
);

ob_start();
$strict_status = npcink_cloud_addon_ai_i18n_audit_main(
	array( 'audit', '--path=' . $fixture_root, '--strict-ui' ), MACA_TEST_ROOT
);
ob_end_clean();
maca_assert( 1 === $strict_status, 'Strict UI audit fails on fixed UI gaps and uncovered runtime domains.' );

$strict_root = $fixture_root . '/strict';
mkdir( $strict_root . '/build/routes/ai-home', 0777, true );
$strict_file = $strict_root . '/build/routes/ai-home/content.js';
file_put_contents( $strict_file, '(0,t._n)("%d field needs attention","%d fields need attention",d);(0,t._x)("Comfortable","Density option for DataView layout");' );
ob_start();
$strict_status = npcink_cloud_addon_ai_i18n_audit_main(
	array( 'audit', '--path=' . $strict_root, '--strict-ui' ), MACA_TEST_ROOT
);
ob_end_clean();
maca_assert( 0 === $strict_status, 'Strict UI audit accepts the reviewed bounded DataViews compatibility exceptions.' );
foreach ( array( 'mcp-adapter', 'abilities-explorer' ) as $bundle ) {
	maca_assert(
		npcink_cloud_addon_ai_i18n_audit_bundled_call_covered( 'Filter', array( 'calls' => array( array(
			'file' => 'build-scripts/experiments/' . $bundle . '.js', 'form' => '_x', 'context' => 'verb',
		) ) ) ),
		'Reviewed AI DataViews bundle covers the exact contextual Filter call: ' . $bundle
	);
}
maca_assert(
	! npcink_cloud_addon_ai_i18n_audit_bundled_call_covered( 'Filter', array( 'calls' => array( array(
		'file' => 'build-scripts/experiments/mcp-adapter.js', 'form' => '_x', 'context' => 'noun',
	) ) ) ),
	'Filter remains bounded to its reviewed verb context.'
);
file_put_contents( $strict_file, '(0,t.__)("Loading suggestions");' );
ob_start();
$strict_status = npcink_cloud_addon_ai_i18n_audit_main(
	array( 'audit', '--path=' . $strict_root, '--strict-ui' ), MACA_TEST_ROOT
);
ob_end_clean();
maca_assert( 1 === $strict_status, 'Strict UI audit rejects new domain-less strings even when the translation map contains them.' );

foreach ( array(
	'(0,t._x)("Comfortable","wrong context");',
	'(0,t.__)("Comfortable");',
	'(0,t._n)("%d field needs attention","Unexpected plural",d);',
) as $wrong_call ) {
	file_put_contents( $strict_file, $wrong_call );
	ob_start();
	$strict_status = npcink_cloud_addon_ai_i18n_audit_main(
		array( 'audit', '--path=' . $strict_root, '--strict-ui' ), MACA_TEST_ROOT
	);
	ob_end_clean();
	maca_assert( 1 === $strict_status, 'Strict UI audit rejects unsupported call forms, plural pairs, and contexts: ' . $wrong_call );
}
unlink( $strict_file );
file_put_contents( $strict_root . '/editor.js', '(0,t._x)("Comfortable","Density option for DataView layout");' );
ob_start();
$strict_status = npcink_cloud_addon_ai_i18n_audit_main(
	array( 'audit', '--path=' . $strict_root, '--strict-ui' ), MACA_TEST_ROOT
);
ob_end_clean();
maca_assert( 1 === $strict_status, 'Strict UI audit rejects a supported key on an unsupported bundle/screen.' );
unlink( $strict_root . '/editor.js' );
file_put_contents( $strict_file, 'var density = [["Comfortable", "comfortable"]];' );
file_put_contents( $strict_root . '/ai.php', "<?php\n/**\n * Version: 1.4.0\n */" );
ob_start();
$strict_status = npcink_cloud_addon_ai_i18n_audit_main(
	array( 'audit', '--path=' . $strict_root, '--strict-ui' ), MACA_TEST_ROOT
);
$strict_report = (string) ob_get_clean();
maca_assert(
	0 === $strict_status && false !== strpos( $strict_report, 'Build literal rescue: 1' )
	&& false !== strpos( $strict_report, 'AI plugin version: 1.4.0' ),
	'Strict UI audit records the scanned plugin version and keeps unproven bare data literals informational.'
);
maca_assert(
	'schema_or_json_fields' === npcink_cloud_addon_ai_i18n_audit_classify_missing( 'The ID of the setting.', array( 'includes/REST/Settings_IO_Controller.php' ) )
	&& 'long_prompt_copy' === npcink_cloud_addon_ai_i18n_audit_classify_missing( str_repeat( 'Image prompt. ', 20 ), array( 'build-scripts/experiments/new-prompt.js' ) ),
	'UI source overrides leave REST schemas and unreviewed experiment prompt files classified separately.'
);

npcink_cloud_addon_ai_i18n_audit_test_rm_dir( $fixture_root );
