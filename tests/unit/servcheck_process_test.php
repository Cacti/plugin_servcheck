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
 * Runs the real servcheck_process.php in its own process, inside a small
 * Cacti tree whose include/cli_check.php keeps one test and its log in a
 * JSON file. Each run takes the result of the check from the test, so the
 * tests cover what the script stores and which mails it sends.
 *
 * Like MariaDB in the SQL mode Cacti sets, the stand-in database stores a
 * value that is not in Y-m-d H:i:s format in a TIMESTAMP column as
 * 0000-00-00 00:00:00.
 */

const SERVCHECK_TEST_NO_DATE = '0000-00-00 00:00:00';

beforeEach(function () {
	$plugin     = realpath(__DIR__ . '/../..');
	$this->root = sys_get_temp_dir() . '/srvck' . bin2hex(random_bytes(6));
	$target     = $this->root . '/plugins/servcheck';

	mkdir($target . '/includes', 0700, true);
	mkdir($this->root . '/include');
	mkdir($this->root . '/lib');

	copy($plugin . '/servcheck_process.php', $target . '/servcheck_process.php');
	copy($plugin . '/includes/functions.php', $target . '/includes/functions.php');
	copy($plugin . '/includes/arrays.php', $target . '/includes/arrays.php');

	file_put_contents($this->root . '/lib/poller.php', "<?php\n");

	file_put_contents($target . '/includes/test_curl.php', <<<'PHP'
		<?php
		function curl_try($test) {
			return $GLOBALS['state']['result'] + ['result' => 'ok', 'curl' => false, 'error' => '', 'result_search' => 'not tested', 'data' => 'x', 'start' => microtime(true) - $GLOBALS['state']['duration']];
		}
		PHP);

	file_put_contents($this->root . '/include/cli_check.php', "<?php\n\$plugin = " . var_export($plugin, true) . ";\n" . <<<'PHP'
		define('CACTI_VERSION', '1.2.32');

		$state = json_decode(file_get_contents(__DIR__ . '/state.json'), true);

		register_shutdown_function(static function () {
			file_put_contents(__DIR__ . '/state.json', json_encode($GLOBALS['state']));
		});

		function servcheck_test_stored(array $columns, array $values): array {
			$row = array_combine($columns, $values);

			foreach (['last_check', 'last_exp_notify', 'cert_expire'] as $column) {
				if (isset($row[$column]) && !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row[$column])) {
					$row[$column] = '0000-00-00 00:00:00';
				}
			}

			return $row;
		}

		function db_execute_prepared($sql, $params = []) {
			if (preg_match('/INSERT INTO plugin_servcheck_log\s*\((.*?)\)/s', $sql, $match)) {
				$GLOBALS['state']['log'][] = servcheck_test_stored(preg_split('/\s*,\s*/', $match[1]), $params);
			} elseif (preg_match('/UPDATE plugin_servcheck_test\s+SET (.*?)\s+WHERE id = \?/s', $sql, $match)) {
				preg_match_all('/(\w+) = \?/', $match[1], $columns);
				array_pop($params);
				$GLOBALS['state']['test'] = servcheck_test_stored($columns[1], $params) + $GLOBALS['state']['test'];
			}

			return true;
		}

		function db_fetch_row_prepared($sql, $params = []) {
			return end($GLOBALS['state']['log']) ?: [];
		}

		function db_fetch_assoc_prepared($sql, $params = []) {
			return str_contains($sql, 'FROM plugin_servcheck_test') ? [$GLOBALS['state']['test'] + ['next_run' => 0]] : array_reverse($GLOBALS['state']['log']);
		}

		function db_fetch_cell_prepared($sql, $params = []) {
			$stored = $GLOBALS['state']['test']['last_exp_notify'];

			if (preg_match('/DATE_ADD\(last_exp_notify, INTERVAL (\d+) DAY/', $sql, $match)) {
				return $stored == '0000-00-00 00:00:00' ? null : strtotime($stored) + $match[1] * 86400;
			}

			if (str_contains($sql, 'SELECT last_exp_notify')) {
				return $stored;
			}

			return str_contains($sql, 'FROM plugin_servcheck_log') ? count($GLOBALS['state']['log']) : 1;
		}

		function read_config_option($name) {
			return $GLOBALS['state']['options'][$name] ?? '';
		}

		function date_time_format() {
			return $GLOBALS['state']['format'];
		}

		function mailer($from, $to, $cc, $bcc, $reply_to, $subject, $body) {
			$GLOBALS['state']['mails'][] = ['subject' => $subject, 'body' => $body];
		}

		function api_plugin_is_enabled($plugin) {
			return false;
		}

		function api_plugin_installed($plugin) {
			return false;
		}

		function unregister_process() {
		}

		require $plugin . '/tests/bootstrap-unit.php';

		$config['base_path'] = dirname(__DIR__);
		$config['poller_id'] = 1;
		PHP);

	$this->start = function (array $test, array $options = [], string $format = 'Y-m-d H:i:s'): void {
		file_put_contents($this->root . '/include/state.json', json_encode([
			'test' => $test + [
				'id'                 => 1, 'name' => 'check', 'type' => 'web_https', 'poller_id' => 1, 'attempt' => 1, 'downtrigger' => 1, 'hostname' => 'server.example', 'path' => '/',
				'certexpirenotify'   => '', 'duration_trigger' => 0, 'duration_count' => 3, 'stats_ok' => 0, 'stats_bad' => 0, 'failures' => 0, 'triggered' => 0,
				'triggered_duration' => 0, 'last_exp_notify' => SERVCHECK_TEST_NO_DATE, 'notify' => 'on', 'notify_accounts' => '', 'notify_list' => 0,
				'notify_extra'       => 'admin@example.org', 'notify_format' => 'html', 'notes' => '', 'run_script' => ''
			],
			'log'     => [], 'mails' => [], 'format' => $format, 'result' => [], 'duration' => 0,
			'options' => $options + ['poller_interval' => 300, 'servcheck_processes' => 1, 'servcheck_certificate_expiry_days' => 30, 'servcheck_certificate_expiry_email_interval' => 10],
		]));
	};

	// runs the script once and returns the state after it
	$this->run = function (array $result = [], float $duration = 0): array {
		$file  = $this->root . '/include/state.json';
		$state = json_decode(file_get_contents($file), true);

		file_put_contents($file, json_encode(['result' => $result, 'duration' => $duration, 'mails' => []] + $state));

		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/plugins/servcheck/servcheck_process.php') . ' --id=1 --force 2>&1', $output, $status);

		expect($status)->toBe(0, implode("\n", $output))
			->and(implode("\n", $output))->toBe('');

		return json_decode(file_get_contents($file), true);
	};
});

