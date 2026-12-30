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
 * The result of a mail check by the replies of the server, and the commands
 * the check sends to sign in and to start TLS, against a local server.
 */

require_once __DIR__ . '/../test-servers.php';

beforeAll(function () {
	foreach (['arrays', 'functions', 'test_mail'] as $file) {
		servcheck_test_load(__DIR__ . '/../../includes/' . $file . '.php');
	}
});

beforeEach(function () {
	$GLOBALS['__test_user_settings']['servcheck_key_v2']             = base64_encode(str_repeat('k', 32));
	$GLOBALS['__test_config_options']['servcheck_test_max_duration'] = 5;
	$GLOBALS['__test_db_fetch_cell_prepared_return']                 = servcheck_encrypt_credential(['username' => 'us"er', 'password' => 'secret']);
	$GLOBALS['__test_db_fetch_row_prepared_return']                  = ['id' => 5, 'type' => 'userpass'];

	$this->server = null;

	$this->run = function (string $type, array $replies, bool $login = false, bool $tls = false): array {
		$this->server = servcheck_test_mail_server($replies, $tls);

		$results = mail_try([
			'type'      => $type, 'hostname' => '127.0.0.1:' . $this->server['port'], 'cred_id' => $login ? 5 : 0, 'ca_id' => 0, 'duration_trigger' => 0,
			'checkcert' => '', 'certexpirenotify' => '', 'search' => '', 'search_failed' => '', 'search_maint' => ''
		]);

		// let the server record the last command
		usleep(100000);

		return $results;
	};
});

afterEach(function () {
	if ($this->server !== null) {
		servcheck_test_server_stop($this->server);
	}

	$GLOBALS['__test_db_fetch_row_prepared_return']  = [];
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	$GLOBALS['__test_config_options']                = [];
});

$plain  = base64_encode("\0us\"er\0secret");
$user   = base64_encode('us"er');
$secret = base64_encode('secret');

