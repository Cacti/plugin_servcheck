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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Runs an SSH service check test: connects and authenticates using the
 * test's associated credential (username/password or SSH key), runs the
 * configured remote command, and evaluates its output against the
 * expected/maintenance/failure search patterns. Called from
 * servcheck_run_test() for tests of type 'ssh'.
 *
 * @param array    $test      The plugin_servcheck_test row describing the check
 *                            to run.
 * @param int|null $phpseclib phpseclib major version to use; detected from
 *                            Cacti's autoloader when null.
 *
 * @return array The check result: 'result' ('ok'/'error'), 'curl'
 *               (false), 'time', 'error', 'result_search', and 'start'.
 *
 * @global array $config              Cacti global configuration array;
 *                                    used to build the temporary SSH
 *                                    key path.
 * @global array $service_types_ports Default port numbers per service
 *                                    type, used when the test's
 *                                    hostname doesn't specify one.
 */
function ssh_try(array $test, ?int $phpseclib = null): array {
	global $config, $service_types_ports;

	require_once(__DIR__ . '/functions.php');

	// default result
	$results['result']        = 'error';
	$results['curl']          = false;
	$results['time']          = time();
	$results['error']         = '';
	$results['result_search'] = 'not tested';
	$results['start']         = microtime(true);
	$results['data']          = '';

	[$category,$service] = explode('_', $test['type']);

	if (empty($test['hostname'])) {
		cacti_log('Empty hostname, nothing to test');
		$results['result'] = 'error';
		$results['error']  = 'Empty hostname';

		return $results;
	}

	[$category,$service] = explode('_', $test['type']);

	$parsed = parse_url('//' . $test['hostname']);

	if (!isset($parsed['port'])) {
		$test['hostname'] .= ':' . $service_types_ports[$test['type']];
	}

	servcheck_debug('Final address is ' . $test['hostname']);

	servcheck_debug('Creating ssh connection');

	$ssh = null;
	$timeout = (int) ($test['duration_trigger'] > 0 ? ($test['duration_trigger'] + 2) : read_config_option('servcheck_test_max_duration'));

	try {
		$phpseclib ??= servcheck_phpseclib_version();

		if ($phpseclib === 0) {
			$results['error'] = 'SSH requires phpseclib 3 or 4';
			return $results;
		}

		servcheck_debug('Using phpseclib ' . $phpseclib);

		$ssh = servcheck_ssh_client($phpseclib, $service, $parsed['host'], (int) ($parsed['port'] ?? $service_types_ports[$test['type']]), $timeout);
		$ssh->enableQuietMode();
		$ssh->setTimeout($timeout);

		if (!servcheck_ssh_verify_host_key($ssh, $test, $results)) {
			servcheck_debug('Error: ' . $results['error']);

			return $results;
		}

		if (!servcheck_load_credential($test, $cred, $credential, $cred_error)) {
			$results['result'] = 'error';
			$results['error']  = $cred_error;

			return $results;
		}

		if ($cred === null) {
			servcheck_debug('Credential is not set!');
			cacti_log('Credential is not set');
			$results['result'] = 'error';
			$results['error']  = 'Credential is not set';

			return $results;
		}

		if (($cred['type'] ?? '') != 'userpass' && ($cred['type'] ?? '') != 'sshkey') {
			servcheck_debug('Incorrect credential type, use user/pass or sshkey');
			cacti_log('Incorrect credential type, use user/pass or sshkey');
			$results['result'] = 'error';
			$results['error']  = 'Incorrect credential type';

			return $results;
		}

		if (($cred['type'] ?? '') == 'sshkey') {
			servcheck_debug('Preparing ssh private key file');

			$keyfilename = tempnam(sys_get_temp_dir(), 'srvck');
			$keyfile     = fopen($keyfilename, 'w+');

			if ($keyfile) {
				fwrite($keyfile, $credential['sshkey'] ?? '');
				fclose($keyfile);

				try {
					$key = servcheck_ssh_load_key($phpseclib, file_get_contents($keyfilename), $credential['sshkey_passphrase'] ?? null);
				} catch (\phpseclib3\Exception\NoKeyLoadedException | \phpseclib4\Exception\NoKeyLoadedException $e) {
					cacti_log("ERROR: Failed to load SSH key (invalid format or wrong passphrase): " . $e->getMessage(), false, 'SERVCHECK');
					$key = null;
				} catch (\Throwable $e) {
					cacti_log("ERROR: Unexpected error while loading SSH key: " . $e->getMessage(), false, 'SERVCHECK');
					$key = null;
				} finally {
					// Always remove the temporary private-key file, even on auth failure or a key-load exception.
					if (file_exists($keyfilename)) {
						unlink($keyfilename);
					}
					servcheck_debug('Removing private key file');
				}

				if ($key === null) {
					servcheck_debug('Failed to load SSH key');

					$results['result'] = 'error';
					$results['error']  = 'Failed to load SSH key';

					return $results;
				}

				if (!servcheck_network_call(static fn() => $ssh->login($credential['ssh_username'] ?? '', $key), ['fsockopen', 'stream_socket_client', 'fread', 'fwrite'], $network_warning)) {
					servcheck_debug('Connection failed');

					$results['result'] = 'error';
					$results['error']  = $network_warning ?: servcheck_ssh_error($ssh, $phpseclib, 'SSH authentication failed');
					servcheck_debug('Error: ' . $results['error']);

					return $results;
				}
			} else {
				cacti_log('Cannot create private key file ' . $keyfilename);
				$results['result'] = 'error';
				$results['error']  = 'Cannot create private key file';

				return $results;
			}
		} elseif (($cred['type'] ?? '') == 'userpass') {
			if (!servcheck_network_call(static fn() => $ssh->login($credential['username'] ?? '', $credential['password'] ?? ''), ['fsockopen', 'stream_socket_client', 'fread', 'fwrite'], $network_warning)) {
				servcheck_debug('Connection failed');

				$results['result'] = 'error';
				$results['error']  = $network_warning ?: servcheck_ssh_error($ssh, $phpseclib, 'SSH authentication failed');
				servcheck_debug('Error: ' . $results['error']);

				return $results;
			}
		}

		servcheck_debug('Connected, running command ' . $test['ssh_command']);

		$data = servcheck_network_call(static fn() => $service == 'command' ? $ssh->exec($test['ssh_command']) : $ssh->nlist($test['path']), ['fsockopen', 'stream_socket_client', 'fread', 'fwrite'], $network_warning);

		if ($data === false || $data === null || $ssh->isTimeout() || $network_warning !== '') {
			$results['error'] = $network_warning ?: ($ssh->isTimeout() ? 'SSH operation timed out' : servcheck_ssh_error($ssh, $phpseclib, 'SSH operation failed'));

			return $results;
		}

		$data = is_array($data) ? implode("\n", $data) : (string) $data;

		if ($service === 'command') {
			servcheck_debug('Error: ' . clean_up_lines(var_export($ssh->getStdError(), true)));
		}

		servcheck_debug('Data: ' . clean_up_lines(var_export($data, true)));

		$results['result'] = 'ok';
		$results['error']  = 'Some data returned';

		$results['data'] = $data;

		if (isset($keyfilename) && file_exists($keyfilename)) {
			unlink($keyfilename);
			servcheck_debug('Removing private key file');
		}

		return servcheck_evaluate_search($test, $data, $results);
	} catch (\RuntimeException | \UnexpectedValueException $e) {
		$results['result'] = 'error';
		$results['error']  = $e->getMessage();

		return $results;
	} finally {
		if ($ssh !== null) {
			try {
				servcheck_network_call(static function () use ($ssh) {
					$ssh->disconnect();
				}, ['fread', 'fwrite'], $disconnect_warning);
			} catch (\RuntimeException $e) {
				servcheck_debug('SSH disconnect failed: ' . $e->getMessage());
			}
		}
	}
}

