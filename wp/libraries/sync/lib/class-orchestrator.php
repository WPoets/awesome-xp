<?php
/**
 * Dev-side step engine. The browser (or WP-CLI) calls analyze, plan,
 * confirm and then step repeatedly; every call is one short request.
 */
namespace aw2\sync;

class Orchestrator {

	const MAX_ATTEMPTS = 3;

	/** @var Sync_Client */
	protected $client;
	/** @var Site_Resolver */
	protected $site;
	/** @var Transformer */
	protected $transformer;

	public function __construct(?Sync_Client $client = null, ?Site_Resolver $site = null) {
		$this->client      = $client ?: Sync_Client::from_config();
		$this->site        = $site ?: new WP_Site_Resolver(true);
		$this->transformer = new Transformer($this->site, Reference_Registry::instance());
	}

	/* ================================================================== */
	/* Phase 0-1: guard, extract, handshake                                */
	/* ================================================================== */

	/** @param array|null $hs handshake to reuse (a bulk sync does it once) */
	public function analyze(int $post_id, int $user_id, ?array $hs = null): array {
		if (!is_source()) {
			throw new Sync_Exception('not_source', 'This site is not configured as a sync source (AWX_SYNC_ROLE).');
		}
		$hs = $hs ?? $this->handshake();
		$with_fields = \in_array(Field_Store::FEATURE, (array) ($hs['features'] ?? array()), true);
		$extractor = new Extractor($this->site, $this->transformer);
		$manifest  = $extractor->analyze($post_id, $with_fields);
		$manifest['fields_unsupported'] = !$with_fields;
		$manifest['registry_hash'] = Reference_Registry::instance()->hash();
		$manifest['source_hosts']  = $this->site->own_hosts();
		$manifest['source_home']   = $this->site->home_url();

		$manifest['handshake'] = $hs;
		if (!\in_array($manifest['page']['type'], (array) ($hs['post_types'] ?? array()), true)) {
			throw new Sync_Exception('post_type_not_allowed', 'The target does not accept the post type ' . $manifest['page']['type'] . '.');
		}

		Manifest_Store::supersede($post_id);
		$run_id = Manifest_Store::create($post_id, $manifest['page']['uuid'], $manifest, $this->client->target_url(), $user_id);
		return array(
			'run_id'    => $run_id,
			'page'      => array('uuid' => $manifest['page']['uuid'], 'title' => $manifest['page']['title'], 'type' => $manifest['page']['type'], 'status' => $manifest['page']['status']),
			'counts'    => array('media' => \count($manifest['media']), 'blocks' => \count($manifest['blocks']), 'posts' => \count($manifest['posts']), 'terms' => \count($manifest['terms'])),
			'warnings'  => $manifest['warnings'],
			'handshake' => $hs,
		);
	}

	protected function handshake(): array {
		$hs = $this->client->post('/handshake', array('protocol' => AWX_SYNC_PROTOCOL, 'probe_url' => Export_Routes::probe_url()));
		$this->throw_if_error($hs, 'handshake');
		if ((int) ($hs['protocol'] ?? 0) !== (int) AWX_SYNC_PROTOCOL) {
			throw new Sync_Exception('protocol_mismatch', 'The target runs sync protocol ' . ($hs['protocol'] ?? '?') . ', this site runs ' . AWX_SYNC_PROTOCOL . '. Update the plugin on the older site.');
		}
		if (($hs['registry_hash'] ?? '') !== Reference_Registry::instance()->hash()) {
			throw new Sync_Exception('registry_mismatch', 'The reference registry differs between the two sites; update the plugin on both so they agree on where references sit.');
		}
		return $hs;
	}

	/* ================================================================== */
	/* Phase 2: plan                                                       */
	/* ================================================================== */

