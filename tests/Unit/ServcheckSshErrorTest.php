<?php

require_once dirname(__DIR__, 2) . '/includes/test_ssh.php';

it('preserves an available SSH diagnostic', function () {
	$client = new class {
		public function getLastError(): string {
			return 'Disconnected by server';
		}
	};
	expect(servcheck_ssh_error($client, 'SSH operation failed'))->toBe('Disconnected by server');
});

it('provides a diagnostic for a client without getLastError', function () {
	expect(servcheck_ssh_error(new stdClass(), 'SSH authentication failed'))->toBe('SSH authentication failed');
});
