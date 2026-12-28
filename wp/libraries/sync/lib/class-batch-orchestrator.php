<?php
/**
 * Bulk sync of several pages. Every page keeps its own normal run (see
 * Orchestrator); the batch prepares them one by one, creates placeholders for
 * new pages that link to each other, and then executes one step per call. A
 * page that fails does not stop the others.
 *
 * Storage: the batch is a run with kind 'batch', its pages are the steps of
 * that run (type 'item'). A step's response holds what the summary needs, so
 * showing a batch never loads the manifests of its pages.
 *
 * Batch status: planning -> awaiting_confirm -> running -> done | partial | failed (or cancelled).
 * Item status:  pending -> ready | blocked | unchanged | error
 *               -> queued -> running -> done | failed | skipped (or cancelled).
 */
namespace aw2\sync;

class Batch_Orchestrator extends Orchestrator {

	const LIMIT_DEFAULT = 50;
	const RESERVE_CHUNK = 10;

	/** Item states that end an item's part in the batch without a problem. */
	const SETTLED = array('done', 'unchanged', 'skipped');

	/** @var array|null the batch whose page is being written, when the target keeps one audit entry per batch */
	private $audited = null;

	/** @var array|null results of files and blocks already sent, while a step runs */
	private $shared = null;

	public static function limit(): int {
		return \max(1, (int) \apply_filters('awx_sync_batch_limit', self::LIMIT_DEFAULT));
	}

	/* ================================================================== */
	/* Create and prepare                                                  */
	/* ================================================================== */

	/** Open a batch. Only the handshake happens here; pages are read by prepare(). */
	public function create(array $post_ids, int $user_id, string $label = ''): array {
		if (!is_source()) {
			throw new Sync_Exception('not_source', 'This site is not configured as a sync source (AWX_SYNC_ROLE).');
		}
		$post_ids = \array_values(\array_unique(\array_filter(\array_map('intval', $post_ids))));
		if (empty($post_ids)) {
			throw new Sync_Exception('empty_selection', 'No pages were selected.');
		}
		if (\count($post_ids) > self::limit()) {
			throw new Sync_Exception('batch_too_large', \sprintf('%d pages were selected; one batch takes at most %d.', \count($post_ids), self::limit()));
		}
		$items = array();
		foreach ($post_ids as $post_id) {
			$post = \get_post($post_id);
			if (!$post) {
				throw new Sync_Exception('post_not_found', "Post #{$post_id} does not exist.");
			}
			$items[] = array(
				'step_id' => \wp_generate_uuid4(),
				'type'    => 'item',
				'payload' => array('post_id' => $post_id, 'title' => (string) $post->post_title, 'type' => $post->post_type),
			);
		}
		$hs = $this->handshake();
		if ($label === '') {
			$label = \sprintf('%d %s', \count($items), \count($items) === 1 ? 'page' : 'pages');
		}
		$batch_id = Manifest_Store::create(0, '', array('handshake' => $hs), $this->client->target_url(), $user_id, 'push', 'batch', $label);
		Step_Store::create($batch_id, $items);
		return $this->batch_view($batch_id);
	}

	/** Read and plan the next page. Call until the status is no longer 'planning'. */
	public function prepare(string $batch_id): array {
		return $this->locked($batch_id, function () use ($batch_id) {
			$batch = $this->load_batch($batch_id, array('planning'));
			foreach (Step_Store::for_run($batch_id) as $item) {
				if ($item['status'] === 'pending') {
					$this->prepare_item($batch, $item);
					break;
				}
			}
			$items = Step_Store::for_run($batch_id);
			if (!\in_array('pending', \array_column($items, 'status'), true)) {
				$this->finish_planning($batch, $items);
			}
			return $this->batch_view($batch_id);
		});
	}