	public function plan(string $run_id): array {
		$run = $this->load($run_id, array('planning', 'awaiting_confirm', 'failed', 'running'));
		$m   = $run['manifest'];
		$req = array(
			'page'       => array('uuid' => $m['page']['uuid'], 'type' => $m['page']['type'], 'status' => $m['page']['status'], 'hash' => Planner::outgoing_hash($m['page']['hash'], (string) $m['page']['content'], $m)) + (isset($m['page']['fields']) ? array('fields' => $m['page']['fields']) : array()),
			'media'      => \array_map(function ($x) { return array('sha256' => $x['sha256'], 'bytes' => $x['bytes']); }, $m['media']),
			'blocks'     => \array_map(function ($b) use ($m) { return array('uuid' => $b['uuid'], 'hash' => Planner::outgoing_hash($b['hash'], (string) $b['content'], $m)); }, $m['blocks']),
			'posts'      => $m['posts'] + (!empty($m['parent']) ? array($m['parent']['uuid'] => $m['parent']) : array()),
			'terms'      => $m['terms'],
			'dgb_blocks' => $m['dgb_blocks'],
			'modules'    => $m['modules'],
			'post_types' => $m['post_types'],
		);
		$answer = $this->client->post('/plan', $req);
		$this->throw_if_error($answer, 'plan');
		$store = new Field_Store($this->site, $this->transformer);
		foreach ((array) ($answer['page']['fields']['diff'] ?? array()) as $i => $d) {
			$answer['page']['fields']['diff'][$i]['to'] = $store->show((array) ($m['page']['fields'][$d['key']]['v'] ?? array()), (string) $d['key']);
		}

		$built = Planner::build($m, $answer, (array) ($m['handshake'] ?? array()), 'wp_generate_uuid4');
		$built['target'] = $answer;
		$built['overwrite'] = false;

		Step_Store::delete_run($run_id);
		Step_Store::create($run_id, $built['steps']);
		$status = !empty($built['blockers']) ? 'blocked' : ($built['summary']['nothing_to_do'] ? 'done' : 'awaiting_confirm');
		Manifest_Store::update($run_id, array('plan' => $built, 'status' => $status, 'media_mode' => $built['media_mode'], 'error' => null));
		return $this->view($run_id);
	}

	/** User confirmed the dry run. */
	public function confirm(string $run_id, bool $overwrite = false, bool $fields = false): array {
		$run  = $this->load($run_id, array('awaiting_confirm'));
		$plan = $run['plan'];
		if (!empty($plan['summary']['edited_on_prod']) && !$overwrite) {
			throw new Sync_Exception('overwrite_required', 'The target page was edited since the last sync; confirm the overwrite explicitly.');
		}
		if (!empty($plan['summary']['fields']) && !$fields) {
			throw new Sync_Exception('fields_unconfirmed', 'Fields differ on the target and would be replaced: ' . \implode(', ', \array_column($plan['summary']['fields'], 'label')) . '. Confirm the field changes explicitly.');
		}
		$plan['overwrite'] = $overwrite;
		$plan['fields_confirmed'] = $fields;
		Manifest_Store::update($run_id, array('plan' => $plan, 'status' => 'running'));
		return $this->view($run_id);
	}

	/* ================================================================== */
	/* Phases 3-6: one step per call                                       */
	/* ================================================================== */

	public function step(string $run_id, ?string $step_id = null): array {
		$run  = $this->load($run_id, array('running'));
		$step = $step_id !== null ? Step_Store::get($run_id, $step_id) : $this->next_step($run_id);
		if ($step === null) {
			if ($step_id !== null) {
				throw new Sync_Exception('step_not_found', 'Unknown step.');
			}
			Manifest_Store::update($run_id, array('status' => 'done'));
			return $this->view($run_id);
		}
		if ($step['status'] === 'done') {
			return $this->view($run_id) + array('step' => $this->step_view($step));
		}
		$payload = \is_array($step['response']) ? $step['response'] : array();
		if (isset($payload['result'])) {
			$payload = (array) ($payload['input'] ?? array());
		}

		try {
			switch ($step['type']) {
				case 'media':
					$result = $this->exec_media($run, $step, $payload);
					break;
				case 'block':
					$result = $this->exec_block($run, $step);
					break;
				case 'page':
					$result = $this->exec_page($run, $step);
					break;
				default:
					throw new Sync_Exception('bad_step', 'Unknown step type ' . $step['type']);
			}
		} catch (Sync_Exception $e) {
			$attempts  = (int) $step['attempts'] + 1;
			$retryable = !empty($e->details['retryable']) && $attempts < self::MAX_ATTEMPTS;
			Step_Store::record($run_id, $step['step_id'], $step['type'], $step['object_uuid'], $retryable ? 'pending' : 'failed', array('input' => $payload, 'error' => $e->code_slug), $e->getMessage());
			if (!$retryable) {
				Manifest_Store::update($run_id, array('status' => 'failed', 'error' => $e->code_slug . ': ' . $e->getMessage()));
			}
			$view = $this->view($run_id);
			$view['step'] = $this->step_view(Step_Store::get($run_id, $step['step_id']));
			$view['error'] = array('code' => $e->code_slug, 'message' => $e->getMessage(), 'retryable' => $retryable, 'details' => $e->details);
			return $view;
		}

		Step_Store::record($run_id, $step['step_id'], $step['type'], $step['object_uuid'], 'done', array('input' => $payload, 'result' => $result));
		if ($step['type'] === 'page') {
			\update_post_meta((int) $run['post_id'], Identity::META_CONTENT_HASH, (string) $run['manifest']['page']['hash']);
			\update_post_meta((int) $run['post_id'], '_awx_last_sync', array('run_id' => $run_id, 'time' => \time(), 'permalink' => $result['permalink'] ?? null, 'revision_id' => $result['revision_id'] ?? null, 'target_id' => $result['id'] ?? null));
			Manifest_Store::update($run_id, array('status' => 'done', 'error' => null));
			$this->audit_page($run, $result);
		}
		$view = $this->view($run_id);
		$view['step'] = $this->step_view(Step_Store::get($run_id, $step['step_id']));
		return $view;
	}

