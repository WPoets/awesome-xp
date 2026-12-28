<?php
/**
 * AWX Sync: bulk sync end to end between two sites, through the abilities.
 *
 *   AWX_TEST_WP_LOAD=/path/to/wp-load.php php test-batch-two-sites.php
 *
 * Both sites are temporary copies of the tables of one WordPress (prefixes
 * awxsrc_ and awxtgt_), dropped at the end; the site's own tables are only read.
 * HTTP requests to the target are answered in this process. Media is a stand-in:
 * see test-receiver-integration.php for the real handler.
 */
$wp_load = getenv('AWX_TEST_WP_LOAD') ?: ($argv[1] ?? '/Users/macbook/development/wptest/wp-load.php');
if (!is_file($wp_load)) {
	fwrite(STDERR, "SKIP: no WordPress at {$wp_load}\n");
	exit(0);
}
error_reporting(E_ALL & ~E_DEPRECATED);
mysqli_report(MYSQLI_REPORT_OFF);
const SRC = 'https://dev.example.com';
const TGT = 'https://www.example.com';
define('WP_USE_THEMES', false);
define('AWX_SYNC_ROLE', 'source');
define('AWX_SYNC_TARGET_URL', TGT);
define('AWX_SYNC_TOKEN', '0123456789abcdef.' . str_repeat('a', 64));
$_SERVER['HTTP_HOST'] = 'dev.example.com';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once $wp_load;
define('WP_CLI', true); // after WordPress, so only the sync command file sees it
require_once __DIR__ . '/cli-stubs.php';
require_once dirname(__DIR__, 3) . '/abilities/operations/class-operation-base.php';
require_once dirname(__DIR__) . '/sync-init.php';
require_once dirname(__DIR__) . '/abilities/class-sync-abilities.php';
require_once dirname(__DIR__) . '/abilities/class-sync-code-abilities.php';

use aw2\sync\{Identity, Receiver, Schema, Sync_Http_Exception, Manifest_Store};
use aw2\sync\abilities\Sync_Abilities;

$failures = 0;
function assert_true($c, $m) { global $failures; if (!$c) { $failures++; echo "❌ FAIL: $m\n"; return; } echo "✅ PASS: $m\n"; }

/* ---- two sites ---- */
$on_target = false;
$real = $wpdb->prefix;
$drop = function () use ($wpdb) {
	foreach (array('awxsrc_', 'awxtgt_') as $p) {
		foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($p) . '%')) as $t) {
			$wpdb->query("DROP TABLE `{$t}`");
		}
	}
};
$drop();
register_shutdown_function(function () use ($drop, $wpdb, $real) { $drop(); $wpdb->set_prefix($real); });
foreach (array('awxsrc_', 'awxtgt_') as $p) {
	foreach ($wpdb->tables('all', false) as $t) {
		$from = isset($wpdb->$t) ? $wpdb->$t : $real . $t;
		if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $from))) { continue; }
		$wpdb->query("CREATE TABLE `{$p}{$t}` LIKE `{$from}`");
		if (!in_array($t, array('posts', 'postmeta', 'comments', 'commentmeta'), true)) {
			$wpdb->query("INSERT INTO `{$p}{$t}` SELECT * FROM `{$from}`");
		}
	}
	$wpdb->query("UPDATE {$p}options SET option_name = '{$p}user_roles' WHERE option_name = '{$real}user_roles'");
	$wpdb->query("UPDATE {$p}usermeta SET meta_key = REPLACE(meta_key, '{$real}', '{$p}') WHERE meta_key IN ('{$real}capabilities', '{$real}user_level')");
}
function site(bool $target) {
	global $on_target, $wpdb;
	$on_target = $target;
	$wpdb->set_prefix($target ? 'awxtgt_' : 'awxsrc_');
	wp_cache_flush();
	wp_roles()->for_site();
}
function on_target(callable $fn) { site(true); try { return $fn(); } finally { site(false); } }
$home = function () { global $on_target; return $on_target ? TGT : SRC; };
foreach (array('pre_option_home', 'pre_option_siteurl') as $f) { add_filter($f, $home, 99); }
remove_all_filters('option_home');
add_filter('option_home', $home, 99);
$wp_rewrite->set_permalink_structure('/%postname%/');
do_action('init');
foreach (array(true, false) as $t) { site($t); Schema::install(); update_option(Schema::OPTION, Schema::DB_VERSION, false); }
$admin = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ids'));
wp_set_current_user((int) $admin[0]);

