<?php
/**
 * Clears the Awesome caches and reports what actually happened.
 *
 * Shared by the awesome/cache-flush ability, the "Purge Global Cache" admin
 * link and the AWX Sync code receiver. The cache connectors signal failure in
 * two ways (they return "Redis Error: ..." strings, and throw on bad
 * parameters), so every call here goes through attempt() instead of assuming
 * that a returned call means a cleared cache.
 *
 * Every method returns a list of results: {cache, flushed, error}.
 */
namespace aw2\cache;

if (!defined('ABSPATH')) {
	exit;
}

class Cache_Flusher {

	/**
	 * The environment: ENV_CACHE (handlers, apps, awesome_core, settings, css,
	 * content types), the design tokens module and the global styles built from
	 * it. Tokens live under their own module key, so deleting ENV_CACHE alone
	 * would leave them stale until their TTL ends.
	 */
	public static function env(): array {
		$results = array(
			self::attempt('env_cache', function () {
				if (!\defined('ENV_CACHE')) {
					return 'ENV_CACHE is not defined.';
				}
				return \aw2\global_cache\del(array('main' => ENV_CACHE), null, null);
			}),
		);
		$post_type = \defined('AWESOME_CORE_POST_TYPE') ? AWESOME_CORE_POST_TYPE : 'awesome_core';
		$results = \array_merge($results, self::module($post_type, 'tokens'));
		$results[] = self::global_styles();
		return $results;
	}

	/**
	 * One module: its content, its meta and the collection entries of its post
	 * type. The keys mirror core/core-handlers/connectors/wp_conn.php.
	 */
	public static function module(string $post_type, string $slug): array {
		$blog = 'blog:' . (\function_exists('get_current_blog_id') ? \get_current_blog_id() : 1);
		$keys = array(
			$blog . ':modules:' . $post_type . ':' . $slug,
			$blog . ':modules_meta:' . $post_type . ':' . $slug,
			$blog . ':collection:' . $post_type,
			$blog . ':collection_list:' . $post_type,
		);
		return array(
			self::attempt('module:' . $post_type . ':' . $slug, function () use ($keys) {
				foreach (self::module_dbs() as $db) {
					foreach ($keys as $key) {
						$atts = array('main' => $key);
						if ($db !== null) {
							$atts['db'] = $db;
						}
						$res = \aw2\global_cache\del($atts, null, null);
						if (self::error_of($res) !== null) {
							return $res;
						}
					}
				}
				return '';
			}),
		);
	}

	/** The whole Awesome cache database, plus what is derived from it. */
	public static function everything(): array {
		return array(
			self::attempt('global_cache', function () {
				return \aw2\global_cache\flush(null, null, null);
			}),
			self::global_styles(),
			self::block_registry(),
		);
	}

	/** WordPress object cache (all sites sharing the backend). */
	public static function wp_object(): array {
		return array(
			self::attempt('wp_object_cache', function () {
				return \wp_cache_flush() ? '' : 'wp_cache_flush() reported a failure.';
			}),
		);
	}

	/** theme.json and global styles caches; the active theme when none is given. */
	public static function global_styles(?string $theme = null): array {
		return self::attempt('global_styles', function () use ($theme) {
			if ($theme === null && \function_exists('get_stylesheet')) {
				$theme = \get_stylesheet();
			}
			if (\function_exists('wp_clean_theme_json_cache')) {
				\wp_clean_theme_json_cache();
			}
			if ($theme !== null && $theme !== '') {
				\delete_transient('global_styles_' . $theme);
				\delete_transient('wp_global_styles_' . $theme);
				if (\function_exists('wp_cache_delete')) {
					\wp_cache_delete('wp_global_styles_' . $theme, 'themes');
					\wp_cache_delete('global_styles_' . $theme, 'themes');
				}
			}
			\delete_transient('global_styles');
			\delete_transient('wp_global_styles');
			return '';
		});
	}

	/** Messages of the results that failed. */
	public static function errors(array $results): array {
		$out = array();
		foreach ($results as $r) {
			if (!$r['flushed']) {
				$out[] = $r['cache'] . ': ' . $r['error'];
			}
		}
		return $out;
	}

	private static function block_registry(): array {
		return self::attempt('block_registry', function () {
			if (\function_exists('aw2\\gutenberg_blocks\\dgb')) {
				\aw2\gutenberg_blocks\dgb()->invalidate_registry();
			}
			return '';
		});
	}

	/**
	 * Cache databases modules may be stored in: the default one (null) and any
	 * other database named by a code connection.
	 */
	private static function module_dbs(): array {
		$default = \defined('REDIS_DATABASE_GLOBAL_CACHE') ? (int) REDIS_DATABASE_GLOBAL_CACHE : 0;
		$dbs = array($default => null);
		$connections = \class_exists('\\aw2_library') ? (\aw2_library::$stack['code_connections'] ?? array()) : array();
		foreach ((array) $connections as $c) {
			if (\is_array($c) && isset($c['redis_db']) && \is_numeric($c['redis_db']) && !\array_key_exists((int) $c['redis_db'], $dbs)) {
				$dbs[(int) $c['redis_db']] = (int) $c['redis_db'];
			}
		}
		return \array_values($dbs);
	}

	private static function attempt(string $cache, callable $fn): array {
		try {
			$error = self::error_of($fn());
		} catch (\Throwable $e) {
			$error = $e->getMessage();
		}
		return array('cache' => $cache, 'flushed' => $error === null, 'error' => $error);
	}

	/** The connectors return '' on success and a message on failure. */
	private static function error_of($result): ?string {
		return \is_string($result) && $result !== '' ? $result : null;
	}
}
