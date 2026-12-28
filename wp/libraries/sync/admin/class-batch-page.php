<?php
/**
 * Source-side bulk sync: the "Sync to linked site" bulk action on the post
 * list screens, and the screen that checks, confirms and runs a batch. The
 * screen is a wp.element app driving the awesome/sync-batch-* abilities.
 */
namespace aw2\sync;

class Batch_Page {

	const SLUG   = 'awx-sync-batch';
	const CAP    = 'develop_for_awesomeui';
	const ACTION = 'awx_sync_batch';

	public static function init(): void {
		\add_action('admin_menu', array(__CLASS__, 'menu'), 21);
		\add_action('admin_init', array(__CLASS__, 'bulk_actions'));
		\add_action('admin_notices', array(__CLASS__, 'notice'));
	}

	public static function url(string $batch_id = ''): string {
		$parent = isset($GLOBALS['admin_page_hooks']['awesome-enterprise']) ? 'admin.php' : 'tools.php';
		return \add_query_arg(\array_filter(array('page' => self::SLUG, 'batch' => $batch_id)), \admin_url($parent));
	}

	private static function configured(): bool {
		return (\defined('AWX_SYNC_TARGET_URL') || \getenv('AWX_SYNC_TARGET_URL')) && (\defined('AWX_SYNC_TOKEN') || \getenv('AWX_SYNC_TOKEN'));
	}

	/* ---- bulk action ---- */

	public static function bulk_actions(): void {
		if (!self::configured() || !\current_user_can(self::CAP)) {
			return;
		}
		$types = \get_post_types(array('public' => true, 'show_ui' => true), 'names');
		unset($types['attachment']);
		foreach ($types as $type) {
			\add_filter("bulk_actions-edit-{$type}", array(__CLASS__, 'add_action'));
			\add_filter("handle_bulk_actions-edit-{$type}", array(__CLASS__, 'handle'), 10, 3);
		}
	}

	public static function add_action($actions) {
		if (($_REQUEST['post_status'] ?? '') !== 'trash') { // phpcs:ignore WordPress.Security.NonceVerification
			$actions[self::ACTION] = 'Sync to linked site';
		}
		return $actions;
	}

	/** WordPress has checked the nonce; the ability checks the user and every post. */
	public static function handle($redirect, $action, $post_ids) {
		if ($action !== self::ACTION) {
			return $redirect;
		}
		$res = \aw2\abilities\awx_execute_ability('awesome/sync-batch-create', array('post_ids' => \array_map('intval', (array) $post_ids)));
		if (!empty($res['success'])) {
			return self::url($res['data']['batch_id']);
		}
		\set_transient(self::notice_key(), \trim($res['error']['message'] . ' ' . $res['error']['next_step']), 5 * MINUTE_IN_SECONDS);
		return $redirect;
	}

	private static function notice_key(): string {
		return 'awx_sync_batch_notice_' . \get_current_user_id();
	}

	public static function notice(): void {
		$screen = \get_current_screen();
		if (!$screen || $screen->base !== 'edit' || !($message = \get_transient(self::notice_key()))) {
			return;
		}
		\delete_transient(self::notice_key());
		echo '<div class="notice notice-error is-dismissible"><p><strong>Nothing was synced.</strong> ' . \esc_html($message) . '</p></div>';
	}

	/* ---- screen ---- */

	public static function menu(): void {
		$parent = isset($GLOBALS['admin_page_hooks']['awesome-enterprise']) ? 'awesome-enterprise' : 'tools.php';
		$hook = \add_submenu_page($parent, 'Bulk Sync', 'Bulk Sync', self::CAP, self::SLUG, array(__CLASS__, 'render'));
		if ($hook) {
			\add_action('load-' . $hook, function () {
				\add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
			});
		}
	}

	private static function batch_id(): string {
		$id = isset($_GET['batch']) ? (string) \wp_unslash($_GET['batch']) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return \preg_match('/^' . Transformer::UUID_RE . '$/', $id) ? $id : '';
	}

	public static function enqueue(): void {
		$js  = AWX_SYNC_DIR . 'assets/js/sync-batch.js';
		$css = AWX_SYNC_DIR . 'assets/css/sync-batch.css';
		\wp_enqueue_style('awx-sync-batch', \plugins_url('assets/css/sync-batch.css', AWX_SYNC_DIR . 'sync-init.php'), array('wp-components'), \file_exists($css) ? (string) \filemtime($css) : AWX_SYNC_VERSION);
		if (self::batch_id() === '') {
			return;
		}
		\wp_enqueue_script(
			'awx-sync-batch',
			\plugins_url('assets/js/sync-batch.js', AWX_SYNC_DIR . 'sync-init.php'),
			array('wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n'),
			\file_exists($js) ? (string) \filemtime($js) : AWX_SYNC_VERSION,
			true
		);
		\wp_localize_script('awx-sync-batch', 'awxSyncBatch', array(
			'batchId'   => self::batch_id(),
			'abilities' => 'awesome-xp/v1/abilities/',
			'editUrl'   => \admin_url('post.php?action=edit&post='),
			'listUrl'   => \admin_url('edit.php?post_type='),
			'batchesUrl' => self::url(),
		));
	}

	public static function render(): void {
		if (!\current_user_can(self::CAP)) {
			\wp_die('Not allowed.');
		}
		echo '<div class="wrap awx-sync-batch"><h1>Bulk Sync</h1>';
		if (self::batch_id() !== '') {
			echo '<div id="awx-sync-batch-app"><p>Loading…</p></div></div>';
			return;
		}
		if (!self::configured()) {
			echo '<div class="notice notice-warning"><p>Add <code>AWX_SYNC_TARGET_URL</code> and <code>AWX_SYNC_TOKEN</code> to wp-config.php on this site to enable sync.</p></div>';
		}
		echo '<p>To start a bulk sync, tick items on the <a href="' . \esc_url(\admin_url('edit.php?post_type=page')) . '">Pages</a> list (or the list of any other public post type) and choose <strong>Sync to linked site</strong> under Bulk actions.</p>';
		$rows = Manifest_Store::recent_batches(20);
		if (!$rows) {
			echo '</div>';
			return;
		}
		$labels = array('planning' => 'Being checked', 'awaiting_confirm' => 'Waiting for confirmation', 'running' => 'Not finished', 'done' => 'Done', 'partial' => 'Partly synced', 'failed' => 'Failed', 'cancelled' => 'Cancelled');
		echo '<h2>Recent bulk syncs</h2><table class="wp-list-table widefat striped awx-batch-recent"><thead><tr><th>Started</th><th>Selection</th><th>By</th><th>Status</th><th><span class="screen-reader-text">Open</span></th></tr></thead><tbody>';
		foreach ($rows as $r) {
			$user = \get_userdata((int) $r['user_id']);
			\printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><span class="awx-batch-badge is-%s">%s</span></td><td><a href="%s">%s<span class="screen-reader-text"> bulk sync of %s</span></a></td></tr>',
				\esc_html((string) \get_date_from_gmt($r['created_at'], \get_option('date_format') . ' ' . \get_option('time_format'))),
				\esc_html($r['label']),
				\esc_html($user ? $user->display_name : '—'),
				\esc_attr($r['status']),
				\esc_html($labels[$r['status']] ?? $r['status']),
				\esc_url(self::url($r['run_id'])),
				\in_array($r['status'], array('planning', 'awaiting_confirm', 'running'), true) ? 'Continue' : 'View',
				\esc_html($r['label'])
			);
		}
		echo '</tbody></table></div>';
	}
}
