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
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for the Intropage panel registration (includes/intropage.php).
 * The dashboard memoizes its queries per Site scope for the request, so each
 * rendering test uses a Site scope of its own.
 */

if (!function_exists('save_panel_result')) {
	function save_panel_result(array $panel, int $user_id = 0): void {
		$GLOBALS['__test_panel_results'][] = ['panel' => $panel, 'user_id' => $user_id];
	}
}

/**
 * Stub Intropage's registration API for panels with the plugin installed.
 *
 * @return void
 */
function servcheck_intropage_test_stub_api(): void {
	if (!function_exists('intropage_register_panel')) {
		function intropage_register_panel(array $panel) {
			$GLOBALS['__test_intropage']['registered'][] = $panel['panel_id'];
			$GLOBALS['__test_intropage']['enabled'][$panel['panel_id']] = $panel['enabled'];

			return in_array($panel['panel_id'], $GLOBALS['__test_intropage']['reject'] ?? [], true) ? ['rejected'] : true;
		}

		function intropage_get_panel_registrations(string $plugin = ''): array {
			return $GLOBALS['__test_intropage']['existing'] ?? [];
		}

		function intropage_unregister_panel(string $panel_id): bool {
			$GLOBALS['__test_intropage']['unregistered'][] = $panel_id;

			return true;
		}

		function intropage_unregister_plugin_panels(string $plugin): int {
			$GLOBALS['__test_intropage']['plugin_unregistered'][] = $plugin;

			return 0;
		}
	}
}

/**
 * A plugin_servcheck_test row for the stub database.
 *
 * @param int    $id     The check id.
 * @param string $name   The check name.
 * @param string $result The last result.
 *
 * @return array
 */
function servcheck_intropage_test_check(int $id, string $name, string $result = 'ok'): array {
	return [
		'id' => $id, 'name' => $name, 'type' => 'web_https', 'enabled' => 'on', 'notify' => '', 'notify_list' => 0,
		'notify_accounts' => '', 'notify_extra' => '', 'poller_id' => 1, 'hostname' => 'web' . $id . '.example.com',
		'checkcert' => '', 'last_check' => '2026-12-05 10:00:00', 'last_result' => $result, 'last_result_search' => 'not tested',
		'last_error' => '', 'last_duration' => 0.5, 'duration_trigger' => 0, 'duration_count' => 3, 'triggered_duration' => 0,
		'failures' => $result === 'ok' ? 0 : 3, 'downtrigger' => 3,
	];
}

/**
 * Make a user hold the Service Check Admin realm for the next update.
 *
 * @param int $user_id The user id.
 *
 * @return void
 */
function servcheck_intropage_test_grant_realm(int $user_id): void {
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '7';
	$GLOBALS['__test_user_realms']                   = [$user_id => [107]];
}

/**
 * Hand these checks to every query of the scoped service checks.
 *
 * @param array $checks plugin_servcheck_test rows.
 *
 * @return void
 */
function servcheck_intropage_test_checks(array $checks): void {
	$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql) use ($checks): array {
		return str_contains($sql, 'FROM plugin_servcheck_test AS t') ? $checks : [];
	};
}

/**
 * Start a fresh PHP request when optional functions or cached counts would leak
 * from a previous test. Load the same database spies used by the Pest worker.
 *
 * @param string $code Test statements that print one JSON result.
 *
 * @return mixed Decoded result from the probe.
 *
 * @throws RuntimeException If the interpreter exits unsuccessfully.
 * @throws JsonException    If the probe fails to return its result.
 */
function servcheck_test_fresh_request(string $code) {
	$bootstrap = <<<'PHP'
		require $argv[1];
		require $argv[2];
		$GLOBALS['__test_db_calls']       = [];
		$GLOBALS['__test_intropage']      = [];
		PHP;

	$command = [
		PHP_BINARY, '-r', $bootstrap . $code, '--',
		dirname(__DIR__) . '/bootstrap-unit.php',
		dirname(__DIR__, 2) . '/includes/intropage.php',
	];

	exec(implode(' ', array_map('escapeshellarg', $command)), $output, $status);

	if ($status !== 0) {
		throw new RuntimeException("Test request exited with status $status");
	}

	return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
}

beforeAll(function () {
	require_once dirname(__DIR__, 2) . '/setup.php';
	require_once dirname(__DIR__, 2) . '/includes/intropage.php';

	// the card bodies read the timespan without a browser session, as Intropage does
	servcheck_fleet_window(servcheck_intropage_window(time()));
});

