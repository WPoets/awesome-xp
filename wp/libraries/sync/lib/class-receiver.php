<?php
/**
 * Prod-side business logic behind the REST routes: handshake, plan, and the
 * idempotent writes of reusable blocks and pages. Media lives in Media_Handler.
 */
namespace aw2\sync;

class Sync_Http_Exception extends Sync_Exception {
	/** @var int */
	public $status;
	/** @var bool */
	public $retryable;

	public function __construct(string $code_slug, string $message, int $status = 400, array $details = array(), bool $retryable = false) {
		parent::__construct($code_slug, $message, $details);
		$this->status    = $status;
		$this->retryable = $retryable;
	}
}

class Receiver {

	const STATUSES = array('publish', 'draft', 'pending', 'private', 'future');

	/**
	 * Target-side markers. _awx_content_hash (Identity::META_CONTENT_HASH) is the
	 * SHA-256 of the content THIS site saved at the last sync, so a later edit here
	 * is detectable. _awx_source_hash is the source's hash at that sync, so an
	 * unchanged source can be skipped.
	 */
	const META_SOURCE_HASH = '_awx_source_hash';

	/**
	 * Marks an empty draft that holds the place of a page a bulk sync is about to
	 * write, so pages can link to each other whatever order they arrive in. The
	 * value is '/' plus the slug that was asked for.
	 */
	const META_RESERVED    = '_awx_sync_reserved';
	const RESERVED_CONTENT = '<!-- Reserved by AWX Sync: the page is filled in when its sync completes. -->';
	const FEATURE_RESERVE  = 'page_reserve';
	const FEATURE_BATCH_AUDIT = 'batch_audit';

	/** @var WP_Site_Resolver */
	private $site;
	/** @var Transformer */
	private $transformer;

	public function __construct(?Site_Resolver $site = null, ?Transformer $transformer = null) {
		$this->site        = $site ?: new WP_Site_Resolver(false);
		$this->transformer = $transformer ?: new Transformer($this->site, Reference_Registry::instance());
	}

	/* ================================================================== */
	/* Configuration                                                       */
	/* ================================================================== */

	public static function allowed_post_types(): array {
		$types = \get_post_types(array('public' => true), 'names');
		unset($types['attachment']);
		return \array_values((array) \apply_filters('awx_sync_allowed_post_types', \array_values($types)));
	}

	public static function push_allowed(): bool {
		return !\defined('AWX_SYNC_ALLOW_PUSH') || (bool) AWX_SYNC_ALLOW_PUSH;
	}

	public static function source_url(): ?string {
		if (!\defined('AWX_SYNC_SOURCE_URL') || !AWX_SYNC_SOURCE_URL) {
			return null;
		}
		return \untrailingslashit((string) AWX_SYNC_SOURCE_URL);
	}

	/** Scheme and host of $url must equal the configured source. */
	public static function url_is_source(string $url): bool {
		$src = self::source_url();
		if ($src === null) {
			return false;
		}
		$a = \parse_url($src);
		$b = \parse_url($url);
		if (!$a || !$b || empty($a['host']) || empty($b['host'])) {
			return false;
		}
		$port_a = isset($a['port']) ? (int) $a['port'] : null;
		$port_b = isset($b['port']) ? (int) $b['port'] : null;
		return \strtolower($a['scheme'] ?? 'https') === \strtolower($b['scheme'] ?? '')
			&& \strtolower($a['host']) === \strtolower($b['host'])
			&& $port_a === $port_b;
	}

	/** Extra request args for fetching from the source (basic auth, no redirects). */
	public static function source_request_args(array $args = array()): array {
		$args['redirection'] = 0;
		$args['timeout']     = isset($args['timeout']) ? $args['timeout'] : 300;
		if (\defined('AWX_SYNC_SOURCE_AUTH') && AWX_SYNC_SOURCE_AUTH) {
			$args['headers'] = isset($args['headers']) ? $args['headers'] : array();
			$args['headers']['Authorization'] = 'Basic ' . \base64_encode((string) AWX_SYNC_SOURCE_AUTH);
		}
		return $args;
	}

	/* ================================================================== */
	/* Handshake                                                           */
	/* ================================================================== */

