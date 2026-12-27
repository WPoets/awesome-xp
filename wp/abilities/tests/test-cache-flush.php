<?php
/**
 * Tests for awesome/cache-flush and Cache_Flusher against an in-memory cache.
 *
 *   php wp/abilities/tests/test-cache-flush.php
 */
namespace aw2\global_cache {
    // Same contract as core/core-handlers/cache: '' on success, a message on failure.
    function del($atts, $content = null, $shortcode = null)
    {
        if ($GLOBALS['cache_error'] !== '') {
            return $GLOBALS['cache_error'];
        }
        unset($GLOBALS['cache'][$atts['db'] ?? REDIS_DATABASE_GLOBAL_CACHE][$atts['main']]);
        return '';
    }
    function flush($atts, $content = null, $shortcode = null)
    {
        if ($GLOBALS['flush_throws']) {
            throw new \InvalidArgumentException('global_cache.flush: db is empty must be an integer.');
        }
        if ($GLOBALS['cache_error'] !== '') {
            return $GLOBALS['cache_error'];
        }
        $GLOBALS['cache'][REDIS_DATABASE_GLOBAL_CACHE] = [];
        return '';
    }
}

namespace aw2\gutenberg_blocks {
    class Fake_DGB
    {
        public function invalidate_registry() { $GLOBALS['registry_invalidated']++; }
    }
    function dgb() { return new Fake_DGB(); }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('ENV_CACHE', 'env_cache-test');
    define('REDIS_DATABASE_GLOBAL_CACHE', 5);
    define('AWESOME_CORE_POST_TYPE', 'awesome_core');

