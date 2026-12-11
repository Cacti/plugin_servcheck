<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for plugin_servcheck_config_arrays(),
 * plugin_servcheck_draw_navigation_text(), servcheck_config_settings(),
 * servcheck_page_head(), and servcheck_replicate_out() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_current_page']     = 'graphs.php';
	$GLOBALS['__test_db_fetch_cell_return'] = '99.0';

	// Sandbox base_path so the on-page version check runs
	// servcheck_prune_files() against a throwaway tree with no
	// manifest.json (prune no-ops), never the real checkout.
	$GLOBALS['__servcheck_base_restore'] = $GLOBALS['config']['base_path'];
	$base = sys_get_temp_dir() . '/servcheck-test-' . uniqid();
	mkdir($base . '/plugins/servcheck', 0777, true);
	copy(__DIR__ . '/../../INFO', $base . '/plugins/servcheck/INFO');
	$GLOBALS['config']['base_path'] = $base;
});

afterEach(function () {
	if (isset($GLOBALS['__servcheck_base_restore'])) {
		$GLOBALS['config']['base_path'] = $GLOBALS['__servcheck_base_restore'];
	}
});

it('adds the Service Checker menu entry and skips the version check off relevant pages', function () {
	global $menu;

	$menu = array(__('Management') => array());

	plugin_servcheck_config_arrays();

	expect($menu[__('Management')])->toHaveKey('plugins/servcheck/servcheck_test.php');

	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared';
	});

	expect($writes)->toBeEmpty();
});

it('runs the version check when on a relevant page', function () {
	global $menu;

	$menu                            = array(__('Management') => array());
	$GLOBALS['__test_current_page']  = 'servcheck_test.php';

	plugin_servcheck_config_arrays();

	$realmUpdates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_realms') !== false;
	});

	expect($realmUpdates)->not->toBeEmpty();
});

it('adds the servcheck breadcrumb entries without disturbing existing ones', function () {
	$nav = plugin_servcheck_draw_navigation_text(array('other.php:' => array('title' => 'Other')));

	expect($nav)->toHaveKey('other.php:');
	expect($nav)->toHaveKey('servcheck_test.php:');
	expect($nav['servcheck_test.php:']['url'])->toBe('servcheck_test.php');
	expect($nav['servcheck_test.php:dashboard']['url'])->toBe('servcheck_test.php?action=dashboard');
});

it('registers the Servcheck settings tab and its options', function () {
	global $tabs, $settings;

	$tabs     = array();
	$settings = array();

	servcheck_config_settings();

	expect($tabs['servcheck'])->toBe('Servcheck');
	expect($settings['servcheck'])->toHaveKey('servcheck_processes');
});

it('prints the common stylesheet in the page head', function () {
	ob_start();
	servcheck_page_head();
	$output = ob_get_clean();

	expect($output)->toContain('common.css');
});

it('does not replicate when the class is not "all"', function () {
	$data = array('remote_poller_id' => 1, 'rcnn_id' => 2, 'class' => 'poller');

	$result = servcheck_replicate_out($data);

	expect($result)->toBe($data);
});

/*
 * Replicates a full ('all') sync for servcheck_replicate_out(), answering the
 * local and remote settings_user reads and the servcheck table reads.
 */
function servcheck_test_replicate($local_keys, $remote_keys, $credentials = array(), $failing_table = '') {
	$GLOBALS['__test_db_reads'] = array();

	$GLOBALS['__test_db_fetch_assoc_handler'] = function ($sql, $params, $db_conn = false) use ($local_keys, $remote_keys, $credentials, $failing_table) {
		if (str_contains($sql, 'settings_user')) {
			$GLOBALS['__test_db_reads'][] = $db_conn === false ? 'keys' : 'remote keys';

			return $db_conn === false ? $local_keys : $remote_keys;
		}

		$table = trim(substr($sql, strrpos($sql, ' ')));
		$GLOBALS['__test_db_reads'][] = $table;

		if ($table === $failing_table) {
			return false;
		}

		return $table === 'plugin_servcheck_credential' ? $credentials : array();
	};

	try {
		return servcheck_replicate_out(array('remote_poller_id' => 2, 'rcnn_id' => 'remote', 'class' => 'all'));
	} finally {
		unset($GLOBALS['__test_db_fetch_assoc_handler']);
	}
}

