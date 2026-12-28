<?php
/**
 * Turns a manifest, the target's plan answer and the handshake into the list
 * of steps to run plus everything the dry-run screen shows. Pure: no
 * WordPress calls, so it is unit-tested on its own.
 */
namespace aw2\sync;

class Planner {

	/**
	 * @return array {
	 *   steps: [ {step_id, type: media|block|page, object_uuid, payload:{mode?}} ],
	 *   blockers: [ {code,message} ]        (the run cannot proceed)
	 *   warnings: [ {code,message} ]
	 *   summary: {media_count, media_bytes, media_push, media_pull, blocks_count, page_action, from_status, to_status, publishes, unpublishes, edited_on_prod, affected_pages[], nothing_to_do}
	 *   media_mode: push|pull|mixed
	 * }
	 */
	public static function build(array $manifest, array $plan, array $handshake, callable $uuid_gen): array {
		$steps = $blockers = $warnings = array();
		$push_ok    = !empty($handshake['push_allowed']);
		$pull_ok    = !empty($handshake['pull']['probe_ok']);
		$upload_max = isset($handshake['limits']['upload_max_bytes']) ? (int) $handshake['limits']['upload_max_bytes'] : 0;

		foreach ((array) ($manifest['warnings'] ?? array()) as $w) {
			$warnings[] = array('code' => $w['code'], 'message' => $w['message']);
		}
		foreach ((array) ($plan['warnings'] ?? array()) as $w) {
			if (($w['code'] ?? '') === 'linked_post_missing') {
				continue; // reported below, where it is known how the post is referenced
			}
			$warnings[] = array('code' => $w['code'], 'message' => $w['message']);
		}

		// Protocol and registry
		if (isset($handshake['protocol']) && (int) $handshake['protocol'] !== (int) ($manifest['protocol'] ?? 1)) {
			$blockers[] = array('code' => 'protocol_mismatch', 'message' => 'The target runs sync protocol ' . $handshake['protocol'] . ', this site runs ' . ($manifest['protocol'] ?? 1) . '. Update the plugin on the older site.');
		}
		if (!empty($handshake['registry_hash']) && !empty($manifest['registry_hash']) && $handshake['registry_hash'] !== $manifest['registry_hash']) {
			$blockers[] = array('code' => 'registry_mismatch', 'message' => 'The reference registry differs between the two sites. Update the plugin so both sites agree on where references sit.');
		}

		// Page (absent for a block-only manifest, see Extractor::analyze_block())
		$has_page = !empty($manifest['page']);
		$page = (array) ($manifest['page'] ?? array());
		$pp   = (array) ($plan['page'] ?? array());
		if ($has_page && isset($pp['type_allowed']) && !$pp['type_allowed']) {
			$blockers[] = array('code' => 'post_type_not_allowed', 'message' => 'The target does not accept the post type ' . ($page['type'] ?? '?') . '.');
		}
		$exists = ($pp['status'] ?? 'missing') === 'exists';
		$from   = $exists ? (string) ($pp['prod_status'] ?? '') : null;
		$to     = (string) ($page['status'] ?? 'draft');
		$edited = $exists && (($pp['edited_on_prod'] ?? null) === true || ($pp['last_synced_hash'] ?? null) === null);
		if (!$has_page) {
			$exists = false;
			$edited = false;
		}
		if ($exists && ($pp['edited_on_prod'] ?? null) === true) {
			$warnings[] = array('code' => 'edited_on_prod', 'message' => 'The target page was edited since the last sync. Syncing overwrites those edits (a revision is kept).');
		} elseif ($exists && ($pp['last_synced_hash'] ?? null) === null) {
			$warnings[] = array('code' => 'no_sync_history', 'message' => 'The target page was paired manually and has never been synced; its current content will be replaced (a revision is kept).');
		}
		// Fields that differ (see Field_Store::compare); the target sends its values, ours are added by the orchestrator.
		$fields = array();
		$fields_write = $exists && !empty($pp['fields']['write']);
		foreach ($exists ? (array) ($pp['fields']['diff'] ?? array()) : array() as $d) {
			list($from_text, $to_text) = self::contrast((string) $d['from'], (string) ($d['to'] ?? ''));
			$fields[] = array('key' => (string) $d['key'], 'label' => (string) $d['label'], 'change' => (string) $d['change'], 'edited' => !empty($d['edited']), 'from' => $from_text, 'to' => $to_text);
		}
		if ($has_page && !empty($manifest['fields_unsupported'])) {
			$warnings[] = array('code' => 'fields_unsupported', 'message' => 'The plugin on the target is too old to receive custom fields and changes to the title, slug, date or parent. Update it first, or only content, status, featured image and terms are synced.');
		}
		$parent = (string) ($page['parent_uuid'] ?? '');
		if ($has_page && (!$exists || \in_array('@parent', \array_column($fields, 'key'), true)) && $parent !== '' && ($plan['posts'][$parent]['status'] ?? '') === 'missing') {
			$name = (string) ($manifest['parent']['title'] ?? '');
			$warnings[] = array('code' => 'parent_missing', 'post_uuid' => $parent, 'message' => 'The parent page' . ($name !== '' ? " \"{$name}\"" : '') . ' is not on the target; this page ' . ($exists ? 'keeps its current parent there.' : 'will be created at the top level.'));
		}
		if (empty($handshake['unfiltered_html'])) {
			$warnings[] = array('code' => 'kses_active', 'message' => 'The target strips unfiltered HTML (DISALLOW_UNFILTERED_HTML); inline styles, iframes and SVG in the content may be removed.');
		}

		// dgb definitions
		foreach ((array) ($plan['dgb_blocks'] ?? array()) as $slug => $d) {
			if (($d['status'] ?? '') === 'missing') {
				$blockers[] = array('code' => 'dgb_block_missing', 'message' => "Block dgb/{$slug} is not defined on the target. Deploy the block definition first.");
			} elseif (($d['status'] ?? '') === 'version_mismatch') {
				$blockers[] = array('code' => 'dgb_block_version', 'message' => "Block dgb/{$slug} is version " . ($manifest['dgb_blocks'][$slug] ?? '?') . " here and " . ($d['version'] ?? '?') . " on the target. Deploy the block definition first.");
			}
		}

		// Media
		$bytes = $push = $pull = 0;
		foreach ((array) ($plan['media'] ?? array()) as $uuid => $m) {
			$status = $m['status'] ?? 'missing';
			if ($status === 'exists_unchanged') {
				continue;
			}
			$info = (array) ($manifest['media'][$uuid] ?? array());
			$size = (int) ($info['bytes'] ?? 0);
			$mode = null;
			if ($push_ok && ($upload_max <= 0 || $size <= $upload_max)) {
				$mode = 'push';
			} elseif ($pull_ok) {
				$mode = 'pull';
			}
			if ($mode === null) {
				$why = !$push_ok && !$pull_ok ? 'The target allows no push uploads and cannot reach this site to pull.' : ("The file is " . self::human($size) . ", above the target upload limit of " . self::human($upload_max) . ", and the target cannot pull from this site.");
				$blockers[] = array('code' => 'no_media_transport', 'message' => ($info['file'] ?? $uuid) . ': ' . $why);
				continue;
			}
			$bytes += $size;
			if ($mode === 'push') {
				$push++;
			} else {
				$pull++;
			}
			$steps[] = array('step_id' => $uuid_gen(), 'type' => 'media', 'object_uuid' => (string) $uuid, 'payload' => array('mode' => $mode, 'status' => $status, 'bytes' => $size, 'file' => $info['file'] ?? ''));
		}

		// Reusable blocks (manifest order is leaves first)
		$affected = array();
		$blocks_count = 0;
		$written = array();
		foreach ((array) ($manifest['blocks'] ?? array()) as $b) {
			$pb = (array) ($plan['blocks'][$b['uuid']] ?? array('status' => 'missing'));
			if (($pb['status'] ?? 'missing') === 'exists_unchanged') {
				continue;
			}
			$blocks_count++;
			$written[] = (string) $b['uuid'];
			foreach ((array) ($pb['affected'] ?? array()) as $a) {
				$affected[$a['id']] = $a;
			}
			$steps[] = array('step_id' => $uuid_gen(), 'type' => 'block', 'object_uuid' => (string) $b['uuid'], 'payload' => array('status' => $pb['status'] ?? 'missing', 'title' => $b['title'] ?? ''));
		}

		// Page step: skipped only when nothing at all changed (or there is no page).
		$page_unchanged = $exists && !empty($pp['unchanged']) && ($from === $to) && !$fields_write;
		$nothing = $has_page ? ($page_unchanged && empty($steps)) : empty($steps);
		if (!$nothing && $has_page) {
			$steps[] = array('step_id' => $uuid_gen(), 'type' => 'page', 'object_uuid' => (string) ($page['uuid'] ?? ''), 'payload' => array('action' => $exists ? 'update' : 'create'));
			$written[] = 'page';
		}

		// Link ?query/#fragment parts an older target cannot read.
		$sent = array('handshake' => $handshake) + $manifest;
		$contents = array('page' => (string) ($page['content'] ?? ''));
		foreach ((array) ($manifest['blocks'] ?? array()) as $b) {
			$contents[(string) $b['uuid']] = (string) ($b['content'] ?? '');
		}
		foreach ($written as $item) {
			if (!self::supports_suffix($sent) && \preg_match(self::suffix_re(), self::link_fallbacks($contents[$item], $item, $manifest, $plan))) {
				$warnings[] = array('code' => 'link_suffix_dropped', 'message' => 'Some links to pages end in #section or ?query. The plugin on the target is too old to keep that part; update it first, or the links will open the plain page.');
				break;
			}
		}

		// Linked posts the target lacks, as far as something written in this run refers to them.
		foreach (self::missing_posts($manifest, $plan) as $uuid => $p) {
			$uses = \array_intersect_key((array) ($p['used_in'] ?? array()), \array_flip($written));
			if (empty($uses)) {
				continue;
			}
			$name = '"' . (($p['title'] ?? '') !== '' ? $p['title'] : ($p['slug'] ?? $uuid)) . '"';
			$is_self = $has_page && $uuid === ($page['uuid'] ?? null);
			if (\in_array('id', $uses, true)) {
				$blockers[] = array('code' => 'linked_post_required', 'post_uuid' => (string) $uuid, 'message' => $is_self
					? "This page refers to itself by ID ({$name}) and is not on the target yet. Remove that reference, sync, then add it back and sync again."
					: "{$name} is referenced by ID but is not on the target. Sync it first, or remove the reference.");
			} elseif (!isset($p['path'])) {
				$blockers[] = array('code' => 'linked_post_no_path', 'post_uuid' => (string) $uuid, 'message' => "{$name} is linked but is not on the target, and its URL here has no path that would work there. " . ($is_self ? 'Remove the link, sync, then add it back and sync again.' : 'Sync it first, or remove the link.'));
			} elseif (!$is_self) {
				$warnings[] = array('code' => 'linked_post_missing', 'post_uuid' => (string) $uuid, 'message' => "{$name} is linked but is not on the target; the link will point at /{$p['path']} there and may not work until that page is synced.");
			}
		}

		$mode = $push && $pull ? 'mixed' : ($pull ? 'pull' : 'push');
		return array(
			'steps'      => $steps,
			'blockers'   => $blockers,
			'warnings'   => self::dedupe($warnings),
			'media_mode' => $mode,
			'summary'    => array(
				'media_count'    => $push + $pull,
				'media_bytes'    => $bytes,
				'media_push'     => $push,
				'media_pull'     => $pull,
				'blocks_count'   => $blocks_count,
				'page_action'    => ($nothing || !$has_page) ? 'none' : ($exists ? 'update' : 'create'),
				'from_status'    => $from,
				'to_status'      => $to,
				'publishes'      => $to === 'publish' && $from !== 'publish',
				'unpublishes'    => $from === 'publish' && $to !== 'publish',
				'edited_on_prod' => $edited,
				'fields'         => $nothing ? array() : $fields,
				'fields_kept'    => $exists ? \array_values((array) ($pp['fields']['kept'] ?? array())) : array(),
				'affected_pages' => \array_values($affected),
				'nothing_to_do'  => $nothing,
				'prod_permalink' => $pp['permalink'] ?? null,
			),
		);
	}