	/** One page was written: record it as a release of its own. */
	protected function audit_page(array $run, array $result): void {
		$title = \get_the_title((int) $run['post_id']) ?: ('Page #' . $run['post_id']);
		Release_Store::record($this->release_info() + array(
			'release_id'   => $run['run_id'],
			'kind'         => 'page',
			'label'        => $title,
			'status'       => 'success',
			'target_url'   => $this->client->target_url(),
			'summary'      => array('total' => 1, 'by_kind' => array('page' => 1)),
			'items'        => array(array('key' => 'page:' . $run['post_id'], 'kind' => 'page', 'title' => $title, 'action' => !empty($result['created']) ? 'created' : 'updated', 'post_id' => (int) ($result['id'] ?? 0), 'note' => Planner::fields_note((array) ($result['fields'] ?? array())))),
			'completed_at' => \current_time('mysql', true),
		));
	}

	/** Who syncs, and from where; also sent to the target for its audit entry. */
	protected function release_info(): array {
		$u = \wp_get_current_user();
		return array(
			'source_url'   => \untrailingslashit(\home_url()),
			'author_name'  => $u->exists() ? (string) $u->display_name : 'Developer',
			'author_email' => $u->exists() ? (string) $u->user_email : '',
		);
	}

	/** Re-plan an interrupted run; the user confirms again. */
	public function resume(string $run_id): array {
		$this->load($run_id, array('running', 'failed', 'awaiting_confirm', 'planning', 'blocked'));
		Manifest_Store::update($run_id, array('status' => 'planning', 'error' => null));
		return $this->plan($run_id);
	}

	public function cancel(string $run_id): array {
		$this->load($run_id);
		Manifest_Store::update($run_id, array('status' => 'cancelled'));
		return $this->view($run_id);
	}

	public function status(string $run_id): array {
		return $this->view($run_id);
	}

	/* ================================================================== */
	/* Step executors                                                      */
	/* ================================================================== */

	protected function exec_media(array $run, array $step, array $payload): array {
		$uuid = (string) $step['object_uuid'];
		$info = (array) ($run['manifest']['media'][$uuid] ?? array());
		if (empty($info)) {
			throw new Sync_Exception('bad_step', 'Media not in manifest.');
		}
		$meta = array('uuid' => $uuid, 'sha256' => $info['sha256'], 'mime' => $info['mime'], 'file' => $info['file'], 'alt' => $info['alt'], 'title' => $info['title']);
		if (($payload['mode'] ?? 'push') === 'pull') {
			$res = $this->client->post('/media/pull', array('run_id' => $run['run_id'], 'step_id' => $step['step_id'], 'fetch_url' => Export_Routes::signed_media_url($uuid, $run['run_id']), 'media' => $meta));
		} else {
			$path = Export_Routes::original_path((int) $info['id']);
			if ($path === null) {
				throw new Sync_Exception('file_missing', 'The original file of ' . $info['file'] . ' is missing on this site.');
			}
			$res = $this->client->post_file('/media', array('run_id' => $run['run_id'], 'step_id' => $step['step_id'], 'media' => $meta), $path, (string) $info['file'], (string) $info['mime']);
		}
		$this->throw_if_error($res, 'media ' . $info['file']);
		return $res;
	}

	protected function exec_block(array $run, array $step): array {
		$uuid  = (string) $step['object_uuid'];
		$block = null;
		foreach ((array) $run['manifest']['blocks'] as $b) {
			if ($b['uuid'] === $uuid) {
				$block = $b;
				break;
			}
		}
		if ($block === null) {
			throw new Sync_Exception('bad_step', 'Block not in manifest.');
		}
		$res = $this->client->post('/blocks', array(
			'run_id'       => $run['run_id'],
			'step_id'      => $step['step_id'],
			'uuid'         => $uuid,
			'slug'         => $block['slug'],
			'title'        => $block['title'],
			'content'      => Planner::outgoing_content((string) $block['content'], $uuid, $run['manifest'], (array) ($run['plan']['target'] ?? array())),
			'hash'         => Planner::outgoing_hash($block['hash'], (string) $block['content'], $run['manifest']),
			'pattern_slug' => $block['pattern_slug'],
			'terms'        => $run['manifest']['terms'],
			'source_hosts' => $run['manifest']['source_hosts'],
		));
		$this->throw_if_error($res, 'block ' . $block['title']);
		return $res;
	}

