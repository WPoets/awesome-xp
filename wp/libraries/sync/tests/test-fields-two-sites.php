<?php
/**
 * AWX Sync: title, slug, featured image, terms and custom fields between two
 * sites, and the confirmation of differences.
 *
 *   AWX_TEST_WP_LOAD=/path/to/wp-load.php AWX_TEST_ACF=/path/to/acf.php php test-fields-two-sites.php
 *
 * See two-sites.php. The ACF part needs ACF Pro and is skipped without it.
 */
$use_acf = true;
require __DIR__ . '/two-sites.php';

use aw2\sync\{Identity, Receiver, Planner, Field_Store, Sync_Http_Exception};

register_post_type('book', array('public' => true, 'supports' => array('title', 'editor', 'custom-fields')));
register_post_type('secret', array('public' => false));
register_taxonomy('genre', array('book', 'page'), array('public' => true));

function single(int $id, array $confirm = array()): array {
	$a = ok('sync-analyze', array('post_id' => $id));
	$p = ok('sync-plan', array('run_id' => $a['run_id']));
	if ($p['status'] !== 'awaiting_confirm') { return $p; }
	$r = ability('sync-confirm', array('run_id' => $a['run_id']) + $confirm);
	if (empty($r['success'])) { return array('status' => 'refused', 'error' => $r['error'], 'plan' => $p['plan']); }
	do { $v = ok('sync-step', array('run_id' => $a['run_id'])); } while ($v['status'] === 'running' && empty($v['error']));
	return $v + array('plan' => $p['plan']);
}
function labels(array $r): string { return implode(',', array_column($r['plan']['summary']['fields'], 'label')); }
function codes(array $r): array { return array_column($r['plan']['warnings'], 'code'); }
function meta_there(int $src, string $key, bool $one = true) { $t = there($src); return on_target(function () use ($t, $key, $one) { return get_post_meta($t->ID, $key, $one); }); }
function id_there(int $src): int { return (int) there($src)->ID; }
function att(string $name): int {
	$f = wp_upload_dir()['basedir'] . "/{$name}";
	wp_mkdir_p(dirname($f)); file_put_contents($f, 'x' . $name);
	register_shutdown_function(function () use ($f) { @unlink($f); });
	$id = wp_insert_attachment(array('post_title' => $name, 'post_mime_type' => 'image/png'), $f);
	update_post_meta($id, '_wp_attached_file', $name);
	Identity::ensure_uuid($id); Identity::file_hash($id);
	return $id;
}
function media_there(int $id): int { $u = Identity::get_uuid($id); return (int) on_target(function () use ($u) { return Identity::find_by_uuid($u); }); }

echo "=== A new post arrives complete ===\n";
$term = wp_insert_term('Crime Novel', 'genre', array('slug' => 'crime'))['term_id'];
$b = add('First Book', a('/x/'), array('post_type' => 'book', 'post_name' => 'first-book', 'post_excerpt' => 'Short "text" with \\ slash', 'post_date' => '2020-02-03 04:05:06', 'post_date_gmt' => '2020-02-03 04:05:06', 'menu_order' => 7, 'comment_status' => 'closed', 'post_password' => 'pw'));
wp_set_object_terms($b, array($term), 'genre');
$img = att('awx-cover.png'); set_post_thumbnail($b, $img);
update_post_meta($b, 'price', '10');
update_post_meta($b, 'quote', wp_slash('He said "C:\\dir" ünïcode'));
update_post_meta($b, 'nested', array('a' => array(1, 2.5, 'x', true), 'link' => SRC . '/nowhere/', 'q' => 'it\'s'));
add_post_meta($b, 'multi', 'one'); add_post_meta($b, 'multi', 'two');
$json = json_encode(array(array('settings' => new stdClass(), 'url' => SRC . '/nowhere/', 'n' => array())));
update_post_meta($b, '_builder_data', wp_slash($json));
update_post_meta($b, '_edit_lock', '123:1');
update_post_meta($b, '_yoast_wpseo_primary_genre', $term);
$r = single($b);
$t = there($b);
assert_true($r['status'] === 'done' && $r['plan']['summary']['fields'] === array(), 'a new post needs no confirmation of fields: ' . json_encode($r['error'] ?? null));
assert_true($t->post_excerpt === 'Short "text" with \\ slash' && $t->post_date_gmt === '2020-02-03 04:05:06' && (int) $t->menu_order === 7 && $t->comment_status === 'closed' && $t->post_password === 'pw', 'excerpt, date, order, comments and password');
assert_true(meta_there($b, 'price') === '10' && meta_there($b, 'quote') === 'He said "C:\\dir" ünïcode' && meta_there($b, 'multi', false) === array('one', 'two'), 'plain, quoted and repeated custom fields');
assert_true(meta_there($b, 'nested') === array('a' => array(1, 2.5, 'x', true), 'link' => TGT . '/nowhere/', 'q' => 'it\'s'), 'arrays keep their types, and links in them move to the target: ' . json_encode(meta_there($b, 'nested')));
assert_true(meta_there($b, '_builder_data') === str_replace('dev.example.com', 'www.example.com', $json), 'links inside JSON move too, the rest is untouched');
$tt = on_target(function () use ($t) { return array(wp_get_object_terms($t->ID, 'genre', array('fields' => 'slugs')), get_term_by('slug', 'crime', 'genre')->term_id, (int) get_post_thumbnail_id($t->ID)); });
assert_true($tt[0] === array('crime') && (string) $tt[1] === meta_there($b, '_yoast_wpseo_primary_genre') && $tt[2] === media_there($img), 'terms, a term ID in an SEO field, and the featured image');
assert_true(meta_there($b, '_edit_lock') === '', 'editor locks stay behind');
$r = single($b);
assert_true($r['status'] === 'done' && $r['plan']['summary']['nothing_to_do'], 'a second sync has nothing to do: ' . labels($r));

