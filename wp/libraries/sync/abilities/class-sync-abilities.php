<?php
/**
 * Abilities for the Dev side: the editor UI, `wp awx sync` and MCP agents
 * all drive the same Orchestrator through awx_execute_ability().
 */
namespace aw2\sync\abilities;

use aw2\abilities\operations\Operation_Base;
use aw2\sync\Orchestrator;
use aw2\sync\Sync_Exception;
use aw2\sync\Manifest_Store;

abstract class Sync_Operation extends Operation_Base {

	/** @return Orchestrator|array error response */
	protected function orchestrator() {
		if (!\aw2\sync\is_source()) {
			return $this->error('This site is not a sync source.', 'Set AWX_SYNC_ROLE to source in wp-config.php.', 'not_source');
		}
		try {
			return new Orchestrator();
		} catch (Sync_Exception $e) {
			return $this->error($e->getMessage(), 'Add AWX_SYNC_TARGET_URL and AWX_SYNC_TOKEN to wp-config.php.', $e->code_slug, $e->details);
		}
	}

	protected function can_edit_run(string $run_id) {
		$run = Manifest_Store::get($run_id);
		if ($run === null) {
			return $this->error('Unknown run.', 'Start with awesome/sync-analyze.', 'run_not_found');
		}
		if (!\current_user_can('edit_post', (int) $run['post_id'])) {
			return $this->error('You cannot edit the post of this run.', '', 'forbidden');
		}
		return true;
	}

	protected function guard(callable $fn) {
		try {
			return $this->success($fn());
		} catch (Sync_Exception $e) {
			return $this->error($e->getMessage(), self::next_step_for($e->code_slug), $e->code_slug, $e->details);
		}
	}

	private static function next_step_for(string $code): string {
		switch ($code) {
			case 'overwrite_required':
				return 'Call awesome/sync-confirm with overwrite=true to replace the target page.';
			case 'fields_unconfirmed':
				return 'Show plan.summary.fields to the user, then call awesome/sync-confirm with confirm_fields=true.';
			case 'conflict':
			case 'edited_on_prod':
				return 'Call awesome/sync-resume to re-plan, then confirm again.';
			case 'protocol_mismatch':
			case 'registry_mismatch':
				return 'Update the Awesome XP plugin on the older site.';
			case 'bad_state':
				return 'Check the current status first; it decides which action is possible.';
			case 'batch_busy':
				return 'Wait a moment and call again.';
			case 'batch_too_large':
				return 'Split the selection into several batches.';
			case 'not_configured':
				return 'Add AWX_SYNC_TARGET_URL and AWX_SYNC_TOKEN to wp-config.php.';
			default:
				return '';
		}
	}
}

class Sync_Analyze extends Sync_Operation {
	public function execute(array $params = []) {
		$post_id = isset($params['post_id']) ? (int) $params['post_id'] : 0;
		if ($post_id <= 0 || !\current_user_can('edit_post', $post_id)) {
			return $this->error('You cannot sync this post.', 'Pass a post_id you may edit.', 'forbidden');
		}
		$o = $this->orchestrator();
		if (\is_array($o)) {
			return $o;
		}
		return $this->guard(function () use ($o, $post_id) {
			return $o->analyze($post_id, \get_current_user_id());
		});
	}
}

class Sync_Plan extends Sync_Operation {
	public function execute(array $params = []) {
		$run_id = (string) ($params['run_id'] ?? '');
		$ok = $this->can_edit_run($run_id);
		if ($ok !== true) {
			return $ok;
		}
		$o = $this->orchestrator();
		if (\is_array($o)) {
			return $o;
		}
		return $this->guard(function () use ($o, $run_id) {
			return $o->plan($run_id);
		});
	}
}

class Sync_Confirm extends Sync_Operation {
	public function execute(array $params = []) {
		$run_id = (string) ($params['run_id'] ?? '');
		$ok = $this->can_edit_run($run_id);
		if ($ok !== true) {
			return $ok;
		}
		$o = $this->orchestrator();
		if (\is_array($o)) {
			return $o;
		}
		$overwrite = !empty($params['overwrite']);
		$fields = !empty($params['confirm_fields']);
		return $this->guard(function () use ($o, $run_id, $overwrite, $fields) {
			return $o->confirm($run_id, $overwrite, $fields);
		});
	}
}

class Sync_Step extends Sync_Operation {
	public function execute(array $params = []) {
		$run_id = (string) ($params['run_id'] ?? '');
		$ok = $this->can_edit_run($run_id);
		if ($ok !== true) {
			return $ok;
		}
		$o = $this->orchestrator();
		if (\is_array($o)) {
			return $o;
		}
		$step_id = !empty($params['step_id']) ? (string) $params['step_id'] : null;
		return $this->guard(function () use ($o, $run_id, $step_id) {
			return $o->step($run_id, $step_id);
		});
	}
}

