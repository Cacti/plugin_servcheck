<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cURL takes the login of a server as it is, but decodes the login of a
 * proxy. Both must reach the other side as they were stored.
 */

beforeAll(function () {
	servcheck_test_load(__DIR__ . '/../../includes/arrays.php');
	servcheck_test_load(__DIR__ . '/../../includes/functions.php');
	servcheck_test_load(__DIR__ . '/../../includes/test_curl.php');

	$GLOBALS['ca_info'] ??= '';
});

beforeEach(function () {
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 5;

	$this->received = tempnam(sys_get_temp_dir(), 'srvck');
	$this->server   = null;
});

afterEach(function () {
	if ($this->server !== null) {
		proc_terminate($this->server);
		proc_close($this->server);
	}

	unlink($this->received);
	unset($GLOBALS['__test_db_fetch_assoc_handler']);

	$GLOBALS['__test_db_fetch_row_prepared_return']  = [];
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	$GLOBALS['__test_config_options']                = [];
});

/**
 * Starts a server for one connection that sends $answer after each request
 * and keeps all it received in $file.
 *
 * @return array The process and the port.
 */
function servcheck_test_login_server(string $file, string $answer): array {
	$code = <<<'PHP'
		$server = stream_socket_server('tcp://127.0.0.1:0');
		echo stream_socket_get_name($server, false), "\n";
		$client = stream_socket_accept($server, 10);
		while (($data = fread($client, 65536)) != '') {
			file_put_contents($argv[1], $data, FILE_APPEND);
			fwrite($client, base64_decode($argv[2]));
		}
		PHP;

	$process = proc_open([PHP_BINARY, '-r', $code, '--', $file, base64_encode($answer)], [1 => ['pipe', 'w']], $pipes);
	$address = trim((string) fgets($pipes[1]));

	return [$process, (int) substr($address, strrpos($address, ':') + 1)];
}

function servcheck_test_curl_check(array $values): array {
	return $values + [
		'path'      => '/', 'cred_id' => 0, 'proxy_id' => 0, 'ca_id' => 0, 'ipaddress' => '', 'duration_trigger' => 0, 'requiresauth' => '',
		'checkcert' => '', 'certexpirenotify' => '', 'search' => '', 'search_failed' => '', 'search_maint' => '', 'ldapsearch' => ''
	];
}

it('sends the stored username unchanged to an SMB server', function (string $username) {
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential(['username' => $username, 'password' => 'secret']);
	$GLOBALS['__test_db_fetch_row_prepared_return']  = ['id' => 5, 'type' => 'userpass'];

	// a NetBIOS header and an SMB negotiate answer, empty but for its sizes
	$body = "\xffSMB\x72" . str_repeat("\0", 27) . "\x11" . str_repeat("\0", 34) . pack('v', 8) . 'nonce123';

	[$this->server, $port] = servcheck_test_login_server($this->received, "\0\0" . pack('n', strlen($body)) . $body);

	curl_try(servcheck_test_curl_check(['type' => 'smb_smb', 'hostname' => '127.0.0.1:' . $port, 'path' => '/share/file', 'cred_id' => 5]));

	expect(file_get_contents($this->received))->toContain($username . "\0" . '127.0.0.1' . "\0");
})->with(['plain' => ['user'], 'at sign' => ['us@er'], 'percent' => ['us%25er']])
	->skip(!in_array('smb', curl_version()['protocols'], true), 'This cURL has no SMB support.');

it('sends the stored login unchanged to the proxy', function (string $username, string $password) {
	[$this->server, $port] = servcheck_test_login_server($this->received, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");

	$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential(['username' => $username, 'password' => $password]);
	$GLOBALS['__test_db_fetch_row_prepared_return']  = ['id' => 3, 'hostname' => '127.0.0.1', 'http_port' => $port, 'https_port' => $port, 'cred_id' => 5];
	$GLOBALS['__test_db_fetch_assoc_handler']        = fn () => [['id' => 5, 'type' => 'userpass']];

	curl_try(servcheck_test_curl_check(['type' => 'web_http', 'hostname' => 'server.example', 'proxy_id' => 3]));

	expect(file_get_contents($this->received))->toContain('Proxy-Authorization: Basic ' . base64_encode("$username:$password") . "\r\n");
})->with([
	'plain'   => ['user', 'secret'],
	'percent' => ['us%41er', 'p%2Fw%'],
	'others'  => ['us@er/x', 'p:w+ #?&'],
]);
