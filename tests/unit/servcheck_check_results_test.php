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
 * The result of an HTTP based check for each HTTP status, from the REST API,
 * DNS over HTTPS and web runners against a local server, and the use of a
 * stored OAuth2 token.
 */

require_once __DIR__ . '/../test-servers.php';

beforeAll(function () {
	foreach (['arrays', 'functions', 'test_restapi', 'test_dns', 'test_curl'] as $file) {
		servcheck_test_load(__DIR__ . '/../../includes/' . $file . '.php');
	}
});

beforeEach(function () {
	$GLOBALS['__test_user_settings']['servcheck_key_v2']             = base64_encode(str_repeat('k', 32));
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 5;

	$this->server = null;

	$this->check = static fn (array $values): array => $values + [
		'path'      => '/', 'cred_id' => 0, 'proxy_id' => 0, 'ca_id' => 0, 'ipaddress' => '', 'duration_trigger' => 0, 'requiresauth' => '',
		'checkcert' => '', 'certexpirenotify' => '', 'search' => '', 'search_failed' => '', 'search_maint' => '', 'dns_query' => ''
	];

	// one credential row, updated by the code under test
	$this->credential = static function (string $type, array $credential): void {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential($credential);
		$GLOBALS['__test_db_fetch_row_prepared_return']  = ['id' => 5, 'type' => $type];

		$GLOBALS['__test_db_execute_prepared_handler'] = static function (string $sql, array $params): bool {
			if (str_contains($sql, 'UPDATE plugin_servcheck_credential')) {
				$GLOBALS['__test_db_fetch_cell_prepared_return'] = $params[0];
			}

			return true;
		};
	};
});

afterEach(function () {
	if ($this->server !== null) {
		servcheck_test_server_stop($this->server);
	}

	unset($GLOBALS['__test_db_execute_prepared_handler']);

	$GLOBALS['__test_db_fetch_row_prepared_return']  = [];
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	$GLOBALS['__test_config_options']                = [];
});

it('names the error of an HTTP status', function (int $status, string $error) {
	expect(servcheck_http_error($status, ['search_failed' => '', 'search' => '', 'search_maint' => 'maintenance'], 'body'))->toBe($error);
})->with([
	[0, ''],
	[200, ''],
	[304, ''],
	[400, 'The requested URL returned error: 400'],
	[401, 'The requested URL returned error: 401'],
	[404, '404 - Not found'],
	[503, 'The requested URL returned error: 503'],
]);

it('reports a REST API check by its HTTP status', function (int $status, string $result, string $error) {
	$this->server = servcheck_test_http_server([[$status, 'body']]);

	($this->credential)('basic', ['username' => 'user', 'password' => 'secret', 'data_url' => 'http://127.0.0.1:' . $this->server['port'] . '/v1']);

	$results = restapi_try(($this->check)(['type' => 'rest_basic', 'hostname' => '', 'cred_id' => 5, 'search' => 'body']));

	expect($results['result'])->toBe($result)
		->and($results['error'])->toBe($error)
		->and($results['data'])->toContain('body');
})->with([
	[200, 'ok', 'Some data returned'],
	[401, 'error', 'The requested URL returned error: 401'],
	[403, 'error', 'The requested URL returned error: 403'],
	[404, 'error', '404 - Not found'],
	[500, 'error', 'The requested URL returned error: 500'],
	[503, 'error', 'The requested URL returned error: 503'],
]);

it('reports a DNS over HTTPS check by its HTTP status', function (int $status, string $result) {
	$this->server = servcheck_test_http_server([[$status, 'answer']], true);

	$results = doh_try(($this->check)(['type' => 'dns_doh', 'hostname' => '127.0.0.1:' . $this->server['port'], 'dns_query' => '/resolve?name=example.com']));

	expect($results['result'])->toBe($result)
		->and($results['data'])->toContain('answer')
		->and(servcheck_test_server_log($this->server)[0])->toBe('GET /resolve?name=example.com HTTP/1.1');
})->with([[200, 'ok'], [404, 'error'], [503, 'error']]);

it('accepts only 401 as an expected error status', function (int $status, string $search, string $result, string $result_search) {
	$this->server = servcheck_test_http_server([[$status, 'body']]);

	$results = curl_try(($this->check)(['type' => 'web_http', 'hostname' => '127.0.0.1:' . $this->server['port'], 'requiresauth' => 'on', 'search' => $search]));

	expect($results['result'])->toBe($result)
		->and($results['result_search'])->toBe($result_search);
})->with([
	'401'                        => [401, '', 'ok', 'not tested'],
	'401 and the search string'  => [401, 'body', 'ok', 'ok'],
	'200 and the search string'  => [200, 'body', 'ok', 'ok'],
	'200 and no search string'   => [200, '', 'error', 'not tested'],
	'500 and the search string'  => [500, 'body', 'error', 'not tested'],
	'404 and the search string'  => [404, 'body', 'error', 'not tested'],
	'500 and no search string'   => [500, '', 'error', 'not tested'],
]);