beforeEach(function () {
	$GLOBALS['__test_intropage']      = [];
	$GLOBALS['__test_panel_results']  = [];
	$GLOBALS['__test_cacti_log']      = [];
	$GLOBALS['__test_db_calls']       = [];
	$GLOBALS['__test_config_options'] = [];
});

afterEach(function () {
	unset($GLOBALS['__test_db_fetch_assoc_handler'], $GLOBALS['__test_user_realms']);
});

describe('Intropage absent', function () {
	it('does nothing while Intropage is absent', function () {
		if (function_exists('intropage_register_panel')) {
			[$calls, $state] = servcheck_test_fresh_request(<<<'PHP'
				servcheck_intropage_sync(true);
				echo json_encode([$GLOBALS['__test_db_calls'], $GLOBALS['__test_intropage']]);
				PHP);
		} else {
			servcheck_intropage_sync(true);
			$calls = $GLOBALS['__test_db_calls'];
			$state = $GLOBALS['__test_intropage'];
		}

		expect($calls)->toBe([])
			->and($state)->toBe([]);
	});

	it('still forgets the sync state on uninstall', function () {
		if (function_exists('intropage_unregister_plugin_panels')) {
			[$calls, $state] = servcheck_test_fresh_request(<<<'PHP'
				servcheck_intropage_unregister();
				echo json_encode([$GLOBALS['__test_db_calls'], $GLOBALS['__test_intropage']]);
				PHP);
		} else {
			servcheck_intropage_unregister();
			$calls = $GLOBALS['__test_db_calls'];
			$state = $GLOBALS['__test_intropage'];
		}

		expect($state)->toBe([])
			->and($calls[0]['params'])->toBe(['servcheck_intropage_sync']);
	});

	it('budgets five rows without the Intropage line count', function () {
		$value = function_exists('get_panel_lines_count')
			? servcheck_test_fresh_request('echo json_encode(servcheck_intropage_lines([\'height\' => \'triple\'], 3));')
			: servcheck_intropage_lines(['height' => 'triple'], 3);

		expect($value)->toBe(5);
	});

	it('declares the site variable as a string without the Intropage type list', function () {
		$value = function_exists('intropage_registration_request_var_types')
			? servcheck_test_fresh_request('echo json_encode(servcheck_intropage_site_var_type());')
			: servcheck_intropage_site_var_type();

		expect($value)->toBe('string');
	});
});

describe('Intropage panel definitions', function () {
	it('defines one panel per dashboard card within the registration limits', function () {
		$panels = servcheck_intropage_panels();
		$ids    = array_column($panels, 'panel_id');

		expect(cacti_sizeof($panels))->toBe(cacti_sizeof(servcheck_fleet_card_catalog()))
			->and(array_unique($ids))->toBe($ids);

		foreach ($panels as $panel) {
			expect(preg_match('/^[a-z0-9_]{1,50}$/', $panel['panel_id']))->toBe(1)
				->and(is_numeric($panel['panel_id']))->toBeFalse()
				->and(strlen($panel['name']))->toBeLessThanOrEqual(30)
				->and(strlen($panel['description']))->toBeLessThanOrEqual(200)
				->and(strlen($panel['class']))->toBeLessThanOrEqual(30)
				->and(strlen($panel['update_func']))->toBeLessThanOrEqual(30)
				->and(function_exists($panel['update_func']))->toBeTrue()
				->and(strlen($panel['width']))->toBeLessThanOrEqual(20)
				->and($panel['level'])->toBe(1)
				->and($panel['request_vars'])->toBe([['name' => 'site', 'type' => servcheck_intropage_site_var_type(), 'required' => false, 'default' => '-1']]);
		}

		expect($ids)->toContain('servcheck_fleet_triggers')
			->and($ids)->toContain('servcheck_fleet_pollers');
	});

	it('gives every panel one Intropage column except the two-column Status Grid', function () {
		$panels = array_column(servcheck_intropage_panels(), null, 'panel_id');
		$widths = array_count_values(array_column($panels, 'width'));

		expect($panels['servcheck_fleet_grid']['width'])->toBe('half-panel')
			->and($widths)->toBe(['quarter-panel' => cacti_sizeof($panels) - 1, 'half-panel' => 1])
			->and(array_unique(array_column($panels, 'height')))->toBe(['normal']);
	});

	it('cuts a long translated name on a character boundary', function () {
		$clipped = servcheck_intropage_clip(str_repeat('é', 20), 30);

		expect(servcheck_intropage_clip('Status Grid', 30))->toBe('Status Grid')
			->and(strlen($clipped))->toBeLessThanOrEqual(30)
			->and(mb_check_encoding($clipped, 'UTF-8'))->toBeTrue()
			->and($clipped)->toEndWith('…');
	});

	it('declares the site variable as numeric_list only when the installed Intropage supports it', function () {
		if (!function_exists('intropage_registration_request_var_types')) {
			function intropage_registration_request_var_types(): array {
				return $GLOBALS['__test_intropage_var_types'];
			}
		}

		$GLOBALS['__test_intropage_var_types'] = ['string' => true, 'int' => true];
		$old_type = servcheck_intropage_site_var_type();
		$old_hash = servcheck_intropage_hash(servcheck_intropage_panels());

		$GLOBALS['__test_intropage_var_types']['numeric_list'] = true;
		$new_panels = servcheck_intropage_panels();

		expect($old_type)->toBe('string')
			->and(servcheck_intropage_site_var_type())->toBe('numeric_list')
			->and($new_panels[0]['request_vars'][0])->toBe(['name' => 'site', 'type' => 'numeric_list', 'required' => false, 'default' => '-1'])
			// the changed definitions change the sync hash, so the next poll re-registers
			->and(servcheck_intropage_hash($new_panels))->not->toBe($old_hash);

		$GLOBALS['__test_intropage_var_types'] = ['string' => true];
	});

	it('maps panel ids back to cards', function () {
		expect(servcheck_intropage_card_key('servcheck_fleet_offenders'))->toBe('offenders')
			->and(servcheck_intropage_card_key('servcheck_fleet_nope'))->toBe('')
			->and(servcheck_intropage_card_key('mikrotik_fleet_overview'))->toBe('');
	});
});

