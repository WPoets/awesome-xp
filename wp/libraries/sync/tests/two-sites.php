<?php
/**
 * Two sites in one process, for end-to-end tests: temporary copies of the
 * tables of one WordPress (prefixes awxsrc_ and awxtgt_), dropped at the end.
 * Requests to the target are answered here. Set $use_acf = true before including to load ACF too.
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
$acf_file = getenv('AWX_TEST_ACF') ?: '/Users/macbook/development/wp-src-experiments/advanced-custom-fields-pro/acf.php';
if (!empty($use_acf) && !function_exists('acf') && is_file($acf_file)) { require_once $acf_file; }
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
// WP_CONTENT_URL is one constant for both sites.
$content = function ($url) use ($home) { return preg_replace('#^https?://[^/]+#', $home(), $url); };
foreach (array('wp_get_attachment_url', 'content_url') as $f) { add_filter($f, $content, 99); }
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

