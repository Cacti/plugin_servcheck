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
 * Redirects of REST API and web checks with two local servers, and the size
 * limit of a download.
 */

require_once __DIR__ . '/../test-servers.php';

beforeAll(function () {
	foreach (['arrays', 'functions', 'test_restapi', 'test_curl'] as $file) {
		servcheck_test_load(__DIR__ . '/../../includes/' . $file . '.php');
	}
});

beforeEach(function () {
	$GLOBALS['__test_user_settings']['servcheck_key_v2']             = base64_encode(str_repeat('k', 32));
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 5;

	$this->servers = [];

	$this->serve = function (array $answers, bool $tls = false): string {
		$this->servers[] = $server = servcheck_test_http_server($answers, $tls, true);

		return '127.0.0.1:' . $server['port'];
	};

	$this->check = static function (string $type, array $credential, string $hostname = ''): array {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential($credential + ['username' => 'user', 'password' => 'secret', 'token_name' => 'X-Key', 'token_value' => 'key', 'oauth_client_id' => 'id', 'oauth_client_secret' => 'secret']);
		$GLOBALS['__test_db_fetch_row_prepared_return']  = ['id' => 5, 'type' => $type];

		$test = ['type' => $type == 'userpass' ? 'web_http' : 'rest_' . $type, 'hostname' => $hostname, 'cred_id' => 5] + array_fill_keys(['checkcert', 'certexpirenotify', 'search', 'search_failed', 'search_maint', 'ipaddress', 'requiresauth'], '')
			+ ['path' => '/', 'proxy_id' => 0, 'ca_id' => 0, 'duration_trigger' => 0];

		return $type == 'userpass' ? curl_try($test) : restapi_try($test);
	};
});

afterEach(function () {
	array_map('servcheck_test_server_stop', $this->servers);

	$GLOBALS['__test_db_fetch_row_prepared_return']  = [];
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	$GLOBALS['__test_config_options']                = [];
});

$credentials = [
	'basic'             => ['basic', []],
	'key in own header' => ['apikey', ['option_apikey' => 'custom']],
	'key in a form'     => ['apikey', ['option_apikey' => 'post']],
	'key in JSON'       => ['apikey', ['option_apikey' => 'post_json']],
	'OAuth2 login'      => ['oauth2', []],
	'cookie login'      => ['cookie', ['option_cookie' => 'json']],
];

it('sends nothing to another server and reports the redirect', function (int $status, string $type, array $credential) {
	$other = ($this->serve)([[200, 'other']]);
	$url   = 'http://' . ($this->serve)([[$status, 'moved', "Location: http://$other/v2?a=b\r\n"]]) . '/v1';

	$results = ($this->check)($type, $credential + ['data_url' => $url, 'login_url' => $url]);

	expect(servcheck_test_server_log($this->servers[0]))->toBe([])
		->and($results['result'])->toBe('error')
		->and($results['error'])->toBe('Redirect to another server was not followed: http://' . $other);
})->with([302, 307])->with($credentials);

it('follows a redirect on the same server with the credential', function (int $status, string $request, array $option) {
	$this->servers[] = $server = servcheck_test_http_server([[$status, 'moved', "Location: /v2\r\n"], [200, 'found']], false, true);

	$results = ($this->check)('apikey', $option + ['data_url' => 'http://127.0.0.1:' . $server['port'] . '/v1']);
	$log     = servcheck_test_server_log($server);

	expect($results['result'])->toBe('ok')
		->and($results['data'])->toContain("$status Status")->toContain('found')->not->toContain('moved')
		->and(array_slice($log, count($log) - 2))->toBe([$request, $option['option_apikey'] == 'custom' ? 'X-Key: key' : '{"X-Key":"key"}']);
})->with([
	'GET 302'  => [302, 'GET /v2 HTTP/1.1', ['option_apikey' => 'custom']],
	'POST 307' => [307, 'POST /v2 HTTP/1.1', ['option_apikey' => 'post_json']],
]);

it('finds the token of a login that redirects on the same server', function () {
	$this->servers[] = $server = servcheck_test_http_server([[307, 'moved', "Location: /login2\r\n"], [200, '{"token":"T1"}'], [200, 'found']]);

	$url = 'http://127.0.0.1:' . $server['port'];

	expect(($this->check)('oauth2', ['token_name' => 'Bearer', 'login_url' => $url . '/login', 'data_url' => $url . '/data'])['result'])->toBe('ok')
		->and(servcheck_test_server_log($server))->toBe(['POST /login HTTP/1.1', 'POST /login2 HTTP/1.1', 'GET /data HTTP/1.1', 'Authorization: Bearer T1']);
});

