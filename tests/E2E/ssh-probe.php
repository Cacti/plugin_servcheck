<?php
/**
 * Run inside a disposable Cacti Docker installation with ServCheck enabled.
 * The loopback SSH fixture must allow the supplied user to list a directory
 * containing READY. Run once with each supported phpseclib autoloader.
 */
if (PHP_SAPI !== 'cli' || getenv('SERVCHECK_SSH_E2E') !== '1') {
	exit(2);
}

require dirname(__DIR__, 4) . '/include/cli_check.php';
require_once dirname(__DIR__, 2) . '/includes/arrays.php';
require_once dirname(__DIR__, 2) . '/includes/test_ssh.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

$user = getenv('SERVCHECK_SSH_USER');
$port = filter_var(getenv('SERVCHECK_SSH_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
$path = getenv('SERVCHECK_SSH_PATH');
if (!$user || !$port || !$path) {
	throw new RuntimeException('Set SERVCHECK_SSH_USER, SERVCHECK_SSH_PORT and SERVCHECK_SSH_PATH for the fixture.');
}

function servcheck_fixture_secret(string $variable): string {
	$file = getenv($variable);
	if (!$file || !is_readable($file)) {
		throw new RuntimeException("Set $variable to a readable fixture file.");
	}
	return file_get_contents($file);
}

$password = rtrim(servcheck_fixture_secret('SERVCHECK_SSH_PASSWORD_FILE'), "\r\n");
$credentials = [
	'password' => ['userpass', ['username' => $user, 'password' => $password], true],
	'key' => ['sshkey', ['ssh_username' => $user, 'sshkey' => servcheck_fixture_secret('SERVCHECK_SSH_KEY_FILE')], true],
	'rejected password' => ['userpass', ['username' => $user, 'password' => bin2hex(random_bytes(20))], false],
];
$test = [
	'duration_trigger' => 5, 'hostname' => '127.0.0.1:' . $port, 'ssh_command' => 'printf READY',
	'search' => 'READY', 'search_maint' => '', 'search_failed' => '', 'path' => $path,
];

$_SESSION['sess_user_id'] = 1;
foreach ($credentials as $label => [$type, $credential, $success]) {
	$name = 'e2e-' . bin2hex(random_bytes(8));
	if (!db_execute_prepared('INSERT INTO plugin_servcheck_credential (name, type, data) VALUES (?, ?, ?)',
		[$name, $type, servcheck_encrypt_credential($credential)])) {
		throw new RuntimeException('Could not create a fixture credential.');
	}
	$id = db_fetch_insert_id();
	try {
		foreach (['ssh_command', 'ssh_sftp'] as $protocol) {
			$result = ssh_try($test + ['type' => $protocol, 'cred_id' => $id]);
			$ok = $success
				? $result['result'] === 'ok' && $result['result_search'] === 'ok' && str_contains($result['data'], 'READY')
				: $result['result'] === 'error' && $result['error'] !== '';
			if (!$ok) {
				throw new RuntimeException("$protocol with $label returned an unexpected result.");
			}
			echo "$protocol with $label passed.\n";
		}
	} finally {
		db_execute_prepared('DELETE FROM plugin_servcheck_credential WHERE id = ? AND name = ?', [$id, $name]);
	}
}
