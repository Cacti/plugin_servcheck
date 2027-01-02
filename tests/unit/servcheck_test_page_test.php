<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../test-pages.php';

it('saves the certificate options only for test types that use TLS', function (string $type, string $saved) {
	$page = servcheck_test_page('servcheck_test.php', [
		'action' => 'save', 'save_component' => '1', 'id' => '0', 'type' => $type, 'name' => 'check', 'hostname' => 'server.example', 'path' => '/', 'checkcert' => 'on', 'certexpirenotify' => 'on'
	], <<<'PHP'
		function sql_save($array, $table) {
			$GLOBALS['report'][] = [$table, $array['checkcert'], $array['certexpirenotify']];

			return 1;
		}

		function api_plugin_installed($plugin) {
			return false;
		}
		PHP);

	expect($page)->toBe(['output' => '', 'report' => [['plugin_servcheck_test', $saved, $saved]]]);
})->with([
	['web_https', 'on'],
	['rest_basic', 'on'],
	['web_http', ''],
	['mail_smtp', ''],
]);

it('opens a stored test with its own checkbox values, and a new test with the defaults', function (array $request, array $row, string $checked) {
	$page = servcheck_test_page('servcheck_test.php', ['action' => 'edit'] + $request, '$row = ' . var_export($row, true) . ";\n" . <<<'PHP'
		$GLOBALS['stored_row'] = $row;

		function db_fetch_row_prepared($sql, $params = []) {
			return $GLOBALS['stored_row'];
		}

		function api_plugin_installed($plugin) {
			return false;
		}

		function form_hidden_box($name, $value, $default) {
		}

		function form_save_button($url) {
		}

		function plugin_servcheck_csp_nonce() {
			return '';
		}

		function isempty_request_var($name) {
			return empty($_REQUEST[$name]);
		}

		function inject_form_variables(&$fields, $data) {
			foreach ($fields as $name => $field) {
				foreach (['value', 'form_id'] as $key) {
					if (isset($field[$key])) {
						$fields[$name][$key] = preg_replace_callback('/\|arg1:([a-z_]+)\|/', static fn ($match) => (string) ($data[$match[1]] ?? ''), $field[$key]);
					}
				}
			}

			return $fields;
		}

		// form_checkbox() of Cacti 1.2.x uses the default for an empty value unless the field has a form_id
		function draw_edit_form($form) {
			foreach ($form['fields'] as $name => $field) {
				if ($field['method'] == 'checkbox' && $field['default'] == 'on') {
					$GLOBALS['report'][$name] = empty($field['form_id']) && empty($field['value']) ? $field['default'] : $field['value'];
				}
			}
		}
		PHP);

	expect($page['output'])->not->toContain('Fatal error')->toContain('function setTest()');
	expect($page['report'])->toBe(['enabled' => $checked, 'run_script' => $checked, 'checkcert' => $checked, 'notify' => $checked]);
})->with([
	'stored off' => [['id' => '7'], ['id' => '7', 'name' => 'check', 'type' => 'web_https', 'enabled' => '', 'run_script' => '', 'checkcert' => '', 'notify' => ''], ''],
	'stored on'  => [['id' => '7'], ['id' => '7', 'name' => 'check', 'type' => 'web_https', 'enabled' => 'on', 'run_script' => 'on', 'checkcert' => 'on', 'notify' => 'on'], 'on'],
	'new'        => [[], [], 'on'],
]);
