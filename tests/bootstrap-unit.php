<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Test bootstrap.
 *
 * servcheck's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default.
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 *
 * Guarding every declaration with function_exists() keeps this file usable
 * if a future integration suite loads real Cacti first.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version     = trim((string) file_get_contents($version));
$expected_version  = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * servcheck's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

/*
 * plugin_servcheck_upgrade() include_once()s $config['library_path'] . '/poller.php'
 * before registering the replicate_out hook. Point library_path at a throwaway stub
 * holding an empty poller.php so every test that reaches that path stays hermetic
 * instead of loading Cacti's real poller (and its redeclarations).
 */
$stub_library_path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'servcheck-test-lib-stub';

if (!is_dir($stub_library_path)) {
	mkdir($stub_library_path, 0777, true);
}

file_put_contents($stub_library_path . '/poller.php', "<?php\n");

$GLOBALS['config']['library_path'] = $stub_library_path;

$GLOBALS['__test_db_calls'] = array();

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array());
		return true;
	}
}

// A test may set $GLOBALS['__test_db_execute_prepared_handler'] to a callable
// taking ($sql, $params) that returns the result; otherwise the statement
// succeeds, and an INSERT IGNORE into settings_user stores the setting unless
// it already exists, as MySQL would.
if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params, 'db_conn' => $db_conn);

		if (isset($GLOBALS['__test_db_execute_prepared_handler'])) {
			return ($GLOBALS['__test_db_execute_prepared_handler'])($sql, $params);
		}

		if (str_contains($sql, 'INSERT IGNORE INTO settings_user')) {
			$GLOBALS['__test_user_settings'][$params[0]] ??= $params[1];
		}

		return true;
	}
}

// A test may set $GLOBALS['__test_db_fetch_assoc_handler'] to a callable taking
// ($sql, $params) to hand rows to the code under test; otherwise no rows.
if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql, $log = true, $db_conn = false) {
		return isset($GLOBALS['__test_db_fetch_assoc_handler']) ? ($GLOBALS['__test_db_fetch_assoc_handler'])($sql, array()) : array();
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return isset($GLOBALS['__test_db_fetch_assoc_handler']) ? ($GLOBALS['__test_db_fetch_assoc_handler'])($sql, $params, $db_conn) : array();
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql, $log = true, $db_conn = false) {
		return array();
	}
}

$GLOBALS['__test_db_fetch_row_prepared_return'] = array();

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
		return $GLOBALS['__test_db_fetch_row_prepared_return'];
	}
}

$GLOBALS['__test_db_fetch_cell_return'] = '';

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
		return $GLOBALS['__test_db_fetch_cell_return'];
	}
}

$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_cell_prepared', 'sql' => $sql, 'params' => $params, 'db_conn' => $db_conn);

		return $GLOBALS['__test_db_fetch_cell_prepared_return'];
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

$GLOBALS['__test_db_column_exists'] = false;

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		return $GLOBALS['__test_db_column_exists'] ?? false;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'plugin' => $plugin, 'table' => $table, 'data' => $data);
		return true;
	}
}

$GLOBALS['__test_registered_hooks']  = array();
$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $enabled = 1) {
		$GLOBALS['__test_registered_hooks'][] = array(
			'plugin'   => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
			'enabled'  => $enabled,
		);
		return true;
	}
}

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $description, $enabled = 1) {
		$GLOBALS['__test_registered_realms'][] = array(
			'plugin'      => $plugin,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);
		return true;
	}
}

$GLOBALS['__test_current_page'] = '';

if (!function_exists('get_current_page')) {
	function get_current_page() {
		return $GLOBALS['__test_current_page'];
	}
}

if (!function_exists('test_set_current_page')) {
	function test_set_current_page($page) {
		$GLOBALS['__test_current_page'] = $page;
	}
}

if (!function_exists('cacti_version_compare')) {
	function cacti_version_compare($a, $b, $operator) {
		return version_compare((string) $a, (string) $b, $operator);
	}
}

$GLOBALS['__test_db_table_exists'] = false;

if (!function_exists('db_table_exists')) {
	function db_table_exists($table) {
		return $GLOBALS['__test_db_table_exists'] ?? false;
	}
}

$GLOBALS['__test_db_update_table'] = true;

if (!function_exists('db_update_table')) {
	function db_update_table($table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_update_table', 'table' => $table, 'data' => $data);
		return $GLOBALS['__test_db_update_table'] ?? true;
	}
}

if (!function_exists('db_add_column')) {
	function db_add_column($table, $column) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_add_column', 'table' => $table, 'column' => $column);
		return true;
	}
}

if (!function_exists('db_remove_column')) {
	function db_remove_column($table, $column) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_remove_column', 'table' => $table, 'column' => $column);
		return true;
	}
}

if (!function_exists('db_fetch_insert_id')) {
	// a test may queue the ids of its inserts in $GLOBALS['__test_insert_ids']
	function db_fetch_insert_id() {
		return isset($GLOBALS['__test_insert_ids']) ? array_shift($GLOBALS['__test_insert_ids']) : 1;
	}
}

if (!function_exists('get_selected_theme')) {
	function get_selected_theme() {
		return 'classic';
	}
}

if (!function_exists('exec_background')) {
	function exec_background($command, $args = '') {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'exec_background', 'command' => $command, 'args' => $args);
		return true;
	}
}