	/**
	 * Linked posts (and the page itself, before its first sync) that have no
	 * counterpart on the target.
	 *
	 * @return array uuid => manifest record {title, slug, path, used_in}
	 */
	public static function missing_posts(array $manifest, array $plan): array {
		$out = array();
		foreach ((array) ($manifest['posts'] ?? array()) as $uuid => $p) {
			if (($plan['posts'][$uuid]['status'] ?? '') === 'missing') {
				$out[$uuid] = (array) $p;
			}
		}
		if (!empty($manifest['self']) && ($plan['page']['status'] ?? 'missing') !== 'exists' && empty($plan['page']['reserved'])) {
			$out[$manifest['self']['uuid']] = $manifest['self'];
		}
		return $out;
	}

	/** Fields as they are sent to the target, with path links for missing pages. */
	public static function outgoing_fields(array $fields, array $manifest, array $plan): array {
		foreach ($fields as $key => $f) {
			\array_walk_recursive($f['v'], function (&$v) use ($manifest, $plan) {
				if (\is_string($v)) {
					$v = self::link_fallbacks($v, 'page', $manifest, $plan);
				}
			});
			$fields[$key] = $f;
		}
		return $fields;
	}

	/** Two texts cut down to where they differ. */
	public static function contrast(string $a, string $b, int $max = 200): array {
		if (\mb_strlen($a) <= $max && \mb_strlen($b) <= $max) {
			return array($a, $b);
		}
		$x = \mb_str_split($a);
		$y = \mb_str_split($b);
		$n = \min(\count($x), \count($y));
		$i = 0;
		while ($i < $n && $x[$i] === $y[$i]) {
			$i++;
		}
		$at  = \max(0, $i - 30);
		$cut = function (array $s) use ($at, $max) {
			return ($at > 0 ? '…' : '') . \implode('', \array_slice($s, $at, $max)) . (\count($s) > $at + $max ? '…' : '');
		};
		return array($cut($x), $cut($y));
	}