it('applies the time limit to all redirects together', function () {
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 2;

	$this->servers[] = $server = servcheck_test_server(<<<'PHP'
		for ($i = 0; $i < 4; $i++) {
			$client = stream_socket_accept($server, 10);
			fgets($client);
			usleep(900000);
			@fwrite($client, "HTTP/1.1 " . ($i < 3 ? "302 Found\r\nLocation: /$i" : '200 OK') . "\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
			fclose($client);
		}
		PHP, []);

	$results = ($this->check)('basic', ['data_url' => 'http://127.0.0.1:' . $server['port'] . '/v1']);

	expect($results['result'])->toBe('error')
		->and($results['curl_return'])->toBe(CURLE_OPERATION_TIMEDOUT);
});

it('sends no body after a redirect that changes the request to GET', function () {
	$this->servers[] = $server = servcheck_test_http_server([[302, 'moved', "Location: /v2\r\n"], [200, 'found']], false, true);

	expect(($this->check)('apikey', ['option_apikey' => 'post_json', 'data_url' => 'http://127.0.0.1:' . $server['port'] . '/v1'])['result'])->toBe('ok')
		->and(array_slice(servcheck_test_server_log($server), 2))->toBe(['GET /v2 HTTP/1.1']);
});

it('follows a redirect from http to https on the same host', function () {
	$secure = ($this->serve)([[200, 'found']], true);
	$url    = 'http://' . ($this->serve)([[301, 'moved', "Location: https://$secure/v1\r\n"]]) . '/v1';

	expect(($this->check)('apikey', ['option_apikey' => 'custom', 'data_url' => $url])['result'])->toBe('ok')
		->and(servcheck_test_server_log($this->servers[0]))->toBe(['GET /v1 HTTP/1.1', 'X-Key: key']);
});

it('stops after four redirects', function () {
	$url = 'http://' . ($this->serve)(array_fill(0, 6, [302, 'moved', "Location: /v1\r\n"])) . '/v1';

	expect(($this->check)('apikey', ['option_apikey' => 'custom', 'data_url' => $url])['error'])->toBe('Too many redirects')
		->and(preg_grep('/^GET/', servcheck_test_server_log($this->servers[0])))->toHaveCount(5);
});

it('uses the cookie of a login that redirects', function (bool $same) {
	$other = ($this->serve)([[200, 'other']]);
	$url   = 'http://' . ($this->serve)([[302, 'moved', "Set-Cookie: session=abc; Path=/\r\nLocation: " . ($same ? '/home' : "http://$other/home") . "\r\n"], ...($same ? [[200, 'home']] : []), [200, 'found']]);

	$results = ($this->check)('cookie', ['option_cookie' => 'json', 'data_url' => $url . '/data', 'login_url' => $url . '/login']);
	$log     = servcheck_test_server_log($this->servers[1]);

	expect($results['result'])->toBe('ok')
		->and(array_slice($log, -2))->toBe(['GET /data HTTP/1.1', 'Cookie: session=abc'])
		->and(servcheck_test_server_log($this->servers[0]))->toBe([]);
})->with(['on the same server' => true, 'to another server' => false]);

it('sends the login of a web check only to its own server', function () {
	$other = ($this->serve)([[200, 'found']]);
	$first = ($this->serve)([[302, 'moved', 'Location: http://localhost:' . explode(':', $other)[1] . "/\r\n"]]);

	expect(($this->check)('userpass', [], $first)['result'])->toBe('ok')
		->and(servcheck_test_server_log($this->servers[1]))->toBe(['GET / HTTP/1.1', 'Authorization: Basic ' . base64_encode('user:secret')])
		->and(servcheck_test_server_log($this->servers[0]))->toBe(['GET / HTTP/1.1']);
});

it('compares the servers of two addresses', function (string $from, string $to, bool $same) {
	expect(servcheck_same_server($from, $to))->toBe($same);
})->with([
	['http://a/x', 'http://A:80/y', true],
	['https://a/x', 'https://a:443/y', true],
	['http://a/x', 'https://a/y', true],
	['http://a:8080/x', 'https://a:8443/y', true],
	['https://a/x', 'http://a/y', false],
	['http://a/x', 'http://a:8080/y', false],
	['https://a/x', 'https://a:8443/y', false],
	['http://a/x', 'http://b/y', false],
	['http://a/x', 'http://b@a.b/y', false],
	['http://a/x', 'http:///y', false],
]);

it('stops a download at the size limit and uses what it has', function () {
	$this->servers[] = $server = servcheck_test_server(<<<'PHP'
		$client = stream_socket_accept($server, 10);
		while (trim((string) fgets($client)) !== '');
		fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nstart");
		for ($i = 0; $i < 40 && @fwrite($client, str_repeat('x', 1048576)); $i++);
		$log($i < 40 ? 'stopped' : 'complete');
		PHP, []);

	$results = ($this->check)('userpass', [], '127.0.0.1:' . $server['port']);

	usleep(200000);

	expect($results['result'])->toBe('ok')
		->and($results['curl_return'])->toBe(0)
		->and($results['truncated'])->toBeTrue()
		->and($results['error'])->toBe('Some data returned')
		->and($results['data'])->toContain("\r\n\r\nstart")
		->and(strlen($results['data']))->toBe(SERVCHECK_MAX_DOWNLOAD)
		->and(servcheck_test_server_log($server))->toBe(['stopped']);
});

it('says when a search string can be in the part of a reply that was not read', function (array $strings, bool $truncated, string $result_search, bool $said) {
	$GLOBALS['__test_cacti_log'] = [];

	$results = servcheck_evaluate_search($strings + ['name' => 'check', 'search' => '', 'search_maint' => '', 'search_failed' => ''], 'found', ['truncated' => $truncated, 'result_search' => 'not tested', 'error' => 'Some data returned']);

	expect($results['result_search'])->toBe($result_search)
		->and($results['error'])->toBe('Some data returned' . ($said ? ', only the first 10 MB were searched' : ''))
		->and(count(preg_grep('/first 10 MB of the reply of test check/', $GLOBALS['__test_cacti_log'])))->toBe((int) $said);
})->with([
	'search string not found'              => [['search' => 'other'], true, 'not ok', true],
	'maintenance string not found'         => [['search_maint' => 'other'], true, 'not tested', true],
	'failure string not found'             => [['search' => 'found', 'search_failed' => 'other'], true, 'ok', true],
	'search string found'                  => [['search' => 'found'], true, 'ok', false],
	'maintenance string found'             => [['search' => 'other', 'search_maint' => 'found'], true, 'maint ok', false],
	'no string set'                        => [[], true, 'not tested', false],
	'search string not found, whole reply' => [['search' => 'other'], false, 'not ok', false],
]);