it('signs in and sends the commands of the protocol', function (string $type, bool $login, bool $tls, array $replies, array $commands) {
	$results = ($this->run)($type, $replies, $login, $tls);

	expect(servcheck_test_server_log($this->server))->toBe($commands)
		->and($results['error'])->toBe('Some data returned')
		->and($results['result'])->toBe('ok');
})->with([
	'SMTP' => ['mail_smtp', false, false,
		['220 mx ESMTP', "250-mx\r\n250 SIZE", '221 bye'],
		['EHLO servcheck.cacti.net', 'QUIT']],
	'SMTP server without EHLO' => ['mail_smtp', false, false,
		['220 mx', '502 unknown command', '250 mx', '221 bye'],
		['EHLO servcheck.cacti.net', 'HELO servcheck.cacti.net', 'QUIT']],
	'SMTPS without login' => ['mail_smtps', false, true,
		['220 mx ESMTP', '221 bye'],
		['QUIT']],
	'SMTPS login' => ['mail_smtps', true, true,
		['220 mx ESMTP', "250-mx\r\n250 AUTH PLAIN LOGIN", '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok', '221 bye'],
		['EHLO localhost', 'AUTH LOGIN', $user, $secret, 'QUIT']],
	'SMTPS login, only PLAIN offered' => ['mail_smtps', true, true,
		['220 mx ESMTP', "250-mx\r\n250 AUTH PLAIN", '235 ok', '221 bye'],
		['EHLO localhost', 'AUTH PLAIN ' . $plain, 'QUIT']],
	'SMTP STARTTLS login' => ['mail_smtptls', true, false,
		['220 mx ESMTP', "250-mx\r\n250 STARTTLS", '220 go', "250-mx\r\n250 AUTH LOGIN", '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok', '221 bye'],
		['EHLO servcheck.cacti.net', 'STARTTLS', 'TLS 1', 'EHLO servcheck.cacti.net', 'AUTH LOGIN', $user, $secret, 'QUIT']],
	'POP3 login' => ['mail_pop3', true, false,
		['+OK ready', '+OK', '+OK', '+OK 2 320', '+OK bye'],
		['USER us"er', 'PASS secret', 'STAT', 'QUIT']],
	'POP3 STARTTLS' => ['mail_pop3tls', false, false,
		['+OK ready', '+OK begin', '+OK bye'],
		['STLS', 'TLS 1', 'QUIT']],
	'IMAP without login' => ['mail_imap', false, false,
		['* OK ready', '{tag} OK bye'],
		['A1000 LOGOUT']],
	'IMAP AUTH=PLAIN' => ['mail_imap', true, false,
		['* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN AUTH=LOGIN] ready', "* CAPABILITY IMAP4rev1 AUTH=PLAIN AUTH=LOGIN\r\n{tag} OK", '+ ', '{tag} OK in', "* 1 EXISTS\r\n{tag} OK done", '{tag} OK bye'],
		['A005 CAPABILITY', 'A010 AUTHENTICATE PLAIN', $plain, 'A020 SELECT INBOX', 'A1000 LOGOUT']],
	'IMAP AUTH=LOGIN' => ['mail_imaps', true, true,
		['* OK ready', "* CAPABILITY IMAP4rev1 AUTH=LOGIN\r\n{tag} OK", '+ VXNlcm5hbWU6', '+ UGFzc3dvcmQ6', '{tag} OK in', "* 1 EXISTS\r\n{tag} OK done", '{tag} OK bye'],
		['A005 CAPABILITY', 'A010 AUTHENTICATE LOGIN', $user, $secret, 'A020 SELECT INBOX', 'A1000 LOGOUT']],
	'IMAP PREAUTH' => ['mail_imap', true, false,
		['* PREAUTH ready', "* 1 EXISTS\r\n{tag} OK done", '{tag} OK bye'],
		['A020 SELECT INBOX', 'A1000 LOGOUT']],
	'IMAP LOGIN command' => ['mail_imap', true, false,
		['* OK ready', "* CAPABILITY IMAP4rev1\r\n{tag} OK", '{tag} OK in', "* 1 EXISTS\r\n{tag} OK done", '{tag} OK bye'],
		['A005 CAPABILITY', 'A010 LOGIN "us\"er" "secret"', 'A020 SELECT INBOX', 'A1000 LOGOUT']],
	'IMAP STARTTLS login' => ['mail_imaptls', true, false,
		['* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] ready', '{tag} OK begin', "* CAPABILITY IMAP4rev1 AUTH=PLAIN\r\n{tag} OK", '+ ', '{tag} OK in', "* 1 EXISTS\r\n{tag} OK done", '{tag} OK bye'],
		['A002 STARTTLS', 'TLS 1', 'A005 CAPABILITY', 'A010 AUTHENTICATE PLAIN', $plain, 'A020 SELECT INBOX', 'A1000 LOGOUT']],
]);