	private function prepare_item(array $batch, array $item): void {
		$batch_id = $batch['run_id'];
		$info = \array_intersect_key((array) $item['response'], \array_flip(array('post_id', 'title', 'type')));
		try {
			$this->assert_can_edit((int) $info['post_id']);
			$a = $this->analyze((int) $info['post_id'], (int) $batch['user_id'], (array) $batch['manifest']['handshake']);
			$info['run_id'] = $a['run_id'];
			$this->plan($a['run_id']);
			$run  = Manifest_Store::get($a['run_id']);
			$m    = $run['manifest'];
			$plan = $run['plan'];
			$s    = $plan['summary'];
			$media = $blocks = array();
			foreach ($plan['steps'] as $st) {
				if ($st['type'] === 'media') {
					$media[$st['object_uuid']] = (int) $st['payload']['bytes'];
				} elseif ($st['type'] === 'block') {
					$blocks[$st['object_uuid']] = (string) $st['payload']['title'];
				}
			}
			$info = \array_merge($info, array(
				'title'       => (string) $m['page']['title'],
				'uuid'        => (string) $m['page']['uuid'],
				'slug'        => (string) $m['page']['slug'],
				'parent_uuid' => $m['page']['parent_uuid'],
				'date'        => $m['page']['date'],
				'new'         => ($plan['target']['page']['status'] ?? 'missing') !== 'exists',
				'summary'     => $s,
				'warnings'    => $plan['warnings'],
				'blockers'    => $plan['blockers'],
				'media'       => $media,
				'blocks'      => $blocks,
				'terms'       => \array_keys(\array_filter((array) $plan['target']['terms'], function ($t) { return ($t['status'] ?? '') === 'will_create'; })),
			));
			$status = $s['nothing_to_do'] && empty($plan['blockers']) ? 'unchanged' : 'ready';
			$this->save_item($batch_id, $item, $status, $info, null);
		} catch (Sync_Exception $e) {
			if (self::target_unavailable($e)) {
				if (!empty($info['run_id'])) {
					Manifest_Store::update($info['run_id'], array('status' => 'cancelled'));
				}
				throw $e; // nothing wrong with this page; it stays pending
			}
			$info['error_code'] = $e->code_slug;
			$this->save_item($batch_id, $item, 'error', $info, $e->getMessage());
		} catch (\Throwable $e) {
			$info['error_code'] = 'internal';
			$this->save_item($batch_id, $item, 'error', $info, $e->getMessage());
		}
	}

	/** All pages are read: work out what they need from each other. */
	private function finish_planning(array $batch, array $items, array $exclude = array()): array {
		$input = array();
		foreach ($items as $it) {
			$r = (array) $it['response'];
			if (\in_array($it['status'], array('ready', 'blocked'), true)) {
				$input[$it['step_id']] = array(
					'uuid' => $r['uuid'], 'title' => $r['title'], 'parent_uuid' => $r['parent_uuid'], 'new' => $r['new'],
					'out' => \in_array((int) $r['post_id'], $exclude, true), 'blockers' => $r['blockers'], 'warnings' => $r['warnings'],
				);
			} elseif ($it['status'] === 'error' && !empty($r['uuid'])) {
				$input[$it['step_id']] = array('uuid' => $r['uuid'], 'title' => $r['title'], 'parent_uuid' => null, 'new' => $r['new'] ?? true, 'out' => true, 'blockers' => array(), 'warnings' => array());
			}
		}
		$built = Batch_Planner::build($input, $this->can_reserve($batch));
		foreach ($items as $it) {
			if (!\in_array($it['status'], array('ready', 'blocked'), true)) {
				continue;
			}
			$r = (array) $it['response'];
			$b = $built['items'][$it['step_id']];
			$r['plan_blockers'] = $b['blockers'];
			$r['plan_warnings'] = $b['warnings'];
			$r['needs']         = $b['needs'];
			$this->save_item($batch['run_id'], $it, empty($b['blockers']) ? 'ready' : 'blocked', $r, null);
		}
		$plan = array('order' => $built['order'], 'reserve' => $built['reserve'], 'reserved' => (array) ($batch['plan']['reserved'] ?? array()), 'shared' => array());
		Manifest_Store::update($batch['run_id'], array('plan' => $plan, 'status' => 'awaiting_confirm', 'error' => null));
		return $plan;
	}

	/* ================================================================== */
	/* Confirm                                                             */
	/* ================================================================== */

