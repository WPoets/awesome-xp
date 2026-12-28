<?php
/**
 * Decides, for a bulk sync, which pages can go, in what order, and which need
 * a placeholder on the target first. Pure: no WordPress calls.
 */
namespace aw2\sync;

class Batch_Planner {

	/** Blockers that go away when the page they name is part of the same batch. */
	const LINK_BLOCKERS = array('linked_post_required', 'linked_post_no_path');
	const LINK_WARNINGS = array('linked_post_missing', 'parent_missing');

	/**
	 * @param array $items item id => {
	 *   uuid, title, parent_uuid,
	 *   new: bool       not on the target yet
	 *   out: bool       cannot be written (failed to read, or left out by the user)
	 *   blockers, warnings: [ {code,message,post_uuid?} ]
	 * }
	 * @param bool $can_reserve the target can create placeholders
	 * @return array {
	 *   items:   item id => {blockers, warnings, needs: [uuid]}   needs = pages of this batch it cannot do without
	 *   order:   [item id]  writable items, pages others depend on first
	 *   reserve: [item id]  new pages that need a placeholder, parents first
	 * }
	 */
	public static function build(array $items, bool $can_reserve): array {
		$by_uuid = array();
		foreach ($items as $id => $it) {
			if (!empty($it['new'])) {
				$by_uuid[$it['uuid']] = $id;
			}
		}
		$blocked = $needs = array();
		foreach ($items as $id => $it) {
			$needs[$id] = array();
			$hard = !empty($it['out']);
			foreach ($it['blockers'] as $b) {
				if (self::is_internal($b, self::LINK_BLOCKERS, $by_uuid)) {
					$needs[$id][$b['post_uuid']] = $by_uuid[$b['post_uuid']];
				} else {
					$hard = true;
				}
			}
			if ($hard) {
				$blocked[$id] = array();
			}
		}

		// A page that needs a blocked page is blocked too, and so on.
		do {
			$changed = false;
			foreach ($items as $id => $it) {
				if (isset($blocked[$id])) {
					continue;
				}
				foreach ($needs[$id] as $dep) {
					if (isset($blocked[$dep])) {
						$blocked[$id] = array(array('code' => 'depends_on_blocked', 'post_uuid' => $items[$dep]['uuid'], 'message' => 'It refers to "' . $items[$dep]['title'] . '", which is not on the target and will not be synced in this batch.'));
						$changed = true;
						break;
					}
				}
			}
		} while ($changed);

		// Without placeholders every page must wait for the ones it needs, so a circle cannot be solved.
		if (!$can_reserve) {
			$left = \array_diff_key($items, $blocked);
			do {
				$n = \count($left);
				foreach (\array_keys($left) as $id) {
					if (!\array_intersect_key($left, \array_flip($needs[$id]))) {
						unset($left[$id]);
					}
				}
			} while (\count($left) < $n);
			foreach ($left as $id => $it) {
				$blocked[$id] = array(array('code' => 'circular_reference', 'message' => 'It refers by ID to pages that refer back to it. The plugin on the target is too old to sync those together; update it and try again.'));
			}
		}

		$out = array();
		$after = array(); // item => items that should be written before it
		$wanted = array();
		foreach ($items as $id => $it) {
			$is_blocked = isset($blocked[$id]);
			$writable   = function ($entry) use ($by_uuid, $blocked) {
				return !isset($blocked[$by_uuid[$entry['post_uuid']]]);
			};
			$blockers = $is_blocked ? $blocked[$id] : array();
			foreach ($it['blockers'] as $b) {
				if (!self::is_internal($b, self::LINK_BLOCKERS, $by_uuid)) {
					$blockers[] = $b;
				}
			}
			$warnings = array();
			$after[$id] = $needs[$id];
			foreach ($it['warnings'] as $w) {
				if (self::is_internal($w, self::LINK_WARNINGS, $by_uuid) && $writable($w)) {
					$after[$id][$w['post_uuid']] = $by_uuid[$w['post_uuid']];
					continue;
				}
				$warnings[] = $w;
			}
			if (!$is_blocked) {
				$wanted += \array_flip($after[$id]);
			}
			$out[$id] = array('blockers' => $blockers, 'warnings' => $warnings, 'needs' => \array_keys($needs[$id]));
		}

		$writable = \array_diff_key($items, $blocked);
		$parents  = array();
		foreach ($items as $id => $it) {
			$p = (string) ($it['parent_uuid'] ?? '');
			$parents[$id] = $p !== '' && isset($by_uuid[$p]) ? array($by_uuid[$p]) : array();
		}
		// Parents of placeholders need one too, or the address would be wrong.
		$reserve = array();
		if ($can_reserve) {
			foreach (self::sort(\array_intersect_key($writable, $wanted), $parents, $writable) as $id) {
				$reserve[] = $id;
			}
		}
		return array('items' => $out, 'order' => self::sort($writable, $after, $writable), 'reserve' => $reserve);
	}

	/** Depth-first order with dependencies first; circles are cut where they are met. */
	private static function sort(array $start, array $deps, array $allowed): array {
		$order = $seen = array();
		$visit = function ($id) use (&$visit, &$order, &$seen, $deps, $allowed) {
			if (isset($seen[$id]) || !isset($allowed[$id])) {
				return;
			}
			$seen[$id] = true;
			foreach ($deps[$id] as $dep) {
				$visit($dep);
			}
			$order[] = $id;
		};
		foreach (\array_keys($start) as $id) {
			$visit($id);
		}
		return $order;
	}

	private static function is_internal(array $entry, array $codes, array $by_uuid): bool {
		return \in_array($entry['code'], $codes, true) && isset($entry['post_uuid'], $by_uuid[$entry['post_uuid']]);
	}
}
