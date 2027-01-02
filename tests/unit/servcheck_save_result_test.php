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

/*
 * What servcheck_process.php stores for a check, and that it sends the mail
 * and starts the command only after that. The script runs in its own process
 * with one check that fails.
 */

require_once __DIR__ . '/../test-scripts.php';

beforeEach(function () {
	// runs the check once; $failed is the start of an SQL statement that fails
	$this->run = static fn (string $data, string $error, string $failed = 'none'): array => servcheck_test_script('servcheck_process.php', ['--id=7', '--force'], '$failed = ' . var_export($failed, true) . ";\n" . <<<'PHP'
		function db_execute_prepared($sql, $params = []) {
			preg_match('/^(INSERT INTO|UPDATE) \w+/', trim($sql), $match);

			if ($match) {
				preg_match_all('/(\w+) = \?/', $sql, $columns);
				servcheck_test_report($match[0], $match[1] == 'UPDATE' ? array_intersect_key(array_combine($columns[1], $params), ['triggered' => 0, 'last_error' => 0, 'last_returned_data' => 0]) : [strlen($params[5]), end($params)]);
			}

			return !str_starts_with(trim($sql), $GLOBALS['failed']);
		}

		function db_fetch_assoc_prepared($sql) {
			return [[
				'id' => 7, 'name' => 'check', 'type' => 'web_http', 'poller_id' => 1, 'attempt' => 1, 'downtrigger' => 1, 'certexpirenotify' => '', 'duration_trigger' => 0, 'hostname' => 'server.example',
				'path' => '/', 'stats_ok' => 0, 'stats_bad' => 0, 'failures' => 0, 'triggered' => 0, 'triggered_duration' => 0, 'notify' => 'on', 'notify_accounts' => '', 'notify_list' => 0,
				'notify_extra' => 'admin@example.org', 'notify_format' => 'html', 'notes' => '', 'run_script' => 'on', 'external_id' => '', 'next_run' => 0,
			]];
		}

		function db_fetch_cell_prepared($sql) {
			return 1;
		}

		function read_config_option($name) {
			return ['poller_interval' => 300, 'servcheck_enable_scripts' => 'on', 'servcheck_change_command' => dirname(__DIR__) . '/command.sh'][$name] ?? '';
		}

		function api_plugin_is_enabled() {
			return false;
		}

		function api_plugin_installed() {
			return false;
		}

		function unregister_process() {
		}

		function date_time_format() {
			return 'Y-m-d H:i:s';
		}

		function mailer() {
			servcheck_test_report('mail');
		}

		function cacti_log($message) {
			if (str_contains($message, 'ERROR')) {
				servcheck_test_report('error');
			}
		}
		PHP, [
		'/command.sh'                                => "#!/bin/sh\necho '[\"command\"]' >> \"\${0%/*}/report\"\n",
		'/plugins/servcheck/includes/test_curl.php'  => '<?php function curl_try() { return ' . var_export(['result' => 'error', 'curl' => false, 'error' => $error, 'result_search' => 'not tested', 'data' => $data, 'start' => microtime(true)], true) . '; }',
	]);
});

it('saves the result and the state before the mail and the command', function () {
	$run = ($this->run)('body', 'reason');

	expect($run['output'])->toBe('')
		->and($run['report'])->toBe([
			['UPDATE plugin_servcheck_test', ['triggered' => 1, 'last_returned_data' => 'body', 'last_error' => 'reason']],
			['INSERT INTO plugin_servcheck_log', [6, 4]],
			['mail'],
			['command'],
		]);
});

it('sends no mail and starts no command when the state was not saved', function () {
	expect(array_column(($this->run)('body', 'reason', 'UPDATE plugin_servcheck_test')['report'], 0))->toBe(['UPDATE plugin_servcheck_test', 'error']);
});

it('stores what fits in the columns and the full size', function () {
	$run = ($this->run)(str_repeat('é', 40000), str_repeat('é', 300));

	expect($run['report'][1][1])->toBe([512, 80000])
		->and($run['report'][0][1]['last_returned_data'])->toBe(str_repeat('é', 32767))
		->and($run['report'][0][1]['last_error'])->toBe(str_repeat('é', 256));
});