	/**
	 * @param bool|int[] $overwrite true, or the posts whose edits on the target may be replaced
	 * @param int[]      $exclude   posts to leave out
	 * @param bool|int[] $fields    true, or the posts whose differing fields may be replaced
	 */
	public function confirm_batch(string $batch_id, $overwrite = array(), array $exclude = array(), $fields = array()): array {
		return $this->locked($batch_id, function () use ($batch_id, $overwrite, $exclude, $fields) {
			$batch   = $this->load_batch($batch_id, array('awaiting_confirm'));
			$exclude = \array_map('intval', $exclude);
			$allowed = function ($list, int $post_id) {
				return $list === true || (\is_array($list) && \in_array($post_id, \array_map('intval', $list), true));
			};
			// Leaving a page out can take away what another one needs.
			$plan  = $this->finish_planning($batch, Step_Store::for_run($batch_id), $exclude);
			$queue = array();
			foreach (Step_Store::for_run($batch_id) as $it) {
				$r = (array) $it['response'];
				$post_id = (int) $r['post_id'];
				if (\in_array($post_id, $exclude, true) && \in_array($it['status'], array('ready', 'blocked'), true)) {
					$this->skip_item($batch_id, $it, 'excluded', 'Left out of this batch.');
				} elseif ($it['status'] !== 'ready') {
					continue;
				} elseif (!empty($r['summary']['edited_on_prod']) && !$allowed($overwrite, $post_id)) {
					$this->skip_item($batch_id, $it, 'overwrite_required', 'The target page was edited since the last sync, and overwriting it was not allowed.');
				} elseif (!empty($r['summary']['fields']) && !$allowed($fields, $post_id)) {
					$this->skip_item($batch_id, $it, 'fields_unconfirmed', 'Fields differ on the target, and replacing them was not confirmed: ' . \implode(', ', \array_column($r['summary']['fields'], 'label')) . '.');
				} else {
					$r['overwrite'] = !empty($r['summary']['edited_on_prod']);
					$this->save_item($batch_id, $it, 'queued', $r, null);
					$queue[$it['step_id']] = true;
				}
			}
			$plan['order'] = \array_values(\array_filter($plan['order'], function ($id) use ($queue) { return isset($queue[$id]); }));
			Manifest_Store::update($batch_id, array('plan' => $plan, 'status' => 'running'));
			if ($queue) {
				Release_Store::record_batch($batch_id, $this->release_info() + array('label' => $batch['label'], 'target_url' => $batch['target_url'], 'status' => 'running', 'error' => ''));
			} else {
				$this->finish_batch($batch_id);
			}
			return $this->batch_view($batch_id);
		});
	}

	/* ================================================================== */
	/* Run                                                                 */
	/* ================================================================== */

	/** One unit of work: some placeholders, or one step of one page. */
	public function step_batch(string $batch_id): array {
		return $this->locked($batch_id, function () use ($batch_id) {
			$batch = $this->load_batch($batch_id, array('running'));
			try {
				if (!empty($batch['plan']['reserve'])) {
					$this->reserve_some($batch);
				} else {
					$items = \array_column(Step_Store::for_run($batch_id), null, 'step_id');
					$next  = null;
					foreach ($batch['plan']['order'] as $id) {
						if (\in_array($items[$id]['status'], array('queued', 'running'), true)) {
							$next = $items[$id];
							break;
						}
					}
					if ($next !== null) {
						$this->step_item($batch, $next, $items);
					} else {
						$this->finish_batch($batch_id);
					}
				}
			} catch (Sync_Exception $e) {
				if (!self::target_unavailable($e)) {
					throw $e;
				}
				// Every other page would fail the same way: stop here, retry() picks up the rest.
				Manifest_Store::update($batch_id, array('status' => 'failed', 'error' => $e->code_slug . ': ' . $e->getMessage()));
				$this->audit_batch($batch, $e->getMessage(), false);
			}
			return $this->batch_view($batch_id);
		});
	}

