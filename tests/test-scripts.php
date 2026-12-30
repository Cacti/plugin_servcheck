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
 * Runs a script of the plugin in its own process, as Cacti does, inside a new
 * Cacti tree that is removed afterwards. The bootstrap stubs stand in for
 * Cacti; $stubs replaces some of them. The script and $stubs can call
 * servcheck_test_report() with values the test wants to see.
 *
 * @param string                $script    The script, e.g. 'servcheck_process.php'.
 * @param array                 $arguments Its arguments.
 * @param string                $stubs     PHP code that runs before the bootstrap.
 * @param array<string, string> $files     More files, path in the tree => content.
 *
 * @return array{pid: int, status: int, output: string, report: array}
 */
function servcheck_test_script(string $script, array $arguments, string $stubs, array $files = []): array {
	$plugin = dirname(__DIR__);
	$root   = sys_get_temp_dir() . '/srvck' . bin2hex(random_bytes(6));
	$target = '/plugins/servcheck/';

	$files += [
		'/lib/poller.php'                    => "<?php\n",
		'/report'                            => '',
		$target . $script                    => file_get_contents($plugin . '/' . $script),
		$target . 'includes/arrays.php'      => file_get_contents($plugin . '/includes/arrays.php'),
		$target . 'includes/functions.php'   => file_get_contents($plugin . '/includes/functions.php'),
		'/include/cli_check.php'             => "<?php\ndefine('CACTI_VERSION', '1.2.32');\n" . <<<'PHP'
			function servcheck_test_report(...$values) {
				file_put_contents(dirname(__DIR__) . '/report', json_encode($values) . "\n", FILE_APPEND);
			}
			PHP . "\n" . $stubs . "\nrequire " . var_export($plugin . '/tests/bootstrap-unit.php', true) . ";\n\$config['base_path'] = dirname(__DIR__);\n\$config['poller_id'] = 1;\n",
	];

	foreach ($files as $path => $content) {
		if (!is_dir(dirname($root . $path))) {
			mkdir(dirname($root . $path), 0700, true);
		}

		file_put_contents($root . $path, $content);
		chmod($root . $path, 0700);
	}

	$process = proc_open([PHP_BINARY, '-d', 'display_errors=1', $root . $target . $script, ...$arguments], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$pid     = proc_get_status($process)['pid'];
	$output  = stream_get_contents($pipes[1]);
	$status  = proc_close($process);
	$report  = array_map(static fn ($line) => json_decode($line, true), file($root . '/report', FILE_IGNORE_NEW_LINES));

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}

	rmdir($root);

	return ['pid' => $pid, 'status' => $status, 'output' => $output, 'report' => $report];
}