it('reports a refused step as an error with the reply of the server', function (string $type, bool $login, array $replies, string $error) {
	$results = ($this->run)($type, $replies, $login, in_array($type, ['mail_smtps', 'mail_imaps', 'mail_pop3s'], true));

	expect($results['result'])->toBe('error')
		->and($results['error'])->toBe($error)
		->and($results['result_search'])->toBe('not tested');
})->with([
	'SMTP not available' => ['mail_smtp', false, ['421 4.3.2 Service not available'], 'Mail server refused the connection: 421 4.3.2 Service not available'],
	'SMTP no service'    => ['mail_smtp', false, ['554 no'], 'Mail server refused the connection: 554 no'],
	'SMTPS no service'   => ['mail_smtps', false, ['554 no'], 'Mail server refused the connection: 554 no'],
	'SMTP EHLO'          => ['mail_smtp', false, ['220 mx', '550 go away'], 'Mail server refused EHLO: 550 go away'],
	'SMTP STARTTLS'      => ['mail_smtptls', false, ['220 mx', '250 mx', '454 no TLS'], 'Mail server refused STARTTLS: 454 no TLS'],
	'SMTPS login'        => ['mail_smtps', true, ['220 mx', '250 AUTH LOGIN', '334 x', '334 x', '535 5.7.8 failed'], 'Mail server refused the login: 535 5.7.8 failed'],
	'SMTPS AUTH PLAIN'   => ['mail_smtps', true, ['220 mx', '250 AUTH PLAIN', '535 5.7.8 failed'], 'Mail server refused the login: 535 5.7.8 failed'],
	'SMTPS AUTH'         => ['mail_smtps', true, ['220 mx', '250 mx', '503 no AUTH'], 'Mail server refused the login: 503 no AUTH'],
	'SMTPS login reply'  => ['mail_smtps', true, ['220 mx', '250 AUTH PLAIN', '250 ok'], 'Mail server refused the login: 250 ok'],
	'POP3 greeting'      => ['mail_pop3', false, ['-ERR busy'], 'Mail server refused the connection: -ERR busy'],
	'POP3S greeting'     => ['mail_pop3s', false, ['-ERR busy'], 'Mail server refused the connection: -ERR busy'],
	'POP3 STARTTLS'      => ['mail_pop3tls', false, ['+OK', '-ERR no TLS'], 'Mail server refused STARTTLS: -ERR no TLS'],
	'POP3 user'          => ['mail_pop3', true, ['+OK', '-ERR no'], 'Mail server refused the login: -ERR no'],
	'POP3 password'      => ['mail_pop3', true, ['+OK', '+OK', '-ERR [AUTH] failed'], 'Mail server refused the login: -ERR [AUTH] failed'],
	'POP3 mailbox'       => ['mail_pop3', true, ['+OK', '+OK', '+OK', '-ERR locked'], 'Mail server refused STAT: -ERR locked'],
	'IMAP greeting'      => ['mail_imap', false, ['* BYE busy'], 'Mail server refused the connection: * BYE busy'],
	'IMAP STARTTLS'      => ['mail_imaptls', false, ['* OK', '{tag} BAD no TLS'], 'Mail server refused STARTTLS: A002 BAD no TLS'],
	'IMAP capability'    => ['mail_imap', true, ['* OK', '{tag} BAD no'], 'Mail server refused CAPABILITY: A005 BAD no'],
	'IMAP mechanism'     => ['mail_imap', true, ['* OK', "* CAPABILITY AUTH=PLAIN\r\n{tag} OK", '{tag} NO off'], 'Mail server refused the login: A010 NO off'],
	'IMAP login'         => ['mail_imap', true, ['* OK', "* CAPABILITY AUTH=PLAIN\r\n{tag} OK", '+', '{tag} NO failed'], 'Mail server refused the login: A010 NO failed'],
	'IMAP no login'      => ['mail_imap', true, ['* OK', "* CAPABILITY LOGINDISABLED\r\n{tag} OK"], 'Mail server offers no supported login method'],
	'IMAP mailbox'       => ['mail_imap', true, ['* OK', "* CAPABILITY AUTH=PLAIN\r\n{tag} OK", '+', '{tag} OK', '{tag} NO none'], 'Mail server refused SELECT INBOX: A020 NO none'],
	'control characters' => ['mail_smtp', false, ["554 a\x01b\xffc"], 'Mail server refused the connection: 554 a?b?c'],
]);

it('keeps the replies of a refused login', function () {
	$results = ($this->run)('mail_pop3', ['+OK hello', '+OK', '-ERR failed'], true);

	expect($results['data'])->toContain('+OK hello')->toContain('-ERR failed');
});

it('reports a server that closes the connection', function (string $type, bool $login, array $replies) {
	$results = ($this->run)($type, $replies, $login, $type == 'mail_smtps');

	expect($results['result'])->toBe('error')
		->and($results['error'])->toBe('Mail server closed the connection');
})->with([
	'before a reply'    => ['mail_imap', true, ['* OK', "* CAPABILITY AUTH=PLAIN\r\n{tag} OK"]],
	'in the login'      => ['mail_smtps', true, ['220 mx', '250 AUTH PLAIN', '235-ok', null]],
	'in the greeting'   => ['mail_smtps', false, ['220-mx', null]],
	'in the EHLO reply' => ['mail_smtp', false, ['220 mx', "250-mx\r\n250-SIZE", null]],
]);

it('takes a line without its end as a closed connection', function (string $reply) {
	$data = '';

	expect(static function () use ($reply, &$data) {
		servcheck_mail_reply($data, $reply, 'the login', '235', '+OK');
	})->toThrow(RuntimeException::class, 'Mail server closed the connection');

	expect($data)->toBe($reply);
})->with(['235 o', '+OK']);