function servcheck_test_replicated_tables(): array {
	return array_column(array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => $call['fn'] === 'replicate_out_table')), 'table');
}

function servcheck_test_remote_deletes(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => $call['fn'] === 'db_execute_prepared' && str_contains($call['sql'], 'DELETE FROM settings_user')));
}

it('replicates and verifies the keys after reading the credentials, then drops a removed legacy key', function () {
	$key = array('user_id' => 1, 'name' => 'servcheck_key_v2', 'value' => 'new');

	unset($GLOBALS['__test_user_settings']['servcheck_key']);
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '0';

	servcheck_test_replicate(array($key), array($key), array(array('id' => 1, 'data' => 'v2:abc')));

	$replicated = array_values(array_filter($GLOBALS['__test_db_calls'], fn($call) => $call['fn'] === 'replicate_out_table'));
	$order      = array_keys(array_filter($GLOBALS['__test_db_calls'], fn($call) => ($call['table'] ?? '') === 'plugin_servcheck_credential' || str_contains($call['sql'] ?? '', 'DELETE FROM settings_user')));
	$deleted    = servcheck_test_remote_deletes();

	expect(array_search('keys', $GLOBALS['__test_db_reads'], true))->toBeGreaterThan(array_search('plugin_servcheck_credential', $GLOBALS['__test_db_reads'], true))
		->and($replicated[0]['table'])->toBe('settings_user')
		->and($replicated[0]['truncate'])->toBeFalse()
		->and($replicated[0]['data'])->toBe(array($key))
		->and($deleted)->toHaveCount(1)
		->and($deleted[0]['db_conn'])->toBe('remote')
		->and($order[0])->toBeLessThan($order[1]);
});

it('keeps the remote legacy key while the main collector or the remote credentials still need it', function (bool $local_legacy, string $remote_legacy_rows) {
	$keys = array(array('user_id' => 1, 'name' => 'servcheck_key_v2', 'value' => 'new'));

	if ($local_legacy) {
		$GLOBALS['__test_user_settings']['servcheck_key'] = 'old';
		$keys[] = array('user_id' => 1, 'name' => 'servcheck_key', 'value' => 'old');
	} else {
		unset($GLOBALS['__test_user_settings']['servcheck_key']);
	}

	$GLOBALS['__test_db_fetch_cell_prepared_return'] = $remote_legacy_rows;

	try {
		servcheck_test_replicate($keys, $keys, $local_legacy ? array(array('id' => 1, 'data' => 'legacy-cbc')) : array());
	} finally {
		unset($GLOBALS['__test_user_settings']['servcheck_key']);
	}

	expect(servcheck_test_replicated_tables())->toContain('plugin_servcheck_credential')
		->and(servcheck_test_remote_deletes())->toBe(array());
})->with(array(
	'main still has the legacy key' => array(true, '0'),
	'remote rows not yet converted' => array(false, '1'),
));

it('skips replication when the keys cannot be confirmed on the remote', function ($local, $remote, $credentials, $failing) {
	$data = array('remote_poller_id' => 2, 'rcnn_id' => 'remote', 'class' => 'all');

	expect(servcheck_test_replicate($local, $remote, $credentials, $failing))->toBe($data)
		->and(servcheck_test_replicated_tables())->not->toContain('plugin_servcheck_credential')
		->and(servcheck_test_remote_deletes())->toBe(array());
})->with(array(
	'local key read fails'        => array(false, array(), array(), ''),
	'table read fails'            => array(array(), array(), array(), 'plugin_servcheck_credential'),
	'legacy key already removed'  => array(array(array('user_id' => 1, 'name' => 'servcheck_key_v2', 'value' => 'new')), array(), array(array('id' => 1, 'data' => 'legacy-cbc')), ''),
	'remote key read fails'       => array(array(array('user_id' => 1, 'name' => 'servcheck_key_v2', 'value' => 'new')), false, array(), ''),
	'remote key does not match'   => array(array(array('user_id' => 1, 'name' => 'servcheck_key_v2', 'value' => 'new')), array(array('name' => 'servcheck_key_v2', 'value' => 'stale')), array(), ''),
));