describe('Intropage sync', function () {
	it('skips an unchanged, complete registration unless forced', function () {
		servcheck_intropage_test_stub_api();

		$panels = servcheck_intropage_panels();

		$GLOBALS['__test_config_options']['servcheck_intropage_sync'] = servcheck_intropage_hash($panels);
		$GLOBALS['__test_intropage']['existing'] = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id']];
		}, $panels);

		servcheck_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'] ?? [])->toBe([]);

		servcheck_intropage_sync(true);

		expect($GLOBALS['__test_intropage']['registered'])->toBe(array_column($panels, 'panel_id'))
			->and(servcheck_intropage_hash($panels))->toBe(hash('sha256', json_encode($panels) . '|' . servcheck_intropage_version()));
	});

	it('re-registers when a registration is missing and withdraws panels no longer defined', function () {
		servcheck_intropage_test_stub_api();

		$panels = servcheck_intropage_panels();
		$hash   = servcheck_intropage_hash($panels);

		$GLOBALS['__test_config_options']['servcheck_intropage_sync'] = $hash;
		$GLOBALS['__test_intropage']['existing'] = [['panel_id' => 'servcheck_fleet_health'], ['panel_id' => 'servcheck_fleet_retired']];

		servcheck_intropage_sync();

		expect(cacti_sizeof($GLOBALS['__test_intropage']['registered']))->toBe(cacti_sizeof($panels))
			->and($GLOBALS['__test_intropage']['unregistered'])->toBe(['servcheck_fleet_retired'])
			->and($GLOBALS['__test_config_options']['servcheck_intropage_sync'])->toBe($hash);
	});

	it('re-registers when a missing panel and a stale one leave the count unchanged', function () {
		servcheck_intropage_test_stub_api();

		$panels   = servcheck_intropage_panels();
		$existing = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id']];
		}, $panels);

		$existing[0] = ['panel_id' => 'servcheck_fleet_retired'];

		$GLOBALS['__test_config_options']['servcheck_intropage_sync'] = servcheck_intropage_hash($panels);
		$GLOBALS['__test_intropage']['existing'] = $existing;

		servcheck_intropage_sync();

		expect($GLOBALS['__test_intropage']['registered'])->toBe(array_column($panels, 'panel_id'))
			->and($GLOBALS['__test_intropage']['unregistered'])->toBe(['servcheck_fleet_retired']);
	});

	it('re-registers after a version change', function () {
		servcheck_intropage_test_stub_api();

		$panels = servcheck_intropage_panels();

		$GLOBALS['__test_config_options']['servcheck_intropage_sync'] = servcheck_intropage_hash($panels);
		$GLOBALS['__test_intropage']['existing'] = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id']];
		}, $panels);
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '9.9';

		servcheck_intropage_sync();

		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';

		expect(cacti_sizeof($GLOBALS['__test_intropage']['registered']))->toBe(cacti_sizeof($panels));
	});

	it('logs a rejected panel and keeps the sync state unset so the next poll retries', function () {
		servcheck_intropage_test_stub_api();

		$GLOBALS['__test_intropage']['reject'] = ['servcheck_fleet_grid'];

		servcheck_intropage_sync(true);

		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Intropage panel servcheck_fleet_grid: rejected')
			->and($GLOBALS['__test_config_options'])->not->toHaveKey('servcheck_intropage_sync');
	});

	it('withdraws every panel and the sync state on uninstall', function () {
		servcheck_intropage_test_stub_api();

		plugin_servcheck_uninstall();

		$last = end($GLOBALS['__test_db_calls']);

		expect($GLOBALS['__test_intropage']['plugin_unregistered'])->toBe(['servcheck'])
			->and($last['sql'])->toContain('DELETE FROM settings')
			->and($last['params'])->toBe(['servcheck_intropage_sync']);
	});
});