afterEach(function () {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}

	rmdir($this->root);
});

describe('certificate dates', function () {
	it('stores the dates and mails once for each interval with any date format', function (string $format) {
		$expires = time() + 20 * 86400 + 3600;

		($this->start)(['certexpirenotify' => 'on'], [], $format);

		$first  = ($this->run)(['cert_valid_to' => $expires]);
		$second = ($this->run)(['cert_valid_to' => $expires]);

		expect(array_column($first['mails'], 'subject'))->toBe(['[Cacti servcheck - check] Certificate will expire in less than 30 days, (days left: 20)'])
			->and($first['mails'][0]['body'])->toContain('20 days (' . date($format, $expires) . ' ')
			->and($second['mails'])->toBe([])
			->and(array_column($second['log'], 'cert_expire'))->toBe([date('Y-m-d H:i:s', $expires), date('Y-m-d H:i:s', $expires)])
			->and(abs(strtotime($second['test']['last_exp_notify']) - time()))->toBeLessThan(60);
	})->with(['Y-m-d H:i:s', 'd-m-Y H:i:s', 'm/d/Y H:i:s', 'd.M.Y H:i:s']);

	it('reads the expiry date that cURL returns', function () {
		$expires = time() + 3 * 86400 + 3600;

		($this->start)(['certexpirenotify' => 'on'], [], 'd-m-Y H:i:s');

		$state = ($this->run)(['options' => ['certinfo' => [['Expire date' => gmdate('M j H:i:s Y', $expires) . ' GMT']]]]);

		expect($state['mails'])->toHaveCount(1)
			->and($state['log'][0]['cert_expire'])->toBe(date('Y-m-d H:i:s', $expires));
	});

	it('sends the expiry mail from the configured number of days on', function (int $days, int $mails) {
		($this->start)(['certexpirenotify' => 'on']);

		expect(($this->run)(['cert_valid_to' => time() + $days * 86400 + 3600])['mails'])->toHaveCount($mails);
	})->with([[30, 1], [31, 0]]);

	it('sends no expiry mail when no certificate was read', function () {
		($this->start)(['certexpirenotify' => 'on']);

		$state = ($this->run)();

		expect($state['mails'])->toBe([])
			->and($state['log'][0]['cert_expire'])->toBe(SERVCHECK_TEST_NO_DATE)
			->and($state['test']['last_exp_notify'])->toBe(SERVCHECK_TEST_NO_DATE);
	});

	it('mentions the certificate in a recovery mail only when it was read', function (array $result, bool $mentioned) {
		($this->start)(['certexpirenotify' => 'on', 'triggered' => 1, 'failures' => 1]);

		$file  = $this->root . '/include/state.json';
		$state = json_decode(file_get_contents($file), true);

		$state['log'][] = ['result' => 'error', 'result_search' => 'not tested', 'cert_expire' => SERVCHECK_TEST_NO_DATE];
		file_put_contents($file, json_encode($state));

		$mails = ($this->run)($result)['mails'];

		expect($mails)->toHaveCount(1)
			->and($mails[0]['subject'])->toContain('Service Recovered')
			->and(str_contains($mails[0]['body'], 'Certificate expires in:'))->toBe($mentioned);
	})->with([
		'read'     => [['cert_valid_to' => 4102444800], true],
		'not read' => [[], false],
	]);
});

