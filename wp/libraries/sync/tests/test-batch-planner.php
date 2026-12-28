<?php
/**
 * AWX Sync: which pages of a bulk sync can go, in what order, and which need a placeholder.
 * Standalone: php wp/libraries/sync/tests/test-batch-planner.php
 */
require_once dirname(__DIR__) . '/lib/class-batch-planner.php';
use aw2\sync\Batch_Planner;

$failures = 0;
function assert_true($c, $m) { global $failures; if (!$c) { $failures++; echo "❌ FAIL: $m\n"; return; } echo "✅ PASS: $m\n"; }
function item($uuid, $x = array()) { return $x + array('uuid' => $uuid, 'title' => $uuid, 'parent_uuid' => null, 'new' => true, 'out' => false, 'blockers' => array(), 'warnings' => array()); }
function needs($uuid) { return array('code' => 'linked_post_required', 'post_uuid' => $uuid, 'message' => 'm'); }
function links($uuid) { return array('code' => 'linked_post_missing', 'post_uuid' => $uuid, 'message' => 'm'); }
function codes($list) { return implode(',', array_column($list, 'code')); }

$r = Batch_Planner::build(array('a' => item('A', array('warnings' => array(links('B')))), 'b' => item('B', array('warnings' => array(links('A')))), 'c' => item('C')), true);
assert_true(!$r['items']['a']['warnings'] && !$r['items']['b']['warnings'], 'links between pages of the batch need no warning');
assert_true($r['reserve'] === array('b', 'a') || $r['reserve'] === array('a', 'b'), 'both pages of a circle get a placeholder, the unrelated page does not');
assert_true(count($r['order']) === 3, 'every page is ordered once');

$r = Batch_Planner::build(array('a' => item('A', array('blockers' => array(needs('B')))), 'b' => item('B', array('blockers' => array(needs('A'))))), true);
assert_true(!$r['items']['a']['blockers'] && !$r['items']['b']['blockers'], 'pages that need each other by ID are fine with placeholders');
$r = Batch_Planner::build(array('a' => item('A', array('blockers' => array(needs('B')))), 'b' => item('B', array('blockers' => array(needs('A')))), 'c' => item('C', array('blockers' => array(needs('D')))), 'd' => item('D')), false);
assert_true(codes($r['items']['a']['blockers']) === 'circular_reference' && codes($r['items']['b']['blockers']) === 'circular_reference', 'the same circle is blocked when the target has no placeholders');
assert_true($r['order'] === array('d', 'c') && $r['reserve'] === array(), 'a one-way reference still works there: the needed page goes first');

$bad = array('code' => 'dgb_block_missing', 'message' => 'm');
$r = Batch_Planner::build(array('a' => item('A', array('blockers' => array(needs('B')))), 'b' => item('B', array('blockers' => array(needs('C')))), 'c' => item('C', array('blockers' => array($bad))), 'd' => item('D', array('warnings' => array(links('C'))))), true);
assert_true(codes($r['items']['c']['blockers']) === 'dgb_block_missing' && codes($r['items']['b']['blockers']) === 'depends_on_blocked' && codes($r['items']['a']['blockers']) === 'depends_on_blocked', 'a blocked page blocks the pages that need it, step by step');
assert_true($r['order'] === array('d') && codes($r['items']['d']['warnings']) === 'linked_post_missing', 'a page that only links to it still goes, and keeps its warning');

$r = Batch_Planner::build(array('a' => item('A', array('blockers' => array(needs('B')))), 'b' => item('B', array('out' => true))), true);
assert_true(codes($r['items']['a']['blockers']) === 'depends_on_blocked', 'leaving a page out blocks the page that needs it');

$parent = array('code' => 'parent_missing', 'post_uuid' => 'P', 'message' => 'm');
$r = Batch_Planner::build(array('k' => item('K', array('parent_uuid' => 'P', 'warnings' => array($parent))), 'x' => item('X', array('warnings' => array(links('K')))), 'p' => item('P')), true);
assert_true($r['reserve'] === array('p', 'k') && $r['order'][0] === 'p' && !$r['items']['k']['warnings'], 'parents come before their children, in placeholders and in order');

$r = Batch_Planner::build(array('a' => item('A', array('blockers' => array(needs('Z'))))), true);
assert_true(codes($r['items']['a']['blockers']) === 'linked_post_required', 'a needed page outside the batch still blocks');

echo $failures ? "\n❌ {$failures} assertion(s) failed\n" : "\n✅ All assertions passed.\n";
exit($failures ? 1 : 0);
