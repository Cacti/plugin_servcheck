<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The REST API credential's login and data URLs are http or https URLs,
 * and the REST API check, its redirects included, uses only HTTP.
 */

beforeAll(function () {
	servcheck_test_load(__DIR__ . '/../../includes/arrays.php');
	servcheck_test_load(__DIR__ . '/../../includes/functions.php');
	servcheck_test_load(__DIR__ . '/../../includes/test_restapi.php');

	$GLOBALS['ca_info'] ??= '';
	$GLOBALS['user_agent'] ??= 'servcheck';
});

beforeEach(function () {
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 5;

	$this->server = null;
});

afterEach(function () {
	if ($this->server !== null) {
		proc_terminate($this->server);
		proc_close($this->server);
	}

	$GLOBALS['__test_db_fetch_row_prepared_return']  = [];
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	$GLOBALS['__test_config_options']                = [];
});

describe('servcheck_http_url_valid()', function () {
	it('accepts an http or https URL', function (string $url) {
		expect(servcheck_http_url_valid($url))->toBeTrue();
	})->with([
		'http'       => ['http://api.example.org/v1/status'],
		'https'      => ['https://api.example.org:8443/login?x=1'],
		'upper case' => ['HTTPS://api.example.org/'],
	]);

	it('rejects other schemes and values that are not URLs', function (mixed $url) {
		expect(servcheck_http_url_valid($url))->toBeFalse();
	})->with([
		'file'      => ['file:///etc/passwd'],
		'ftp'       => ['ftp://files.example.org/file'],
		'gopher'    => ['gopher://api.example.org:70/_x'],
		'dict'      => ['dict://api.example.org:2628/d:x'],
		'ldap'      => ['ldap://ldap.example.org/'],
		'empty'     => [''],
		'no scheme' => ['api.example.org/v1'],
		'array'     => [['http://api.example.org/']],
	]);
});

it('limits cURL to HTTP and HTTPS, redirects included', function () {
	expect(servcheck_curl_http_protocols())->toBe([
		CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
	]);
});

/**
 * Starts a server for one HTTP request that sends $answer, over TLS when it
 * gets a file with a certificate and its key.
 *
 * @return array The process and the port.
 */
function servcheck_test_restapi_server(string $answer, string $pem = ''): array {
	$code = <<<'PHP'
		$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $argv[2]]]));
		echo stream_socket_get_name($server, false), "\n";
		$client = stream_socket_accept($server, 10);
		if ($argv[2] !== '') {
			stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
		}
		fread($client, 65536);
		fwrite($client, base64_decode($argv[1]));
		fclose($client);
		PHP;

	$process = proc_open([PHP_BINARY, '-r', $code, '--', base64_encode($answer), $pem], [1 => ['pipe', 'w']], $pipes);
	$address = trim((string) fgets($pipes[1]));

	return [$process, (int) substr($address, strrpos($address, ':') + 1)];
}

function servcheck_test_restapi_check(string $data_url): array {
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential(['username' => 'user', 'password' => 'secret', 'data_url' => $data_url]);
	$GLOBALS['__test_db_fetch_row_prepared_return']  = ['id' => 5, 'type' => 'basic'];

	return restapi_try([
		'type' => 'rest_basic', 'hostname' => 'api.example.org', 'cred_id' => 5, 'duration_trigger' => 0, 'checkcert' => '', 'certexpirenotify' => 'on',
		'search' => '', 'search_failed' => '', 'search_maint' => '',
	]);
}

describe('restapi_try()', function () {
	it('does not read a stored URL with another scheme', function () {
		$file = tempnam(sys_get_temp_dir(), 'srvck');
		file_put_contents($file, 'local file contents');

		$results = servcheck_test_restapi_check('file://' . $file);

		unlink($file);

		expect($results['result'])->toBe('error')
			->and($results['curl_return'])->toBe(CURLE_UNSUPPORTED_PROTOCOL)
			->and($results['data'])->not->toContain('local file contents');
	});

	it('does not follow a redirect to another scheme', function () {
		$probe = stream_socket_server('tcp://127.0.0.1:0');
		$ftp   = stream_socket_get_name($probe, false);
		fclose($probe);

		[$this->server, $port] = servcheck_test_restapi_server("HTTP/1.1 302 Found\r\nLocation: ftp://$ftp/file\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");

		$results = servcheck_test_restapi_check('http://127.0.0.1:' . $port . '/v1/status');

		expect($results['result'])->toBe('error')
			->and($results['error'])->toBe('Redirect to another server was not followed: ftp://' . $ftp);
	});

	it('still reads an http URL', function () {
		[$this->server, $port] = servcheck_test_restapi_server("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");

		$results = servcheck_test_restapi_check('http://127.0.0.1:' . $port . '/v1/status');

		expect($results['result'])->toBe('ok')
			->and($results['data'])->toContain('ok');
	});

	it('returns the certificate expiry date of an https URL', function () {
		$pem  = tempnam(sys_get_temp_dir(), 'srvck');
		$key  = openssl_pkey_new(['private_key_bits' => 2048]);
		$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 20);
		openssl_x509_export($cert, $cert_text);
		openssl_pkey_export($key, $key_text);
		file_put_contents($pem, $cert_text . $key_text);

		[$this->server, $port] = servcheck_test_restapi_server("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok", $pem);

		$results = servcheck_test_restapi_check('https://127.0.0.1:' . $port . '/v1/status');

		unlink($pem);

		expect($results['result'])->toBe('ok')
			->and(strtotime($results['options']['certinfo'][0]['Expire date'] ?? ''))->toBe(openssl_x509_parse($cert)['validTo_time_t']);
	});
});

describe('servcheck_credential_url()', function () {
	beforeEach(function () {
		$_REQUEST = [];
		$_SESSION['sess_error_fields'] = [];
	});

	afterEach(function () {
		$_REQUEST = [];
		unset($_SESSION['sess_error_fields']);
	});

	it('keeps an http or https URL', function (string $field) {
		$cred = [];

		$_REQUEST[$field] = 'https://api.example.com/v1';

		servcheck_credential_url($cred, $field);

		expect($cred)->toBe([$field => 'https://api.example.com/v1'])
			->and($_SESSION['sess_error_fields'])->toBe([]);
	})->with(['data_url', 'login_url']);

	it('marks the field in error for another URL or none', function (?string $url) {
		$cred = [];

		if ($url !== null) {
			$_REQUEST['data_url'] = $url;
		}

		servcheck_credential_url($cred, 'data_url');

		expect($cred)->toBe([])
			->and($_SESSION['sess_error_fields'])->toBe(['data_url' => 'data_url']);
	})->with([
		'file'    => ['file:///etc/passwd'],
		'gopher'  => ['gopher://example.com/'],
		'empty'   => [''],
		'missing' => [null],
	]);
});

/*
 * servcheck_credential.php includes Cacti's auth.php at load time, so its
 * form_save() can not be run here; check the source that every login and
 * data URL goes through servcheck_credential_url().
 */
it('checks every credential URL with servcheck_credential_url()', function () {
	$source = file_get_contents(__DIR__ . '/../../servcheck_credential.php');

	expect($source)->not->toContain('FILTER_VALIDATE_URL')
		->and(preg_match_all('/servcheck_credential_url\(\$cred, \'(data_url|login_url)\'\);/', $source))->toBe(6);
});
