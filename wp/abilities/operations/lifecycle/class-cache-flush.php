<?php
namespace aw2\abilities\operations\lifecycle;

use aw2\abilities\operations\Operation_Base;
use aw2\cache\Cache_Flusher;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Ability: awesome/cache-flush
 *
 * Clears the Awesome caches so changed modules, tokens and apps take effect.
 */
class Cache_Flush extends Operation_Base
{
    const SCOPES = ['env', 'module', 'global', 'wp_object', 'all'];

    public function execute(array $params = [])
    {
        $scope     = isset($params['scope']) && $params['scope'] !== '' ? $params['scope'] : 'env';
        $post_type = isset($params['post_type']) && is_string($params['post_type']) ? trim($params['post_type']) : '';
        $slug      = isset($params['slug']) && is_string($params['slug']) ? trim($params['slug']) : '';

        if (!in_array($scope, self::SCOPES, true)) {
            return $this->error(
                'Unknown cache scope.',
                'Use one of: ' . implode(', ', self::SCOPES) . '.',
                'invalid_scope'
            );
        }

        $target = $scope;
        if ($scope === 'module') {
            // Checked rather than sanitized: a silently altered key would miss the cached entry.
            if (!preg_match('/^[a-z0-9_-]+$/i', $post_type) || !preg_match('/^[a-z0-9_%-]+$/i', $slug)) {
                return $this->error(
                    'The module scope needs a valid post_type and slug.',
                    'Pass both, e.g. post_type "awesome_core" and slug "tokens".',
                    'missing_module'
                );
            }
            $target = $post_type . ':' . $slug;
        }

        switch ($scope) {
            case 'module':
                $results = Cache_Flusher::module($post_type, $slug);
                break;
            case 'global':
                $results = Cache_Flusher::everything();
                break;
            case 'wp_object':
                $results = Cache_Flusher::wp_object();
                break;
            case 'all':
                $results = array_merge(Cache_Flusher::everything(), Cache_Flusher::wp_object());
                break;
            default:
                $results = Cache_Flusher::env();
        }

        $errors = Cache_Flusher::errors($results);
        $this->audit_log('awesome/cache-flush', 'cache', $target, $errors ? 'failure' : 'success', ['caches' => $results]);

        if ($errors) {
            return $this->error(
                'Some caches were not flushed: ' . implode('; ', $errors),
                'Check the cache backend (Redis or MySQL) connection and REDIS_DATABASE_GLOBAL_CACHE, then retry.',
                'cache_flush_failed',
                ['scope' => $scope, 'caches' => $results]
            );
        }

        return $this->success(
            [
                'scope'   => $scope,
                'flushed' => array_column($results, 'cache'),
                'note'    => 'Page caches outside WordPress (NGINX/FastCGI, CDN) are not cleared and may still serve old pages.'
            ],
            "Cache flushed ({$target})."
        );
    }
}