echo "\n=== Differences are shown and must be confirmed ===\n";
wp_update_post(array('ID' => $b, 'post_title' => 'Renamed Book', 'post_name' => 'renamed'));
update_post_meta($b, 'price', '12');
delete_post_meta($b, 'quote');
$r = single($b);
assert_true($r['status'] === 'refused' && $r['error']['code'] === 'fields_unconfirmed' && labels($r) === 'Title,Slug,price,quote', 'refused until confirmed: ' . labels($r));
$f = array_column($r['plan']['summary']['fields'], null, 'key');
assert_true($f['price']['from'] === '10' && $f['price']['to'] === '12' && $f['price']['edited'] === false && $f['quote']['change'] === 'removed' && $f['@title']['to'] === 'Renamed Book', 'both values are shown');
assert_true(meta_there($b, 'price') === '10' && there($b)->post_title === 'First Book', 'nothing was written');
$r = single($b, array('confirm_fields' => true));
$t = there($b);
assert_true($r['status'] === 'done' && $t->post_title === 'Renamed Book' && $t->post_name === 'renamed' && meta_there($b, 'price') === '12' && meta_there($b, 'quote') === '', 'written after confirmation, removed fields included');
$note = on_target(function () use ($r) { return aw2\sync\Release_Store::get($r['run_id'])['items'][0]['note']; });
assert_true(strpos($note, 'price: 10 → 12') !== false && strpos($note, 'Title: First Book → Renamed Book') !== false && $note === aw2\sync\Release_Store::get($r['run_id'])['items'][0]['note'], 'the audit keeps the old values: ' . $note);
$tid = $t->ID;
on_target(function () use ($tid) { update_post_meta($tid, 'price', '99'); update_post_meta($tid, 'only_here', 'yes'); });
$r = single($b);
$f = $r['plan']['summary']['fields'];
assert_true($r['status'] === 'refused' && count($f) === 1 && $f[0]['from'] === '99' && $f[0]['edited'] === true, 'a value edited on the target is found and marked');
assert_true($r['plan']['summary']['fields_kept'] === array('only_here'), 'fields only the target has are listed');
$a1 = ok('sync-analyze', array('post_id' => $b)); ok('sync-plan', array('run_id' => $a1['run_id'])); ok('sync-confirm', array('run_id' => $a1['run_id'], 'confirm_fields' => true));
on_target(function () use ($tid) { update_post_meta($tid, 'price', '100'); });
$v = ok('sync-step', array('run_id' => $a1['run_id']));
assert_true($v['error']['code'] === 'conflict' && meta_there($b, 'price') === '100', 'a change after the check stops the sync');
$r = single($b, array('confirm_fields' => true));
assert_true($r['status'] === 'done' && meta_there($b, 'price') === '12' && meta_there($b, 'only_here') === 'yes', 'and target-only fields are kept');