it('accepts an error status with the maintenance search string', function (string $type, string $search, string $result, string $result_search, string $body) {
	$this->server = servcheck_test_http_server([[503, $body]], $type == 'dns_doh');

	$address = '127.0.0.1:' . $this->server['port'];

	($this->credential)('basic', ['username' => 'user', 'password' => 'secret', 'data_url' => 'http://' . $address . '/v1']);

	$test    = ($this->check)(['type' => $type, 'hostname' => $address, 'dns_query' => '/resolve', 'cred_id' => $type == 'rest_basic' ? 5 : 0, 'requiresauth' => 'on', 'search' => $search, 'search_maint' => 'planned work']);
	$results = match ($type) {
		'rest_basic' => restapi_try($test),
		'dns_doh'    => doh_try($test),
		'web_http'   => curl_try($test),
	};

	expect($results['result'])->toBe($result)
		->and($results['result_search'])->toBe($result_search);
})->with(['rest_basic', 'dns_doh', 'web_http'])->with(['', 'welcome'])->with([
	'found'     => ['ok', 'maint ok', 'planned work until 6'],
	'not found' => ['error', 'not tested', 'failure'],
]);

it('looks for the maintenance string in a DNS answer without the search string', function (string $maintenance, string $expected) {
	$this->server = servcheck_test_server(<<<'PHP'
		$dns = stream_socket_server('udp://' . stream_socket_get_name($server, false), $errno, $errstr, STREAM_SERVER_BIND);

		foreach (['A', 'AAAA'] as $query) {
			$packet = stream_socket_recvfrom($dns, 512, 0, $client);
			$answer = $query == 'A' ? "\xc0\x0c\0\x01\0\x01\0\0\0\x3c\0\x04\xc0\0\x02\x07" : '';
			stream_socket_sendto($dns, "\x12\x34\x81\x80\0\x01\0" . chr($answer == '' ? 0 : 1) . "\0\0\0\0" . substr($packet, 12) . $answer, 0, $client);
		}
		PHP, []);

	$results = dns_try(($this->check)(['type' => 'dns_dns', 'hostname' => '127.0.0.1:' . $this->server['port'], 'dns_query' => 'example.com', 'search' => '192.0.2.1', 'search_maint' => $maintenance]));

	expect($results['result'])->toBe('ok')
		->and($results['result_search'])->toBe($expected);
})->with([['192.0.2.7', 'maint ok'], ['192.0.2.9', 'not ok']]);

it('describes every HTTP status', function (int $status, string $expected) {
	expect(servcheck_http_status_text($status))->toBe($expected);
})->with([[200, 'OK'], [503, 'Service Unavailable'], [429, '429'], [520, '520']]);

describe('OAuth2 token', function () {
	beforeEach(function () {
		$this->run = function (): array {
			return restapi_try(($this->check)(['type' => 'rest_oauth2', 'hostname' => '', 'cred_id' => 5, 'search_maint' => 'planned work']));
		};

		$this->start = function (array $answers): void {
			$this->server = servcheck_test_http_server($answers);

			$url = 'http://127.0.0.1:' . $this->server['port'];

			($this->credential)('oauth2', [
				'oauth_client_id' => 'id', 'oauth_client_secret' => 'secret', 'token_name' => 'Bearer', 'data_url' => $url . '/data', 'login_url' => $url . '/login'
			]);
		};
	});

	it('is used again until it expires', function () {
		($this->start)([[200, '{"token":"T1","expires_in":3600}'], [200, 'one'], [200, 'two']]);

		expect(($this->run)()['result'])->toBe('ok');

		$second = ($this->run)();

		expect($second['result'])->toBe('ok')
			->and($second['data'])->toContain('two')
			->and(servcheck_test_server_log($this->server))->toBe([
				'POST /login HTTP/1.1',
				'GET /data HTTP/1.1', 'Authorization: Bearer T1',
				'GET /data HTTP/1.1', 'Authorization: Bearer T1',
			]);
	});

	it('is requested for each run when the server gives no lifetime', function () {
		($this->start)([[200, '{"token":"T1"}'], [200, 'one'], [200, '{"token":"T2"}'], [200, 'two']]);

		($this->run)();

		expect(($this->run)()['result'])->toBe('ok')
			->and(servcheck_test_server_log($this->server)[3])->toBe('POST /login HTTP/1.1');
	});

	it('is replaced when the server no longer accepts it', function (int $status) {
		($this->start)([[200, '{"token":"T1","expires_in":3600}'], [200, 'one'], [$status, 'no'], [200, '{"token":"T2","expires_in":3600}'], [200, 'two']]);

		($this->run)();

		expect(($this->run)()['result'])->toBe('ok')
			->and(array_slice(servcheck_test_server_log($this->server), 5))->toBe([
				'POST /login HTTP/1.1',
				'GET /data HTTP/1.1', 'Authorization: Bearer T2',
			]);
	})->with([400, 401, 403]);

	it('is kept during maintenance', function () {
		($this->start)([[200, '{"token":"T1","expires_in":3600}'], [200, 'one'], [503, 'planned work'], [503, 'planned work']]);

		($this->run)();

		$results = ($this->run)();

		expect($results['result'])->toBe('ok')
			->and($results['result_search'])->toBe('maint ok');
	});

	it('fails when the server refuses a new token', function () {
		($this->start)([[200, '{"token":"T1","expires_in":3600}'], [403, 'no']]);

		$results = ($this->run)();

		expect($results['result'])->toBe('error')
			->and($results['error'])->toBe('The requested URL returned error: 403');
	});
});
