<?php

require_once dirname(__DIR__, 2) . '/includes/test_ssh.php';

function servcheck_test_class_lookup(array $available): callable {
	return static fn(string $class): bool => in_array($class, $available, true);
}

/**
 * Identify the actual transport for the client and key integration checks.
 *
 * @return int Installed major version, or zero if unavailable.
 */
function servcheck_test_installed_ssh_version(): int {
	// A preceding transport test can have aliased the missing library to our fake.
	return servcheck_phpseclib_version(static function (string $class): bool {
		return class_exists($class) && !is_a($class, ServcheckFixtureSshClient::class, true);
	});
}

it('prefers phpseclib 3 when both versions are installed', function () {
	expect(servcheck_phpseclib_version(servcheck_test_class_lookup([\phpseclib3\Net\SSH2::class, \phpseclib4\Net\SSH2::class])))->toBe(3);
});

it('uses phpseclib 4 when version 3 is not installed', function () {
	expect(servcheck_phpseclib_version(servcheck_test_class_lookup([\phpseclib4\Net\SSH2::class])))->toBe(4);
});

it('reports no supported phpseclib when neither version is installed', function () {
	expect(servcheck_phpseclib_version(servcheck_test_class_lookup([])))->toBe(0);
});

it('builds the SSH2 and SFTP clients from the phpseclib version Cacti loads', function () {
	$version = servcheck_test_installed_ssh_version();

	if ($version === 0) {
		$this->markTestSkipped('Cacti does not provide phpseclib');
	}

	expect(servcheck_ssh_client($version, 'command', '127.0.0.1', 22, 2))->toBeInstanceOf("phpseclib$version\\Net\\SSH2")
		->and(servcheck_ssh_client($version, 'sftp', '127.0.0.1', 22, 2))->toBeInstanceOf("phpseclib$version\\Net\\SFTP");
});

it('loads private keys with and without a passphrase through the loaded phpseclib', function () {
	$version = servcheck_test_installed_ssh_version();

	if ($version === 0) {
		$this->markTestSkipped('Cacti does not provide phpseclib');
	}

	$ec  = "phpseclib$version\\Crypt\\EC";
	$key = $ec::createKey('Ed25519');

	expect(servcheck_ssh_load_key($version, $key->toString('OpenSSH'), null))->toBeInstanceOf("phpseclib$version\\Crypt\\Common\\PrivateKey")
		->and(servcheck_ssh_load_key($version, $key->withPassword('fixture')->toString('PKCS8'), 'fixture'))->toBeInstanceOf("phpseclib$version\\Crypt\\Common\\PrivateKey");

	expect(fn() => servcheck_ssh_load_key($version, 'not a key', null))->toThrow("phpseclib$version\\Exception\\NoKeyLoadedException");
});

it('reports the phpseclib 3 transport diagnostic', function () {
	$client = new class {
		public function getLastError(): string {
			return 'Disconnected by server';
		}
	};

	expect(servcheck_ssh_error($client, 3, 'SSH operation failed'))->toBe('Disconnected by server');
});

it('falls back to a generic diagnostic for phpseclib 4, which has no getLastError', function () {
	expect(servcheck_ssh_error(new stdClass(), 4, 'SSH authentication failed'))->toBe('SSH authentication failed');
});

it('reports a missing phpseclib without attempting a connection', function () {
	expect(ssh_try(['type' => 'ssh_command', 'hostname' => 'fixture.invalid:22', 'duration_trigger' => 2], 0)['error'])->toBe('SSH requires phpseclib 3 or 4');
});

it('runs commands and SFTP listings through the phpseclib version that Cacti does not ship', function () {
	// Fixtures stand in for whichever version is absent, so both API paths run in one process.
	$version = match (true) {
		!class_exists(\phpseclib3\Net\SSH2::class) => 3,
		!class_exists(\phpseclib4\Net\SSH2::class) => 4,
		default                                    => 0,
	};
	if ($version === 0) {
		$this->markTestSkipped('Both phpseclib versions are installed');
	}

	class_alias(ServcheckFixtureSshClient::class, "phpseclib$version\\Net\\SSH2");
	class_alias(ServcheckFixtureSshClient::class, "phpseclib$version\\Net\\SFTP");
	class_alias(ServcheckFixtureKeyLoader::class, "phpseclib$version\\Crypt\\PublicKeyLoader");
	class_alias(ServcheckFixtureKeyError::class, "phpseclib$version\\Exception\\NoKeyLoadedException");

	require_once dirname(__DIR__, 2) . '/includes/functions.php';

	$saved = [$GLOBALS['__test_user_settings'] ?? null, $GLOBALS['__test_db_fetch_row_prepared_return'] ?? null, $GLOBALS['__test_db_fetch_cell_prepared_return'] ?? null];
	$GLOBALS['__test_user_settings']['servcheck_key'] = base64_encode(random_bytes(32));

	$test = [
		'hostname' => 'fixture.invalid:22', 'duration_trigger' => 2, 'cred_id' => 1,
		'ssh_command' => 'fixture command', 'path' => '/fixture', 'search' => 'READY',
		'search_failed' => '', 'search_maint' => '',
	];
	$password = bin2hex(random_bytes(12));
	$records  = [
		['userpass', ['username' => 'fixture', 'password' => $password], true],
		['sshkey', ['ssh_username' => 'fixture', 'sshkey' => 'sample'], true],
		['sshkey', ['ssh_username' => 'fixture', 'sshkey' => 'sample', 'sshkey_passphrase' => 'sample'], true],
		['userpass', ['username' => 'denied', 'password' => $password], false],
		['sshkey', ['ssh_username' => 'denied', 'sshkey' => 'sample'], false],
		['sshkey', ['ssh_username' => 'fixture', 'sshkey' => 'bad format'], false],
	];

	try {
		foreach ($records as [$type, $record, $valid]) {
			$GLOBALS['__test_db_fetch_row_prepared_return']  = ['type' => $type];
			$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential($record);

			foreach (['ssh_command', 'ssh_sftp'] as $protocol) {
				$result = ssh_try($test + ['type' => $protocol], $version);

				expect($result['result'])->toBe($valid ? 'ok' : 'error');
				if ($valid) {
					expect($result['data'])->toBe('READY');
				} else {
					expect($result['error'])->not->toBe('');
				}
			}
		}

		$GLOBALS['__test_db_fetch_row_prepared_return']  = ['type' => 'userpass'];
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential(['username' => 'fixture', 'password' => $password]);
		$test['path'] = '/missing';

		expect(ssh_try($test + ['type' => 'ssh_sftp'], $version)['error'])->toBe('SSH operation failed');

		$pinned = ssh_try($test + ['type' => 'ssh_command', 'ssh_hostkey' => 'SHA256:' . str_repeat('A', 43)], $version);

		expect($pinned['result'])->toBe('error')
			->and($pinned['error'])->toContain('SSH host key mismatch');
	} finally {
		[$GLOBALS['__test_user_settings'], $GLOBALS['__test_db_fetch_row_prepared_return'], $GLOBALS['__test_db_fetch_cell_prepared_return']] = $saved;
	}
});