echo "\n=== Featured image, terms and parent on their own ===\n";
$img2 = att('awx-cover-2.png'); $x = add('Carrier'); set_post_thumbnail($x, $img2); single($x); // the file is on the target now
set_post_thumbnail($b, $img2); wp_set_object_terms($b, array(), 'genre');
$r = single($b);
assert_true(labels($r) === 'Featured image,Tags' || strpos(labels($r), 'Featured image,') === 0, 'noticed although the content is the same: ' . labels($r));
$f = array_column($r['plan']['summary']['fields'], null, 'key');
assert_true($f['@thumbnail']['from'] === 'awx-cover.png' && $f['@thumbnail']['to'] === 'awx-cover-2.png' && $f['@terms:genre']['from'] === 'Crime Novel' && $f['@terms:genre']['to'] === '', 'shown by name: ' . json_encode(array($f['@terms:genre'], $f['@thumbnail'])));
single($b, array('confirm_fields' => true));
assert_true(on_target(function () use ($tid) { return (int) get_post_thumbnail_id($tid); }) === media_there($img2) && on_target(function () use ($tid) { return wp_get_object_terms($tid, 'genre'); }) === array(), 'both updated');
$p1 = add('New Parent'); $c = add('Child Page'); single($c);
wp_update_post(array('ID' => $c, 'post_parent' => $p1));
$r = single($c, array('confirm_fields' => true));
assert_true(in_array('parent_missing', codes($r), true) && (int) there($c)->post_parent === 0, 'a parent the target lacks is a warning');
$r = batch(array($c, $p1), array('confirm_fields_all' => true));
assert_true($r['status'] === 'done' && (int) there($c)->post_parent === id_there($p1), 'together in a batch the page moves below its new parent: ' . states($r));

echo "\n=== Things that cannot be sent ===\n";
$h = add('Odd');
global $wpdb;
$wpdb->insert($wpdb->postmeta, array('post_id' => $h, 'meta_key' => 'obj', 'meta_value' => 'O:8:"stdClass":1:{s:1:"a";i:1;}'));
update_post_meta($h, 'hero_image', (string) $img);
$r = single($h);
assert_true($r['status'] === 'done' && meta_there($h, 'obj') === '' && in_array('field_not_sent', codes($r), true), 'PHP objects are left out with a warning');
assert_true(in_array('field_id_unverified', codes($r), true), 'a number that looks like an ID is pointed out');
$t = there($h);
on_target(function () use ($t) {
	$payload = array('uuid' => Identity::get_uuid($t->ID), 'type' => 'page', 'content' => '', 'hash' => 'h', 'status' => 'publish', 'expected_prod_hash' => hash('sha256', $t->post_content), 'overwrite' => true, 'fields_confirmed' => true,
		'fields' => array('_awx_sync_uuid' => array('v' => array('evil'), 'h' => '1'), '@bogus' => array('v' => array('x'), 'h' => '1'), 'fine' => array('v' => array('y'), 'h' => '1')));
	$plan = (new Receiver())->plan(array('page' => $payload));
	$payload['expected_fields'] = $plan['page']['fields']['state'];
	(new Receiver())->write_page($payload, wp_generate_uuid4(), wp_generate_uuid4());
	assert_true(Identity::get_uuid($t->ID) === $payload['uuid'] && get_post_meta($t->ID, 'fine', true) === 'y', 'the target refuses internal keys whatever the source sends');
	try { unset($payload['fields_confirmed']); $payload['fields']['fine'] = array('v' => array('z'), 'h' => '2'); $payload['expected_fields'] = (new Receiver())->plan(array('page' => $payload))['page']['fields']['state']; (new Receiver())->write_page($payload, wp_generate_uuid4(), wp_generate_uuid4()); $code = ''; } catch (Sync_Http_Exception $e) { $code = $e->code_slug; }
	assert_true($code === 'fields_unconfirmed', 'and enforces the confirmation itself');
});