/**
 * Detects the phpseclib major version provided by Cacti's Composer autoloader.
 * phpseclib 3 is checked first so installations that ship it keep their
 * existing behavior; phpseclib 4 is used only when version 3 is absent.
 *
 * @param callable|null $class_exists Class lookup, injectable for tests.
 *
 * @return int 3 or 4, or 0 when no supported phpseclib is available.
 */
function servcheck_phpseclib_version(?callable $class_exists = null): int {
	$class_exists ??= 'class_exists';

	if ($class_exists(\phpseclib3\Net\SSH2::class)) {
		return 3;
	}

	if ($class_exists(\phpseclib4\Net\SSH2::class)) {
		return 4;
	}

	return 0;
}

/**
 * Creates the SSH2 (command) or SFTP client from the detected phpseclib version.
 * The constructor does not open the connection; that happens on login().
 */
function servcheck_ssh_client(int $phpseclib, string $service, string $host, int $port, int $timeout): object {
	if ($phpseclib === 4) {
		return $service === 'command'
			? new \phpseclib4\Net\SSH2($host, $port, $timeout)
			: new \phpseclib4\Net\SFTP($host, $port, $timeout);
	}

	return $service === 'command'
		? new \phpseclib3\Net\SSH2($host, $port, $timeout)
		: new \phpseclib3\Net\SFTP($host, $port, $timeout);
}