describe('Intropage panel realm', function () {
	afterEach(function () {
		unset($GLOBALS['__test_user_realms']);
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
	});

	it('looks the realm up by its file and checks it for the panel user', function () {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '7';
		$GLOBALS['__test_user_realms'] = [5 => [], 6 => [107]];

		expect(servcheck_intropage_realm_allowed(6))->toBeTrue()
			->and(servcheck_intropage_realm_allowed(5))->toBeFalse()
			->and(servcheck_intropage_realm_allowed(0))->toBeFalse();

		$lookup = end($GLOBALS['__test_db_calls']);

		expect($lookup['sql'])->toContain('FIND_IN_SET(?, file) > 0')
			->and($lookup['params'])->toBe(['servcheck', 'servcheck_test.php']);

		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';

		expect(servcheck_intropage_realm_allowed(6))->toBeFalse();
	});

	it('gives a user without the Service Check Admin realm a grey notice', function () {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '7';
		$GLOBALS['__test_user_realms'] = [5 => []];

		servcheck_intropage_test_checks([servcheck_intropage_test_check(1, 'secret-check', 'error')]);

		servcheck_intropage_update(['id' => 9, 'panel_id' => 'servcheck_fleet_grid', 'vars' => ['site' => '641']], 5);

		$saved = $GLOBALS['__test_panel_results'][0];

		expect($saved['user_id'])->toBe(5)
			->and($saved['panel']['alarm'])->toBe('grey')
			->and($saved['panel']['data'])->toContain('You do not have permission to view the Service Checks.')
			->and($saved['panel']['data'])->not->toContain('secret-check');
	});

	it('refuses user 0 with the notice and reads no checks, even when a realm row maps to it', function () {
		servcheck_intropage_test_grant_realm(0);
		servcheck_intropage_test_checks([servcheck_intropage_test_check(1, 'secret-check', 'error')]);

		servcheck_intropage_update(['id' => 11, 'panel_id' => 'servcheck_fleet_grid', 'vars' => ['site' => '643']], 0);

		$saved = $GLOBALS['__test_panel_results'][0];

		expect($saved['user_id'])->toBe(0)
			->and($saved['panel']['alarm'])->toBe('grey')
			->and($saved['panel']['data'])->toContain('You do not have permission to view the Service Checks.')
			->and($saved['panel']['data'])->not->toContain('secret-check')
			->and(implode(' ', array_column($GLOBALS['__test_db_calls'], 'sql')))->not->toContain('plugin_servcheck_test');
	});

	it('renders the card for a user with the realm', function () {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '7';
		$GLOBALS['__test_user_realms'] = [6 => [107]];

		servcheck_intropage_test_checks([servcheck_intropage_test_check(1, 'allowed-check', 'error')]);

		servcheck_intropage_update(['id' => 10, 'panel_id' => 'servcheck_fleet_grid', 'vars' => ['site' => '642']], 6);

		$saved = $GLOBALS['__test_panel_results'][0];

		expect($saved['user_id'])->toBe(6)
			->and($saved['panel']['alarm'])->toBe('red')
			->and($saved['panel']['data'])->toContain('allowed-check');
	});

	it('leaves the sync hash unsaved when moving a shared result fails, and finishes the move on the next sync', function (string $failing, int $insert_id) {
		servcheck_intropage_test_stub_api();

		$panels = servcheck_intropage_panels();
		$hash   = servcheck_intropage_hash($panels);

		// the registrations are already user panels: an earlier move stopped partway
		$GLOBALS['__test_intropage']['existing'] = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id'], 'level' => 1, 'enabled' => 1];
		}, $panels);

		$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql, array $params): array {
			if (str_contains($sql, 'AND user_id = 0') && $params === ['servcheck_fleet_grid']) {
				return [['id' => 40, 'priority' => 30, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal']];
			}

			return str_contains($sql, 'FROM plugin_intropage_panel_dashboard') && $params === [40] ? [['user_id' => 5]] : [];
		};
		$GLOBALS['__test_db_execute_prepared_handler'] = function (string $sql) use ($failing): bool {
			return $failing === '' || !str_contains($sql, $failing);
		};
		$GLOBALS['__test_insert_ids'] = [$insert_id];

		servcheck_intropage_sync();

		expect($GLOBALS['__test_config_options'])->not->toHaveKey('servcheck_intropage_sync')
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Intropage panel servcheck_fleet_grid to per-user results, retrying on the next poll');

		unset($GLOBALS['__test_db_execute_prepared_handler']);
		$GLOBALS['__test_insert_ids'] = [53];
		$GLOBALS['__test_db_calls']   = [];

		servcheck_intropage_sync();

		unset($GLOBALS['__test_insert_ids']);

		$last = end($GLOBALS['__test_db_calls']);

		expect($GLOBALS['__test_config_options']['servcheck_intropage_sync'])->toBe($hash)
			->and($last['sql'])->toContain('DELETE FROM plugin_intropage_panel_data')
			->and($last['params'])->toBe([40]);
	})->with([
		'the insert fails'             => ['INSERT INTO plugin_intropage_panel_data', 52],
		'the insert has no id'         => ['', 0],
		'moving the placements fails'  => ['UPDATE IGNORE plugin_intropage_panel_dashboard', 52],
		'clearing the placements fails' => ['DELETE FROM plugin_intropage_panel_dashboard', 52],
		'removing the shared row fails' => ['DELETE FROM plugin_intropage_panel_data', 52],
	]);

	it('saves the sync hash once a former system panel has moved', function () {
		servcheck_intropage_test_stub_api();

		$panels = servcheck_intropage_panels();

		$GLOBALS['__test_intropage']['existing'] = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id'], 'level' => 0, 'enabled' => 1];
		}, $panels);

		servcheck_intropage_sync();

		expect($GLOBALS['__test_config_options']['servcheck_intropage_sync'])->toBe(servcheck_intropage_hash($panels));
	});

	it('moves a former system panel to per-user results without losing dashboard placements, and keeps a disabled panel disabled', function () {
		servcheck_intropage_test_stub_api();

		$panels = servcheck_intropage_panels();

		$GLOBALS['__test_intropage']['existing'] = array_map(function ($panel) {
			return ['panel_id' => $panel['panel_id'], 'level' => $panel['panel_id'] === 'servcheck_fleet_health' ? 0 : 1, 'enabled' => $panel['panel_id'] === 'servcheck_fleet_mix' ? 0 : 1];
		}, $panels);

		// shared row 40 is placed by users 5 and 6; user 6 already has row 41
		$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql, array $params): array {
			if (str_contains($sql, 'AND user_id = 0') && $params === ['servcheck_fleet_health']) {
				return [['id' => 40, 'priority' => 30, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'double']];
			}

			if (str_contains($sql, 'AND user_id > 0') && str_contains($sql, 'FROM plugin_intropage_panel_data')) {
				return [['id' => 41, 'user_id' => 6]];
			}

			if (str_contains($sql, 'FROM plugin_intropage_panel_dashboard') && $params === [40]) {
				return [['user_id' => 5], ['user_id' => 6]];
			}

			return [];
		};
		$GLOBALS['__test_insert_ids'] = [52];

		servcheck_intropage_sync(true);

		unset($GLOBALS['__test_insert_ids']);

		$writes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared' && str_contains($call['sql'], 'plugin_intropage_panel_');
		}));

		$calls = array_map(function ($call) {
			return [strtok(trim($call['sql']), "\n"), $call['params']];
		}, $writes);

		expect($calls)->toBe([
			['INSERT INTO plugin_intropage_panel_data', ['servcheck_fleet_health', 5, 30, 300, 0, 'double', 301]],
			['UPDATE IGNORE plugin_intropage_panel_dashboard', [52, 40, 5]],
			['UPDATE IGNORE plugin_intropage_panel_dashboard', [41, 40, 6]],
			['DELETE FROM plugin_intropage_panel_dashboard', [40]],
			['DELETE FROM plugin_intropage_panel_data', [40]],
		])
			->and($writes[0]['sql'])->toContain("'grey'")
			->and($writes[0]['sql'])->toContain('DATE_SUB(NOW(), INTERVAL ? SECOND)')
			->and($GLOBALS['__test_intropage']['enabled']['servcheck_fleet_mix'])->toBeFalse()
			->and($GLOBALS['__test_intropage']['enabled']['servcheck_fleet_grid'])->toBeTrue();
	});
});

