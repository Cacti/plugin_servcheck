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
 | about.php and/or the AUTHORS file for specific developer information.    |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The FTP, SCP and MQTT checks hand the stored login to cURL inside the URL.
 * Any character the URL syntax uses, such as a slash in a password, must
 * arrive at the server unchanged and must not change which host is contacted.
 */

beforeAll(function () {
	servcheck_test_load(__DIR__ . '/../../includes/arrays.php');
	servcheck_test_load(__DIR__ . '/../../includes/functions.php');
	servcheck_test_load(__DIR__ . '/../../includes/test_mqtt.php');
});

afterEach(function () {
	$GLOBALS['__test_db_fetch_row_prepared_return']  = array();
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	$GLOBALS['__test_config_options']                = array();
});

dataset('url credentials', [
	'plain'             => ['user', 'secret'],
	'at sign'           => ['us@er', 'p@ss'],
	'slash in password' => ['user', '12/x'],
	'slash in username' => ['us/er', 'secret'],
	'question mark'     => ['user', 'a?b'],
	'hash'              => ['user', 'a#b'],
	'percent sequence'  => ['user', 'p%41q'],
	'colon'             => ['us:er', 'p:w'],
	'space and plus'    => ['us er', 'a+b c'],
]);

it('keeps the host and the login apart for any character', function ($username, $password) {
	$url = parse_url('scp://' . servcheck_url_credential($username, $password) . 'files.example.org:22/file');

	expect($url['host'] ?? null)->toBe('files.example.org')
		->and($url['port'] ?? null)->toBe(22)
		->and($url['path'] ?? null)->toBe('/file')
		->and(rawurldecode($url['user']))->toBe($username)
		->and(rawurldecode($url['pass']))->toBe($password);
})->with('url credentials');

it('sends the stored login unchanged to the MQTT server', function ($username, $password) {
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 1;
	$GLOBALS['__test_db_fetch_cell_prepared_return']                 = servcheck_encrypt_credential(['username' => $username, 'password' => $password]);
	$GLOBALS['__test_db_fetch_row_prepared_return']                  = ['id' => 5, 'type' => 'userpass'];

	// the system accepts the connection and keeps what cURL sends until it is read below
	$server = stream_socket_server('tcp://127.0.0.1:0');

	mqtt_try([
		'type'             => 'mqtt_mqtt',
		'hostname'         => stream_socket_get_name($server, false),
		'path'             => '/topic',
		'cred_id'          => 5,
		'duration_trigger' => 0,
	]);

	$client = @stream_socket_accept($server, 0);

	expect($client)->not->toBeFalse();

	expect(fread($client, 1024))->toContain(pack('n', strlen($username)) . $username . pack('n', strlen($password)) . $password);
})->with('url credentials')->skip(!in_array('mqtt', curl_version()['protocols'], true), 'This cURL has no MQTT support.');