    class aw2_library
    {
        public static $stack = ['code_connections' => [
            '#default' => ['redis_db' => 5],
            'shared'   => ['redis_db' => 7],
            'folder'   => ['path' => '/x'],
        ]];
    }
    function get_current_blog_id() { return 1; }
    function get_current_user_id() { return 1; }
    function current_time($type) { return gmdate('Y-m-d H:i:s'); }
    function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
    function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k] = $v; return true; }
    function get_stylesheet() { return 'monomyth'; }
    function delete_transient($k) { unset($GLOBALS['transients'][$k]); return true; }
    function wp_cache_delete($k, $g = '') { return true; }
    function wp_clean_theme_json_cache() { $GLOBALS['theme_json_cleaned']++; }
    function wp_cache_flush() { $GLOBALS['object_flushes']++; return $GLOBALS['object_flush_ok']; }
    function current_user_can($cap) { return in_array($cap, $GLOBALS['caps'], true); }

    $base = dirname(__DIR__);
    require $base . '/operations/class-operation-base.php';
    require dirname($base) . '/libraries/cache-flusher.php';
    require $base . '/operations/lifecycle/class-cache-flush.php';
    require $base . '/class-abilities-registry.php';

    function check($ok, $label)
    {
        echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . "\n";
        if (!$ok) {
            exit(1);
        }
    }

    function reset_state()
    {
        $GLOBALS['cache'] = [
            5 => [
                'env_cache-test'                     => 'env',
                'blog:1:modules:awesome_core:tokens' => 'tokens',
                'blog:1:modules:awesome_core:header' => 'header',
                'blog:1:modules_meta:awesome_core:header' => 'meta',
                'blog:1:collection:awesome_core'      => 'all',
                'blog:1:collection_list:awesome_core' => 'list',
                'site_data'                           => 'keep',
            ],
            7 => ['blog:1:modules:awesome_core:header' => 'header', 'other_app' => 'keep'],
        ];
        $GLOBALS['transients'] = ['global_styles_monomyth' => 'css'];
        $GLOBALS['options'] = [];
        $GLOBALS['cache_error'] = '';
        $GLOBALS['flush_throws'] = false;
        $GLOBALS['object_flush_ok'] = true;
        $GLOBALS['registry_invalidated'] = $GLOBALS['theme_json_cleaned'] = $GLOBALS['object_flushes'] = 0;
    }
    function run_flush(array $in = []) { return \aw2\abilities\Abilities_Registry::instance()->execute_ability('awesome/cache-flush', $in); }
    function has($key, $db = 5) { return isset($GLOBALS['cache'][$db][$key]); }
    function audit() { return $GLOBALS['options']['awx_abilities_audit_log'][0] ?? null; }

    // Registration and permissions
    $registry = \aw2\abilities\Abilities_Registry::instance();
    $meta = $registry->get_all_abilities()['awesome/cache-flush'] ?? null;
    check($meta && $meta['category'] === 'awesome-lifecycle', 'registered under awesome-lifecycle');
    $GLOBALS['caps'] = ['publish_posts', 'edit_pages'];
    check($registry->check_tier_permission($meta['tier']) === false, 'editors are refused');
    $GLOBALS['caps'] = ['develop_for_awesomeui'];
    check($registry->check_tier_permission($meta['tier']) === true, 'Awesome developers are allowed');

    // env
    reset_state();
    $r = run_flush();
    check($r['success'] && $r['data']['scope'] === 'env', 'scope defaults to env');
    check(!has('env_cache-test'), 'env deletes ENV_CACHE');
    check(!has('blog:1:modules:awesome_core:tokens'), 'env deletes the separately cached tokens module');
    check(!isset($GLOBALS['transients']['global_styles_monomyth']) && $GLOBALS['theme_json_cleaned'] === 1, 'env clears global styles and theme.json');
    check(has('site_data') && has('blog:1:modules:awesome_core:header') && $GLOBALS['object_flushes'] === 0, 'env leaves other cached data alone');
    check(audit()['ability'] === 'awesome/cache-flush' && audit()['outcome'] === 'success', 'env is audited');

    // module
    reset_state();
    $r = run_flush(['scope' => 'module', 'post_type' => 'awesome_core', 'slug' => 'header']);
    check($r['success'] && !has('blog:1:modules:awesome_core:header') && !has('blog:1:modules_meta:awesome_core:header'), 'module deletes content and meta');
    check(!has('blog:1:collection:awesome_core') && !has('blog:1:collection_list:awesome_core'), 'module deletes the collection entries holding it');
    check(!has('blog:1:modules:awesome_core:header', 7) && has('other_app', 7), 'module also covers other connection databases');
    check(has('env_cache-test') && has('blog:1:modules:awesome_core:tokens') && has('site_data'), 'module leaves the rest alone');
    check(run_flush(['scope' => 'module', 'slug' => 'header'])['error']['code'] === 'missing_module', 'module without post_type is refused');
    check(run_flush(['scope' => 'module', 'post_type' => 'awesome_core', 'slug' => "x' OR 1"])['error']['code'] === 'missing_module', 'module with an invalid slug is refused');

    // global, wp_object, all
    reset_state();
    $r = run_flush(['scope' => 'global']);
    check($r['success'] && $GLOBALS['cache'][5] === [] && has('other_app', 7), 'global empties the Awesome cache database only');
    check($GLOBALS['registry_invalidated'] === 1 && $GLOBALS['theme_json_cleaned'] === 1 && $GLOBALS['object_flushes'] === 0, 'global invalidates blocks and global styles, not the object cache');
    reset_state();
    $r = run_flush(['scope' => 'wp_object']);
    check($r['success'] && $GLOBALS['object_flushes'] === 1 && has('env_cache-test'), 'wp_object flushes only the object cache');
    reset_state();
    $r = run_flush(['scope' => 'all']);
    check($r['success'] && $GLOBALS['cache'][5] === [] && $GLOBALS['object_flushes'] === 1 && $GLOBALS['theme_json_cleaned'] === 1, 'all does both');

    // Failures are never reported as success
    reset_state();
    $GLOBALS['cache_error'] = 'Redis Error: connection refused';
    $r = run_flush();
    check(!$r['success'] && $r['error']['code'] === 'cache_flush_failed' && strpos($r['error']['message'], 'connection refused') !== false, 'a returned backend error is reported');
    check(array_column($r['error']['details']['caches'], 'flushed', 'cache')['global_styles'] === true, 'caches that were cleared are still listed');
    check(audit()['outcome'] === 'failure', 'the failure is audited');
    reset_state();
    $GLOBALS['flush_throws'] = true;
    $r = run_flush(['scope' => 'global']);
    check(!$r['success'] && $r['error']['code'] === 'cache_flush_failed' && $GLOBALS['registry_invalidated'] === 1, 'an exception is reported and the other caches still flush');
    reset_state();
    $GLOBALS['object_flush_ok'] = false;
    check(run_flush(['scope' => 'wp_object'])['success'] === false, 'a failed wp_cache_flush() is reported');
    reset_state();
    check(run_flush(['scope' => 'nope'])['error']['code'] === 'invalid_scope' && count($GLOBALS['cache'][5]) === 7, 'an unknown scope is refused and clears nothing');

    echo "\nAll cache-flush tests passed.\n";
}
