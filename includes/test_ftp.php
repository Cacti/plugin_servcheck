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

global $config;

/**
 * Runs an FTP/FTPS service check test via cURL, applying the test's
 * configured credential, proxy, CA certificate, and timeout, and
 * evaluating the response against the expected/maintenance/failure
 * search patterns. Called from servcheck_run_test() for tests of an
 * FTP-based type.
 *
 * @param array $test The plugin_servcheck_test row describing the check
 *                    to run.
 *
 * @return array The check result: 'result' ('ok'/'error'), 'curl'
 *               (true), 'time', 'error', 'result_search', 'start', and
 *               (once the request completes) cURL timing/status
 *               'options' and response 'data'.
 *
 * @global string $user_agent          The User-Agent string sent with
 *                                     the request.
 * @global array  $config              Cacti global configuration array;
 *                                     used to build a per-test CA file
 *                                     path.
 * @global string $ca_info              Path to the bundled CA
 *                                     certificate file used for TLS
 *                                     verification.
 * @global array  $service_types_ports Default port numbers per service
 *                                     type, used when the test's
 *                                     hostname doesn't specify one.
 */
function ftp_try(array $test): array {
	global $user_agent, $config, $ca_info, $service_types_ports;

	// default result
	$results['result']        = 'error';
	$results['curl']          = true;
	$results['time']          = time();
	$results['error']         = '';
	$results['result_search'] = 'not tested';
	$results['start']         = microtime(true);

	$final_cred = '';
	$debug_final_cred = '';

	$options = servcheck_curl_base_options($test, $user_agent, $ca_info);

	[$category,$service] = explode('_', $test['type']);

	if (!servcheck_prepare_test($test, $results, $cred, $credential)) {
		return $results;
	}

	if ($service == 'ftp' || $service == 'scp') {
		if (($cred['type'] ?? '') == 'userpass') {
			// curl needs username with %40 instead of @
			$final_cred  = str_replace('@', '%40', $credential['username'] ?? '');
			$final_cred .= ':';
			$final_cred .= str_replace('@', '%40', $credential['password'] ?? '');
			$final_cred .= '@';
			
			$debug_final_cred  = str_replace('@', '%40', mask_string($credential['username']));
			$debug_final_cred .= ':';
			$debug_final_cred .= str_replace('@', '%40', mask_string($credential['password'], true));
			$debug_final_cred .= '@';
	
		} else {
			servcheck_debug('Incorrect credential type, use user/pass');
			cacti_log('Incorrect credential type, use user/pass');
			$results['result'] = 'error';
			$results['error']  = 'Incorrect credential type';

			return $results;
		}
	}

	$url = $service . '://' . $final_cred . $test['hostname'] . $test['path'];

	servcheck_debug('Final url is ' . $service . '://' . $debug_final_cred . $test['hostname'] . $test['path']);

	$process = curl_init($url);

	if ($test['ca_id'] > 0) {

		servcheck_debug('Preparing own CA chain file ' . $ca_info);

		$cert = db_fetch_cell_prepared('SELECT cert FROM plugin_servcheck_ca WHERE id = ?',
			[$test['ca_id']]);

		$ca_file = tempnam(sys_get_temp_dir(), 'srvck');
		$cert_file = fopen($ca_file, 'w+');

		if ($cert_file) {
			fwrite($cert_file, $cert);
			fclose($cert_file);
			// CURLOPT_CAINFO is to updated based on the custom CA certificate
			$options[CURLOPT_CAINFO] = $ca_file;
		} else {
			cacti_log('Cannot create ca cert file ' . $ca_file);
			$results['result'] = 'error';
			$results['error']  = 'Cannot create ca cert file';

			return $results;
		}
	}

	// Disable Cert checking for now
	if ($test['checkcert'] == '') {
		$options[CURLOPT_SSL_VERIFYPEER] = false;
		$options[CURLOPT_SSL_VERIFYHOST] = 0;
	} else { // for sure, it seems that it isn't enabled by default now
		$options[CURLOPT_SSL_VERIFYPEER] = true;
		$options[CURLOPT_SSL_VERIFYHOST] = 2;
	}

	if ($test['certexpirenotify'] != '') {
		$options[CURLOPT_CERTINFO] = true;
	}

	if ($service == 'scp' && ($test['ssh_hostkey'] ?? '') != '') {
		if (!defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
			$results['result'] = 'error';
			$results['error']  = 'SSH host key pinning requires cURL 7.80 or later';

			return $results;
		}

		$options[CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256] = substr($test['ssh_hostkey'], 7);
	}

	servcheck_debug('cURL options: ' . clean_up_lines(var_export($options, true)));

	// a rejected option (e.g. host key pinning unsupported by the SSH backend) must not reach curl_exec()
	if (!curl_setopt_array($process, $options)) {
		if (isset($ca_file) && file_exists($ca_file)) {
			unlink($ca_file);
		}

		$results['result'] = 'error';
		$results['error']  = 'Cannot apply the cURL options: ' . curl_error($process);

		return $results;
	}

	servcheck_debug('Executing curl request');

	$data            = curl_exec($process);
	$data            = str_replace(["'", '\\'], [''], (string) $data);
	$results['data'] = $data;

	// Get information regarding a specific transfer, cert info too
	$results['options'] = curl_getinfo($process);

	$results['curl_return'] = curl_errno($process);
	$connection_error       = curl_error($process);

	servcheck_debug('cURL error: ' . $results['curl_return']);

	servcheck_debug('Data: ' . clean_up_lines(var_export($data, true)));

	if ($test['ca_id'] > 0 && file_exists($ca_file)) {
		servcheck_debug('Removing own CA file');
		unlink($ca_file);
	}

	if ($results['curl_return'] > 0) {
		$results['error']  =  str_replace(['"', "'"], '', $connection_error);
		$results['result'] = 'error';

		return $results;
	}

	if (empty($results['data'])) {
		$results['result'] = 'error';
		$results['error']  = 'No data returned';

		return $results;
	}

	$results['result'] = 'ok';
	$results['error']  = 'Some data returned';

	return servcheck_evaluate_search($test, $data, $results);
}