echo "\n=== Batches ===\n";
$m1 = add('Batch A'); $m2 = add('Batch B'); update_post_meta($m1, 'v', '1'); update_post_meta($m2, 'v', '1');
batch(array($m1, $m2)); update_post_meta($m1, 'v', '2'); update_post_meta($m2, 'v', '2');
$r = prepare(ok('sync-batch-create', array('post_ids' => array($m1, $m2))));
assert_true($r['summary']['needs_fields'] === 2 && $r['items'][0]['fields'][0]['label'] === 'v', 'differences are listed per post');
$r = run($r, array('confirm_fields' => array($m2)));
assert_true(states($r) === 'skipped,done' && $r['items'][0]['error']['code'] === 'fields_unconfirmed' && meta_there($m1, 'v') === '1' && meta_there($m2, 'v') === '2', 'only confirmed posts are written');
$old_target = true; update_post_meta($m2, 'v', '3');
$r = single($m2);
assert_true($r['plan']['summary']['nothing_to_do'] && in_array('fields_unsupported', codes($r), true), 'an older target is named as the reason fields are missing');
$old_target = false;
$long = str_repeat('word ', 2000);
assert_true(Planner::contrast($long . 'old end', $long . 'new end')[0] !== Planner::contrast($long . 'old end', $long . 'new end')[1] && mb_strlen(Planner::contrast($long . 'old', $long . 'new')[0]) < 210, 'long texts are cut to where they differ');

