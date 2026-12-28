<?php
/** Just enough WP-CLI to call command methods from a test: output is collected, error() throws. */
namespace {
	class WP_CLI_Command {}
	class WP_CLI {
		public static $out = array();
		public static function add_command() {}
		public static function line($s = '') { self::$out[] = $s; }
		public static function warning($s) { self::$out[] = 'Warning: ' . $s; }
		public static function success($s) { self::$out[] = 'Success: ' . $s; }
		public static function error($s) { self::$out[] = 'Error: ' . $s; throw new \RuntimeException($s); }
	}
}
namespace WP_CLI\Utils {
	function make_progress_bar($label, $total) { return new class { public function tick($n = 1) {} public function finish() {} }; }
	function format_items($format, $items, $fields) { foreach ($items as $i) { \WP_CLI::line(\implode(' | ', \array_intersect_key($i, \array_flip($fields)))); } }
}
namespace aw2\abilities {
	function awx_execute_ability($name, $input) { $a = \aw2\sync\abilities\Sync_Abilities::abilities()[$name]; return (new $a['operation']())->execute($input); }
}