	private function reserve_some(array $batch): void {
		$plan  = $batch['plan'];
		$items = \array_column(Step_Store::for_run($batch['run_id']), null, 'step_id');
		$chunk = \array_splice($plan['reserve'], 0, self::RESERVE_CHUNK);
		$pages = array();
		foreach ($chunk as $id) {
			if (\in_array($items[$id]['status'], array('queued', 'running'), true)) {
				$r = $items[$id]['response'];
				$pages[] = array('uuid' => $r['uuid'], 'type' => $r['type'], 'slug' => $r['slug'], 'title' => $r['title'], 'parent_uuid' => $r['parent_uuid'], 'date' => $r['date'] ?? null);
			}
		}
		if ($pages) {
			$res = $this->client->post('/pages/reserve', array('run_id' => $batch['run_id'], 'step_id' => \wp_generate_uuid4(), 'pages' => $pages));
			$this->throw_if_error($res, 'placeholders');
			foreach ((array) ($res['pages'] ?? array()) as $uuid => $p) {
				if (($p['status'] ?? '') !== 'failed') {
					$plan['reserved'][$uuid] = (int) $p['id'];
				}
			}
		}
		Manifest_Store::update($batch['run_id'], array('plan' => $plan));
	}

	private function step_item(array $batch, array $item, array $items): void {
		$batch_id = $batch['run_id'];
		$r = (array) $item['response'];
		$run_id = (string) $r['run_id'];
		$fail = function (string $code, string $message) use ($batch_id, $item, &$r) {
			$r['error_code'] = $code;
			$this->save_item($batch_id, $item, 'failed', $r, $message);
		};
		try {
			$this->assert_can_edit((int) $r['post_id']);
			if ($item['status'] === 'queued') {
				$this->start_item($batch, $r, $items);
				$this->save_item($batch_id, $item, 'running', $r, null);
			}
			$this->audited = $this->has_feature($batch, Receiver::FEATURE_BATCH_AUDIT) ? $batch : null;
			$this->shared = (array) $batch['plan']['shared'];
			$before = \count($this->shared);
			$view   = $this->step($run_id);
			if (\count($this->shared) !== $before) {
				$batch['plan']['shared'] = $this->shared;
				Manifest_Store::update($batch_id, array('plan' => $batch['plan']));
			}
		} catch (Sync_Exception $e) {
			$fail($e->code_slug, $e->getMessage());
			return;
		} catch (\Throwable $e) {
			Manifest_Store::update($run_id, array('status' => 'failed', 'error' => 'internal: ' . $e->getMessage()));
			$fail('internal', $e->getMessage());
			return;
		} finally {
			$this->shared = null;
			$this->audited = null;
		}

		$r['progress'] = $view['progress'];
		if ($view['status'] === 'done') {
			$last = (array) $view['last_sync'];
			$r['permalink'] = $last['permalink'] ?? null;
			$r['target_id'] = $last['target_id'] ?? null;
			$r['created'] = !empty($view['step']['result']['created']);
			$r['fields_note'] = Planner::fields_note((array) ($view['step']['result']['fields'] ?? array()));
			$r['result_warnings'] = (array) ($view['step']['result']['warnings'] ?? array());
			$this->save_item($batch_id, $item, 'done', $r, null);
		} elseif ($view['status'] === 'failed') {
			$err = (array) $view['error'];
			$fail((string) ($err['code'] ?? 'failed'), (string) ($err['message'] ?? 'The sync failed.'));
			$e = new Sync_Exception((string) ($err['code'] ?? ''), (string) ($err['message'] ?? ''), array('status' => $err['details']['status'] ?? 0));
			if (self::target_unavailable($e)) {
				throw $e;
			}
		} else {
			$this->save_item($batch_id, $item, 'running', $r, null);
		}
	}