if (!function_exists('acf_add_local_field_group')) {
	echo "\nSKIP: no ACF\n";
} else {
	echo "\n=== ACF " . acf()->version . " ===\n";
	acf_add_local_field_group(array('key' => 'group_awx', 'title' => 'T', 'location' => array(array(array('param' => 'post_type', 'operator' => '==', 'value' => 'book'))), 'fields' => array(
		array('key' => 'field_txt', 'name' => 'txt', 'label' => 'Text', 'type' => 'text'),
		array('key' => 'field_img', 'name' => 'img', 'label' => 'Photo', 'type' => 'image'),
		array('key' => 'field_gal', 'name' => 'gal', 'label' => 'Gallery', 'type' => 'gallery'),
		array('key' => 'field_rel', 'name' => 'rel', 'label' => 'Related books', 'type' => 'relationship'),
		array('key' => 'field_po', 'name' => 'po', 'label' => 'Main page', 'type' => 'post_object'),
		array('key' => 'field_sec', 'name' => 'sec', 'label' => 'Hidden', 'type' => 'post_object'),
		array('key' => 'field_tax', 'name' => 'tax', 'label' => 'Genres', 'type' => 'taxonomy', 'taxonomy' => 'genre', 'field_type' => 'checkbox'),
		array('key' => 'field_usr', 'name' => 'usr', 'label' => 'Editor', 'type' => 'user'),
		array('key' => 'field_lnk', 'name' => 'lnk', 'label' => 'Link', 'type' => 'link'),
		array('key' => 'field_wys', 'name' => 'wys', 'label' => 'Body', 'type' => 'wysiwyg'),
		array('key' => 'field_num', 'name' => 'num', 'label' => 'Number', 'type' => 'number'),
		array('key' => 'field_rep', 'name' => 'team', 'label' => 'Team', 'type' => 'repeater', 'sub_fields' => array(
			array('key' => 'field_rn', 'name' => 'name', 'label' => 'Name', 'type' => 'text'),
			array('key' => 'field_rp', 'name' => 'photo', 'label' => 'Portrait', 'type' => 'image'))),
		array('key' => 'field_fc', 'name' => 'flex', 'label' => 'Sections', 'type' => 'flexible_content', 'layouts' => array(array('key' => 'layout_a', 'name' => 'hero', 'label' => 'Hero', 'sub_fields' => array(array('key' => 'field_fi', 'name' => 'bg', 'label' => 'Background', 'type' => 'image'))))),
	)));
	on_target(function () { for ($i = 0; $i < 7; $i++) { wp_insert_post(array('post_title' => 'shift ids', 'post_status' => 'draft')); } wp_insert_term('Filler', 'genre'); });
	$g1 = add('ACF One', '', array('post_type' => 'book')); $g2 = add('ACF Two', '', array('post_type' => 'book')); $pg = add('ACF Page');
	$sec = wp_insert_post(array('post_type' => 'secret', 'post_status' => 'publish', 'post_title' => 'Sec'));
	$i1 = att('awx-i1.png'); $i2 = att('awx-i2.png'); $i3 = att('awx-i3.png');
	$g = wp_insert_term('Poetry', 'genre', array('slug' => 'poetry'))['term_id'];
	$me = get_current_user_id();
	$fill = array('field_txt' => 'Hi', 'field_img' => $i1, 'field_gal' => array($i2, $i3), 'field_rel' => array($g2, $g1), 'field_po' => $pg, 'field_sec' => $sec, 'field_tax' => array($g), 'field_usr' => $me, 'field_num' => $i1,
		'field_lnk' => array('title' => 'Go', 'url' => get_permalink($pg) . '#top', 'target' => ''),
		'field_wys' => '<p><img class="wp-image-' . $i1 . '" src="' . wp_get_attachment_url($i1) . '"><a href="' . get_permalink($pg) . '">x</a></p>',
		'field_rep' => array(array('field_rn' => 'Ann', 'field_rp' => $i1), array('field_rn' => 'Bob', 'field_rp' => $i2)),
		'field_fc' => array(array('acf_fc_layout' => 'hero', 'field_fi' => $i3)));
	foreach ($fill as $k => $v) { update_field($k, $v, $g1); }
	update_field('field_rel', array($g1), $g2);
	$r = single($g1);
	assert_true($r['status'] === 'blocked' && strpos(json_encode($r['plan']['blockers']), 'ACF Two') !== false, 'alone it is blocked: it needs posts the target lacks');
	$r = batch(array($g1, $g2, $pg));
	assert_true($r['status'] === 'done', 'together they go, although they relate to each other: ' . json_encode(array_column($r['items'], 'error')));
	$raw = function (string $k) use ($g1) { return meta_there($g1, $k); };
	assert_true($raw('img') === (string) media_there($i1) && $raw('gal') === array((string) media_there($i2), (string) media_there($i3)), 'image and gallery');
	assert_true($raw('rel') === array((string) id_there($g2), (string) id_there($g1)) && meta_there($g2, 'rel') === array((string) id_there($g1)) && $raw('po') === (string) id_there($pg), 'relationships, stored as strings like ACF does');
	assert_true($raw('tax') === array(on_target(function () { return get_term_by('slug', 'poetry', 'genre')->term_id; })) && $raw('usr') === (string) $me, 'taxonomy, stored as integers like ACF does, and user');
	assert_true($raw('lnk')['url'] === TGT . '/acf-page/#top' && strpos($raw('wys'), 'wp-image-' . media_there($i1) . '"') !== false && strpos($raw('wys'), 'dev.example') === false, 'links and rich text');
	assert_true($raw('team') === '2' && $raw('team_1_photo') === (string) media_there($i2) && $raw('team_1_name') === 'Bob' && $raw('_team_1_photo') === 'field_rp' && $raw('flex') === array('hero') && $raw('flex_0_bg') === (string) media_there($i3), 'repeater and flexible content');
	assert_true($raw('num') === (string) $i1, 'a number field is not mistaken for an ID');
	assert_true($raw('sec') === '' && in_array('field_not_sent', array_column($r['items'][0]['warnings'], 'code'), true), 'a reference to a type that is not synced is left out with a warning');
	$there_id = id_there($g1);
	$tf = on_target(function () use ($there_id) { acf_get_store('values')->reset(); return get_field('team', $there_id); });
	assert_true($tf[1]['name'] === 'Bob' && $tf[1]['photo']['ID'] === media_there($i2), 'ACF itself reads the values on the target');
	$r = single($g1);
	assert_true($r['plan']['summary']['nothing_to_do'], 'nothing to do afterwards: ' . labels($r));
	$stamp = on_target(function () use ($there_id) { $s = get_post_meta($there_id, Field_Store::META_SYNCED, true); delete_post_meta($there_id, Field_Store::META_SYNCED); return $s; });
	$r = single($g1);
	assert_true($r['plan']['summary']['nothing_to_do'], 'also without a record of the last sync: ' . json_encode($r['plan']['summary']['fields']));
	on_target(function () use ($there_id, $stamp) { update_post_meta($there_id, Field_Store::META_SYNCED, $stamp); });
	update_field('field_rep', array(array('field_rn' => 'Ann', 'field_rp' => $i3)), $g1); wp_delete_attachment($i1, true);
	$r = single($g1);
	$f = array_column($r['plan']['summary']['fields'], null, 'key');
	assert_true($f['team_0_photo']['label'] === 'Team 1 › Portrait' && $f['team_0_photo']['from'] === 'awx-i1.png' && $f['team_0_photo']['to'] === 'awx-i3.png' && $f['team_1_name']['change'] === 'removed' && !isset($f['_team_1_name']), 'a shorter repeater shows by label and file name what changes: ' . labels($r));
	$r = single($g1, array('confirm_fields' => true));
	assert_true($r['status'] === 'done' && $raw('team') === '1' && $raw('team_1_name') === '' && $raw('_team_1_name') === '' && $raw('img') === '', 'removed rows and deleted images go away on the target');
}

echo $failures ? "\n❌ {$failures} assertion(s) failed\n" : "\n✅ All assertions passed.\n";
exit($failures ? 1 : 0);
