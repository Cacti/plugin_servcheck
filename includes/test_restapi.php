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
 * Runs a REST API service check test via cURL, handling the test's
 * configured authentication (basic/API key/OAuth2/cookie login flow, via
 * a decrypted credential), applying its proxy/CA certificate/timeout,
 * and evaluating the response against the expected/maintenance/failure
 * search patterns. Called from servcheck_run_test() for tests of a REST
 * API-based type.
 *
 * @param array $test        The plugin_servcheck_test row describing the
 *                           check to run.
 * @param bool  $reuse_token False to log in for a new OAuth2 token even if
 *                           the stored one has not expired.
 *
 * @return array The check result: 'result' ('ok'/'error'), 'curl'
 *               (true), 'time', 'error', 'result_search', 'start', and
 *               (once the request completes) cURL timing/status
 *               'options' and response 'data'.
 *
 * @global string $user_agent    The User-Agent string sent with the
 *                               request.
 * @global array  $config        Cacti global configuration array;
 *                               used to build the cookie file path.
 * @global string $ca_info        Path to the bundled CA certificate file
 *                               used for TLS verification.
 * @global array  $service_types Valid service/test type keys (declared
 *                               but not directly used here).
 */
function restapi_try(array $test, bool $reuse_token = true): array {
	global $user_agent, $config, $ca_info, $service_types;

	$cert_info    = [];
	$http_headers = [];
	$debug_http_headers = [];

	// default result
	$results['result']        = 'error';
	$results['curl']          = true;
	$results['time']          = time();
	$results['error']         = '';
	$results['result_search'] = 'not tested';
	$results['start']         = microtime(true);

	$process = null;
	$cookie_file = null;

	$token_reused = false;

	try {
		$options = [
			CURLOPT_HEADER         => true,
			CURLOPT_USERAGENT      => $user_agent,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => $test['duration_trigger'] > 0 ? ($test['duration_trigger'] + 3) : read_config_option('servcheck_test_max_duration'),
			CURLOPT_CAINFO         => $ca_info,
		] + servcheck_curl_http_protocols();

		[$category,$service] = explode('_', $test['type']);

		if (!servcheck_load_credential($test, $cred, $credential, $cred_error)) {
			$results['result'] = 'error';
			$results['error']  = $cred_error;

			return $results;
		}

		if ($cred === null) {
			servcheck_debug('No credential set!');
			cacti_log('No credential set');
			$results['result'] = 'error';
			$results['error']  = 'No credential set';

			return $results;
		}

		if (is_null($cred['type'] ?? null)) {
			cacti_log('Rest API method not set');
			$results['result'] = 'error';
			$results['error']  = 'Rest API method not set';

			return $results;
		}

		// Disable Cert checking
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

		$url = $credential['data_url'];

		servcheck_debug('Using Rest API method ' . $service_types[$test['type']]);

		switch ($cred['type']) {
			case 'basic':
				// we don't need set content type for login or GET/POST request because we don't set any data
				$options[CURLOPT_USERPWD]  = $credential['username'] . ':' . $credential['password'];
				$options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;

				$debug_options[CURLOPT_USERPWD]  = mask_string($credential['username']) . ':' . mask_string($credential['password'], true);
				$debug_options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;

				servcheck_debug('cURL options: ' . clean_up_lines(var_export($debug_options, true)));

				break;
			case 'apikey':
				switch ($credential['option_apikey']) {
					case 'http':
						$http_headers[] = 'Authorization: ' . $credential['token_name'] . ' ' . $credential['token_value'];
						$debug_http_headers[] = 'Authorization: ' . mask_string($credential['token_name']) . ' ' . mask_string($credential['token_value'], true);

						break;
					case 'custom':
						$http_headers[] = $credential['token_name'] . ': ' . $credential['token_value'];
						$debug_http_headers[] = mask_string($credential['token_name']) . ': ' . mask_string($credential['token_value'], true);

						break;
					case 'post':
						$data = [
							$credential['token_name'] => $credential['token_value']
						];

						$debug_data = [
							$credential['token_name'] => mask_string($credential['token_value'], true)
						];

						$options[CURLOPT_POST]       = true;
						$options[CURLOPT_POSTFIELDS] = $data;

						$debug_options[CURLOPT_POST]       = true;
						$debug_options[CURLOPT_POSTFIELDS] = $debug_data;

						break;
					case 'post_json':
						$data = (string) json_encode([
							$credential['token_name'] => $credential['token_value']
						]);

						$debug_data = json_encode([
							$credential['token_name'] => mask_string($credential['token_value'], true)
						]);

						$options[CURLOPT_POST]       = true;
						$options[CURLOPT_POSTFIELDS] = $data;
						$http_headers[]              = 'Content-Type: application/json';

						$debug_options[CURLOPT_POST]       = true;
						$debug_options[CURLOPT_POSTFIELDS] = $debug_data;
						$debug_http_headers[]              = 'Content-Type: application/json';

						break;
				}

				$options[CURLOPT_HTTPHEADER] = $http_headers;
				$debug_options[CURLOPT_HTTPHEADER] = $debug_http_headers;

				servcheck_debug('cURL options: ' . clean_up_lines(var_export($debug_options, true)));

				break;
			case 'oauth2':
				if (!$reuse_token || ($credential['cred_validity'] ?? 0) < time()) {
					servcheck_debug('No valid token, generating new request');

					$cred_data = (string) json_encode([
						'grant_type' => 'password',
						'username'   => $credential['oauth_client_id'],
						'password'   => $credential['oauth_client_secret']
					]);

					$debug_cred_data = json_encode([
						'grant_type' => 'password',
						'username'   => mask_string($credential['oauth_client_id']),
						'password'   => mask_string($credential['oauth_client_secret'], true)
					]);

					$options[CURLOPT_POST]       = true;
					$options[CURLOPT_POSTFIELDS] = $cred_data;
					$http_headers[]              = 'Content-Type: application/json';

					$options[CURLOPT_HTTPHEADER] = $http_headers;

					$debug_options[CURLOPT_POST]       = true;
					$debug_options[CURLOPT_POSTFIELDS] = $debug_cred_data;
					$debug_http_headers[]              = 'Content-Type: application/json';

					$debug_options[CURLOPT_HTTPHEADER] = $debug_http_headers;

					$process = curl_init($credential['login_url']);

					servcheck_debug('cURL options for login: ' . clean_up_lines(var_export($debug_options, true)));

					curl_setopt_array($process,$options);

					servcheck_debug('Executing curl request for login: ' . $credential['login_url']);

					[$response, $header_size, $errno, $redirect] = servcheck_restapi_request($process, $options);

					if ($errno > 0) {
						// Get information regarding a specific transfer, cert info too
						$results['options']     = curl_getinfo($process);
						$results['curl_return'] = $errno;
						$results['data']        = (string) $response;

						servcheck_debug('Problem with login: ' . $results['curl_return']);
						$results['result'] = 'error';
						$results['error']  =  str_replace(['"', "'"], '', curl_error($process));

						return $results;
					}

					$login_info = curl_getinfo($process);
					$process = null;

					$header      = substr($response, 0, $header_size);
					$header      = str_replace(["'", '\\'], [''], $header);

					$body = json_decode(substr((string) $response, $header_size), true);

					if (isset($body['token'])) {
						servcheck_debug('We got token and expiration, saving');

						if (isset($body['expires_in'])) {
							$newcred['cred_validity'] = time() + $body['expires_in'];
						} else {
							servcheck_debug('We got token and don\'t know expiration. We will use it only one time.');
						}

						$newcred['type']                = 'oauth2';
						$newcred['oauth_client_id']     = $credential['oauth_client_id'];
						$newcred['oauth_client_secret'] = $credential['oauth_client_secret'];
						$newcred['token_value']         = $body['token'];
						$newcred['token_name']          = $credential['token_name'];
						$newcred['data_url']            = $credential['data_url'];
						$newcred['login_url']           = $credential['login_url'];

						$enc = servcheck_encrypt_credential($newcred);

						db_execute_prepared('UPDATE plugin_servcheck_credential
							SET data = ? WHERE id = ?',
							[$enc, $test['cred_id']]);
					} else {
						servcheck_debug('We did not get a token.');
						$results['options']     = $login_info;
						$results['result']      = 'error';
						$results['curl_return'] = 0;
						$results['data']        = (string) $response;
						$results['error']       = $redirect ?: 'OAuth login returned no token';

						return $results;
					}
				} else {
					servcheck_debug('Using existing token');
					$newcred      = $credential;
					$token_reused = true;
				}

				$http_headers                = [];
				$http_headers[]              = 'Authorization: ' . $newcred['token_name'] . ' ' . $newcred['token_value'];
				$options[CURLOPT_HTTPHEADER] = $http_headers;
				$options[CURLOPT_POST]       = false;
				unset($options[CURLOPT_POSTFIELDS]);

				$debug_http_headers                = [];
				$debug_http_headers[]              = 'Authorization: ' . mask_string($newcred['token_name']) . ' ' . mask_string($newcred['token_value'], true);
				$debug_options[CURLOPT_HTTPHEADER] = $debug_http_headers;
				$debug_options[CURLOPT_POST]       = false;
				unset($debug_options[CURLOPT_POSTFIELDS]);

				servcheck_debug('cURL options for login: ' . clean_up_lines(var_export($debug_options, true)));

				break;
			case 'cookie':
				// first we have to create login request and get cookie

				$cred_data = [
					'username'   => $credential['username'],
					'password'   => $credential['password']
				];

				$debug_cred_data = [
					'username'   => mask_string($credential['username']),
					'password'   => mask_string($credential['password'], true)
				];

				if ($credential['option_cookie'] == 'json') {
					$cred_data      = (string) json_encode($cred_data);
					$http_headers[] = 'Content-Type: application/json';
					$debug_cred_data      = json_encode($debug_cred_data);
					$debug_http_headers[] = 'Content-Type: application/json';
				}

				$options[CURLOPT_POST]       = true;
				$options[CURLOPT_POSTFIELDS] = $cred_data;
				$options[CURLOPT_HTTPHEADER] = $http_headers;

				$debug_options[CURLOPT_POST]       = true;
				$debug_options[CURLOPT_POSTFIELDS] = $debug_cred_data;
				$debug_options[CURLOPT_HTTPHEADER] = $debug_http_headers;

				$cookie_file                = tempnam(sys_get_temp_dir(), 'srvck');
				$options[CURLOPT_COOKIEJAR] = $cookie_file;  // store cookie
				$process                    = curl_init($credential['login_url']);

				servcheck_debug('cURL options for login: ' . clean_up_lines(var_export($debug_options, true)));

				curl_setopt_array($process,$options);

				servcheck_debug('Executing curl request for login: ' . $credential['login_url']);

				[$response, $header_size, $errno, $redirect] = servcheck_restapi_request($process, $options);

				if ($errno > 0) {
					// Get information regarding a specific transfer, cert info too
					$results['options']     = curl_getinfo($process);
					$results['curl_return'] = $errno;
					$results['data']        =  str_replace(["'", '\\'], [''], (string) $response);

					servcheck_debug('Problem with login: ' . $results['curl_return']);
					$results['result'] = 'error';
					$results['error']  =  str_replace(['"', "'"], '', curl_error($process));

					return $results;
				}

				$header      = substr((string) $response, 0, $header_size);

				if (preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', $header, $matches)) {
					foreach ($matches[1] as $cookie) {
						servcheck_debug('We got cookie');
					}
				} else {
					servcheck_debug('We didn\'t get cookie');

					// Get information regarding a specific transfer, cert info too
					$results['options']     = curl_getinfo($process);
					$results['curl_return'] = $errno;
					$results['data']        =  str_replace(["'", '\\'], [''], (string) $response);
					$results['error']       = $redirect ?: 'Login returned no cookie';
					$results['result']      = 'error';

					return $results;
				}

				$response = str_replace(["'", '\\'], [''], (string) $response);

				$process = null;

				// preparing query to protected restapi

				unset($http_headers);
				$options[CURLOPT_COOKIEFILE] = $cookie_file; // send cookie
				$options[CURLOPT_POST]       = false;
				unset($options[CURLOPT_POSTFIELDS]);

				break;
		}

		servcheck_debug('Final url is ' . $url);

		$process = curl_init($url);

		curl_setopt_array($process,$options);

		servcheck_debug('Executing curl request');

		[$data, , $errno, $redirect, $results['truncated']] = servcheck_restapi_request($process, $options);

		$data            = str_replace(["'", '\\'], [''], $data);
		$results['data'] = $data;

		// Get information regarding a specific transfer, cert info too
		$results['options'] = curl_getinfo($process);
		$results['curl_return'] = $errno;

		servcheck_debug('cURL error: ' . $results['curl_return']);

		servcheck_debug('Data: ' . clean_up_lines(var_export($data, true)));

		if ($results['curl_return'] > 0) {
			$results['error']  =  str_replace(['"', "'"], '', (curl_error($process)));
			$results['result'] = 'error';

			return $results;
		}

		$http_error = $redirect ?: servcheck_http_error($results['options']['http_code'], $test, $data);

		// the server can end a stored token early, so log in again once
		if ($token_reused && $http_error != '') {
			servcheck_debug('Stored token was not accepted, generating new request');

			return ['start' => $results['start']] + restapi_try($test, false);
		}

		if ($http_error != '') {
			$results['result'] = 'error';
			$results['error']  = $http_error;

			return $results;
		}

		if (empty($results['data'])) {
			$results['result'] = 'error';
			$results['error']  = 'No data returned';

			return $results;
		}

		$results['error']  =  'Some data returned';
		$results['result'] = 'ok';

		return servcheck_evaluate_search($test, $data, $results);
	} finally {
		if ($cookie_file !== null && $cookie_file !== false && file_exists($cookie_file)) {
			unlink($cookie_file);
		}
	}
}