	/** Confirm the page's own run, now that the pages it refers to have a place on the target. */
	private function start_item(array $batch, array $r, array $items): void {
		$run = Manifest_Store::get((string) $r['run_id']);
		if ($run === null || !\in_array($run['status'], array('awaiting_confirm', 'blocked'), true)) {
			throw new Sync_Exception('superseded', 'The page was synced or changed from elsewhere after this batch was prepared. Retry it to read it again.');
		}
		$reserved = (array) $batch['plan']['reserved'];
		$state = array();
		foreach ($items as $it) {
			if (!empty($it['response']['uuid'])) {
				$state[$it['response']['uuid']] = $it;
			}
		}
		foreach ((array) ($r['needs'] ?? array()) as $uuid) {
			$dep = $state[$uuid] ?? null;
			$ok  = $dep && ($dep['status'] === 'done' || (isset($reserved[$uuid]) && \in_array($dep['status'], array('queued', 'running'), true)));
			if (!$ok) {
				throw new Sync_Exception('dependency_failed', 'It refers to "' . ($dep['response']['title'] ?? $uuid) . '", which could not be synced.');
			}
		}
		$plan = $run['plan'];
		foreach ((array) $plan['target']['posts'] as $uuid => $p) {
			if (($p['status'] ?? '') === 'missing' && (isset($reserved[$uuid]) || ($state[$uuid]['status'] ?? '') === 'done')) {
				$plan['target']['posts'][$uuid]['status'] = 'exists';
			}
		}
		if (isset($reserved[$r['uuid']])) {
			$plan['target']['page']['reserved'] = true;
		}
		$plan['blockers']  = array();
		$plan['overwrite'] = !empty($r['overwrite']);
		$plan['fields_confirmed'] = true; // confirm_batch() left out the others
		Manifest_Store::update($run['run_id'], array('plan' => $plan, 'status' => 'running'));
	}

	/* Files and blocks several pages use are sent once per batch. */

	protected function exec_media(array $run, array $step, array $payload): array {
		$uuid = (string) $step['object_uuid'];
		return $this->once('media:' . $uuid . ':' . ($run['manifest']['media'][$uuid]['sha256'] ?? ''), function () use ($run, $step, $payload) {
			return parent::exec_media($run, $step, $payload);
		});
	}

	protected function exec_block(array $run, array $step): array {
		$uuid = (string) $step['object_uuid'];
		$sent = '';
		foreach ((array) $run['manifest']['blocks'] as $b) {
			if ($b['uuid'] === $uuid) {
				$sent = Planner::outgoing_content((string) $b['content'], $uuid, $run['manifest'], (array) ($run['plan']['target'] ?? array()));
			}
		}
		return $this->once('block:' . $uuid . ':' . \hash('sha256', $sent), function () use ($run, $step) {
			return parent::exec_block($run, $step);
		});
	}

	private function once(string $key, callable $send): array {
		if (isset($this->shared[$key])) {
			return $this->shared[$key] + array('shared' => true);
		}
		$result = $send();
		if ($this->shared !== null) {
			$this->shared[$key] = $result;
		}
		return $result;
	}

	private function finish_batch(string $batch_id): void {
		$bad = $done = 0;
		foreach (Step_Store::for_run($batch_id) as $it) {
			$done += $it['status'] === 'done' ? 1 : 0;
			$bad  += \in_array($it['status'], self::SETTLED, true) ? 0 : 1;
		}
		Manifest_Store::update($batch_id, array(
			'status' => !$bad ? 'done' : ($done ? 'partial' : 'failed'),
			'error'  => $this->audit_batch($this->load_batch($batch_id)),
		));
	}

	/* ================================================================== */
	/* Audit: one release per batch on both sites                          */
	/* ================================================================== */

	/** Pages of a batch are items of its release, not releases of their own. */
	protected function audit_page(array $run, array $result): void {
	}

	protected function release_info(): array {
		return parent::release_info() + ($this->audited ? array('batch_id' => $this->audited['run_id'], 'label' => $this->audited['label']) : array());
	}

