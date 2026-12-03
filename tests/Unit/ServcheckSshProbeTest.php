<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ServcheckSshProbeTest extends TestCase {
	public static function libraries(): array {
		return [['phpseclib3'], ['phpseclib4'], [null]];
	}

	#[DataProvider('libraries')]
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testProbeReportsLibraryAndTransportOutcomes(?string $library): void {
		require_once dirname(__DIR__, 2) . '/includes/arrays.php';
		require_once dirname(__DIR__, 2) . '/includes/test_ssh.php';
		require_once dirname(__DIR__, 2) . '/includes/functions.php';

		// A worker sees exactly one installed library (or neither), regardless of the host's vendor tree.
		foreach (spl_autoload_functions() as $loader) {
			spl_autoload_unregister($loader);
			spl_autoload_register(static function ($class) use ($loader) {
				if (!str_starts_with($class, 'phpseclib')) {
					$loader($class);
				}
			});
		}
		$test = [
			'hostname' => 'fixture.invalid:22', 'duration_trigger' => 2, 'cred_id' => 1,
			'ssh_command' => 'fixture command', 'path' => '/fixture', 'search' => 'READY',
			'search_failed' => '', 'search_maint' => '',
		];
		if ($library === null) {
			self::assertSame('SSH requires phpseclib 3 or 4', ssh_try($test + ['type' => 'ssh_command'])['error']);
			return;
		}
		class_alias(ServcheckFixtureSshClient::class, $library . '\\Net\\SSH2');
		class_alias(ServcheckFixtureSshClient::class, $library . '\\Net\\SFTP');
		class_alias(ServcheckFixtureKeyLoader::class, $library . '\\Crypt\\PublicKeyLoader');
		class_alias(ServcheckFixtureKeyError::class, $library . '\\Exception\\NoKeyLoadedException');
		$GLOBALS['__test_user_settings']['servcheck_key'] = base64_encode(random_bytes(32));
		$password = bin2hex(random_bytes(12));
		$records = [
			['userpass', ['username' => 'fixture', 'password' => $password], true],
			['sshkey', ['ssh_username' => 'fixture', 'sshkey' => 'sample'], true],
			['sshkey', ['ssh_username' => 'fixture', 'sshkey' => 'sample', 'sshkey_passphrase' => 'sample'], true],
			['userpass', ['username' => 'denied', 'password' => $password], false],
			['sshkey', ['ssh_username' => 'denied', 'sshkey' => 'sample'], false],
			['sshkey', ['ssh_username' => 'fixture', 'sshkey' => 'bad format'], false],
		];
		foreach ($records as [$type, $record, $valid]) {
			$GLOBALS['__test_db_fetch_row_prepared_return'] = ['type' => $type];
			$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential($record);
			foreach (['ssh_command', 'ssh_sftp'] as $protocol) {
				$result = ssh_try($test + ['type' => $protocol]);
				self::assertSame($valid ? 'ok' : 'error', $result['result'], "$library $protocol $type");
				if ($valid) {
					self::assertSame('READY', $result['data']);
				} else {
					self::assertNotSame('', $result['error']);
				}
			}
		}
		$GLOBALS['__test_db_fetch_row_prepared_return'] = ['type' => 'userpass'];
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = servcheck_encrypt_credential(['username' => 'fixture', 'password' => $password]);
		$test['path'] = '/missing';
		self::assertSame('SSH operation failed', ssh_try($test + ['type' => 'ssh_sftp'])['error']);
	}
}

final class ServcheckFixtureKeyError extends RuntimeException {}

final class ServcheckFixtureKeyLoader {
	public static function load(string $data, ?string $passphrase = null): object {
		if ($data !== 'sample') {
			throw new ServcheckFixtureKeyError('Unrecognized fixture key');
		}
		return new stdClass();
	}
}

final class ServcheckFixtureSshClient {
	public function enableQuietMode(): void {}
	public function setTimeout(int $timeout): void {}
	public function disconnect(): void {}
	public function getStdError(): string { return ''; }
	public function isTimeout(): bool { return false; }
	public function login(string $user, $credential): bool { return $user === 'fixture'; }
	public function exec(string $command): string { return 'READY'; }
	public function nlist(string $path): array|false { return $path === '/fixture' ? ['READY'] : false; }
}