/* ---- the target, answering HTTP ---- */
$requests = array();
$fail = null;        // fn(route, body): ?Sync_Http_Exception|'down'
$old_target = false; // no placeholders
add_filter('pre_http_request', function ($x, $args, $url) {
	global $requests, $fail, $old_target;
	$route = preg_replace('#^.*/awx-sync/v1/#', '', (string) parse_url($url, PHP_URL_PATH));
	if ($route === 'media') {
		preg_match('/\r\n\r\n(\{.*?\})\r\n--/s', $args['body'], $m);
		$b = json_decode($m[1], true);
	} else {
		$b = json_decode($args['body'], true);
	}
	$requests[] = array($route, $b);
	return on_target(function () use ($route, $b, $fail, $old_target) {
		$r = new Receiver();
		try {
			$e = $fail ? $fail($route, $b) : null;
			if ($e === 'down') { return new WP_Error('http_request_failed', 'connection refused'); }
			if ($e) { throw $e; }
			switch ($route) {
				case 'handshake':
					$d = $r->handshake($b);
					if ($old_target) { $d['features'] = array(); }
					break;
				case 'plan': $d = $r->plan($b); break;
				case 'pages': $d = $r->write_page($b, $b['run_id'], $b['step_id']); break;
				case 'blocks': $d = $r->write_block($b, $b['run_id'], $b['step_id']); break;
				case 'pages/reserve': $d = $r->reserve_pages($b, $b['run_id'], $b['step_id']); break;
				case 'pages/release': $d = $r->release_pages($b, $b['run_id'], $b['step_id']); break;
				case 'batches/finish': $d = $r->finish_batch($b, $b['run_id']); break;
				case 'media':
					$id = wp_insert_attachment(array('post_title' => $b['media']['title'], 'post_mime_type' => $b['media']['mime']), '2026/01/' . $b['media']['file']);
					wp_update_attachment_metadata($id, array('width' => 1, 'height' => 1, 'file' => $b['media']['file']));
					update_post_meta($id, Identity::META_UUID, $b['media']['uuid']);
					update_post_meta($id, Identity::META_FILE_HASH, $b['media']['sha256']);
					$d = array('id' => $id);
					break;
				default: throw new Sync_Http_Exception('no_route', $route, 404);
			}
			return array('response' => array('code' => 200), 'headers' => array(), 'body' => json_encode($d));
		} catch (Sync_Http_Exception $e) {
			return array('response' => array('code' => $e->status), 'headers' => array(), 'body' => json_encode(array('code' => 'awx_sync_' . $e->code_slug, 'message' => $e->getMessage(), 'data' => array('status' => $e->status, 'retryable' => $e->retryable, 'details' => $e->details))));
		}
	});
}, 10, 3);