	/**
	 * Write the outcome of every page to the release, here and on the target.
	 * Does nothing for a batch that never wrote anything.
	 *
	 * @return string|null what went wrong; it never fails the batch
	 */
	private function audit_batch(array $batch, string $error = '', bool $tell_target = true): ?string {
		$batch_id = $batch['run_id'];
		if (!Release_Store::get($batch_id, false)) {
			return null;
		}
		$actions = array('unchanged' => 'unchanged', 'skipped' => 'skipped', 'failed' => 'failed', 'error' => 'failed', 'blocked' => 'failed');
		$items = array();
		$done = $bad = 0;
		foreach (Step_Store::for_run($batch_id) as $it) {
			$r = (array) $it['response'];
			if (($r['error_code'] ?? '') === 'excluded' && $it['status'] === 'skipped') {
				continue;
			}
			$done += $it['status'] === 'done' ? 1 : 0;
			$bad  += \in_array($it['status'], self::SETTLED, true) ? 0 : 1;
			$items[] = array(
				'key'     => 'page:' . ($r['uuid'] ?? '#' . $r['post_id']),
				'kind'    => 'page',
				'title'   => (string) $r['title'],
				'action'  => $it['status'] === 'done' ? (!empty($r['created']) ? 'created' : 'updated') : ($actions[$it['status']] ?? 'not_synced'),
				'post_id' => (int) ($r['target_id'] ?? 0),
				'note'    => (string) ($it['error'] ?: ($r['fields_note'] ?? ($r['plan_blockers'][0]['message'] ?? ''))),
			);
		}
		$outcome = array('status' => !$bad ? 'success' : ($done ? 'partial' : 'failed'), 'error' => $error);
		Release_Store::record_batch($batch_id, $outcome, $items, true);

		if (!$tell_target || !$this->has_feature($batch, Receiver::FEATURE_BATCH_AUDIT)) {
			return null;
		}
		$res = $this->client->post('/batches/finish', array(
			'run_id'  => $batch_id,
			'step_id' => \wp_generate_uuid4(),
			'release' => parent::release_info() + array('label' => $batch['label']) + $outcome,
			'items'   => $items,
		));
		return \is_wp_error($res) ? 'The audit entry on the target could not be completed: ' . $res->get_error_message() : null;
	}

	/* ================================================================== */
	/* Retry and cancel                                                    */
	/* ================================================================== */

	/** Read the pages that did not make it again; prepare and confirm follow as for a new batch. */
	public function retry(string $batch_id): array {
		return $this->locked($batch_id, function () use ($batch_id) {
			$batch = $this->load_batch($batch_id, array('partial', 'failed'));
			$again = 0;
			$items = Step_Store::for_run($batch_id);
			$hs    = $this->handshake(); // the target may have been updated in between
			foreach ($items as $it) {
				if (\in_array($it['status'], array('done', 'unchanged', 'skipped'), true)) {
					continue;
				}
				$this->save_item($batch_id, $it, 'pending', \array_intersect_key((array) $it['response'], \array_flip(array('post_id', 'title', 'type'))), null);
				$again++;
			}
			if (!$again) {
				throw new Sync_Exception('nothing_to_retry', 'No page of this batch failed.');
			}
			Manifest_Store::update($batch_id, array('manifest' => array('handshake' => $hs), 'status' => 'planning', 'error' => null));
			return $this->batch_view($batch_id);
		});
	}

	/** Stop the batch. Pages already written stay; placeholders nothing refers to are removed. */
	public function cancel_batch(string $batch_id): array {
		return $this->locked($batch_id, function () use ($batch_id) {
			$batch = $this->load_batch($batch_id, array('planning', 'awaiting_confirm', 'running', 'partial', 'failed'));
			$items = Step_Store::for_run($batch_id);
			$warning = null;
			$unused = (array) ($batch['plan']['reserved'] ?? array());
			foreach ($items as $it) {
				$r = (array) $it['response'];
				if ($it['status'] !== 'done') {
					continue;
				}
				unset($unused[$r['uuid']]);
				$run = $unused ? Manifest_Store::get((string) $r['run_id']) : null;
				if ($run) {
					$unused = \array_diff_key($unused, (array) $run['manifest']['posts'], array((string) $r['parent_uuid'] => true));
				}
			}
			// Removing a parent would change the address of the pages below it.
			$parent_of = array();
			foreach ($items as $it) {
				$parent_of[$it['response']['uuid'] ?? ''] = (string) ($it['response']['parent_uuid'] ?? '');
			}
			$kept = \array_diff_key((array) ($batch['plan']['reserved'] ?? array()), $unused);
			foreach (\array_keys($kept) as $uuid) {
				for ($i = 0; $i < 50 && !empty($parent_of[$uuid]); $i++) {
					$uuid = $parent_of[$uuid];
					unset($unused[$uuid]);
				}
			}
			if ($unused) {
				$res = $this->client->post('/pages/release', array('run_id' => $batch_id, 'step_id' => \wp_generate_uuid4(), 'uuids' => \array_keys($unused)));
				if (\is_wp_error($res)) {
					$warning = 'Empty drafts created for this batch could not be removed from the target: ' . $res->get_error_message();
				}
			}
			foreach ($items as $it) {
				if (\in_array($it['status'], array('done', 'unchanged', 'skipped', 'failed', 'error', 'blocked'), true)) {
					if ($it['status'] === 'blocked') {
						$this->close_run($it);
					}
					continue;
				}
				$this->close_run($it);
				$this->save_item($batch_id, $it, 'cancelled', (array) $it['response'], null);
			}
			$audit = $this->audit_batch($batch, 'Cancelled.', $warning === null);
			Manifest_Store::update($batch_id, array('status' => 'cancelled', 'error' => $warning ?? $audit));
			return $this->batch_view($batch_id);
		});
	}