	public function handshake(array $params): array {
		$pull = array('configured' => self::source_url() !== null, 'probe_ok' => null, 'error' => null);
		if ($pull['configured'] && !empty($params['probe_url'])) {
			$probe = (string) $params['probe_url'];
			if (!self::url_is_source($probe)) {
				$pull['probe_ok'] = false;
				$pull['error']    = 'probe_url_not_source';
			} else {
				$res = \wp_safe_remote_get($probe, self::source_request_args(array('timeout' => 15)));
				if (\is_wp_error($res)) {
					$pull['probe_ok'] = false;
					$pull['error']    = $res->get_error_message();
				} elseif ((int) \wp_remote_retrieve_response_code($res) !== 200 || \trim((string) \wp_remote_retrieve_body($res)) !== 'awx-sync-probe-ok') {
					$pull['probe_ok'] = false;
					$pull['error']    = 'probe_http_' . \wp_remote_retrieve_response_code($res);
				} else {
					$pull['probe_ok'] = true;
				}
			}
		}
		$upload_max = (int) \wp_max_upload_size();
		return array(
			'plugin_version'  => \defined('AWE_VERSION') ? AWE_VERSION : null,
			'sync_version'    => AWX_SYNC_VERSION,
			'protocol'        => AWX_SYNC_PROTOCOL,
			'registry_hash'   => Reference_Registry::instance()->hash(),
			'features'        => array(Transformer::FEATURE_LINK_SUFFIX, self::FEATURE_RESERVE, self::FEATURE_BATCH_AUDIT, Field_Store::FEATURE),
			'post_types'      => self::allowed_post_types(),
			'server_time'     => \time(),
			'home_url'        => \untrailingslashit(\home_url()),
			'theme'           => \get_stylesheet(),
			'limits'          => array('upload_max_bytes' => $upload_max),
			'push_allowed'    => self::push_allowed(),
			'pull'            => $pull,
			'unfiltered_html' => Service_User::has_unfiltered_html(),
			'mime_allowlist'  => Media_Handler::allowed_mimes(),
			'allow_code'      => Code_Receiver::allowed(),
			'acf_active'      => \function_exists('acf_import_field_group'),
		);
	}

	/* ================================================================== */
	/* Plan                                                                */
	/* ================================================================== */