/**
 * Runs a REST API request and follows its redirects, at most four, as long
 * as they stay on the same server. The request carries a credential in a
 * header, a cookie or the body, which another server must not get.
 *
 * @param \CurlHandle       $process The prepared request.
 * @param array<int, mixed> $options Its options, for the time limit of all requests together.
 *
 * @return array{string, int, int, string, bool} The headers of all responses with the last body, the size
 *                                               of the headers, the cURL error number, the error text of a
 *                                               redirect that was not followed, and whether the last
 *                                               response was longer.
 */
function servcheck_restapi_request(\CurlHandle $process, array $options): array {
	$limit    = (float) $options[CURLOPT_TIMEOUT];
	$deadline = microtime(true) + $limit;
	$headers  = '';

	for ($redirects = 0; ; $redirects++) {
		[$response, $errno, $truncated] = servcheck_curl_fetch($process);

		$size  = curl_getinfo($process, CURLINFO_HEADER_SIZE);
		$next  = $errno > 0 ? '' : (string) curl_getinfo($process, CURLINFO_REDIRECT_URL);
		$error = '';

		if ($next != '' && !servcheck_same_server(curl_getinfo($process, CURLINFO_EFFECTIVE_URL), $next)) {
			$parts = parse_url($next) ?: [];
			$error = 'Redirect to another server was not followed: ' . ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
		} elseif ($next != '' && $redirects == 4) {
			$error = 'Too many redirects';
		}

		if ($next == '' || $error != '') {
			return [$headers . $response, strlen($headers) + $size, $errno, $error, $truncated];
		}

		$headers .= substr($response, 0, $size);

		curl_setopt($process, CURLOPT_URL, $next);

		if ($limit > 0) {
			curl_setopt($process, CURLOPT_TIMEOUT_MS, max(1, (int) (($deadline - microtime(true)) * 1000)));
		}

		// as cURL does it: only 307 and 308 repeat a POST request
		if (in_array(curl_getinfo($process, CURLINFO_RESPONSE_CODE), [301, 302, 303], true)) {
			curl_setopt($process, CURLOPT_HTTPGET, true);
		}
	}
}