	/* ================================================================== */
	/* View                                                                */
	/* ================================================================== */

	public function batch_view(string $batch_id): array {
		$batch = $this->load_batch($batch_id);
		$rows  = Step_Store::for_run($batch_id);
		$counts = \array_count_values(\array_column($rows, 'status'));
		$failed = array(); // uuid => title of pages others may link to in vain
		foreach ($rows as $it) {
			if (!empty($it['response']['uuid']) && !empty($it['response']['new']) && \in_array($it['status'], array('failed', 'cancelled'), true)) {
				$failed[$it['response']['uuid']] = $it['response']['title'];
			}
		}
		$post_of = array();
		foreach ($rows as $it) {
			$post_of[$it['response']['uuid'] ?? ''] = (int) $it['response']['post_id'];
		}
		$items = $media = $blocks = $terms = $affected = array();
		$sum = array('create' => 0, 'update' => 0, 'publishes' => 0, 'unpublishes' => 0, 'needs_overwrite' => 0, 'needs_fields' => 0);
		foreach ($rows as $it) {
			$r = (array) $it['response'];
			$s = (array) ($r['summary'] ?? array());
			$goes = !\in_array($it['status'], array('blocked', 'error', 'unchanged', 'skipped', 'pending', 'cancelled'), true);
			if ($goes && $s) {
				$sum[$s['page_action'] === 'create' ? 'create' : 'update']++;
				$sum['publishes']       += !empty($s['publishes']) ? 1 : 0;
				$sum['unpublishes']     += !empty($s['unpublishes']) ? 1 : 0;
				$sum['needs_overwrite'] += !empty($s['edited_on_prod']) ? 1 : 0;
				$sum['needs_fields']    += !empty($s['fields']) ? 1 : 0;
				$media  += $r['media'];
				$blocks += $r['blocks'];
				$terms  += \array_flip($r['terms']);
				foreach ($s['affected_pages'] as $a) {
					$affected[$a['id']] = $a;
				}
			}
			$warnings = \array_merge((array) ($r['plan_warnings'] ?? $r['warnings'] ?? array()), (array) ($r['result_warnings'] ?? array()));
			$items[] = array(
				'item_id'         => $it['step_id'],
				'post_id'         => (int) $r['post_id'],
				'title'           => $r['title'],
				'type'            => $r['type'],
				'status'          => $it['status'],
				'run_id'          => $r['run_id'] ?? null,
				'action'          => $s['page_action'] ?? null,
				'from_status'     => $s['from_status'] ?? null,
				'to_status'       => $s['to_status'] ?? null,
				'needs_overwrite' => !empty($s['edited_on_prod']),
				'fields'          => (array) ($s['fields'] ?? array()),
				'fields_kept'     => (array) ($s['fields_kept'] ?? array()),
				'needs'           => \array_values(\array_intersect_key($post_of, \array_flip($r['needs'] ?? array()))),
				'media_count'     => \count($r['media'] ?? array()),
				'blocks_count'    => \count($r['blocks'] ?? array()),
				'media'           => (object) ($r['media'] ?? array()), // uuid => bytes; the same file can be in several items
				'blocks'          => \array_keys($r['blocks'] ?? array()),
				'warnings'        => $warnings,
				'blockers'        => $r['plan_blockers'] ?? $r['blockers'] ?? array(),
				'progress'        => $r['progress'] ?? null,
				'permalink'       => $r['permalink'] ?? ($s['prod_permalink'] ?? null),
				'error'           => $it['error'] ? array('code' => $r['error_code'] ?? '', 'message' => $it['error']) : null,
			);
		}
		$settled = \count(\array_filter($rows, function ($it) { return !\in_array($it['status'], array('pending', 'ready', 'queued', 'running'), true); }));
		return array(
			'batch_id'   => $batch_id,
			'label'      => $batch['label'],
			'status'     => $batch['status'],
			'target_url' => $batch['target_url'],
			'error'      => $batch['error'],
			'created_at' => $batch['created_at'],
			'counts'     => $counts,
			'progress'   => array('done' => $settled, 'total' => \count($rows), 'prepared' => \count($rows) - ($counts['pending'] ?? 0)),
			'summary'    => $sum + array(
				'media_count'    => \count($media),
				'media_bytes'    => \array_sum($media),
				'blocks_count'   => \count($blocks),
				'terms_created'  => \array_keys($terms),
				'affected_pages' => \array_values($affected),
				'drafts_left'    => \array_values(\array_intersect_key($failed, (array) ($batch['plan']['reserved'] ?? array()))),
			),
			'items'      => $items,
		);
	}