	public function plan(array $m): array {
		global $wpdb;
		$out = array('page' => null, 'media' => array(), 'blocks' => array(), 'posts' => array(), 'terms' => array(), 'dgb_blocks' => array(), 'modules' => array(), 'post_types' => array(), 'warnings' => array());

		// Page
		$page = isset($m['page']) && \is_array($m['page']) ? $m['page'] : array();
		$allowed = self::allowed_post_types();
		$p = array('status' => 'missing', 'type_allowed' => !empty($page['type']) && \in_array($page['type'], $allowed, true));
		if (!empty($page['uuid'])) {
			$id = $this->site->post_id_by_uuid((string) $page['uuid']);
			if ($id !== null && self::is_reserved($id)) {
				$p['reserved'] = true; // an empty placeholder: still to be created
			} elseif ($id !== null) {
				$post = \get_post($id);
				$prod_hash = \hash('sha256', (string) $post->post_content);
				$last = (string) \get_post_meta($id, Identity::META_CONTENT_HASH, true);
				$src  = (string) \get_post_meta($id, self::META_SOURCE_HASH, true);
				$p = \array_merge($p, array(
					'status'           => 'exists',
					'prod_id'          => $id,
					'prod_type'        => $post->post_type,
					'prod_status'      => $post->post_status,
					'title'            => $post->post_title,
					'permalink'        => \get_permalink($id),
					'prod_hash'        => $prod_hash,
					'last_synced_hash' => $last !== '' ? $last : null,
					'edited_on_prod'   => $last !== '' ? ($prod_hash !== $last) : null,
					'unchanged'        => !empty($page['hash']) && $src !== '' && \hash_equals($src, (string) $page['hash']) && $last !== '' && $prod_hash === $last,
				));
				if (!empty($page['type']) && $post->post_type !== $page['type']) {
					$out['warnings'][] = array('code' => 'post_type_differs', 'message' => "The target post #{$id} is a {$post->post_type}, the source is a {$page['type']}; the type is not changed.");
				}
			}
		}
		if (isset($page['fields']) && $p['type_allowed']) {
			$store  = new Field_Store($this->site, $this->transformer);
			$fields = Field_Store::accept($page['fields'], $p['prod_type'] ?? (string) $page['type']);
			if ($p['status'] === 'exists') {
				$p['fields'] = $store->compare($p['prod_id'], $fields);
			}
			$out['warnings'] = \array_merge($out['warnings'], $store->warnings($fields));
		}
		$out['page'] = $p;

		// Media
		foreach ((array) ($m['media'] ?? array()) as $uuid => $info) {
			$id = $this->site->media_id_by_uuid((string) $uuid);
			if ($id === null) {
				$out['media'][$uuid] = array('status' => 'missing');
				continue;
			}
			$hash = (string) \get_post_meta($id, Identity::META_FILE_HASH, true);
			if ($hash === '' && \class_exists(__NAMESPACE__ . '\\Identity')) {
				$hash = (string) Identity::file_hash($id);
			}
			$same = !empty($info['sha256']) && $hash !== '' && \hash_equals($hash, (string) $info['sha256']);
			$out['media'][$uuid] = array('status' => $same ? 'exists_unchanged' : 'exists_changed', 'prod_id' => $id);
		}

		// Reusable blocks
		foreach ((array) ($m['blocks'] ?? array()) as $b) {
			if (empty($b['uuid'])) {
				continue;
			}
			$id = $this->site->block_id_by_uuid((string) $b['uuid']);
			if ($id === null) {
				$out['blocks'][$b['uuid']] = array('status' => 'missing', 'affected' => array());
				continue;
			}
			$src  = (string) \get_post_meta($id, self::META_SOURCE_HASH, true);
			$same = !empty($b['hash']) && $src !== '' && \hash_equals($src, (string) $b['hash']);
			$entry = array('status' => $same ? 'exists_unchanged' : 'exists_changed', 'prod_id' => $id, 'affected' => array());
			if (!$same) {
				$like = '%' . $wpdb->esc_like('"ref":' . $id) . '%';
				$types = "'" . \implode("','", \array_map('esc_sql', $allowed)) . "'";
				$rows = $wpdb->get_results($wpdb->prepare("SELECT ID, post_title, post_type FROM {$wpdb->posts} WHERE post_type IN ({$types}) AND post_status NOT IN ('trash','auto-draft') AND post_content LIKE %s LIMIT 50", $like), ARRAY_A);
				foreach ((array) $rows as $r) {
					if (!empty($page['uuid']) && isset($p['prod_id']) && (int) $r['ID'] === (int) $p['prod_id']) {
						continue;
					}
					$entry['affected'][] = array('id' => (int) $r['ID'], 'title' => $r['post_title'], 'type' => $r['post_type'], 'permalink' => \get_permalink((int) $r['ID']));
				}
			}
			$out['blocks'][$b['uuid']] = $entry;
		}

		// Linked posts
		foreach ((array) ($m['posts'] ?? array()) as $uuid => $info) {
			$key = \is_array($info) && !empty($info['uuid']) ? $info['uuid'] : (string) $uuid;
			$id  = $this->site->post_id_by_uuid((string) $key);
			if ($id !== null && self::is_reserved($id)) {
				$id = null;
			}
			$out['posts'][$key] = array('status' => $id !== null ? 'exists' : 'missing', 'prod_id' => $id);
			if ($id === null) {
				$out['warnings'][] = array('code' => 'linked_post_missing', 'message' => 'A linked post (' . ($info['slug'] ?? $key) . ') has no counterpart on the target.');
			}
		}

		// Terms
		foreach ((array) ($m['terms'] ?? array()) as $key => $t) {
			$exists = !empty($t['taxonomy']) && !empty($t['slug']) ? $this->site->term_id_by_slug((string) $t['taxonomy'], (string) $t['slug']) : null;
			$tax_ok = !empty($t['taxonomy']) && \taxonomy_exists((string) $t['taxonomy']);
			$out['terms'][$key] = array('status' => $exists !== null ? 'exists' : ($tax_ok ? 'will_create' : 'taxonomy_missing'), 'prod_id' => $exists);
			if (!$tax_ok) {
				$out['warnings'][] = array('code' => 'taxonomy_missing', 'message' => "Taxonomy " . ($t['taxonomy'] ?? '?') . " does not exist on the target; term {$key} cannot be created.");
			}
		}

		// dgb block definitions
		foreach ((array) ($m['dgb_blocks'] ?? array()) as $slug => $version) {
			$prod_version = $this->site->dgb_block_version((string) $slug);
			if ($prod_version === null) {
				$out['dgb_blocks'][$slug] = array('status' => 'missing');
			} elseif ($version !== null && (string) $version !== (string) $prod_version) {
				$out['dgb_blocks'][$slug] = array('status' => 'version_mismatch', 'version' => $prod_version);
			} else {
				$out['dgb_blocks'][$slug] = array('status' => 'ok', 'version' => $prod_version);
			}
		}

		// Code modules and post types: warn only
		foreach ((array) ($m['modules'] ?? array()) as $slug) {
			$exists = (bool) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s LIMIT 1", \defined('AWESOME_CORE_POST_TYPE') ? AWESOME_CORE_POST_TYPE : 'awesome_core', $slug));
			$out['modules'][$slug] = array('status' => $exists ? 'exists' : 'missing');
			if (!$exists) {
				$out['warnings'][] = array('code' => 'module_missing', 'message' => "Code module {$slug} is not on the target; the shortcode will render nothing until it is deployed.");
			}
		}
		foreach ((array) ($m['post_types'] ?? array()) as $pt) {
			$exists = \post_type_exists((string) $pt);
			$out['post_types'][$pt] = array('status' => $exists ? 'exists' : 'missing');
			if (!$exists) {
				$out['warnings'][] = array('code' => 'post_type_missing', 'message' => "Post type {$pt} queried by a block does not exist on the target.");
			}
		}

		$out['unfiltered_html'] = Service_User::has_unfiltered_html();
		return $out;
	}