class Sync_Resume extends Sync_Operation {
	public function execute(array $params = []) {
		$run_id = (string) ($params['run_id'] ?? '');
		$ok = $this->can_edit_run($run_id);
		if ($ok !== true) {
			return $ok;
		}
		$o = $this->orchestrator();
		if (\is_array($o)) {
			return $o;
		}
		return $this->guard(function () use ($o, $run_id) {
			return $o->resume($run_id);
		});
	}
}

class Sync_Cancel extends Sync_Operation {
	public function execute(array $params = []) {
		$run_id = (string) ($params['run_id'] ?? '');
		$ok = $this->can_edit_run($run_id);
		if ($ok !== true) {
			return $ok;
		}
		return $this->guard(function () use ($run_id) {
			Manifest_Store::update($run_id, array('status' => 'cancelled'));
			return array('run_id' => $run_id, 'status' => 'cancelled');
		});
	}
}

class Sync_Status extends Sync_Operation {
	public function execute(array $params = []) {
		if (!empty($params['run_id'])) {
			$run_id = (string) $params['run_id'];
			$ok = $this->can_edit_run($run_id);
			if ($ok !== true) {
				return $ok;
			}
			$o = $this->orchestrator();
			if (\is_array($o)) {
				return $o;
			}
			return $this->guard(function () use ($o, $run_id) {
				return $o->status($run_id);
			});
		}
		$post_id = isset($params['post_id']) ? (int) $params['post_id'] : 0;
		if ($post_id <= 0 || !\current_user_can('edit_post', $post_id)) {
			return $this->error('You cannot view this post.', '', 'forbidden');
		}
		$open = Manifest_Store::open_for_post($post_id);
		$last = \get_post_meta($post_id, '_awx_last_sync', true);
		return $this->success(array(
			'configured' => \aw2\sync\is_source() && (\defined('AWX_SYNC_TARGET_URL') || \getenv('AWX_SYNC_TARGET_URL')) && (\defined('AWX_SYNC_TOKEN') || \getenv('AWX_SYNC_TOKEN')),
			'target_url' => \defined('AWX_SYNC_TARGET_URL') ? (string) AWX_SYNC_TARGET_URL : (string) \getenv('AWX_SYNC_TARGET_URL'),
			'open_run'   => $open ? array('run_id' => $open['run_id'], 'status' => $open['status'], 'created_at' => $open['created_at'], 'progress' => \aw2\sync\Step_Store::summary($open['run_id'])) : null,
			'last_sync'  => \is_array($last) ? $last : null,
			'recent'     => \array_map(function ($r) { return array('run_id' => $r['run_id'], 'status' => $r['status'], 'created_at' => $r['created_at'], 'error' => $r['error']); }, Manifest_Store::recent_for_post($post_id, 5)),
		));
	}
}

/** Bulk sync: Awesome developers only, and every page needs edit rights. */
abstract class Sync_Batch_Operation extends Sync_Operation {

	protected function batch(callable $fn, ?string $batch_id = null) {
		if (!\current_user_can('develop_for_awesomeui') && !\current_user_can('manage_options')) {
			return $this->error('Only Awesome developers can sync several pages at once.', 'Run as a user with the develop_for_awesomeui capability or an administrator.', 'forbidden');
		}
		if ($batch_id !== null) {
			$run = Manifest_Store::get($batch_id);
			if ($run === null || $run['kind'] !== 'batch') {
				return $this->error('Unknown batch.', 'Start with awesome/sync-batch-create.', 'run_not_found');
			}
			if ((int) $run['user_id'] !== \get_current_user_id()) {
				foreach (\aw2\sync\Step_Store::for_run($batch_id) as $item) {
					if (!\current_user_can('edit_post', (int) $item['response']['post_id'])) {
						return $this->error('This batch contains pages you cannot edit.', '', 'forbidden');
					}
				}
			}
		}
		if (!\aw2\sync\is_source()) {
			return $this->error('This site is not a sync source.', 'Set AWX_SYNC_ROLE to source in wp-config.php.', 'not_source');
		}
		return $this->guard(function () use ($fn) {
			return $fn(new \aw2\sync\Batch_Orchestrator());
		});
	}
}

class Sync_Batch_Create extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$ids = \array_map('intval', (array) ($params['post_ids'] ?? array()));
		$denied = \array_values(\array_filter($ids, function ($id) { return $id <= 0 || !\current_user_can('edit_post', $id); }));
		if ($denied) {
			return $this->error('You cannot sync these posts: ' . \implode(', ', $denied) . '.', 'Pass only post_ids you may edit.', 'forbidden', array('post_ids' => $denied));
		}
		return $this->batch(function ($o) use ($ids, $params) {
			return $o->create($ids, \get_current_user_id(), (string) ($params['label'] ?? ''));
		});
	}
}