	/* ================================================================== */
	/* Helpers                                                             */
	/* ================================================================== */

	private function load_batch(string $batch_id, array $statuses = array()): array {
		$run = $this->load($batch_id);
		if ($run['kind'] !== 'batch') {
			throw new Sync_Exception('run_not_found', 'Unknown batch.');
		}
		if ($statuses && !\in_array($run['status'], $statuses, true)) {
			throw new Sync_Exception('bad_state', 'The batch is ' . $run['status'] . '; this action needs ' . \implode(' or ', $statuses) . '.');
		}
		return $run;
	}

	private function can_reserve(array $batch): bool {
		return $this->has_feature($batch, Receiver::FEATURE_RESERVE);
	}

	private function has_feature(array $batch, string $feature): bool {
		return \in_array($feature, (array) ($batch['manifest']['handshake']['features'] ?? array()), true);
	}

	private function assert_can_edit(int $post_id): void {
		if (!\current_user_can('edit_post', $post_id)) {
			throw new Sync_Exception('forbidden', 'You cannot edit this page.');
		}
	}

	/** Unreachable, or it refuses this site: no page of the batch can succeed. */
	private static function target_unavailable(Sync_Exception $e): bool {
		return $e->code_slug === 'transport' || \in_array((int) ($e->details['status'] ?? 0), array(401, 403), true);
	}

	private function save_item(string $batch_id, array $item, string $status, array $response, ?string $error): void {
		Step_Store::set($batch_id, $item['step_id'], $status, $response, $error);
	}

	private function skip_item(string $batch_id, array $item, string $code, string $message): void {
		$this->close_run($item);
		$r = (array) $item['response'];
		$r['error_code'] = $code;
		$this->save_item($batch_id, $item, 'skipped', $r, $message);
	}

	/** So the editor does not offer to resume a run the batch has dropped. */
	private function close_run(array $item): void {
		$run = !empty($item['response']['run_id']) ? Manifest_Store::get((string) $item['response']['run_id']) : null;
		if ($run && \in_array($run['status'], array('planning', 'awaiting_confirm', 'blocked', 'running'), true)) {
			Manifest_Store::update($run['run_id'], array('status' => 'cancelled'));
		}
	}

	/** Two tabs must not work on one batch at once. The database drops the lock if the request dies. */
	private function locked(string $batch_id, callable $fn) {
		global $wpdb;
		$name = 'awx_' . $batch_id;
		if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) !== '1') {
			throw new Sync_Exception('batch_busy', 'This batch is already being worked on, for example in another tab.', array('retryable' => true));
		}
		try {
			return $fn();
		} finally {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
		}
	}
}