	/* ================================================================== */
	/* Reusable block                                                      */
	/* ================================================================== */

	public function write_block(array $payload, string $run_id, string $step_id): array {
		$replay = Step_Store::replay($run_id, $step_id);
		if ($replay !== null) {
			return $replay + array('replayed' => true);
		}
		foreach (array('uuid', 'content', 'hash') as $k) {
			if (!isset($payload[$k])) {
				throw new Sync_Http_Exception('invalid_payload', "Missing field {$k}.", 400);
			}
		}
		$uuid = (string) $payload['uuid'];
		$res  = $this->transformer->resolve((string) $payload['content'], (array) ($payload['terms'] ?? array()));
		$this->assert_resolved($res, (array) ($payload['source_hosts'] ?? array()));

		$result = Service_User::run(function () use ($payload, $uuid, $res) {
			$existing = $this->site->block_id_by_uuid($uuid);
			$postarr = array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => $res->content,
			);
			if ($existing !== null) {
				$postarr['ID'] = $existing;
				$id = \wp_update_post(\wp_slash($postarr), true);
			} else {
				$postarr['post_title'] = isset($payload['title']) ? (string) $payload['title'] : 'Synced block';
				$postarr['post_name']  = isset($payload['slug']) ? (string) $payload['slug'] : '';
				$id = \wp_insert_post(\wp_slash($postarr), true);
			}
			if (\is_wp_error($id)) {
				throw new Sync_Http_Exception('write_failed', $id->get_error_message(), 500, array(), true);
			}
			\update_post_meta($id, Identity::META_UUID, $uuid);
			self::stamp_hashes((int) $id, (string) $payload['hash']);
			if (!empty($payload['pattern_slug']) && '' === (string) \get_post_meta($id, '_awx_pattern_slug', true)) {
				\update_post_meta($id, '_awx_pattern_slug', (string) $payload['pattern_slug']);
			}
			\do_action('awx_sync_after_write', (int) $id, 'block');
			return array('id' => (int) $id, 'created' => $existing === null, 'revision_id' => self::latest_revision((int) $id), 'warnings' => $res->warnings);
		});
		Step_Store::record($run_id, $step_id, 'block', $uuid, 'done', $result);
		return $result;
	}

	/* ================================================================== */
	/* Page                                                                */
	/* ================================================================== */

	public function write_page(array $payload, string $run_id, string $step_id): array {
		$replay = Step_Store::replay($run_id, $step_id);
		if ($replay !== null) {
			return $replay + array('replayed' => true);
		}
		foreach (array('uuid', 'type', 'content', 'hash', 'status') as $k) {
			if (!isset($payload[$k])) {
				throw new Sync_Http_Exception('invalid_payload', "Missing field {$k}.", 400);
			}
		}
		$uuid = (string) $payload['uuid'];
		$type = (string) $payload['type'];
		if (!\in_array($type, self::allowed_post_types(), true)) {
			throw new Sync_Http_Exception('post_type_not_allowed', "Post type {$type} is not accepted by this site.", 422);
		}
		$status = (string) $payload['status'];
		if (!\in_array($status, self::STATUSES, true)) {
			throw new Sync_Http_Exception('status_not_allowed', "Status {$status} cannot be synced.", 422);
		}

		$existing = $this->site->post_id_by_uuid($uuid);
		$reserved = null;
		if ($existing !== null && self::is_reserved($existing)) {
			$reserved = $existing; // filled in as if it were created now
			$existing = null;
		}
		if ($existing !== null) {
			$post = \get_post($existing);
			$prod_hash = \hash('sha256', (string) $post->post_content);
			if (empty($payload['expected_prod_hash']) || !\hash_equals($prod_hash, (string) $payload['expected_prod_hash'])) {
				throw new Sync_Http_Exception('conflict', 'The target page changed since the plan was made. Re-plan and confirm again.', 409, array('prod_hash' => $prod_hash));
			}
			$last = (string) \get_post_meta($existing, Identity::META_CONTENT_HASH, true);
			$edited = ($last === '') || ($prod_hash !== $last);
			if ($edited && empty($payload['overwrite'])) {
				throw new Sync_Http_Exception('edited_on_prod', 'The target page was edited since the last sync. Confirm overwrite to replace it.', 409, array('prod_hash' => $prod_hash));
			}
		}

		$terms_catalog = (array) ($payload['terms_catalog'] ?? array());
		$res = $this->transformer->resolve((string) $payload['content'], $terms_catalog);
		$this->assert_resolved($res, (array) ($payload['source_hosts'] ?? array()));

		// Fields: all of them on a new page, on an existing one those that differ.
		$with_fields = isset($payload['fields']) && \is_array($payload['fields']);
		$store  = new Field_Store($this->site, $this->transformer);
		$fields = $with_fields ? Field_Store::accept($payload['fields'], $existing !== null ? \get_post($existing)->post_type : $type) : array();
		$keys   = \array_map('strval', \array_keys($fields));
		$diff   = array();
		if ($with_fields && $existing !== null) {
			$cmp = $store->compare($existing, $fields);
			if (!\hash_equals($cmp['state'], (string) ($payload['expected_fields'] ?? ''))) {
				throw new Sync_Http_Exception('conflict', 'Fields of the target page changed since the plan was made. Re-plan and confirm again.', 409);
			}
			$keys = $cmp['write'];
			$diff = $cmp['diff'];
			if ($diff && empty($payload['fields_confirmed'])) {
				throw new Sync_Http_Exception('fields_unconfirmed', 'Fields differ on the target page. Confirm the differences to replace them.', 409, array('fields' => \array_column($diff, 'label')));
			}
		}
		$local = $store->resolve($fields, $keys, $terms_catalog);
		$this->assert_resolved($local['result'], (array) ($payload['source_hosts'] ?? array()));
		$values = $local['values'];

		// Featured image and parent resolve before anything is written.
		$thumb = null;
		if (!$with_fields && !empty($payload['featured_media'])) {
			$thumb = $this->site->media_id_by_uuid((string) $payload['featured_media']);
			if ($thumb === null) {
				throw new Sync_Http_Exception('unresolved_references', 'The featured image is not on the target yet.', 422, array('missing' => array(array('type' => 'media', 'key' => $payload['featured_media']))));
			}
		}
		$parent = 0;
		$warnings = $res->warnings;
		if ($existing === null && !empty($payload['parent_uuid'])) {
			$parent = (int) ($this->site->post_id_by_uuid((string) $payload['parent_uuid']) ?? 0);
			if ($parent === 0) {
				$warnings[] = array('code' => 'parent_missing', 'message' => 'The parent page is not on the target; the page was created at the top level.');
			}
		}
		$unwritten = array();
		if (\in_array('@parent', $keys, true) && !isset($values['@parent'])) {
			$unwritten[] = '@parent';
			if ($existing !== null) {
				$warnings[] = array('code' => 'parent_missing', 'message' => 'The new parent page is not on the target; the page keeps its current parent there.');
			}
		}

		$result = Service_User::run(function ($service_uid) use ($payload, $uuid, $type, $status, $existing, $reserved, $res, $thumb, $parent, $terms_catalog, $with_fields, $store, $fields, $keys, $values, $unwritten, &$warnings) {
			$postarr = array(
				'post_type'    => $existing !== null ? \get_post($existing)->post_type : $type,
				'post_content' => $res->content,
				'post_status'  => $status,
			);
			if ($status === 'future' && !empty($payload['date'])) {
				$postarr['post_date_gmt'] = (string) $payload['date'];
				$postarr['post_date']     = \get_date_from_gmt((string) $payload['date']);
			}
			if ($existing !== null) {
				$postarr['ID'] = $existing;
				$id = \wp_update_post(\wp_slash(Field_Store::postarr($values) + $postarr), true);
			} else {
				$postarr = Field_Store::postarr($values) + $postarr;
				$postarr['post_title']  = isset($payload['title']) ? (string) $payload['title'] : '';
				$postarr['post_name']   = isset($payload['slug']) ? (string) $payload['slug'] : '';
				$postarr['post_parent'] = $parent;
				$author = !empty($payload['author_login']) ? \get_user_by('login', (string) $payload['author_login']) : null;
				$postarr['post_author'] = $author ? (int) $author->ID : (int) $service_uid;
				if ($reserved !== null) {
					$postarr['ID'] = $reserved;
					if (\get_post_meta($reserved, self::META_RESERVED, true) === '/' . $postarr['post_name']) {
						unset($postarr['post_name']); // pages already written link to the reserved address
					}
					$id = \wp_update_post(\wp_slash($postarr), true);
				} else {
					$id = \wp_insert_post(\wp_slash($postarr), true);
				}
				if (!\is_wp_error($id) && !empty($payload['template'])) {
					\update_post_meta($id, '_wp_page_template', (string) $payload['template']);
				}
			}
			if (\is_wp_error($id)) {
				throw new Sync_Http_Exception('write_failed', $id->get_error_message(), 500, array(), true);
			}
			\update_post_meta($id, Identity::META_UUID, $uuid);
			\delete_post_meta($id, self::META_RESERVED);
			self::stamp_hashes((int) $id, (string) $payload['hash']);

			if ($with_fields) {
				$store->write((int) $id, $keys, $values);
				Field_Store::stamp((int) $id, $fields, $unwritten);
			} elseif ($thumb !== null) {
				\set_post_thumbnail($id, $thumb);
			} elseif (\array_key_exists('featured_media', $payload) && empty($payload['featured_media']) && $existing !== null) {
				\delete_post_thumbnail($id);
			}

			// Term assignments by slug, grouped per taxonomy; untouched taxonomies keep their terms.
			if (!$with_fields && isset($payload['terms']) && \is_array($payload['terms'])) {
				$by_tax = array();
				foreach ($payload['terms'] as $key) {
					$info = $terms_catalog[$key] ?? null;
					if (!$info) {
						list($tax, $slug) = \array_pad(\explode(':', (string) $key, 2), 2, '');
						$info = array('taxonomy' => $tax, 'slug' => $slug, 'name' => $slug, 'parent' => null);
					}
					$tid = $this->site->ensure_term($info);
					if ($tid === null) {
						$warnings[] = array('code' => 'term_not_assigned', 'message' => "Term {$key} could not be created on the target.");
						continue;
					}
					$by_tax[$info['taxonomy']][] = $tid;
				}
				foreach ($by_tax as $tax => $ids) {
					\wp_set_object_terms($id, \array_map('intval', $ids), $tax, false);
				}
			}

			\do_action('awx_sync_after_write', (int) $id, 'page');
			return array(
				'id'          => (int) $id,
				'created'     => $existing === null,
				'status'      => $status,
				'permalink'   => \get_permalink((int) $id),
				'revision_id' => self::latest_revision((int) $id),
				'warnings'    => $warnings,
			);
		});
		$result['fields'] = array();
		foreach ($diff as $d) {
			$to = isset($fields[$d['key']]) ? $store->show($fields[$d['key']]['v'], $d['key']) : '';
			$result['fields'][] = \array_combine(array('from', 'to'), Planner::contrast($d['from'], $to, 60)) + array('label' => $d['label']);
		}
		Step_Store::record($run_id, $step_id, 'page', $uuid, 'done', $result);
		$this->audit_page($payload, $run_id, $result);
		return $result;
	}

	/* ================================================================== */
	/* Audit entries                                                       */
	/* ================================================================== */

	/** Record a written page: in the release of its bulk sync, or as a release of its own. */
	private function audit_page(array $payload, string $run_id, array $result): void {
		$info  = (array) ($payload['release'] ?? array());
		$title = isset($payload['title']) ? (string) $payload['title'] : 'Page';
		$item  = array('key' => 'page:' . $payload['uuid'], 'kind' => 'page', 'title' => $title, 'action' => !empty($result['created']) ? 'created' : 'updated', 'post_id' => (int) $result['id'], 'note' => Planner::fields_note((array) ($result['fields'] ?? array())));
		$data  = self::release_fields($payload);

		$batch_id = isset($info['batch_id']) && \is_string($info['batch_id']) ? $info['batch_id'] : '';
		if ($batch_id !== '' && Release_Store::record_batch($batch_id, array('status' => 'running', 'label' => self::text($info, 'label')) + $data, array($item))) {
			return;
		}
		Release_Store::record($data + array(
			'release_id'   => $run_id,
			'kind'         => 'page',
			'label'        => $title,
			'status'       => 'success',
			'summary'      => array('total' => 1, 'by_kind' => array('page' => 1)),
			'items'        => array($item),
			'completed_at' => \current_time('mysql', true),
		));
	}

	/** The source reports how a bulk sync ended, including the pages that never got here. */
	public function finish_batch(array $payload, string $batch_id): array {
		$info   = (array) ($payload['release'] ?? array());
		$status = self::text($info, 'status');
		if (!\in_array($status, array('success', 'partial', 'failed'), true)) {
			throw new Sync_Http_Exception('invalid_payload', 'release.status must be success, partial or failed.', 400);
		}
		$items = array();
		foreach (\array_slice((array) ($payload['items'] ?? array()), 0, 1000) as $it) {
			$it = (array) $it;
			$action = self::text($it, 'action');
			if (self::text($it, 'key') === '') {
				continue;
			}
			$items[] = array(
				'key'     => \mb_substr(self::text($it, 'key'), 0, 100),
				'kind'    => 'page',
				'title'   => \mb_substr(self::text($it, 'title'), 0, 200),
				'action'  => \in_array($action, array('created', 'updated', 'unchanged', 'skipped', 'failed'), true) ? $action : 'not_synced',
				'post_id' => (int) ($it['post_id'] ?? 0),
				'note'    => \mb_substr(self::text($it, 'note'), 0, 500),
			);
		}
		$ok = Release_Store::record_batch($batch_id, self::release_fields($payload) + array('status' => $status, 'label' => self::text($info, 'label'), 'error' => self::text($info, 'error')), $items, true);
		return array('recorded' => $ok);
	}

	/** Who and where a write came from. Older sources send only their host names and the page's author. */
	private static function release_fields(array $payload): array {
		$info = (array) ($payload['release'] ?? array());
		$host = ((array) ($payload['source_hosts'] ?? array()))[0] ?? '';
		return array(
			'source_url'   => self::text($info, 'source_url') ?: ($host ? 'https://' . $host : ''),
			'target_url'   => \untrailingslashit(\home_url()),
			'author_name'  => self::text($info, 'author_name') ?: (self::text($payload, 'author_login') ?: 'Dev User'),
			'author_email' => self::text($info, 'author_email'),
			'token_id'     => isset($_SERVER['HTTP_X_AWX_TOKEN_ID']) ? (string) $_SERVER['HTTP_X_AWX_TOKEN_ID'] : null,
			'ip'           => Request_Auth::client_ip(),
		);
	}

	private static function text(array $a, string $key): string {
		return isset($a[$key]) && \is_scalar($a[$key]) ? (string) $a[$key] : '';
	}

	/* ================================================================== */
	/* Placeholders for a bulk sync                                        */
	/* ================================================================== */

	/** True while a post is an untouched placeholder; one edited here counts as a normal page. */
	public static function is_reserved(int $post_id): bool {
		if ((string) \get_post_meta($post_id, self::META_RESERVED, true) === '') {
			return false;
		}
		$post = \get_post($post_id);
		return $post && $post->post_status === 'draft' && \trim((string) $post->post_content) === self::RESERVED_CONTENT;
	}

	/**
	 * Create empty drafts for pages about to be synced. Parents must come before
	 * their children.
	 *
	 * @param array $payload pages: [ {uuid,type,slug,title,parent_uuid} ]
	 * @return array pages: uuid => {id, status: exists|reserved|failed, message?}
	 */
	public function reserve_pages(array $payload, string $run_id, string $step_id): array {
		$replay = Step_Store::replay($run_id, $step_id);
		if ($replay !== null) {
			return $replay + array('replayed' => true);
		}
		$out = Service_User::run(function () use ($payload) {
			$out = array();
			foreach ((array) ($payload['pages'] ?? array()) as $p) {
				$uuid = (string) ($p['uuid'] ?? '');
				$type = (string) ($p['type'] ?? '');
				if (!\preg_match('/^' . Transformer::UUID_RE . '$/', $uuid)) {
					throw new Sync_Http_Exception('invalid_payload', 'Every page needs a UUID.', 400);
				}
				if (!\in_array($type, self::allowed_post_types(), true)) {
					$out[$uuid] = array('id' => null, 'status' => 'failed', 'message' => "Post type {$type} is not accepted by this site.");
					continue;
				}
				// Not through the resolver: it remembers "not found" for the rest of the request.
				$id = (new WP_Site_Resolver(false))->post_id_by_uuid($uuid);
				if ($id !== null && !self::is_reserved($id)) {
					$out[$uuid] = array('id' => $id, 'status' => 'exists');
					continue;
				}
				$title  = (string) ($p['title'] ?? '');
				$asked  = (string) ($p['slug'] ?? '');
				$parent = !empty($p['parent_uuid']) ? (int) ((new WP_Site_Resolver(false))->post_id_by_uuid((string) $p['parent_uuid']) ?? 0) : 0;
				$slug   = $asked !== '' ? $asked : \sanitize_title($title, $uuid);
				// Links may contain the date, so it has to be the one the page will get.
				$now    = \preg_match('/^[1-9]\d{3}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) ($p['date'] ?? '')) ? (string) $p['date'] : \current_time('mysql', true);
				$postarr = array(
					'post_type'     => $type,
					'post_status'   => 'draft',
					'post_title'    => $title,
					'post_content'  => self::RESERVED_CONTENT,
					// WordPress only makes slugs unique on publish; links need the final one now.
					'post_name'     => \wp_unique_post_slug($slug, (int) $id, 'publish', $type, $parent),
					'post_parent'   => $parent,
					'post_date_gmt' => $now,
					'post_date'     => \get_date_from_gmt($now),
					'meta_input'    => array(Identity::META_UUID => $uuid, self::META_RESERVED => '/' . $asked),
				);
				if ($id !== null) {
					$postarr['ID'] = $id;
				}
				$new = $id !== null ? \wp_update_post(\wp_slash($postarr), true) : \wp_insert_post(\wp_slash($postarr), true);
				$out[$uuid] = \is_wp_error($new)
					? array('id' => null, 'status' => 'failed', 'message' => $new->get_error_message())
					: array('id' => (int) $new, 'status' => 'reserved');
			}
			return $out;
		});
		$result = array('pages' => $out);
		Step_Store::record($run_id, $step_id, 'reserve', null, 'done', $result);
		return $result;
	}

	/** Delete placeholders that were never filled in. Anything else is left alone. */
	public function release_pages(array $payload, string $run_id, string $step_id): array {
		$deleted = Service_User::run(function () use ($payload) {
			$deleted = array();
			foreach ((array) ($payload['uuids'] ?? array()) as $uuid) {
				$id = $this->site->post_id_by_uuid((string) $uuid);
				if ($id !== null && self::is_reserved($id) && \wp_delete_post($id, true)) {
					$deleted[] = (string) $uuid;
				}
			}
			return $deleted;
		});
		$result = array('deleted' => $deleted);
		Step_Store::record($run_id, $step_id, 'release', null, 'done', $result);
		return $result;
	}

	/* ================================================================== */
	/* Helpers                                                             */
	/* ================================================================== */

	private function assert_resolved(Transform_Result $res, array $source_hosts): void {
		if (!$res->ok()) {
			throw new Sync_Http_Exception('unresolved_references', 'Some referenced objects are not on the target yet.', 422, array('missing' => $res->missing));
		}
		$left = Transformer::leftover_tokens($res->content);
		if (!empty($left)) {
			throw new Sync_Http_Exception('unresolved_references', 'Resolved content still contains sync tokens.', 422, array('tokens' => $left));
		}
		if (!empty($source_hosts) && Transformer::contains_host($res->content, $source_hosts)) {
			throw new Sync_Http_Exception('source_host_present', 'Resolved content still mentions the source site host.', 422);
		}
	}

	/** Record what this site saved and which source version it came from. */
	public static function stamp_hashes(int $post_id, string $source_hash): void {
		\clean_post_cache($post_id);
		$saved = \get_post($post_id);
		\update_post_meta($post_id, Identity::META_CONTENT_HASH, \hash('sha256', (string) ($saved ? $saved->post_content : '')));
		\update_post_meta($post_id, self::META_SOURCE_HASH, $source_hash);
	}

	public static function latest_revision(int $post_id): ?int {
		$revs = \wp_get_post_revisions($post_id, array('posts_per_page' => 1, 'fields' => 'ids'));
		if (empty($revs)) {
			return null;
		}
		$first = \reset($revs);
		return (int) (\is_object($first) ? $first->ID : $first);
	}

	public function run_status(string $run_id): array {
		return array('run_id' => $run_id, 'steps' => \array_map(function ($s) {
			return array('step_id' => $s['step_id'], 'type' => $s['type'], 'object_uuid' => $s['object_uuid'], 'status' => $s['status'], 'response' => $s['response'], 'updated_at' => $s['updated_at']);
		}, Step_Store::for_run($run_id)));
	}
}