/* ---- helpers ---- */
function ability(string $name, array $in) { $a = Sync_Abilities::abilities()['awesome/' . $name]; return (new $a['operation']())->execute($in); }
function ok(string $name, array $in) { $r = ability($name, $in); if (empty($r['success'])) { throw new RuntimeException($name . ': ' . json_encode($r['error'])); } return $r['data']; }
function prepare(array $b) { $n = 0; while ($b['status'] === 'planning' && $n++ < 200) { $b = ok('sync-batch-prepare', array('batch_id' => $b['batch_id'])); } return $b; }
function run(array $b, array $confirm = array()) { $b = ok('sync-batch-confirm', array('batch_id' => $b['batch_id']) + $confirm); $n = 0; while ($b['status'] === 'running' && $n++ < 1000) { $b = ok('sync-batch-step', array('batch_id' => $b['batch_id'])); } return $b; }
function batch(array $ids, array $confirm = array()) { return run(prepare(ok('sync-batch-create', array('post_ids' => $ids))), $confirm); }
function states(array $b): string { return implode(',', array_column($b['items'], 'status')); }
function add(string $title, string $content = '', array $x = array()): int { $id = wp_insert_post(wp_slash($x + array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content))); Identity::ensure_uuid($id); return $id; }
function edit(int $id, string $content) { wp_update_post(wp_slash(array('ID' => $id, 'post_content' => $content))); }
function a(string $path): string { return '<!-- wp:paragraph --><p><a href="' . SRC . $path . '">x</a></p><!-- /wp:paragraph -->'; }
function by_id(int $id, string $path): string { return '<!-- wp:navigation-link {"label":"T","type":"page","id":' . $id . ',"url":"' . SRC . $path . '"} /-->'; }
function there(int $source_id): ?WP_Post { $u = Identity::get_uuid($source_id); return on_target(function () use ($u) { $id = Identity::find_by_uuid($u); return $id ? get_post($id) : null; }); }
function sent(string $route): int { global $requests; return count(array_filter($requests, function ($r) use ($route) { return $r[0] === $route; })); }
function drafts(): int { return on_target(function () { global $wpdb; return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = '" . Receiver::META_RESERVED . "'"); }); }

function release(string $id): ?array { return aw2\sync\Release_Store::get($id); }
/** "status: action,action" of the entry on both sites, which must agree. */
function audit(array $b): string {
	$one = function () use ($b) { $x = release($b['batch_id']); return $x ? $x['status'] . ': ' . implode(',', array_column($x['items'], 'action')) : 'none'; };
	$here = $one(); $there = on_target($one);
	return $here === $there ? $here : "source [{$here}] target [{$there}]";
}
function releases(): int { global $wpdb; return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Schema::table('releases')); }

echo "=== Pages that refer to each other ===\n";
$a = add('Alpha'); $b = add('Beta', a('/alpha/'));
$p = add('Parent'); $k = add('Kid', '', array('post_parent' => $p));
edit($a, by_id($b, '/beta/') . a('/parent/kid/#top'));
edit($b, by_id($a, '/alpha/'));
on_target(function () { wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Other', 'post_name' => 'beta')); });
$r = prepare(ok('sync-batch-create', array('post_ids' => array($a, $b, $k, $p))));
assert_true($r['status'] === 'awaiting_confirm' && states($r) === 'ready,ready,ready,ready', 'all four can go: ' . states($r));
assert_true($r['summary']['create'] === 4 && $r['summary']['publishes'] === 4, 'summary counts pages to create and publish');
assert_true(there($a) === null && drafts() === 0, 'nothing is written before the confirmation');
$r = run($r);
assert_true($r['status'] === 'done' && states($r) === 'done,done,done,done', 'batch done');
$ta = there($a); $tb = there($b); $tk = there($k); $tp = there($p);
assert_true(strpos($ta->post_content, '"id":' . $tb->ID) !== false && strpos($tb->post_content, '"id":' . $ta->ID) !== false, 'pages that need each other by ID carry the target IDs');
assert_true($tb->post_name === 'beta-2' && strpos($ta->post_content, TGT . '/beta-2/') !== false, 'a link uses the address the page really gets when its slug is taken');
assert_true(strpos($ta->post_content, TGT . '/parent/kid/#top') !== false && (int) $tk->post_parent === $tp->ID, 'child page sits under its parent and links to it are right');
assert_true($ta->post_status === 'publish' && $ta->post_title === 'Alpha' && drafts() === 0, 'placeholders became real pages');
assert_true(audit($r) === 'success: created,created,created,created' && releases() === 1 && on_target('releases') === 1, 'one audit entry on each site: ' . audit($r));
$x = on_target(function () use ($r) { return release($r['batch_id']); });
$me = wp_get_current_user();
assert_true($x['kind'] === 'batch' && $x['label'] === '4 pages' && $x['source_url'] === SRC && $x['target_url'] === TGT && $x['author_name'] === $me->display_name && $x['author_email'] === $me->user_email && $x['completed_at'], 'the target knows who synced, and from where');
assert_true($x['items'][0]['post_id'] > 0 && get_class($ta) && in_array($ta->ID, array_column($x['items'], 'post_id'), true), 'items carry the target IDs');
$n = sent('pages');
$r = batch(array($a, $b, $k, $p));
assert_true(audit($r) === 'none', 'a batch that writes nothing leaves no entry');
assert_true($r['status'] === 'done' && states($r) === 'unchanged,unchanged,unchanged,unchanged' && sent('pages') === $n, 'a second run has nothing to do');

echo "\n=== Shared files and blocks ===\n";
$file = wp_upload_dir()['basedir'] . '/awx-batch-test.png';
wp_mkdir_p(dirname($file));
file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
register_shutdown_function(function () use ($file) { @unlink($file); });
$m = wp_insert_attachment(array('post_title' => 'Pic', 'post_mime_type' => 'image/png'), $file);
wp_update_attachment_metadata($m, array('width' => 1, 'height' => 1, 'file' => 'awx-batch-test.png'));
Identity::ensure_uuid($m); Identity::file_hash($m);
$cta = add('CTA', a('/share-one/'), array('post_type' => 'wp_block'));
$use = '<!-- wp:block {"ref":' . $cta . '} /-->';
$s1 = add('Share One', $use); $s2 = add('Share Two', $use);
foreach (array($s1, $s2) as $id) { set_post_thumbnail($id, $m); }
$r = prepare(ok('sync-batch-create', array('post_ids' => array($s1, $s2))));
assert_true($r['summary']['media_count'] === 1 && $r['summary']['blocks_count'] === 1, 'counted once in the summary');
$media = sent('media'); $blocks = sent('blocks');
$once = true;
$fail = function ($route) use (&$once) { if ($route === 'media' && $once) { $once = false; return new Sync_Http_Exception('bad_file', 'refused', 422); } };
$r = run($r);
$fail = null;
assert_true(states($r) === 'failed,done' && $r['status'] === 'partial', 'the page whose upload failed fails, the next page tries the file again: ' . states($r));
$r = run(prepare(ok('sync-batch-retry', array('batch_id' => $r['batch_id']))));
assert_true($r['status'] === 'done' && states($r) === 'done,done', 'retry finishes the failed page only');
assert_true(sent('media') - $media === 2 && sent('blocks') - $blocks === 1, 'the file was sent once after the failure, the block once in all');
$u1 = add('Share Three', $use); $u2 = add('Share Four', $use);
edit($cta, a('/share-two/')); $blocks = sent('blocks');
$r = batch(array($u1, $u2));
assert_true($r['status'] === 'done' && sent('blocks') - $blocks === 1, 'a changed block is updated once for both pages');

echo "\n=== A page that fails halfway ===\n";
$f1 = add('Fail One'); $f2 = add('Fail Two', a('/fail-one/')); $f3 = add('Fail Three', by_id($f1, '/fail-one/')); $f4 = add('Fail Four');
$uf = Identity::get_uuid($f1);
$fail = function ($route, $b) use ($uf) { if ($route === 'pages' && $b['uuid'] === $uf) { return new Sync_Http_Exception('write_failed', 'nope', 422); } };
$r = batch(array($f1, $f2, $f3, $f4));
assert_true($r['status'] === 'partial' && states($r) === 'failed,done,failed,done', 'the others go on: ' . states($r));
assert_true($r['items'][2]['error']['code'] === 'dependency_failed' && strpos($r['items'][2]['error']['message'], 'Fail One') !== false, 'the page that needs it by ID names it');
assert_true($r['summary']['drafts_left'] === array('Fail One') && there($f1)->post_status === 'draft', 'its placeholder stays a hidden draft');
assert_true(on_target(function () use ($r) { return release($r['batch_id'])['status']; }) === 'partial' && release($r['batch_id'])['summary']['by_action'] == array('failed' => 2, 'created' => 2), 'audit entry is partial');
$x = on_target(function () use ($r) { return array_column(release($r['batch_id'])['items'], 'note', 'title'); });
assert_true($x['Fail One'] !== '' && strpos($x['Fail Three'], 'Fail One') !== false, 'the target keeps why pages failed');
$fail = null;
$n = sent('pages');
$r = run(prepare(ok('sync-batch-retry', array('batch_id' => $r['batch_id']))));
assert_true($r['status'] === 'done' && sent('pages') - $n === 2 && there($f1)->post_status === 'publish' && drafts() === 0, 'retry writes only the two failed pages');
$x = on_target(function () use ($r) { return release($r['batch_id']); });
assert_true($x['status'] === 'success' && $x['summary']['by_action'] == array('created' => 4) && release($r['batch_id'])['summary']['by_action'] == array('created' => 4), 'retry completes the same entry');
assert_true(strpos(there($f2)->post_content, TGT . '/fail-one/"') !== false, 'the page written earlier already links to the right address');

echo "\n=== Cancel ===\n";
$c1 = add('Cancel One', a('/cancel-two/')); $c2 = add('Cancel Two', a('/cancel-three/')); $c3 = add('Cancel Three', a('/cancel-two/'));
$r = prepare(ok('sync-batch-create', array('post_ids' => array($c1, $c2, $c3))));
$r = ok('sync-batch-confirm', array('batch_id' => $r['batch_id']));
$r = ok('sync-batch-step', array('batch_id' => $r['batch_id']));
assert_true(drafts() === 2, 'placeholders exist');
$r = ok('sync-batch-cancel', array('batch_id' => $r['batch_id']));
assert_true(audit($r) === 'failed: not_synced,not_synced,not_synced' && release($r['batch_id'])['error'] === 'Cancelled.', 'a cancelled batch is closed in the audit: ' . audit($r));
assert_true($r['status'] === 'cancelled' && drafts() === 0 && there($c2) === null, 'cancel removes unused placeholders');
assert_true(Manifest_Store::open_for_post($c1) === null, 'the editor is not offered a run to resume');
$uf = Identity::get_uuid($c2);
$fail = function ($route, $b) use ($uf) { if ($route === 'pages' && $b['uuid'] === $uf) { return new Sync_Http_Exception('write_failed', 'nope', 422); } };
$r = batch(array($c1, $c2, $c3));
$r = ok('sync-batch-cancel', array('batch_id' => $r['batch_id']));
assert_true(there($c2) !== null, 'a placeholder a written page links to is kept');
$fail = null;
$x = ok('sync-analyze', array('post_id' => $c2)); $x = ok('sync-plan', array('run_id' => $x['run_id']));
assert_true($x['plan']['summary']['page_action'] === 'create', 'a single sync sees it as a page to create');
ok('sync-confirm', array('run_id' => $x['run_id']));
do { $x = ok('sync-step', array('run_id' => $x['run_id'])); } while ($x['status'] === 'running');
$y = on_target(function () use ($x) { return release($x['run_id']); });
assert_true($y['kind'] === 'page' && $y['source_url'] === SRC && $y['author_name'] === $me->display_name && $y['items'][0]['action'] === 'created' && release($x['run_id'])['items'][0]['action'] === 'created', 'a single sync has its own entry, with its source site');
assert_true($x['status'] === 'done' && there($c2)->post_status === 'publish' && drafts() === 0, 'and fills it in');

echo "\n=== Edited on the target ===\n";
on_target(function () use ($a) { global $wpdb; $wpdb->query("UPDATE {$wpdb->posts} SET post_content = CONCAT(post_content, '<!-- edited -->') WHERE post_name IN ('alpha','share-one')"); });
edit($a, a('/beta/')); edit($s1, $use . a('/beta/')); edit($f4, a('/beta/'));
$r = prepare(ok('sync-batch-create', array('post_ids' => array($a, $s1, $f4))));
assert_true($r['summary']['needs_overwrite'] === 2, 'edited pages are flagged');
$r = run($r, array('overwrite' => array($s1)));
assert_true(states($r) === 'skipped,done,done' && $r['items'][0]['error']['code'] === 'overwrite_required' && $r['status'] === 'done', 'only the page that was allowed is overwritten: ' . states($r));
assert_true(strpos(there($a)->post_content, 'edited') !== false && strpos(there($s1)->post_content, 'edited') === false, 'edits on the target are kept or replaced accordingly');

echo "\n=== Problems ===\n";
$g1 = add('Gone'); $g2 = add('Stays'); $r = ok('sync-batch-create', array('post_ids' => array($g1, $g2)));
wp_trash_post($g1);
$r = prepare($r);
assert_true(states($r) === 'error,ready' && $r['items'][0]['error']['code'] === 'post_trashed', 'a page that cannot be read does not stop the batch');
$fail = function () { return 'down'; };
ok('sync-batch-confirm', array('batch_id' => $r['batch_id']));
$client = aw2\sync\Sync_Client::from_config();
$client->sleeper = function () {}; // same retries, without the waiting
$engine = new aw2\sync\Batch_Orchestrator($client);
do { $r = $engine->step_batch($r['batch_id']); } while ($r['status'] === 'running');
assert_true($r['status'] === 'failed' && strpos((string) $r['error'], 'transport') === 0, 'an unreachable target stops the batch with a clear reason');
assert_true(release($r['batch_id'])['status'] === 'failed' && release($r['batch_id'])['error'] !== '', 'recorded as failed here');
$fail = null;
$r = run(prepare(ok('sync-batch-retry', array('batch_id' => $r['batch_id']))));
assert_true(there($g2) !== null && $r['status'] === 'partial', 'retry continues when it is back');
assert_true(audit($r) === 'partial: failed,created' && release($r['batch_id'])['error'] === '', 'and corrects the entry: ' . audit($r));
$fail = function ($route) { if ($route === 'batches/finish') { return new Sync_Http_Exception('broken', 'nope', 422); } };
$x1 = add('Audit Broken'); $r = batch(array($x1));
$fail = null;
assert_true($r['status'] === 'done' && strpos((string) $r['error'], 'audit entry on the target') !== false && on_target(function () use ($r) { return release($r['batch_id'])['status']; }) === 'running', 'a failing audit call does not fail the batch, but is reported');
$code = wp_generate_uuid4();
on_target(function () use ($code) {
	aw2\sync\Release_Store::record(array('release_id' => $code, 'kind' => 'code', 'label' => 'Deploy', 'status' => 'success'));
	$d = (new Receiver())->finish_batch(array('release' => array('status' => 'failed', 'label' => 'x'), 'items' => array()), $code);
	assert_true($d['recorded'] === false && release($code)['label'] === 'Deploy' && release($code)['status'] === 'success', 'a batch cannot overwrite the entry of a code deploy');
});
$h = add('Conflict'); batch(array($h)); edit($h, a('/beta/'));
$r = prepare(ok('sync-batch-create', array('post_ids' => array($h, $g2))));
ok('sync-analyze', array('post_id' => $h));
$r = run($r);
assert_true($r['items'][0]['error']['code'] === 'superseded', 'a page synced from the editor meanwhile is not written from old data');
$o1 = add('Ex One'); $o2 = add('Ex Two', by_id($o1, '/ex-one/'));
$r = run(prepare(ok('sync-batch-create', array('post_ids' => array($o1, $o2)))), array('exclude' => array($o1)));
assert_true(states($r) === 'skipped,blocked' && there($o2) === null, 'leaving out a page also holds back the page that needs it: ' . states($r));

echo "\n=== Older target ===\n";
$old_target = true;
$n = sent('pages/reserve');
$q1 = add('Old One', by_id(0, '/x/')); $q2 = add('Old Two'); edit($q1, by_id($q2, '/old-two/')); $q3 = add('Old Three', a('/old-one/'));
$r = batch(array($q1, $q3, $q2));
assert_true($r['status'] === 'done' && strpos(there($q1)->post_content, '"id":' . there($q2)->ID) !== false, 'one-way references work by order alone: ' . states($r));
assert_true(release($r['batch_id'])['status'] === 'success' && on_target(function () use ($r) { return release($r['batch_id']) === null && release($r['items'][0]['run_id'])['kind'] === 'page'; }), 'an older target keeps one entry per page');
$z1 = add('Loop One'); $z2 = add('Loop Two', by_id($z1, '/loop-one/')); edit($z1, by_id($z2, '/loop-two/'));
$l1 = add('Link One', a('/link-two/')); $l2 = add('Link Two', a('/link-one/'));
$r = batch(array($z1, $z2, $l1, $l2));
assert_true(states($r) === 'blocked,blocked,done,done' && $r['items'][0]['blockers'][0]['code'] === 'circular_reference', 'only references by ID in a circle are blocked: ' . states($r));
assert_true(strpos(there($l1)->post_content, TGT . '/link-two/') !== false && strpos(there($l2)->post_content, TGT . '/link-one/') !== false, 'plain links in a circle use the path');
assert_true(sent('pages/reserve') === $n, 'no placeholder was asked for');
$old_target = false;

echo "\n=== Limits and access ===\n";
$r = ability('sync-batch-create', array('post_ids' => array($a, 999999999)));
assert_true($r['error']['code'] === 'forbidden', 'posts that do not exist or cannot be edited are refused');
add_filter('awx_sync_batch_limit', function () { return 2; });
$r = ability('sync-batch-create', array('post_ids' => array($a, $b, $k)));
assert_true($r['error']['code'] === 'batch_too_large', 'a selection above the limit is refused whole');
remove_all_filters('awx_sync_batch_limit');
$r = ok('sync-batch-create', array('post_ids' => array($a, $b)));
$editor = wp_insert_user(array('user_login' => 'awx-batch-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor'));
wp_set_current_user($editor);
assert_true(ability('sync-batch-status', array('batch_id' => $r['batch_id']))['error']['code'] === 'forbidden', 'editors who are not Awesome developers are refused');
$author = new WP_User($editor); $author->set_role('author'); $author->add_cap('develop_for_awesomeui'); wp_set_current_user(0); wp_set_current_user($editor);
assert_true(ability('sync-batch-prepare', array('batch_id' => $r['batch_id']))['error']['code'] === 'forbidden', 'a developer who cannot edit the pages is refused');
wp_set_current_user((int) $admin[0]);
$other = new mysqli();
$sock = strpos(DB_HOST, ':') !== false ? explode(':', DB_HOST, 2) : array(DB_HOST, null);
if (@$other->real_connect($sock[0], DB_USER, DB_PASSWORD, DB_NAME, is_numeric($sock[1]) ? (int) $sock[1] : 0, is_numeric($sock[1]) ? null : $sock[1])) {
	$other->query("SELECT GET_LOCK('awx_{$r['batch_id']}', 0)");
	assert_true(ability('sync-batch-prepare', array('batch_id' => $r['batch_id']))['error']['code'] === 'batch_busy', 'a second tab is told the batch is busy');
	$other->close();
}

echo "\n=== wp awx sync push ===\n";
function push(array $ids, array $flags = array()): string {
	WP_CLI::$out = array();
	try { (new aw2\sync\Sync_CLI_Command())->push(array_map('strval', $ids), $flags); } catch (RuntimeException $e) {}
	return implode("\n", WP_CLI::$out);
}
$w1 = add('Cli One'); $w2 = add('Cli Two', by_id($w1, '/cli-one/'));
$o = push(array($w2, $w1));
assert_true(strpos($o, '2 to create') !== false && strpos($o, 'Dry run only') !== false && there($w1) === null, 'several IDs without --yes only print the plan');
$o = push(array($w2, $w1), array('yes' => true));
assert_true(strpos($o, 'Success: 2 synced, 0 already up to date.') !== false && there($w2) !== null, 'with --yes both are synced');
$uf = Identity::get_uuid($w1); edit($w1, a('/alpha/')); edit($w2, a('/alpha/'));
$fail = function ($route, $b) use ($uf) { if ($route === 'pages' && $b['uuid'] === $uf) { return new Sync_Http_Exception('write_failed', 'nope', 422); } };
$o = push(array($w1, $w2), array('yes' => true));
assert_true(strpos($o, 'Error: 1 of 2 posts were not synced.') !== false && strpos(there($w2)->post_content, '/alpha/') !== false, 'one failure ends with an error, the other page is synced');
$fail = null;
$o = push(array($w1), array('yes' => true));
assert_true(strpos($o, 'Success: Synced.') !== false && strpos($o, 'Batch') === false, 'a single ID still takes the single-page route');

echo "\n=== Fifty pages ===\n";
$ids = array();
for ($i = 0; $i < 50; $i++) { $ids[] = add("Bulk {$i}", a('/bulk-' . (($i + 1) % 50) . '/')); }
$t = microtime(true);
$r = batch($ids);
$wrong = 0;
foreach ($ids as $i => $id) { $wrong += strpos(there($id)->post_content, TGT . '/bulk-' . (($i + 1) % 50) . '/') === false ? 1 : 0; }
assert_true($r['status'] === 'done' && $wrong === 0 && drafts() === 0, sprintf('50 pages linked in a circle all arrive with working links (%.1fs)', microtime(true) - $t));

echo $failures ? "\n❌ {$failures} assertion(s) failed\n" : "\n✅ All assertions passed.\n";
exit($failures ? 1 : 0);