describe('Intropage panel rendering', function () {
	it('maps card severities to alarms', function () {
		expect(servcheck_intropage_alarm('down'))->toBe('red')
			->and(servcheck_intropage_alarm('crit'))->toBe('red')
			->and(servcheck_intropage_alarm('error'))->toBe('red')
			->and(servcheck_intropage_alarm('warn'))->toBe('yellow')
			->and(servcheck_intropage_alarm('warning'))->toBe('yellow')
			->and(servcheck_intropage_alarm('up'))->toBe('green')
			->and(servcheck_intropage_alarm('ok'))->toBe('green')
			->and(servcheck_intropage_alarm('none'))->toBe('grey')
			->and(servcheck_intropage_alarm(''))->toBe('grey');
	});

	it('falls back when the HTML would not fit the panel data column', function () {
		expect(servcheck_intropage_fit('small', 'fallback'))->toBe('small')
			->and(servcheck_intropage_fit(str_repeat('x', 60000), 'fallback'))->toBe('fallback')
			->and(servcheck_intropage_fit('12345', 'fallback', 5))->toBe('fallback');
	});

	it('covers the last day, whatever the session timespan', function () {
		expect(servcheck_intropage_window(100000))->toBe(['begin' => 13600, 'end' => 100000, 'custom' => false, 'preset' => 7]);
	});

	it('renders the card body with its alarm for the requested Sites and saves it', function () {
		servcheck_intropage_test_grant_realm(8);
		servcheck_intropage_test_checks([servcheck_intropage_test_check(1, 'web'), servcheck_intropage_test_check(2, '<b>api</b>', 'error')]);

		servcheck_intropage_update(['id' => 42, 'panel_id' => 'servcheck_fleet_health', 'vars' => ['site' => [601, 0]]], 8);

		$saved = $GLOBALS['__test_panel_results'][0];

		expect($saved['user_id'])->toBe(8)
			->and($saved['panel']['id'])->toBe(42)
			->and($saved['panel']['alarm'])->toBe('red')
			->and($saved['panel']['data'])->toStartWith("<link rel='stylesheet' href='/cacti/plugins/servcheck/css/dashboard.css?v=")
			->and(substr_count($saved['panel']['data'], '<link'))->toBe(1)
			->and($saved['panel']['data'])->toContain('servcheckDashSplit')
			->and($saved['panel']['data'])->not->toContain('ccCardHeader')
			->and($saved['panel']['data'])->not->toContain('ccTool');
	});

	it('reads the site variable as a numeric_list array or a comma separated string', function () {
		$checks = [];

		for ($i = 1; $i <= 200; $i++) {
			$checks[] = servcheck_intropage_test_check($i, 'check-' . $i . '-' . str_repeat('x', 300));
		}

		servcheck_intropage_test_grant_realm(8);
		servcheck_intropage_test_checks($checks);

		// an oversized Status Grid links to the Dashboard for the Sites the panel read
		servcheck_intropage_update(['id' => 1, 'panel_id' => 'servcheck_fleet_grid', 'vars' => ['site' => [612, 0, 611]]], 8);
		servcheck_intropage_update(['id' => 2, 'panel_id' => 'servcheck_fleet_grid', 'vars' => ['site' => '613,0, 612']], 8);

		[$from_array, $from_string] = $GLOBALS['__test_panel_results'];

		expect($from_array['panel']['data'])->toContain('servcheck_test.php?action=dashboard&amp;site=0,611,612')
			->and($from_string['panel']['data'])->toContain('servcheck_test.php?action=dashboard&amp;site=0,612,613');
	});

	it('budgets the user lines per panel height as Intropage core panels do', function () {
		if (!function_exists('get_panel_lines_count')) {
			function get_panel_lines_count(string $height, int $user_id): int {
				$GLOBALS['__test_lines_users'][] = $user_id;

				return 5 * (['double' => 2, 'triple' => 3][$height] ?? 1);
			}
		}

		expect(servcheck_intropage_lines(['height' => 'normal'], 4))->toBe(5)
			->and(servcheck_intropage_lines([], 4))->toBe(5)
			->and(servcheck_intropage_lines(['height' => 'double'], 4))->toBe(10)
			->and(servcheck_intropage_lines(['height' => 'triple'], 4))->toBe(15)
			->and($GLOBALS['__test_lines_users'])->toBe([4, 4, 4, 4]);
	});

	it('keeps the items that fit the rows left, with a row for the "+N more" line', function () {
		$items = range(1, 10);

		expect(servcheck_fleet_take($items, null, 3))->toBe($items)
			->and(servcheck_fleet_take($items, 11, 1))->toBe($items)
			->and(servcheck_fleet_take($items, 5, 1))->toBe([1, 2, 3])
			->and(servcheck_fleet_take(range(1, 12), 5, 0, 2))->toBe([1, 2, 3, 4, 5, 6, 7, 8])
			->and(servcheck_fleet_take($items, 5, 0, 1, 2))->toBe([1, 2])
			->and(servcheck_fleet_take($items, 2, 4))->toBe([1])
			->and(servcheck_fleet_more(0, []))->toBe('');
	});

	it('fits a table card to a normal panel with a "+N more" link, leaving the dashboard card whole', function () {
		$checks = [];
		$totals = [];

		for ($i = 1; $i <= 12; $i++) {
			$checks[] = servcheck_intropage_test_check($i, 'offender-' . $i, 'error');
			$totals[] = ['test_id' => $i, 'ok' => 10, 'bad' => 20 - $i, 'runs' => 30 - $i, 'avg' => 0.5, 'min' => 0.1, 'max' => 0.9];
		}

		$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql) use ($checks, $totals): array {
			if (str_contains($sql, 'FROM plugin_servcheck_test AS t')) {
				return $checks;
			}

			return str_contains($sql, 'COUNT(*) AS runs') ? $totals : [];
		};

		servcheck_intropage_test_grant_realm(8);
		servcheck_intropage_update(['id' => 3, 'panel_id' => 'servcheck_fleet_offenders', 'height' => 'normal', 'vars' => ['site' => '621']], 8);

		$data = $GLOBALS['__test_panel_results'][0]['panel']['data'];
		$card = servcheck_fleet_card_body('offenders', [621]);

		// a header row, three offenders and the "+N more" row fill the five rows
		expect(substr_count($data, '<tr>'))->toBe(4)
			->and($data)->toContain('offender-1<')
			->and($data)->toContain('offender-3<')
			->and($data)->not->toContain('offender-4<')
			->and(substr_count($data, 'servcheck_test.php?action=dashboard&amp;site=621">'))->toBe(1)
			->and($data)->toContain('more</a></p>')
			->and(substr_count($card, '<tr>'))->toBe(13)
			->and($card)->not->toContain('more</a>');
	});

	it('gives up summary tiles so expiring certificates fit a normal panel', function () {
		$now    = time();
		$checks = [];
		$expiry = [];

		foreach ([-1, 3, 20, 25, 60, 200] as $i => $days) {
			$check              = servcheck_intropage_test_check($i + 1, 'cert-' . ($i + 1));
			$check['checkcert'] = 'on';
			$checks[]           = $check;
			$expiry[]           = ['test_id' => $i + 1, 'expires' => $now + $days * 86400];
		}

		$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql) use ($checks, $expiry): array {
			if (str_contains($sql, 'FROM plugin_servcheck_test AS t')) {
				return $checks;
			}

			return str_contains($sql, 'AS expires') ? $expiry : [];
		};

		$data = servcheck_intropage_render('certs', [631], 5)['data'];

		// two tile rows (the most urgent buckets), the header, one certificate and "+N more"
		expect(substr_count($data, 'ccTile '))->toBe(4)
			->and($data)->not->toContain('90 days or more')
			->and(substr_count($data, '<tr>'))->toBe(2)
			->and($data)->toContain('cert-1<')
			->and($data)->toContain('more</a></p>');
	});

	it('gives a taller panel more rows', function () {
		$checks = [];

		for ($i = 1; $i <= 50; $i++) {
			$checks[] = servcheck_intropage_test_check($i, 'tile-' . $i);
		}

		servcheck_intropage_test_checks($checks);

		$normal = servcheck_intropage_render('grid', [622], 5)['data'];
		$double = servcheck_intropage_render('grid', [622], 10)['data'];

		// four tiles a row in the two-column panel, less the "+N more" row
		expect(substr_count($normal, 'ccTile '))->toBe(16)
			->and($normal)->toContain('more</a></p>')
			->and(substr_count($double, 'ccTile '))->toBe(36)
			->and($double)->toContain('more</a></p>');
	});

	it('renders a log card without runs with a grey alarm', function () {
		servcheck_intropage_test_grant_realm(8);
		servcheck_intropage_update(['id' => 7, 'panel_id' => 'servcheck_fleet_availability', 'vars' => ['site' => '602']], 8);

		$saved = $GLOBALS['__test_panel_results'][0];

		// the empty state uses Card API classes alone, so no stylesheet is linked
		expect($saved['panel']['alarm'])->toBe('grey')
			->and($saved['panel']['data'])->toContain('No runs were logged')
			->and($saved['panel']['data'])->not->toContain('<link');
	});

	it('shows a not in use notice for an optional card that does not apply', function () {
		$result = servcheck_intropage_render('pollers', [603]);

		expect($result['alarm'])->toBe('grey')
			->and($result['data'])->toContain('Not in use');
	});

	it('shows a notice for an unknown panel', function () {
		servcheck_intropage_test_grant_realm(8);
		servcheck_intropage_update(['id' => 1, 'panel_id' => 'servcheck_fleet_gone'], 8);

		expect($GLOBALS['__test_panel_results'][0]['panel']['alarm'])->toBe('grey')
			->and($GLOBALS['__test_panel_results'][0]['panel']['data'])->toContain('no longer available');
	});

	it('replaces a Status Grid too large for the panel with the health summary and a link', function () {
		$checks = [];

		for ($i = 1; $i <= 200; $i++) {
			$checks[] = servcheck_intropage_test_check($i, 'check-' . $i . '-' . str_repeat('x', 300));
		}

		servcheck_intropage_test_checks($checks);

		$result = servcheck_intropage_render('grid', [0, 604]);

		expect(strlen($result['data']))->toBeLessThan(60000)
			->and(substr_count($result['data'], '<link'))->toBe(1)
			->and($result['data'])->toContain('servcheckDashSplit')
			->and($result['data'])->toContain('servcheck_test.php?action=dashboard&amp;site=0,604')
			->and($result['data'])->not->toContain('check-1-')
			->and($result['alarm'])->toBe('green');
	});

	it('links the versioned plugin stylesheet once, and only for plugin classes', function () {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '1.1';

		$link = servcheck_intropage_css_link();

		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';

		$styled = servcheck_intropage_styled('<p class="servcheckDashNote">a</p><div class=\'ccTiles servcheckDashGrid\'>b</div>');

		expect($link)->toBe("<link rel='stylesheet' href='/cacti/plugins/servcheck/css/dashboard.css?v=1.1'>")
			->and(substr_count($styled, '<link'))->toBe(1)
			->and($styled)->toStartWith("<link rel='stylesheet' href='")
			->and(servcheck_intropage_styled('<p class="ccEmpty">servcheck</p>'))->toBe('<p class="ccEmpty">servcheck</p>')
			->and(servcheck_intropage_notice('Gone'))->not->toContain('<link');
	});

	it('scopes every rule of the linked stylesheet to a servcheck class or id', function () {
		$css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(dirname(__DIR__, 2) . '/css/dashboard.css'));

		preg_match_all('/([^{}]+)\{/', $css, $matches);

		$selectors = [];

		foreach ($matches[1] as $group) {
			if (str_starts_with(trim($group), '@')) {
				continue;
			}

			foreach (explode(',', $group) as $selector) {
				$selectors[] = trim($selector);
			}
		}

		expect($selectors)->not->toBeEmpty();

		// the first compound selector of each rule must carry a servcheck class or id
		foreach ($selectors as $selector) {
			expect(preg_match('/^[a-z]*(?:[.#][\w-]+)*[.#]servcheck/', $selector))->toBe(1, $selector);
		}
	});

	it('replaces another oversized card with a link alone', function () {
		$fallback = servcheck_intropage_fallback('offenders', []);

		expect($fallback)->toContain('site=-1')
			->and($fallback)->not->toContain('servcheckDashSplit');
	});
});