class Sync_Batch_Prepare extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$id = (string) ($params['batch_id'] ?? '');
		return $this->batch(function ($o) use ($id) { return $o->prepare($id); }, $id);
	}
}

class Sync_Batch_Confirm extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$id = (string) ($params['batch_id'] ?? '');
		$overwrite = !empty($params['overwrite_all']) ? true : (array) ($params['overwrite'] ?? array());
		$fields = !empty($params['confirm_fields_all']) ? true : (array) ($params['confirm_fields'] ?? array());
		return $this->batch(function ($o) use ($id, $overwrite, $fields, $params) {
			return $o->confirm_batch($id, $overwrite, (array) ($params['exclude'] ?? array()), $fields);
		}, $id);
	}
}

class Sync_Batch_Step extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$id = (string) ($params['batch_id'] ?? '');
		return $this->batch(function ($o) use ($id) { return $o->step_batch($id); }, $id);
	}
}

class Sync_Batch_Retry extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$id = (string) ($params['batch_id'] ?? '');
		return $this->batch(function ($o) use ($id) { return $o->retry($id); }, $id);
	}
}

class Sync_Batch_Cancel extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$id = (string) ($params['batch_id'] ?? '');
		return $this->batch(function ($o) use ($id) { return $o->cancel_batch($id); }, $id);
	}
}

class Sync_Batch_Status extends Sync_Batch_Operation {
	public function execute(array $params = []) {
		$id = (string) ($params['batch_id'] ?? '');
		return $this->batch(function ($o) use ($id) { return $o->batch_view($id); }, $id);
	}
}

/**
 * Definitions merged into the Abilities registry.
 */
class Sync_Abilities {

	public static function categories(): array {
		return array(
			'awesome-sync' => array('label' => 'Awesome Sync', 'description' => 'Move saved pages (with their media and reusable blocks) and deploy Awesome code (core, services, apps, block definitions, ACF, patterns) from this source site to the configured target site.'),
		);
	}