describe('long duration', function () {
	beforeEach(function () {
		// runs the check with each duration; returns the counts and the mail subjects
		$this->durations = function (array $durations): array {
			$counts = $subjects = [];

			foreach ($durations as $duration) {
				$state    = ($this->run)([], $duration);
				$counts[] = $state['test']['triggered_duration'];

				foreach ($state['mails'] as $mail) {
					$subjects[] = substr($mail['subject'], strlen('[Cacti servcheck - check] '));
				}
			}

			return [$counts, $subjects];
		};
	});

	it('counts only slow runs in a row', function () {
		($this->start)(['duration_trigger' => 5, 'duration_count' => 3]);

		expect(($this->durations)([9, 0, 9, 9, 0, 9]))->toBe([[1, 0, 1, 2, 0, 1], []]);
	});

	it('takes a duration equal to the limit as normal', function () {
		// so large that the time between two clock reads is lost in rounding
		$limit = 1e22;

		($this->start)(['duration_trigger' => $limit, 'duration_count' => 1]);

		expect(($this->durations)([$limit, $limit]))->toBe([[0, 0], []]);
	});

	it('sends one mail when the limit is reached and one after it', function () {
		($this->start)(['duration_trigger' => 5, 'duration_count' => 2]);

		[$counts, $subjects] = ($this->durations)([9, 9, 9, 0, 0]);

		expect($subjects)->toBe(['Service long duration detected', 'Service long duration restored to normal'])
			->and($counts[3])->toBe(0)
			->and($counts[4])->toBe(0);
	});
});