	protected function exec_page(array $run, array $step): array {
		$m  = $run['manifest'];
		$pp = (array) ($run['plan']['target']['page'] ?? array());
		$res = $this->client->post('/pages', \array_merge($m['page'], array(
			'content'            => Planner::outgoing_content((string) $m['page']['content'], 'page', $m, (array) ($run['plan']['target'] ?? array())),
			'hash'               => Planner::outgoing_hash($m['page']['hash'], (string) $m['page']['content'], $m),
			'run_id'             => $run['run_id'],
			'step_id'            => $step['step_id'],
			'expected_prod_hash' => $pp['prod_hash'] ?? null,
			'overwrite'          => !empty($run['plan']['overwrite']),
			'terms_catalog'      => $m['terms'],
			'source_hosts'       => $m['source_hosts'],
			'release'            => $this->release_info(),
		), isset($m['page']['fields']) ? array(
			'fields'           => Planner::outgoing_fields($m['page']['fields'], $m, (array) ($run['plan']['target'] ?? array())),
			'expected_fields'  => $pp['fields']['state'] ?? null,
			'fields_confirmed' => !empty($run['plan']['fields_confirmed']),
		) : array()));
		$this->throw_if_error($res, 'page');
		return $res;
	}

	/* ================================================================== */
	/* Helpers                                                             */
	/* ================================================================== */

	protected function load(string $run_id, array $statuses = array()): array {
		$run = Manifest_Store::get($run_id);
		if ($run === null) {
			throw new Sync_Exception('run_not_found', 'Unknown run.');
		}
		if (!empty($statuses) && !\in_array($run['status'], $statuses, true)) {
			throw new Sync_Exception('bad_state', 'The run is ' . $run['status'] . '; this action needs ' . \implode(' or ', $statuses) . '.');
		}
		return $run;
	}

	protected function next_step(string $run_id): ?array {
		foreach (Step_Store::for_run($run_id) as $s) {
			if ($s['status'] === 'pending') {
				return $s;
			}
		}
		return null;
	}

	protected function throw_if_error($res, string $what): void {
		if (\is_wp_error($res)) {
			$data = (array) $res->get_error_data();
			throw new Sync_Exception(\preg_replace('/^awx_sync_/', '', $res->get_error_code()), "{$what}: " . $res->get_error_message(), array(
				'status'    => $data['status'] ?? 0,
				'retryable' => !empty($data['retryable']),
				'details'   => $data['details'] ?? array(),
			));
		}
	}

	protected function step_view(?array $s): ?array {
		if ($s === null) {
			return null;
		}
		$r = \is_array($s['response']) ? $s['response'] : array();
		return array('step_id' => $s['step_id'], 'seq' => (int) $s['seq'], 'type' => $s['type'], 'object_uuid' => $s['object_uuid'], 'status' => $s['status'], 'attempts' => (int) $s['attempts'], 'input' => $r['input'] ?? ($r ?: null), 'result' => $r['result'] ?? null, 'error' => $s['error']);
	}

	public function view(string $run_id): array {
		$run   = Manifest_Store::get($run_id);
		$steps = \array_map(array($this, 'step_view'), Step_Store::for_run($run_id));
		$done  = \count(\array_filter($steps, function ($s) { return $s['status'] === 'done'; }));
		$next  = null;
		foreach ($steps as $s) {
			if ($s['status'] === 'pending') {
				$next = $s['step_id'];
				break;
			}
		}
		$last = \get_post_meta((int) $run['post_id'], '_awx_last_sync', true);
		return array(
			'run_id'     => $run_id,
			'status'     => $run['status'],
			'post_id'    => (int) $run['post_id'],
			'target_url' => $run['target_url'],
			'media_mode' => $run['media_mode'],
			'error'      => $run['error'],
			'plan'       => $run['plan'] ? array('summary' => $run['plan']['summary'], 'warnings' => $run['plan']['warnings'], 'blockers' => $run['plan']['blockers'], 'overwrite' => $run['plan']['overwrite'] ?? false) : null,
			'steps'      => $steps,
			'progress'   => array('done' => $done, 'total' => \count($steps)),
			'next_step'  => $next,
			'last_sync'  => \is_array($last) ? $last : null,
		);
	}
}
