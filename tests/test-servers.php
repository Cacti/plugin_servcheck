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
 * Small local servers for the service-check tests. Each runs in its own PHP
 * process, listens on 127.0.0.1 and stops when the test calls
 * servcheck_test_server_stop().
 */

/**
 * Starts a server that runs $code with $server (the listening socket), $dns (a
 * UDP socket with the same port), $log (a function that records a line) and
 * $input (the decoded $input).
 *
 * @return array{process: resource, port: int, log: string, pem: string}
 */
function servcheck_test_server(string $code, array $input): array {
	$log = tempnam(sys_get_temp_dir(), 'srvck');
	$pem = tempnam(sys_get_temp_dir(), 'srvck');

	$key  = openssl_pkey_new(['private_key_bits' => 2048]);
	$csr  = openssl_csr_new(['commonName' => 'localhost'], $key);
	$cert = openssl_csr_sign($csr, null, $key, 20);
	openssl_x509_export($cert, $cert_text);
	openssl_pkey_export($key, $key_text);
	file_put_contents($pem, $cert_text . $key_text);

	$start = <<<'PHP'
		[$script, $logfile, $pem, $input] = $argv;
		$input  = unserialize(base64_decode($input), ['allowed_classes' => false]);
		$log    = static fn ($line) => file_put_contents($logfile, $line . "\n", FILE_APPEND);
		$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]));
		$dns = stream_socket_server('udp://' . stream_socket_get_name($server, false), $errno, $errstr, STREAM_SERVER_BIND);
		echo stream_socket_get_name($server, false), "\n";
		PHP;

	$process = proc_open([PHP_BINARY, '-r', $start . "\n" . $code, '--', $log, $pem, base64_encode(serialize($input))], [1 => ['pipe', 'w']], $pipes);
	$address = trim((string) fgets($pipes[1]));

	return ['process' => $process, 'port' => (int) substr($address, strrpos($address, ':') + 1), 'log' => $log, 'pem' => $pem];
}

function servcheck_test_server_stop(array $server): void {
	proc_terminate($server['process']);
	proc_close($server['process']);
	unlink($server['log']);
	unlink($server['pem']);
}

/**
 * The lines the server has recorded so far.
 */
function servcheck_test_server_log(array $server): array {
	return file($server['log'], FILE_IGNORE_NEW_LINES);
}

/**
 * Starts an HTTP server that gives one answer to each request, in order, and
 * records each request line with its credentials, and its body if $bodies is
 * set. Each answer is a status, a body and more header lines.
 */
function servcheck_test_http_server(array $answers, bool $tls = false, bool $bodies = false): array {
	return servcheck_test_server(<<<'PHP'
		foreach ($input['answers'] as $answer) {
			[$status, $body, $headers] = $answer + [2 => ''];
			$client = stream_socket_accept($server, 10);

			if ($input['tls'] && !@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
				continue;
			}

			$log(trim(fgets($client)));

			while (trim((string) ($line = fgets($client))) !== '') {
				if (preg_match('/^(Authorization|X-Key|Cookie):/i', $line)) {
					$log(trim($line));
				} elseif (preg_match('/^Content-Length: (\d+)/i', $line, $match)) {
					$length = (int) $match[1];
				}
			}

			if ($input['bodies'] && !empty($length)) {
				$log(fread($client, $length));
			}

			$length = 0;

			fwrite($client, "HTTP/1.1 $status Status\r\n$headers" . 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n$body");
			fclose($client);
		}
		PHP, ['answers' => $answers, 'tls' => $tls, 'bodies' => $bodies]);
}

/**
 * Starts a mail server for one connection. The first reply is the greeting,
 * each other reply answers one received line, and every line is recorded. The
 * server starts TLS after a reply that accepts STARTTLS or STLS. "{tag}" in a
 * reply is the tag of the last tagged IMAP command. A null closes the connection
 * after the reply before it.
 */
function servcheck_test_mail_server(array $replies, bool $tls = false): array {
	return servcheck_test_server(<<<'PHP'
		$client = stream_socket_accept($server, 10);

		if ($input['tls']) {
			stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
		}

		$tag  = '';
		$line = '';

		foreach ($input['replies'] as $number => $reply) {
			fwrite($client, str_replace('{tag}', $tag, $reply) . "\r\n");

			if (preg_match('/(STARTTLS|STLS)$/', $line) && preg_match('/^(220|\+OK|\S+ OK)/', $reply)) {
				$log('TLS ' . (int) stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER));
			}

			// a null as the next reply closes the connection at once
			$line = in_array(null, array_slice($input['replies'], $number + 1, 1), true) ? false : fgets($client);

			if ($line === false) {
				fclose($client);
				break;
			}

			$line = trim($line);
			$log($line);

			if (preg_match('/^(A\d+) /', $line, $match)) {
				$tag = $match[1];
			}
		}

		usleep(200000);
		PHP, ['replies' => $replies, 'tls' => $tls]);
}
