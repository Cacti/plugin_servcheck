<?php

require_once dirname(__DIR__, 2) . '/includes/test_ssh.php';

function servcheck_test_class_lookup(array $available): callable {
	return static fn(string $class): bool => in_array($class, $available, true);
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
	$version = servcheck_phpseclib_version();
	if ($version === 0) {
		$this->markTestSkipped('Cacti does not provide phpseclib');
	}

	expect(servcheck_ssh_client($version, 'command', '127.0.0.1', 22, 2))->toBeInstanceOf("phpseclib$version\\Net\\SSH2")
		->and(servcheck_ssh_client($version, 'sftp', '127.0.0.1', 22, 2))->toBeInstanceOf("phpseclib$version\\Net\\SFTP");
});

it('loads private keys with and without a passphrase through the loaded phpseclib', function () {
	$version = servcheck_phpseclib_version();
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