	/** One line for the audit: what was replaced by what. */
	public static function fields_note(array $fields): string {
		$parts = array();
		foreach ($fields as $f) {
			list($from, $to) = self::contrast((string) $f['from'], (string) $f['to'], 60);
			$parts[] = $f['label'] . ': ' . ($from === '' ? '(empty)' : $from) . ' → ' . ($to === '' ? '(empty)' : $to);
		}
		return \mb_substr(\implode('; ', $parts), 0, 500);
	}

	/**
	 * Point links to posts the target lacks at the same path on the target.
	 * References by id have no such fallback and keep their token.
	 *
	 * @param string $item 'page' or the uuid of the reusable block $content belongs to
	 */
	private static function link_fallbacks(string $content, string $item, array $manifest, array $plan): string {
		foreach (self::missing_posts($manifest, $plan) as $uuid => $p) {
			if (($p['used_in'][$item] ?? '') === 'link' && isset($p['path'])) {
				$content = \str_replace(Transformer::T_POST . $uuid, Transformer::T_SITE . $p['path'], $content);
			}
		}
		return $content;
	}

	/**
	 * Content as it is sent to the target: with path links for missing pages,
	 * and without link ?query/#fragment parts when the target cannot read them.
	 */
	public static function outgoing_content(string $content, string $item, array $manifest, array $plan): string {
		$content = self::link_fallbacks($content, $item, $manifest, $plan);
		return self::supports_suffix($manifest) ? $content : (string) \preg_replace(self::suffix_re(), '$1', $content);
	}