/**
 * Loads a private key with the detected phpseclib version. phpseclib 3 uses
 * false for "no passphrase" while phpseclib 4 requires null.
 */
function servcheck_ssh_load_key(int $phpseclib, string $key, ?string $passphrase): object {
	if ($phpseclib === 4) {
		return \phpseclib4\Crypt\PublicKeyLoader::load($key, $passphrase);
	}

	return \phpseclib3\Crypt\PublicKeyLoader::load($key, $passphrase ?? false);
}

/**
 * phpseclib 3 exposes the last transport diagnostic through getLastError().
 * phpseclib 4 removed it and reports failures through exceptions instead.
 */
function servcheck_ssh_error(object $ssh, int $phpseclib, string $fallback): string {
	$message = $phpseclib === 3 ? $ssh->getLastError() : '';

	return $message ?: $fallback;
}

/**
 * The OpenSSH-style SHA256 fingerprint of a host key in 'type base64' form.
 *
 * @param string $hostkey The host key as returned by getServerPublicHostKey().
 *
 * @return string The fingerprint, e.g. 'SHA256:...', or '' when malformed.
 */
function servcheck_ssh_fingerprint(string $hostkey): string {
	$parts = explode(' ', trim($hostkey));
	$blob  = base64_decode($parts[1] ?? '', true);

	if (!is_string($blob) || $blob === '') {
		return '';
	}

	return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
}

/**
 * Checks the server host key against the test's pinned fingerprint before
 * any credential is sent. With no fingerprint pinned, the presented key is
 * recorded for the test (trust on first use).
 *
 * @param object $ssh     The phpseclib SSH2 or SFTP client.
 * @param array  $test    The plugin_servcheck_test row.
 * @param array  $results The check result; 'error' is set on failure.
 *
 * @return bool True when the host key is trusted.
 */
function servcheck_ssh_verify_host_key(object $ssh, array $test, array &$results): bool {
	$hostkey = servcheck_network_call(static fn() => $ssh->getServerPublicHostKey(), ['fsockopen', 'stream_socket_client', 'fread', 'fwrite'], $network_warning);
	$fingerprint = is_string($hostkey) ? servcheck_ssh_fingerprint($hostkey) : '';

	if ($fingerprint === '') {
		$results['error'] = $network_warning ?: 'Cannot read the SSH host key';

		return false;
	}

	$pinned = (string) ($test['ssh_hostkey'] ?? '');

	if ($pinned === '') {
		if (empty($test['id'])) {
			return true;
		}

		$pinned = servcheck_ssh_record_host_key((int) $test['id'], $fingerprint);

		if ($pinned === '') {
			$results['error'] = 'Cannot record the SSH host key on the main data collector';

			return false;
		}
	}

	if (!hash_equals($pinned, $fingerprint)) {
		$results['error'] = 'SSH host key mismatch, expected ' . $pinned . ' but the server presented ' . $fingerprint;

		return false;
	}

	return true;
}

/**
 * Records a host key fingerprint for a test that has none, in the main
 * data collector's database so replication to remote data collectors
 * cannot discard it, and returns the fingerprint stored there, which may be
 * one another worker recorded first.
 *
 * @param int    $test_id     The plugin_servcheck_test.id.
 * @param string $fingerprint The fingerprint the server presented.
 *
 * @return string The stored fingerprint, or '' when it cannot be recorded.
 *
 * @global array      $config           Cacti configuration; 'poller_id' identifies a remote data collector.
 * @global mixed|null $remote_db_cnn_id The main database connection on a remote data collector.
 */
function servcheck_ssh_record_host_key(int $test_id, string $fingerprint): string {
	global $config, $remote_db_cnn_id;

	$cnn = false;

	if (($config['poller_id'] ?? 1) > 1) {
		if (empty($remote_db_cnn_id)) {
			return '';
		}

		$cnn = $remote_db_cnn_id;
	}

	$saved = db_execute_prepared('UPDATE plugin_servcheck_test
		SET ssh_hostkey = ?
		WHERE id = ?
		AND ssh_hostkey = ""',
		[$fingerprint, $test_id], true, $cnn);

	$stored = $saved ? (string) db_fetch_cell_prepared('SELECT ssh_hostkey
		FROM plugin_servcheck_test
		WHERE id = ?',
		[$test_id], '', true, $cnn) : '';

	if ($stored === $fingerprint) {
		cacti_log('Recorded SSH host key ' . $fingerprint . ' for service check ' . $test_id, false, 'SERVCHECK');
	}

	return $stored;
}
