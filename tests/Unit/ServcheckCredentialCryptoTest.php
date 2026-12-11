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
 * Credential encryption: the AES-256-GCM format, reading the pre-1.0
 * AES-256-CBC format, and the upgrade that re-encrypts old credentials.
 */

beforeAll(function () {
	servcheck_test_load(__DIR__ . '/../../includes/arrays.php');
	servcheck_test_load(__DIR__ . '/../../includes/functions.php');
});

beforeEach(function () {
	$GLOBALS['__test_user_settings'] = [];
	$GLOBALS['__test_db_calls']      = [];
});

afterEach(function () {
	unset($GLOBALS['__test_db_fetch_assoc_handler']);
});

function servcheck_test_legacy_encrypt(array $cred, string $key): string {
	$iv = random_bytes((int) openssl_cipher_iv_length(SERVCHECK_CIPHER));

	return base64_encode($iv . openssl_encrypt((string) json_encode($cred), SERVCHECK_CIPHER, $key, OPENSSL_RAW_DATA, $iv));
}

it('encrypts with a random 32-byte key and authenticated encryption', function () {
	$data = servcheck_encrypt_credential(['username' => 'u', 'password' => 'p']);
	$key  = base64_decode($GLOBALS['__test_user_settings']['servcheck_key_v2'], true);

	expect($data)->toStartWith('v2:')
		->and(strlen($key))->toBe(32)
		->and(servcheck_decrypt_credential_data($data))->toBe(['username' => 'u', 'password' => 'p']);
});

it('rejects credential data that was altered', function () {
	$raw     = base64_decode(substr(servcheck_encrypt_credential(['password' => 'p']), 3), true);
	$raw[30] = chr(ord($raw[30]) ^ 1);

	expect(servcheck_decrypt_credential_data('v2:' . base64_encode($raw)))->toBeNull()
		->and(servcheck_decrypt_credential_data('v2:' . base64_encode('short')))->toBeNull();
});

it('reports a missing key instead of creating one when decrypting', function () {
	$data = servcheck_encrypt_credential(['password' => 'p']);

	$GLOBALS['__test_user_settings'] = [];

	expect(servcheck_decrypt_credential_data($data))->toBeFalse()
		->and($GLOBALS['__test_user_settings'])->toBe([]);
});

it('re-encrypts pre-1.0 credentials and drops the old key once none need it', function () {
	$legacy = random_bytes(32);
	$GLOBALS['__test_user_settings']['servcheck_key'] = base64_encode($legacy);

	$current = servcheck_encrypt_credential(['password' => 'current']);
	$GLOBALS['__test_db_fetch_assoc_handler'] = fn() => [
		['id' => 1, 'data' => servcheck_test_legacy_encrypt(['password' => 'old'], $legacy)],
		['id' => 2, 'data' => $current],
	];

	$failed  = servcheck_reencrypt_credentials();
	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => $call['fn'] === 'db_execute_prepared'));

	expect($failed)->toBe(0)
		->and($updates)->toHaveCount(2)
		->and($updates[0]['params'][1])->toBe(1)
		->and(servcheck_decrypt_credential_data($updates[0]['params'][0]))->toBe(['password' => 'old'])
		->and($updates[1]['sql'])->toContain('DELETE FROM settings_user')
		->and($updates[1]['params'])->toBe(['servcheck_key']);
});

it('keeps the old key while a credential cannot be re-encrypted', function () {
	$GLOBALS['__test_user_settings']['servcheck_key'] = base64_encode(random_bytes(32));
	$GLOBALS['__test_db_fetch_assoc_handler']         = fn() => [['id' => 3, 'data' => 'not a credential']];

	expect(servcheck_reencrypt_credentials())->toBe(1)
		->and(array_filter($GLOBALS['__test_db_calls'], fn($call) => $call['fn'] === 'db_execute_prepared'))->toBe([]);
});