	public static function abilities(): array {
		$batch = array('batch_id' => array('type' => 'string', 'description' => 'Batch id returned by awesome/sync-batch-create'));
		$ids = array('type' => 'array', 'items' => array('type' => 'integer'));
		$run = array('run_id' => array('type' => 'string', 'description' => 'Run id returned by awesome/sync-analyze'));
		return array(
			'awesome/sync-analyze' => array(
				'label' => 'Sync Analyze', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Analyze::class,
				'description' => 'Reads the saved post, lists its dependencies, performs the handshake with the target and opens a run. Nothing is written on the target.',
				'input_schema' => array('type' => 'object', 'required' => array('post_id'), 'properties' => array('post_id' => array('type' => 'integer', 'description' => 'Post to sync'))),
			),
			'awesome/sync-plan' => array(
				'label' => 'Sync Plan', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Plan::class,
				'description' => 'Asks the target what is missing or changed and returns the dry run: steps, warnings, blockers and the status the target page will end up with. Nothing is written.',
				'input_schema' => array('type' => 'object', 'required' => array('run_id'), 'properties' => $run),
			),
			'awesome/sync-confirm' => array(
				'label' => 'Sync Confirm', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Confirm::class,
				'description' => 'Confirms the dry run so steps may be executed. overwrite=true is required when the target page was edited since the last sync. confirm_fields=true is required when plan.summary.fields is not empty: show those differences (title, slug, custom fields and so on; the value on the target and the new one) to the user first.',
				'input_schema' => array('type' => 'object', 'required' => array('run_id'), 'properties' => $run + array('overwrite' => array('type' => 'boolean', 'default' => false), 'confirm_fields' => array('type' => 'boolean', 'default' => false, 'description' => 'The user agreed to the differences in plan.summary.fields'))),
			),
			'awesome/sync-step' => array(
				'label' => 'Sync Step', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Step::class,
				'description' => 'Executes the next pending step (or a given step_id) of a confirmed run: one media file, one reusable block or the page. Call until status is done.',
				'input_schema' => array('type' => 'object', 'required' => array('run_id'), 'properties' => $run + array('step_id' => array('type' => 'string'))),
			),
			'awesome/sync-resume' => array(
				'label' => 'Sync Resume', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Resume::class,
				'description' => 'Re-plans an interrupted or failed run so it can be confirmed and continued without duplicating anything already written.',
				'input_schema' => array('type' => 'object', 'required' => array('run_id'), 'properties' => $run),
			),
			'awesome/sync-cancel' => array(
				'label' => 'Sync Cancel', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Cancel::class,
				'description' => 'Cancels a run. Objects already written on the target stay in place.',
				'input_schema' => array('type' => 'object', 'required' => array('run_id'), 'properties' => $run),
			),
			'awesome/sync-status' => array(
				'label' => 'Sync Status', 'category' => 'awesome-sync', 'tier' => 'read', 'operation' => Sync_Status::class,
				'description' => 'Status of a run, or of a post: its open run, last sync and recent runs.',
				'input_schema' => array('type' => 'object', 'properties' => $run + array('post_id' => array('type' => 'integer'))),
			),
			'awesome/sync-batch-create' => array(
				'label' => 'Sync Batch Create', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Batch_Create::class,
				'description' => 'Opens a bulk sync of several posts (at most 50 by default). Then call sync-batch-prepare until the status is awaiting_confirm. Nothing is written on the target.',
				'input_schema' => array('type' => 'object', 'required' => array('post_ids'), 'properties' => array('post_ids' => $ids + array('description' => 'Posts to sync'), 'label' => array('type' => 'string', 'description' => 'Optional name for the batch'))),
			),
			'awesome/sync-batch-prepare' => array(
				'label' => 'Sync Batch Prepare', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Batch_Prepare::class,
				'description' => 'Reads and plans the next post of a batch. Call while the status is planning; awaiting_confirm means the combined dry run is ready. Nothing is written on the target.',
				'input_schema' => array('type' => 'object', 'required' => array('batch_id'), 'properties' => $batch),
			),
			'awesome/sync-batch-confirm' => array(
				'label' => 'Sync Batch Confirm', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Batch_Confirm::class,
				'description' => 'Confirms the combined dry run. Posts that were edited on the target (needs_overwrite) are skipped unless listed in overwrite. Posts with entries in fields differ on the target in title, slug, custom fields and so on: show those differences to the user first; they are skipped unless listed in confirm_fields. Blocked posts are left out.',
				'input_schema' => array('type' => 'object', 'required' => array('batch_id'), 'properties' => $batch + array(
					'overwrite'     => $ids + array('description' => 'post_ids whose edits on the target may be replaced'),
					'overwrite_all' => array('type' => 'boolean', 'default' => false, 'description' => 'Replace edits on the target for every post'),
					'confirm_fields' => $ids + array('description' => 'post_ids whose field differences the user agreed to'),
					'confirm_fields_all' => array('type' => 'boolean', 'default' => false, 'description' => 'The user agreed to the field differences of every post'),
					'exclude'       => $ids + array('description' => 'post_ids to leave out'),
				)),
			),
			'awesome/sync-batch-step' => array(
				'label' => 'Sync Batch Step', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Batch_Step::class,
				'description' => 'Executes the next piece of a confirmed batch: one media file, one reusable block or one post. Call while the status is running. A post that fails does not stop the others; the end status is done, partial or failed.',
				'input_schema' => array('type' => 'object', 'required' => array('batch_id'), 'properties' => $batch),
			),
			'awesome/sync-batch-retry' => array(
				'label' => 'Sync Batch Retry', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Batch_Retry::class,
				'description' => 'Reopens a partial or failed batch for the posts that were not synced. Prepare and confirm it again afterwards; finished posts are not repeated.',
				'input_schema' => array('type' => 'object', 'required' => array('batch_id'), 'properties' => $batch),
			),
			'awesome/sync-batch-cancel' => array(
				'label' => 'Sync Batch Cancel', 'category' => 'awesome-sync', 'tier' => 'publish', 'operation' => Sync_Batch_Cancel::class,
				'description' => 'Stops a batch. Posts already written stay in place; empty placeholder drafts nothing refers to are removed from the target.',
				'input_schema' => array('type' => 'object', 'required' => array('batch_id'), 'properties' => $batch),
			),
			'awesome/sync-batch-status' => array(
				'label' => 'Sync Batch Status', 'category' => 'awesome-sync', 'tier' => 'read', 'operation' => Sync_Batch_Status::class,
				'description' => 'Status of a batch: summary, progress, and the plan and result of every post.',
				'input_schema' => array('type' => 'object', 'required' => array('batch_id'), 'properties' => $batch),
			),
		);
	}

	public static function register(): void {
		if (!\class_exists('\aw2\abilities\Abilities_Registry')) {
			return;
		}
		$registry = \aw2\abilities\Abilities_Registry::instance();
		if (\method_exists($registry, 'add_abilities')) {
			$abilities = self::abilities();
			if (\class_exists('\\aw2\\sync\\Code_Orchestrator')) {
				require_once __DIR__ . '/class-sync-code-abilities.php';
				$abilities += Sync_Code_Abilities::abilities();
			}
			$registry->add_abilities(self::categories(), $abilities);
		}
	}
}