final class ServcheckFixtureKeyError extends RuntimeException {}

final class ServcheckFixtureKeyLoader {
	public static function load(string $data, string|false|null $passphrase = null): object {
		if ($data !== 'sample') {
			throw new ServcheckFixtureKeyError('Unrecognized fixture key');
		}

		return new stdClass();
	}
}

final class ServcheckFixtureSshClient {
	public function __construct(string $host, int $port, int $timeout) {}
	public function enableQuietMode(): void {}
	public function setTimeout(int $timeout): void {}
	public function disconnect(): void {}
	public function getStdError(): string { return ''; }
	public function getLastError(): string { return ''; }
	public function isTimeout(): bool { return false; }
	public function login(string $user, $credential): bool { return $user === 'fixture'; }
	public function exec(string $command): string { return 'READY'; }
	public function nlist(string $path): array|false { return $path === '/fixture' ? ['READY'] : false; }
	public function getServerPublicHostKey(): string { return 'ssh-ed25519 ' . base64_encode('fixture-host-key'); }
}

it('records the host key on first use and refuses a different one before login', function () {
	$ssh         = new class () {
		public function getServerPublicHostKey(): string { return 'ssh-ed25519 ' . base64_encode('fixture-host-key'); }
	};
	$fingerprint = 'SHA256:' . rtrim(base64_encode(hash('sha256', 'fixture-host-key', true)), '=');

	$GLOBALS['__test_db_calls'] = [];
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = $fingerprint;
	$results = ['error' => ''];

	expect(servcheck_ssh_fingerprint('ssh-ed25519 ' . base64_encode('fixture-host-key')))->toBe($fingerprint)
		->and(servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => ''], $results))->toBeTrue();

	$recorded = array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => $call['fn'] === 'db_execute_prepared'));

	expect($recorded[0]['params'])->toBe([$fingerprint, 9])
		->and(servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => $fingerprint], $results))->toBeTrue()
		->and(servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => 'SHA256:' . str_repeat('A', 43)], $results))->toBeFalse()
		->and($results['error'])->toContain('SSH host key mismatch');

	// another worker recorded a different key first
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = 'SHA256:' . str_repeat('B', 43);

	expect(servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => ''], $results))->toBeFalse()
		->and($results['error'])->toContain('SSH host key mismatch');

	$GLOBALS['__test_db_execute_prepared_handler'] = fn() => false;

	try {
		expect(servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => ''], $results))->toBeFalse()
			->and($results['error'])->toBe('Cannot record the SSH host key on the main data collector');
	} finally {
		unset($GLOBALS['__test_db_execute_prepared_handler']);
	}

	// a remote data collector records the pin in the main database, or refuses without it
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = $fingerprint;

	try {
		$GLOBALS['remote_db_cnn_id'] = null;
		$offline = servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => ''], $results);

		$GLOBALS['__test_db_calls']  = [];
		$GLOBALS['remote_db_cnn_id'] = 'main';
		$online = servcheck_ssh_verify_host_key($ssh, ['id' => 9, 'ssh_hostkey' => ''], $results);
	} finally {
		unset($GLOBALS['config']['poller_id'], $GLOBALS['remote_db_cnn_id']);
	}

	$central = array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => in_array($call['fn'], ['db_execute_prepared', 'db_fetch_cell_prepared'], true)));

	expect($offline)->toBeFalse()
		->and($online)->toBeTrue()
		->and($central)->toHaveCount(2)
		->and(array_column($central, 'db_conn'))->toBe(['main', 'main']);

	$silent = new class () {
		public function getServerPublicHostKey(): bool { return false; }
	};

	expect(servcheck_ssh_fingerprint('ssh-ed25519'))->toBe('')
		->and(servcheck_ssh_verify_host_key($silent, ['id' => 9, 'ssh_hostkey' => $fingerprint], $results))->toBeFalse()
		->and($results['error'])->toBe('Cannot read the SSH host key');
});
