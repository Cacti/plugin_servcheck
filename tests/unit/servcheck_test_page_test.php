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
