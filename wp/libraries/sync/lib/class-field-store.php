<?php
/**
 * Everything of a post besides its content and status: title, slug, dates,
 * featured image, terms and all custom fields. Reads them on both sites,
 * compares what the source sends with what the target has, and writes it.
 *
 * A field travels as key => {
 *   v: [values]   neutral (tokens instead of ids and own URLs); custom fields can repeat, so always a list
 *   t: type       text | media | media_csv | post | term | user | ref (an ACF field reference)
 *   x: taxonomy   for terms
 *   i: true       ids are integers here (ACF stores them as strings)
 *   l: label
 *   h: hash of v before links to missing pages are replaced
 * }
 * Keys starting with '@' are properties of the post, all others are post meta.
 */
namespace aw2\sync;

class Field_Store {

	/** Handshake feature: the target compares and writes fields. */
	const FEATURE = 'fields';

	/** On the target: key => [hash of the source value, hash of what was stored], as of the last sync. */
	const META_SYNCED = '_awx_sync_fields';

	const PROPS = array(
		'@title'      => 'Title',
		'@slug'       => 'Slug',
		'@excerpt'    => 'Excerpt',
		'@date'       => 'Published date (UTC)',
		'@parent'     => 'Parent',
		'@template'   => 'Template',
		'@menu_order' => 'Order',
		'@comments'   => 'Comments',
		'@password'   => 'Password',
		'@thumbnail'  => 'Featured image',
	);
	const TERMS = '@terms:';

	/** Site-specific, temporary, or handled elsewhere. */
	const SKIP = '/^(_edit_lock|_edit_last|_thumbnail_id|_wp_page_template|_wp_old_slug|_wp_old_date|_wp_trash_.*|_wp_desired_post_slug|_wp_attached_file|_wp_attachment_.*|_pingme|_encloseme|_oembed_.*|_awx_sync_.*|_awx_content_hash|_awx_source_hash|_awx_file_hash|_awx_last_sync|_awx_code_last_sync|_elementor_css|total_sales|_wc_average_rating|_wc_rating_count|_wc_review_count)$/';

	const ACF_TYPES = array('image' => 'media', 'file' => 'media', 'gallery' => 'media', 'post_object' => 'post', 'relationship' => 'post', 'page_link' => 'post', 'taxonomy' => 'term', 'user' => 'user');

	/** Longest value sent for display. */
	const SHOW_MAX = 5000;

	/** @var Site_Resolver */
	private $site;
	/** @var Transformer */
	private $transformer;

	public function __construct(Site_Resolver $site, Transformer $transformer) {
		$this->site        = $site;
		$this->transformer = $transformer;
	}

	/* ================================================================== */
	/* Read                                                                */
	/* ================================================================== */

	/** Is this meta key part of a sync? */
	public static function syncs(string $key, string $post_type): bool {
		return (bool) \apply_filters('awx_sync_field_syncs', $key !== '' && $key[0] !== '@' && !\preg_match(self::SKIP, $key), $key, $post_type);
	}