if (!function_exists('replicate_out_table')) {
	function replicate_out_table($rcnn_id, &$data, $table, $remote_poller_id, $truncate = true, $exclude = false, $level = 0) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'replicate_out_table', 'table' => $table, 'data' => $data, 'truncate' => $truncate);

		return true;
	}
}

$GLOBALS['__test_config_options'] = array();

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return $GLOBALS['__test_config_options'][$name] ?? '';
	}
}

// Cacti 1.2.x (csrf-magic) and later both provide csrf_check(); a test sets
// $GLOBALS['__test_csrf_valid'] to make a POST pass validation.
if (!function_exists('csrf_check')) {
	function csrf_check($fatal = true) {
		return $GLOBALS['__test_csrf_valid'] ?? false;
	}
}

if (!function_exists('get_order_string')) {
	function get_order_string() {
		return 'ORDER BY `name` ASC';
	}
}

$GLOBALS['__test_user_settings'] = array();

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = false, $force = false, $user = 0) {
		return array_key_exists($name, $GLOBALS['__test_user_settings'])
			? $GLOBALS['__test_user_settings'][$name]
			: $default;
	}
}

if (!function_exists('get_md5_include_js')) {
	function get_md5_include_js($path, $async = false) {
		return "<script type='text/javascript' src='" . $path . "'></script>";
	}
}

if (!function_exists('get_md5_include_css')) {
	function get_md5_include_css($path) {
		return "<link href='" . $path . "' type='text/css' rel='stylesheet'>";
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['__test_config_options'][$name] = $value;
	}
}

if (!function_exists('set_request_var')) {
	function set_request_var($name, $value) {
		$_REQUEST[$name] = $value;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	function __($text, ...$args) {
		return $text;
	}
}

// Variadic like Cacti's own __esc(): sprintf arguments, then the text domain.
if (!function_exists('__esc')) {
	function __esc($text, ...$args) {
		return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__n')) {
	function __n($singular, $plural, $number, $domain = '') {
		return $number == 1 ? $singular : $plural;
	}
}

if (!function_exists('__esc_n')) {
	function __esc_n($singular, $plural, $number, $domain = '') {
		return htmlspecialchars($number == 1 ? $singular : $plural, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('input_validate_input_number')) {
	function input_validate_input_number($value) {
	}
}

if (!function_exists('clean_up_lines')) {
	function clean_up_lines($text) {
		return preg_replace('/\s*[\r\n]+\s*/', ' ', $text);
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	// a test may set $GLOBALS['__test_user_realms'] (user id => realm ids) to
	// decide another user's realms; the session user holds every realm
	function is_realm_allowed($realm, $check_user = false) {
		if ($check_user !== false && isset($GLOBALS['__test_user_realms'])) {
			return in_array((int) $realm, $GLOBALS['__test_user_realms'][(int) $check_user] ?? [], true);
		}

		return true;
	}
}

if (!function_exists('raise_message')) {
	function raise_message($id, $text = '', $level = 0) {
	}
}

// The request-variable stubs read $_REQUEST so a test can set a request variable;
// with nothing set they return '' as before.
if (!function_exists('get_request_var')) {
	function get_request_var($name) {
		return $_REQUEST[$name] ?? '';
	}
}

if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name) {
		return $_REQUEST[$name] ?? '';
	}
}

if (!function_exists('get_filter_request_var')) {
	function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = array()) {
		return $_REQUEST[$name] ?? '';
	}
}

if (!defined('FILTER_VALIDATE_IS_NUMERIC_LIST')) {
	define('FILTER_VALIDATE_IS_NUMERIC_LIST', 100001);
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($_REQUEST[$name]);
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value, $user = -1) {
		$GLOBALS['__test_user_settings'][$name] = $value;
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0, $baseu = 1024) {
		return number_format((float) $number, (int) $decimals);
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('html_start_box')) {
	function html_start_box($title = '', $width = '100%', $div = '', $cell_padding = 3, $align = 'center', $add_text = '') {
	}
}

if (!function_exists('html_end_box')) {
	function html_end_box($trailing_br = true, $resizable = false) {
	}
}

if (!function_exists('top_header')) {
	function top_header() {
	}
}

if (!function_exists('bottom_footer')) {
	function bottom_footer() {
	}
}

if (!function_exists('form_start')) {
	function form_start($action, $id = '', $enctype = false) {
	}
}

if (!function_exists('form_end')) {
	function form_end($render_magic = true) {
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return false;
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!function_exists('servcheck_test_read_source')) {
	function servcheck_test_read_source($relative_file) {
		$path = realpath(__DIR__ . '/../' . $relative_file);
		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

/**
 * Load a plugin source file at global scope.
 *
 * Some plugin files define data as file-scope variables that the rest of
 * the plugin reads as globals, and they read $config while doing so.
 * Requiring them from inside a method would make both halves of that
 * method-local, so the require happens here and any variable the file
 * introduced is published to $GLOBALS.
 *
 * @param string $path Absolute path to the file.
 *
 * @return void
 */
function servcheck_test_load($path) {
	global $config;

	$__before = get_defined_vars();

	require_once $path;

	foreach (get_defined_vars() as $__name => $__value) {
		if (!array_key_exists($__name, $__before) && strncmp($__name, '__', 2) !== 0) {
			$GLOBALS[$__name] = $__value;
		}
	}
}