	/**
	 * Source hash as the target knows it. Versions before link suffixes dropped
	 * them silently, so content that has any gets a different hash: pages synced
	 * back then show up as changed and are repaired by the next sync.
	 */
	public static function outgoing_hash(string $hash, string $content, array $manifest): string {
		return self::supports_suffix($manifest) && \preg_match(self::suffix_re(), $content) ? \hash('sha256', $hash . '|' . Transformer::FEATURE_LINK_SUFFIX) : $hash;
	}

	private static function supports_suffix(array $manifest): bool {
		return \in_array(Transformer::FEATURE_LINK_SUFFIX, (array) ($manifest['handshake']['features'] ?? array()), true);
	}

	private static function suffix_re(): string {
		return '#(' . Transformer::T_POST . Transformer::UUID_RE . ')[?\#][^\s"\'<>\\\\)\]]*#';
	}

	public static function human(int $bytes): string {
		if ($bytes >= 1048576) {
			return \round($bytes / 1048576, 1) . ' MB';
		}
		if ($bytes >= 1024) {
			return \round($bytes / 1024) . ' KB';
		}
		return $bytes . ' B';
	}

	private static function dedupe(array $list): array {
		$seen = array();
		$out  = array();
		foreach ($list as $w) {
			$k = $w['code'] . '|' . $w['message'];
			if (isset($seen[$k])) {
				continue;
			}
			$seen[$k] = true;
			$out[] = $w;
		}
		return $out;
	}
}