	/**
	 * The fields of a post with their local values.
	 *
	 * @return array key => {v,t,l,x?, skip?: why it cannot be sent, unsure?: may hold ids}
	 */
	public static function read(int $post_id): array {
		global $wpdb;
		$post = \get_post($post_id);
		if (!$post) {
			return array();
		}
		$no_date = '0000-00-00 00:00:00';
		$values = array(
			'@title'      => $post->post_title,
			'@slug'       => $post->post_name,
			'@excerpt'    => $post->post_excerpt,
			'@date'       => $post->post_date_gmt === $no_date ? '' : $post->post_date_gmt,
			'@parent'     => (int) $post->post_parent,
			'@template'   => (string) \get_post_meta($post_id, '_wp_page_template', true),
			'@menu_order' => (int) $post->menu_order,
			'@comments'   => $post->comment_status,
			'@password'   => $post->post_password,
			'@thumbnail'  => (int) \get_post_meta($post_id, '_thumbnail_id', true),
		);
		if ($values['@template'] === 'default') {
			$values['@template'] = '';
		}
		$types = array('@parent' => 'post', '@thumbnail' => 'media');
		$out = array();
		foreach ($values as $key => $v) {
			$out[$key] = array('v' => array($v), 't' => $types[$key] ?? 'text', 'l' => self::PROPS[$key]);
		}
		foreach (\get_object_taxonomies($post->post_type, 'objects') as $tax) {
			$ids = \wp_get_object_terms($post_id, $tax->name, array('fields' => 'ids', 'orderby' => 'slug'));
			if (!\is_wp_error($ids)) {
				$out[self::TERMS . $tax->name] = array('v' => array(\array_map('intval', $ids)), 't' => 'term', 'x' => $tax->name, 'l' => $tax->label);
			}
		}

		// Straight from the table: values as stored, and objects are never created.
		$rows = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $post_id), ARRAY_N);
		$meta = array();
		foreach ($rows as $r) {
			if (self::syncs((string) $r[0], $post->post_type)) {
				$meta[(string) $r[0]][] = (string) $r[1];
			}
		}
		$known = self::known_types();
		$groups = array(); // ACF fields that hold other fields: key => is it made of rows
		$labels = array();
		foreach ($meta as $key => $raw) {
			$key = (string) $key;
			$f = array('v' => array(), 't' => 'text', 'l' => $key);
			foreach ($raw as $s) {
				$value = \is_serialized($s) ? @\unserialize(\trim($s), array('allowed_classes' => false)) : $s;
				if (self::has_object($value)) {
					$f['skip'] = 'it holds a PHP object';
				} elseif (\json_encode($value) === false) {
					$f['skip'] = 'it holds binary data';
				}
				$f['v'][] = $value;
			}
			if (!empty($f['skip'])) {
				$f['v'] = array();
			}
			$ref = isset($meta['_' . $key]) ? (string) $meta['_' . $key][0] : '';
			if (self::is_ref($key, $raw[0]) && isset($meta[\substr($key, 1)])) {
				$f['t'] = 'ref';
			} elseif (isset($known[$key])) {
				$f = self::with_type($f, $known[$key]);
			} elseif (\preg_match('/^(?:_yoast_wpseo_primary_|rank_math_primary_)(.+)$/', $key, $m) && \taxonomy_exists($m[1])) {
				$f = self::with_type($f, 'term:' . $m[1]);
			} elseif ($ref !== '' && self::is_ref('_' . $key, $ref)) {
				$acf = self::acf_field($ref);
				if ($acf) {
					$labels[$key] = $f['l'] = (string) ($acf['label'] ?: $key);
					if (\in_array($acf['type'], array('repeater', 'flexible_content', 'group'), true)) {
						$groups[$key] = $acf['type'] !== 'group';
					}
					$f['t'] = self::ACF_TYPES[$acf['type']] ?? 'text';
					if ($f['t'] === 'term') {
						$f['x'] = (string) ($acf['taxonomy'] ?? '');
					}
				} else {
					$f['unsure'] = self::has_id($f['v']);
				}
			} elseif (\preg_match('/(^|[_-])(ids?|images?|posts?|pages?|attachments?|gallery|file)$/i', $key)) {
				$f['unsure'] = self::has_id($f['v']);
			}
			$out[$key] = $f;
		}
		foreach ($groups ? \array_keys($labels) : array() as $key) {
			$out[$key]['l'] = self::full_label((string) $key, $labels, $groups);
		}
		return $out;
	}

	/** "Team 2 › Name" for team_1_name, so rows can be told apart. */
	private static function full_label(string $key, array $labels, array $groups): string {
		for ($at = \strrpos($key, '_'); $at; $at = \strrpos(\substr($key, 0, $at), '_')) {
			$parent = \substr($key, 0, $at);
			if (isset($groups[$parent]) && !$groups[$parent]) {
				return self::full_label($parent, $labels, $groups) . ' › ' . $labels[$key];
			}
			if (\preg_match('/^(.+)_(\d+)$/', $parent, $m) && !empty($groups[$m[1]])) {
				return self::full_label($m[1], $labels, $groups) . ' ' . ($m[2] + 1) . ' › ' . $labels[$key];
			}
		}
		return $labels[$key];
	}

	/** meta key => 'type' or 'term:taxonomy', for fields that hold ids outside ACF. */
	private static function known_types(): array {
		return (array) \apply_filters('awx_sync_field_types', array(
			'_yoast_wpseo_opengraph-image-id' => 'media',
			'_yoast_wpseo_twitter-image-id'   => 'media',
			'rank_math_facebook_image_id'     => 'media',
			'rank_math_twitter_image_id'      => 'media',
			'_product_image_gallery'          => 'media_csv',
			'_upsell_ids'                     => 'post',
			'_crosssell_ids'                  => 'post',
			'_children'                       => 'post',
		));
	}

	private static function with_type(array $f, string $type): array {
		$p = \explode(':', $type, 2);
		$f['t'] = $p[0];
		if (isset($p[1])) {
			$f['x'] = $p[1];
		}
		return $f;
	}

	private static function is_ref(string $key, string $value): bool {
		return $key[0] === '_' && 0 === \strpos($value, 'field_');
	}

	/** The definition behind a reference; cloned fields are stored as "field_clone_field_original". */
	private static function acf_field(string $ref): ?array {
		if (!\function_exists('acf_get_field')) {
			return null;
		}
		$f = \acf_get_field($ref);
		if (!$f && ($at = \strrpos($ref, 'field_')) > 0) {
			$f = \acf_get_field(\substr($ref, $at));
		}
		return \is_array($f) ? $f : null;
	}

	private static function has_object($v): bool {
		if (\is_array($v)) {
			foreach ($v as $x) {
				if (self::has_object($x)) {
					return true;
				}
			}
			return false;
		}
		return \is_object($v);
	}

	private static function has_id($v): bool {
		if (\is_array($v)) {
			foreach ($v as $x) {
				if (self::has_id($x)) {
					return true;
				}
			}
			return false;
		}
		return \is_scalar($v) && \ctype_digit((string) $v) && (int) $v > 0 && \get_post((int) $v) !== null;
	}

	/* ================================================================== */
	/* Compare (target)                                                    */
	/* ================================================================== */

	public static function hash($v): string {
		return \substr(\hash('sha256', (string) \json_encode($v)), 0, 20);
	}

	/** Never synced, unset and empty all look the same to a visitor. */
	private static function is_empty($v): bool {
		if (\is_array($v)) {
			foreach ($v as $x) {
				if (!self::is_empty($x)) {
					return false;
				}
			}
			return true;
		}
		return $v === null || $v === '' || $v === false || $v === 0;
	}

	/** Only known properties and meta keys that may be synced. */
	public static function accept($fields, string $post_type): array {
		$out = array();
		foreach ((array) $fields as $key => $f) {
			$key = (string) $key;
			$ok  = isset(self::PROPS[$key])
				|| (0 === \strpos($key, self::TERMS) && \is_object_in_taxonomy($post_type, \substr($key, \strlen(self::TERMS))))
				|| ($key !== '' && $key[0] !== '@' && self::syncs($key, $post_type));
			if ($ok && \is_array($f) && isset($f['v'], $f['h']) && \is_array($f['v'])) {
				$out[$key] = array('v' => \array_values($f['v']), 't' => (string) ($f['t'] ?? 'text'), 'x' => (string) ($f['x'] ?? ''), 'i' => !empty($f['i']), 'l' => (string) ($f['l'] ?? $key), 'h' => (string) $f['h']);
			}
		}
		return $out;
	}

	/**
	 * What a sync would change on an existing post.
	 *
	 * @param array $fields from accept()
	 * @return array {
	 *   write:  [key]     fields to write or delete
	 *   diff:   [{key,label,change: added|changed|removed, edited: bool, from}]  what the user must confirm
	 *   kept:   [label]   fields only the target has; they stay
	 *   state:  hash of the values the comparison is based on
	 * }
	 */
	public function compare(int $post_id, array $fields): array {
		$here   = self::read($post_id);
		$synced = (array) (\get_post_meta($post_id, self::META_SYNCED, true) ?: array());
		$write = $diff = $kept = $raw = array();
		foreach ($fields + \array_diff_key($synced, $fields) as $key => $f) {
			$key  = (string) $key;
			$mine = $here[$key] ?? null;
			$last = $synced[$key] ?? null;
			$sent = isset($fields[$key]);
			if (!$sent && ($mine === null || $key[0] === '@')) {
				continue; // gone on both sites, or a property the source does not have
			}
			$raw[$key] = $mine ? self::hash($mine['v']) : '';
			if ($sent && $last && $last[0] === $f['h'] && $last[1] === $raw[$key]) {
				continue;
			}
			$type = $sent ? $f : ($mine + array('x' => ''));
			$old  = $mine ? $this->transformer->field($mine['v'], array('keep' => true) + $type, 'neutralise')->values : array();
			$new  = $sent ? $f['v'] : array();
			if (self::hash($old) === self::hash($new) || (self::is_empty($old) && self::is_empty($new))) {
				continue;
			}
			$write[] = $key;
			if ($type['t'] === 'ref' && (isset($fields[\substr($key, 1)]) || isset($synced[\substr($key, 1)]))) {
				continue; // belongs to the field it describes
			}
			$diff[] = array(
				'key'    => $key,
				'label'  => $type['l'],
				'change' => self::is_empty($old) ? 'added' : (self::is_empty($new) ? 'removed' : 'changed'),
				'edited' => $last !== null && $last[1] !== $raw[$key],
				'from'   => $this->show($old, $key),
			);
		}
		foreach ($here as $key => $f) {
			if (((string) $key)[0] !== '@' && $f['t'] !== 'ref' && !isset($fields[$key]) && !isset($synced[$key]) && !self::is_empty($f['v'])) {
				$kept[] = $f['l'];
			}
		}
		\ksort($raw);
		return array('write' => $write, 'diff' => $diff, 'kept' => $kept, 'state' => self::hash($raw));
	}

	/** Problems this site will have with the fields: users or field groups it does not know. */
	public function warnings(array $fields): array {
		$users = array();
		$groups = 0;
		foreach ($fields as $f) {
			if ($f['t'] === 'user') {
				\array_walk_recursive($f['v'], function ($v) use (&$users) {
					$login = \is_string($v) && 0 === \strpos($v, Transformer::T_USER) ? \rawurldecode(\substr($v, \strlen(Transformer::T_USER))) : '';
					if ($login !== '' && $this->site->user_id($login) === null) {
						$users[$login] = true;
					}
				});
			} elseif ($f['t'] === 'ref' && !self::acf_field((string) ($f['v'][0] ?? ''))) {
				$groups++;
			}
		}
		$out = array();
		if ($users) {
			$out[] = array('code' => 'field_user_missing', 'message' => 'These users do not exist on the target and are left out of user fields: ' . \implode(', ', \array_keys($users)) . '.');
		}
		if ($groups) {
			$out[] = array('code' => 'acf_fields_missing', 'message' => "The target does not know the ACF definition of {$groups} field(s). The values are saved, but deploy the field group too, or they will not show in the editor.");
		}
		return $out;
	}

	/* ================================================================== */
	/* Write (target)                                                      */
	/* ================================================================== */

	/**
	 * Turn neutral values into local ones.
	 *
	 * @param string[] $keys fields to resolve
	 * @return array {values: key => [values], result: Transform_Result}
	 */
	public function resolve(array $fields, array $keys, array $terms_catalog): array {
		$all = new Transform_Result();
		$values = array();
		foreach ($keys as $key) {
			if (!isset($fields[$key])) {
				continue; // to be deleted
			}
			if ($key === '@parent') {
				$uuid = \substr((string) $fields[$key]['v'][0], \strlen(Transformer::T_POST));
				$id   = $uuid !== '' ? $this->site->post_id_by_uuid($uuid) : 0;
				if ($id !== null) {
					$values[$key] = array($id);
				}
				continue;
			}
			$r = $this->transformer->field($fields[$key]['v'], $fields[$key], 'resolve', $terms_catalog);
			$all->merge($r);
			$all->content .= "\n" . \json_encode($r->values, JSON_UNESCAPED_SLASHES);
			$values[$key] = $r->values;
		}
		return array('values' => $values, 'result' => $all);
	}

	/** wp_insert_post() arguments for the properties among the resolved values. */
	public static function postarr(array $values): array {
		$map = array('@title' => 'post_title', '@slug' => 'post_name', '@excerpt' => 'post_excerpt', '@parent' => 'post_parent', '@menu_order' => 'menu_order', '@comments' => 'comment_status', '@password' => 'post_password');
		$out = array();
		foreach ($map as $key => $col) {
			if (isset($values[$key]) && ($key !== '@slug' || $values[$key][0] !== '')) {
				$out[$col] = $values[$key][0];
			}
		}
		$date = (string) ($values['@date'][0] ?? '');
		if (\preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $date)) {
			$out['post_date_gmt'] = $date;
			$out['post_date']     = \get_date_from_gmt($date);
			$out['edit_date']     = true; // otherwise WordPress ignores the date of a draft
		}
		return $out;
	}

	/**
	 * Everything wp_insert_post() does not take. $keys without a value are deleted.
	 */
	public function write(int $post_id, array $keys, array $values): void {
		foreach ($keys as $key) {
			$new = $values[$key] ?? null;
			if ($key === '@thumbnail') {
				empty($new[0]) ? \delete_post_thumbnail($post_id) : \set_post_thumbnail($post_id, (int) $new[0]);
			} elseif ($key === '@template') {
				empty($new[0]) ? \delete_post_meta($post_id, '_wp_page_template') : \update_post_meta($post_id, '_wp_page_template', \wp_slash((string) $new[0]));
			} elseif (0 === \strpos($key, self::TERMS)) {
				\wp_set_object_terms($post_id, \array_map('intval', (array) ($new[0] ?? array())), \substr($key, \strlen(self::TERMS)), false);
			} elseif ($key[0] !== '@') {
				$slashed = \wp_slash($key);
				if ($new !== null && \count($new) === 1 && \count(\get_post_meta($post_id, $key)) <= 1) {
					\update_post_meta($post_id, $slashed, \wp_slash($new[0]));
					continue;
				}
				\delete_post_meta($post_id, $slashed);
				foreach ((array) $new as $v) {
					\add_post_meta($post_id, $slashed, \wp_slash($v));
				}
			}
		}
	}

	/** Remember what was synced, so later edits on either site can be told apart. */
	public static function stamp(int $post_id, array $fields, array $unwritten = array()): void {
		\clean_post_cache($post_id);
		$here = self::read($post_id);
		$out  = array();
		foreach (\array_diff_key($fields, \array_flip($unwritten)) as $key => $f) {
			$out[$key] = array($f['h'], isset($here[$key]) ? self::hash($here[$key]['v']) : '');
		}
		\update_post_meta($post_id, self::META_SYNCED, \wp_slash($out));
	}

	/* ================================================================== */
	/* Show                                                                */
	/* ================================================================== */

	/** Neutral values as text, with names instead of tokens. */
	public function show(array $values, string $key = ''): string {
		if (self::is_empty($values)) {
			return '';
		}
		if ($key === '@password') {
			return '••••••';
		}
		$parts = array();
		foreach ($values as $v) {
			if (\is_array($v) && \count(\array_filter($v, 'is_array')) === 0 && \array_values($v) === $v) {
				$parts[] = \implode(', ', $v);
			} else {
				$parts[] = \is_array($v) ? (string) \json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $v;
			}
		}
		$text = (string) \preg_replace_callback('#awx-(media|post|user|term|site)://([^\s"\'<>\\\\)\],?\#]*)#', function ($m) {
			$uuid = \explode('/', $m[2])[0];
			switch ($m[1]) {
				case 'media':
					$id = $this->site->media_id_by_uuid($uuid);
					$file = $id !== null ? (string) \get_post_meta($id, '_wp_attached_file', true) : '';
					return $file !== '' ? \basename($file) : 'file ' . \substr($uuid, 0, 8);
				case 'post':
					$id = $this->site->post_id_by_uuid($uuid);
					return $id !== null ? '"' . \get_post($id)->post_title . '"' : 'post ' . \substr($uuid, 0, 8);
				case 'term':
					list($tax, $slug) = \explode('/', $m[2], 2) + array('', '');
					$t = \get_term_by('slug', $slug, $tax);
					return $t instanceof \WP_Term ? $t->name : $slug;
				case 'user':
					return \rawurldecode($m[2]);
				default:
					return '/' . $m[2];
			}
		}, \implode(' | ', $parts));
		return \mb_substr($text, 0, self::SHOW_MAX);
	}
}
