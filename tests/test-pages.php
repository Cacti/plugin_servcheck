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

/**
 * Runs a page of the plugin in its own process, as the web server does. The
 * bootstrap stubs stand in for Cacti; $stubs replaces some of them. The page
 * runs in an empty Cacti tree whose include/auth.php loads the stubs.
 *
 * @param string $page    The page, e.g. 'servcheck_test.php'.
 * @param array  $request The submitted form.
 * @param string $stubs   PHP code that runs before the bootstrap. It can add
 *                        to $GLOBALS['report'].
 *
 * @return array{output: string, report: array} What the page printed, and its report.
 */
function servcheck_test_page(string $page, array $request, string $stubs = ''): array {
	$plugin = dirname(__DIR__);
	$root   = sys_get_temp_dir() . '/srvck' . bin2hex(random_bytes(6));

	mkdir($root . '/include', 0700, true);
	mkdir($root . '/plugins/servcheck', 0700, true);

	file_put_contents($root . '/include/auth.php', "<?php\n" . $stubs . "\n" . <<<'PHP'
		function set_default_action($default = '') {
			$_REQUEST['action'] ??= $default;
		}
		PHP . "\nrequire " . var_export($plugin . '/tests/bootstrap-unit.php', true) . ";\n\$GLOBALS['__test_csrf_valid'] = true;\n");

	$code = <<<'PHP'
		[, $page, $request, $report_file] = $argv;
		$GLOBALS['report'] = [];
		register_shutdown_function(static fn () => file_put_contents($report_file, json_encode($GLOBALS['report'])));
		$_REQUEST = $_POST = json_decode($request, true);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['PHP_SELF'] = basename($page);
		$_SESSION = [];
		require $page;
		PHP;

	$process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-r', $code, '--', $plugin . '/' . $page, json_encode($request), $root . '/report.json'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root . '/plugins/servcheck');
	$output  = stream_get_contents($pipes[1]);
	proc_close($process);

	$report = json_decode((string) file_get_contents($root . '/report.json'), true);

	unlink($root . '/report.json');
	unlink($root . '/include/auth.php');
	rmdir($root . '/include');
	rmdir($root . '/plugins/servcheck');
	rmdir($root . '/plugins');
	rmdir($root);

	return ['output' => $output, 'report' => $report];
}
