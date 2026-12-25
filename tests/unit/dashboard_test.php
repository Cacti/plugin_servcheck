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
 * The Service Check Dashboard: the bundled Card API copies, the Dashboard tab,
 * and the pure helpers behind the cards (state classification, timespan hints,
 * chart fallbacks and layout persistence). The cards' database queries run
 * against a live Cacti; these tests cover the logic that shapes their output.
 */

// beforeEach rather than beforeAll: the loads run inside a measured test, so the
// first (require_once) load of arrays.php and functions.php still counts toward
// coverage when this file runs before the other suites.
beforeEach(function () {
	servcheck_test_load(__DIR__ . '/../../includes/arrays.php');
	servcheck_test_load(__DIR__ . '/../../includes/functions.php');
	servcheck_test_load(__DIR__ . '/../../includes/dashboard_fleet.php');
});

afterEach(function () {
	$_REQUEST                         = [];
	$GLOBALS['__test_user_settings'] = [];
	unset($GLOBALS['__test_db_fetch_assoc_handler'], $_SERVER['REQUEST_METHOD']);
});

it('escapes check names, hosts and errors in the rendered cards', function () {
	$hostile = [
		'id' => 7, 'name' => '<script>alert(1)</script>', 'type' => 'web_https', 'enabled' => 'on',
		'notify' => 'on', 'notify_list' => 0, 'notify_accounts' => '', 'notify_extra' => '', 'poller_id' => 1,
		'hostname' => 'h"><img src=x onerror=alert(2)>', 'checkcert' => '', 'last_check' => '2026-12-05 10:00:00',
		'last_result' => 'error', 'last_result_search' => 'not tested', 'last_error' => '<img src=x onerror=alert(3)>',
		'last_duration' => 0.5, 'duration_trigger' => 0, 'duration_count' => 3, 'triggered_duration' => 0,
		'failures' => 3, 'downtrigger' => 3,
	];

	$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql) use ($hostile): array {
		return str_contains($sql, 'FROM plugin_servcheck_test AS t') ? [$hostile] : [];
	};

	// The fleet caches rows per site for the duration of the request.
	$grid   = servcheck_fleet_render_card('grid', [701]);
	$health = servcheck_fleet_render_card('health', [701]);

	expect($grid)->toContain('data-card="grid" data-severity="down"')
		->and($grid)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
		->and($grid)->toContain('href="/cacti/plugins/servcheck/servcheck_test.php?action=history&amp;id=7"')
		->and($grid . $health)->not->toContain('<script>')
		->and($grid . $health)->not->toContain('<img')
		->and($health)->toContain('class="ccRing ccRing--down"');
});

it('rejects a card, layout or refresh request that is not a CSRF-checked POST', function (string $endpoint) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_REQUEST                  = ['card' => 'grid', 'layout' => '{"order":["grid"]}', 'refresh' => '60'];

	expect(json_decode($endpoint(), true))->toBe(['error' => 'Invalid request. Please try again.'])
		->and($GLOBALS['__test_user_settings'])->toBe([]);
})->with(['servcheck_fleet_card_ajax', 'servcheck_fleet_layout_save', 'servcheck_fleet_refresh_save']);

it('lets only the page remember the requested Site', function () {
	$_REQUEST['site'] = '-1';
	$GLOBALS['__test_user_settings']['servcheck_dash_site'] = 10;

	// a card refresh or layout save still in flight must not put an old Site back
	expect(servcheck_fleet_resolve_site(false))->toBe([])
		->and($GLOBALS['__test_user_settings']['servcheck_dash_site'])->toBe(10);
});

/*
 * js/cards.js, css/cards.css and css/card-widgets.css are verbatim copies of
 * Cacti core's include/js/cards.js, include/css/cards.css and
 * include/css/card-widgets.css, loaded only when the running core does not
 * ship them. The pinned hashes are the core files as of Cacti/cacti#9322 and
 * Cacti/cacti#9323, shared by every plugin that bundles the Card API; re-sync
 * a file and its hash together.
 */
test('the bundled Card API files are the pinned copies of the core files', function (string $file, string $hash) {
	$path = dirname(__DIR__, 2) . '/' . $file;

	expect(is_file($path))->toBeTrue()
		->and(hash_file('sha256', $path))->toBe($hash);
})->with([
	['js/cards.js',          'c875828824e8617ad533f60791bfca9cf39f4adf576ff47584bc1979bd30eea5'],
	['css/cards.css',        '8d8459946111fb79c18fa73ac07ffca53a2b68e55474dcf160001fac07e5ba4b'],
	['css/card-widgets.css', 'f1b152e70086de7b31ea3e27b6f66b7a199d21d9d29fff38af0bd66d833e6301'],
]);

test('each bundled copy is loaded only when core does not ship the file', function (string $core, string $load) {
	$source = file_get_contents(dirname(__DIR__, 2) . '/includes/dashboard_common.php');
	$guard  = "if (!file_exists(\$config['base_path'] . '/$core')) {";

	// the negated guard must wrap the one bundled load directly, so a dropped
	// '!' (no fallback on older cores, a duplicate on newer ones) fails here
	expect(preg_match('/' . preg_quote($guard, '/') . '\s*' . preg_quote($load, '/') . '/', $source))->toBe(1)
		->and(substr_count($source, $load))->toBe(1);
})->with([
	['include/css/cards.css',        "print get_md5_include_css('plugins/servcheck/css/cards.css');"],
	['include/css/card-widgets.css', "print get_md5_include_css('plugins/servcheck/css/card-widgets.css');"],
	['include/js/cards.js',          "print '<script type=\"text/javascript\" ' . plugin_servcheck_csp_nonce() . ' src=\"' . \$config['url_path'] . 'plugins/servcheck/js/cards.js?v="],
]);

it('selects the Dashboard tab on the dashboard action', function () {
	$_REQUEST['action'] = 'dashboard';

	ob_start();
	servcheck_show_tab('servcheck_test.php');
	$tabs = ob_get_clean();

	expect($tabs)->toContain("class='pic selected' href='/cacti/plugins/servcheck/servcheck_test.php?action=dashboard'")
		->and($tabs)->toContain("class='pic' href='/cacti/plugins/servcheck/servcheck_test.php'");
});

it('classifies checks the way the Tests list colours them', function (array $test, string $state, string $severity) {
	expect(servcheck_fleet_state($test))->toBe($state)
		->and(servcheck_fleet_state_severity($state))->toBe($severity);
})->with([
	'disabled'          => [['enabled' => '', 'last_result' => 'error'], 'disabled', 'none'],
	'not tested yet'    => [['enabled' => 'on', 'last_result' => 'not yet'], 'pending', 'none'],
	'long duration'     => [['enabled' => 'on', 'last_result' => 'ok', 'duration_trigger' => 2, 'duration_count' => 3, 'triggered_duration' => 3], 'duration', 'warn'],
	'no trigger set'    => [['enabled' => 'on', 'last_result' => 'ok', 'duration_trigger' => 0, 'duration_count' => 0, 'triggered_duration' => 0], 'ok', 'up'],
	'failing'           => [['enabled' => 'on', 'last_result' => 'error', 'failures' => 1, 'downtrigger' => 3], 'failing', 'warn'],
	'search not found'  => [['enabled' => 'on', 'last_result' => 'ok', 'last_result_search' => 'not ok'], 'warning', 'warn'],
	'ok'                => [['enabled' => 'on', 'last_result' => 'ok', 'last_result_search' => 'ok'], 'ok', 'up'],
	'triggered error'   => [['enabled' => 'on', 'last_result' => 'error', 'failures' => 3, 'downtrigger' => 3], 'error', 'down'],
]);

it('groups check types into protocol families', function () {
	expect(servcheck_fleet_family('web_https'))->toBe('web')
		->and(servcheck_fleet_family('mail_smtptls'))->toBe('mail')
		->and(servcheck_fleet_family(''))->toBe('other')
		->and(servcheck_fleet_family_label('rest'))->toBe('REST API')
		->and(servcheck_fleet_family_label('gopher'))->toBe('Other');
});

it('reports whether a check would notify anyone, by the rules the poller sends with', function (array $test, bool $suppressed, string $expected) {
	$recipients = ['suppressed' => $suppressed, 'accounts' => [3 => true], 'lists' => [2 => true]];

	expect(servcheck_fleet_alerting($test, $recipients))->toBe($expected);
})->with([
	'check notifications off'    => [['notify' => '', 'notify_accounts' => '3'], false, 'off'],
	'disabled globally'          => [['notify' => 'on', 'notify_accounts' => '3'], true, 'off'],
	'no recipient at all'        => [['notify' => 'on', 'notify_accounts' => '', 'notify_list' => 0, 'notify_extra' => ' , '], false, 'no_recipients'],
	'account without an email'   => [['notify' => 'on', 'notify_accounts' => '7'], false, 'no_recipients'],
	'account with an email'      => [['notify' => 'on', 'notify_accounts' => '7,3'], false, 'notifies'],
	'list unknown or Thold gone' => [['notify' => 'on', 'notify_list' => 9], false, 'no_recipients'],
	'list with addresses'        => [['notify' => 'on', 'notify_list' => 2], false, 'notifies'],
	'extra address'              => [['notify' => 'on', 'notify_extra' => 'ops@example.com'], false, 'notifies'],
]);

it('buckets certificates by days to expiry', function () {
	$now = 1_000_000_000;

	expect(servcheck_fleet_cert_bucket($now - 1, $now))->toBe('expired')
		->and(servcheck_fleet_cert_bucket($now + 6 * 86400, $now))->toBe('d7')
		->and(servcheck_fleet_cert_bucket($now + 7 * 86400, $now))->toBe('d30')
		->and(servcheck_fleet_cert_bucket($now + 60 * 86400, $now))->toBe('d90')
		->and(servcheck_fleet_cert_bucket($now + 90 * 86400, $now))->toBe('later');
});

it('links each status tile to the Tests list with every filter set', function () {
	expect(servcheck_fleet_list_url([10, 11], 'ok'))->toBe('/cacti/plugins/servcheck/servcheck_test.php?state=8&cert=-1&site=10,11&rfilter=&page=1')
		->and(servcheck_fleet_list_url([], 'disabled'))->toBe('/cacti/plugins/servcheck/servcheck_test.php?state=2&cert=-1&site=-1&rfilter=&page=1')
		->and(servcheck_fleet_list_url([0], null, 'd30'))->toBe('/cacti/plugins/servcheck/servcheck_test.php?state=-1&cert=3&site=0&rfilter=&page=1')
		->and(servcheck_fleet_list_ids([], -1, -1))->toBeNull()
		->and(servcheck_fleet_list_ids([], 1, -1))->toBeNull();
});

it('lists exactly the checks each Service Health and Certificate Expiry tile counts', function () {
	$row = [
		'type' => 'web_https', 'notify' => '', 'notify_list' => 0, 'notify_accounts' => '', 'notify_extra' => '',
		'poller_id' => 1, 'hostname' => 'h', 'checkcert' => 'on', 'last_check' => '2026-12-05 10:00:00',
		'last_result' => 'ok', 'last_result_search' => 'ok', 'last_error' => '', 'last_duration' => 0.1,
		'duration_trigger' => 0, 'duration_count' => 3, 'triggered_duration' => 0, 'failures' => 0, 'downtrigger' => 3,
	];
	$tests = [
		['id' => 1, 'name' => 'a', 'enabled' => 'on'] + $row,
		['id' => 2, 'name' => 'b', 'enabled' => 'on', 'last_result' => 'error', 'failures' => 3] + $row,
		['id' => 3, 'name' => 'c', 'enabled' => ''] + $row,
		['id' => 4, 'name' => 'd', 'enabled' => 'on', 'last_result' => 'not yet'] + $row,
	];

	$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql) use ($tests): array {
		if (str_contains($sql, 'FROM plugin_servcheck_test AS t')) {
			return $tests;
		}

		return str_contains($sql, 'cert_expire') ? [['test_id' => 1, 'expires' => time() + 10 * 86400], ['test_id' => 2, 'expires' => time() - 60]] : [];
	};

	$counts = servcheck_fleet_state_counts([]);

	foreach (servcheck_fleet_list_states() as $value => $state) {
		$ids = servcheck_fleet_list_ids([], $value, -1);

		// the list applies its own Disabled filter, so the ids are only the scope
		expect($state === 'disabled' ? $ids : cacti_sizeof($ids))->toBe($state === 'disabled' ? null : $counts[$state]);
	}

	$buckets = array_count_values(array_map(function (int $expires): string {
		return servcheck_fleet_cert_bucket($expires, time());
	}, servcheck_fleet_cert_expiry([])));

	foreach (servcheck_fleet_list_certs() as $value => $bucket) {
		expect(cacti_sizeof(servcheck_fleet_list_ids([], -1, $value)))->toBe($buckets[$bucket] ?? 0);
	}

	expect(servcheck_fleet_render_card('health', []))->toContain('servcheckDashTileLink" href="/cacti/plugins/servcheck/servcheck_test.php?state=4&amp;cert=-1&amp;site=-1&amp;rfilter=&amp;page=1"');
});

it('scores availability against the 99% and 99.9% marks on a 90-100% gauge', function () {
	expect(servcheck_fleet_availability(0, 0))->toBeNull()
		->and(servcheck_fleet_availability(999, 1))->toEqualWithDelta(99.9, 1e-9)
		->and(servcheck_fleet_availability_severity(null))->toBe('none')
		->and(servcheck_fleet_availability_severity(99.95))->toBe('up')
		->and(servcheck_fleet_availability_severity(99.5))->toBe('warn')
		->and(servcheck_fleet_availability_severity(98.0))->toBe('down')
		->and(servcheck_fleet_gauge_fill(99.9))->toEqualWithDelta(99.0, 0.0001)
		->and(servcheck_fleet_gauge_fill(50.0))->toBe(0.0)
		->and(servcheck_fleet_gauge_fill(100.0))->toBe(100.0);
});

it('compares a count with the previous timespan only when there is one', function () {
	expect(servcheck_dash_delta(5, 0))->toBeNull()
		->and(servcheck_dash_delta(15, 10))->toBe(50.0)
		->and(servcheck_dash_delta(5, 10))->toBe(-50.0);
});

it('marks a worse change with words as well as colour', function () {
	$worse  = servcheck_dash_stat('15', 'Failed runs', 50.0, false);
	$better = servcheck_dash_stat('5', 'Failed runs', -50.0, false);

	expect($worse)->toContain('ccStatDelta--down')->toContain('title="Worse"')->toContain('servcheckDashSrOnly"> Worse')
		->and($better)->toContain('ccStatDelta--up')->toContain('Better')
		->and(servcheck_dash_stat('5', 'Failed runs', null))->not->toContain('ccStatDelta');
});

it('summarises values with quartiles', function () {
	expect(servcheck_dash_quartiles([]))->toBeNull()
		->and(servcheck_dash_quartiles([4.0, 1.0, 3.0, 2.0, 5.0]))->toBe(['min' => 1.0, 'q1' => 2.0, 'median' => 3.0, 'q3' => 4.0, 'max' => 5.0])
		->and(servcheck_dash_quartiles([2.0, NAN])['median'])->toBe(2.0);
});

it('rounds a scale up to 1, 2 or 5 times a power of ten', function () {
	expect(servcheck_fleet_nice_scale(0.0))->toBe(1.0)
		->and(servcheck_fleet_nice_scale(0.42))->toEqualWithDelta(0.5, 1e-9)
		->and(servcheck_fleet_nice_scale(1.3))->toEqualWithDelta(2.0, 1e-9)
		->and(servcheck_fleet_nice_scale(7.0))->toEqualWithDelta(10.0, 1e-9);
});

it('spreads bucketed rows over the timespan, leaving empty buckets as gaps', function () {
	$series = servcheck_fleet_series([['bucket' => 0, 'avg' => '0.25'], ['bucket' => 23, 'avg' => '1.5'], ['bucket' => 24, 'avg' => '9']], 'avg', null, SERVCHECK_DASH_BUCKETS);

	expect($series)->toHaveCount(SERVCHECK_DASH_BUCKETS)
		->and($series[0])->toBe(0.25)
		->and($series[1])->toBeNull()
		->and($series[23])->toBe(1.5)
		->and(servcheck_fleet_series([], 'bad', 0, 10)[5])->toBe(0);
});

it('compares with the previous timespan only while the log still holds it', function () {
	$now  = 1_000_000_000;
	$week = ['begin' => $now - 7 * 86400, 'end' => $now];
	$day  = ['begin' => $now - 86400, 'end' => $now];

	expect(servcheck_fleet_previous_logged($week, 8, $now))->toBeFalse()
		->and(servcheck_fleet_previous_logged($week, 0, $now))->toBeTrue()
		->and(servcheck_fleet_previous_logged($day, 7, $now))->toBeTrue()
		->and(servcheck_fleet_previous_logged($day, 1, $now))->toBeFalse();
});

it('uses the configured log retention without a 30-day cap', function () {
	$GLOBALS['__test_config_options']['servcheck_data_retention'] = '365';
	$retention = servcheck_fleet_retention();

	$GLOBALS['__test_config_options']['servcheck_data_retention'] = '0';
	$never = servcheck_fleet_retention();

	unset($GLOBALS['__test_config_options']['servcheck_data_retention']);

	expect($retention)->toBe(365)
		->and($never)->toBe(0)
		->and(servcheck_fleet_previous_logged(['begin' => 1_000_000_000 - 20 * 86400, 'end' => 1_000_000_000], $retention, 1_000_000_000))->toBeTrue();
});

it('describes the timespan and warns when it reaches past the log retention', function () {
	global $graph_timespans;

	$graph_timespans = [7 => 'Last Day', 10 => 'Last Week'];
	$now             = 1_000_000_000;
	$day             = ['begin' => $now - 86400, 'end' => $now, 'custom' => false, 'preset' => 7];
	$week            = ['begin' => $now - 7 * 86400, 'end' => $now, 'custom' => false, 'preset' => 10];
	$custom          = ['begin' => $now - 3600, 'end' => $now, 'custom' => true, 'preset' => 0];

	expect(servcheck_fleet_window_hint($day, 'Failed runs', 1, $now))->toBe('Failed runs · Last Day')
		->and(servcheck_fleet_window_hint($week, 'Failed runs', 1, $now))->toContain('logs are kept for %d days')
		->and(servcheck_fleet_window_hint($week, 'Failed runs', 0, $now))->toBe('Failed runs · Last Week')
		->and(servcheck_fleet_window_hint($custom, 'Failed runs', 0, $now))->toBe('Failed runs · %s to %s')
		->and(servcheck_fleet_live_hint('Checks per protocol'))->toBe('Checks per protocol · now');
});

it('sizes trend buckets so none reaches past the end of the timespan', function () {
	expect(servcheck_fleet_bucket_count(['begin' => 0, 'end' => 86400]))->toBe(SERVCHECK_DASH_BUCKETS)
		->and(servcheck_fleet_bucket_seconds(['begin' => 0, 'end' => 86400]))->toBe(3600)
		->and(servcheck_fleet_bucket_count(['begin' => 0, 'end' => 600]))->toBe(10)
		->and(servcheck_fleet_bucket_seconds(['begin' => 0, 'end' => 600]))->toBe(60)
		->and(servcheck_fleet_bucket_count(['begin' => 0, 'end' => 90]))->toBe(1)
		->and(servcheck_fleet_bucket_seconds(['begin' => 0, 'end' => 90]))->toBe(90)
		->and(servcheck_fleet_bucket_label(['begin' => 0, 'end' => 86400]))->toBe('%s h')
		->and(servcheck_fleet_bucket_label(['begin' => 0, 'end' => 3600]))->toBe('%s min')
		->and(servcheck_fleet_bucket_label(['begin' => 0, 'end' => 60 * 86400]))->toBe('%s d');
});

it('matches a check to a device by its host, without a port or IPv6 brackets', function () {
	expect(servcheck_fleet_normalize_host(' Web1.Example.com:8443 '))->toBe('web1.example.com')
		->and(servcheck_fleet_normalize_host('[2001:db8::1]:443'))->toBe('2001:db8::1')
		->and(servcheck_fleet_normalize_host('[2001:db8::1]'))->toBe('2001:db8::1')
		->and(servcheck_fleet_normalize_host('2001:db8::1'))->toBe('2001:db8::1')
		->and(servcheck_fleet_normalize_host('10.0.0.53'))->toBe('10.0.0.53');

	$map = servcheck_fleet_test_sites([
		['id' => 1, 'hostname' => 'web1.example.com:8443', 'ipaddress' => ''],
		['id' => 2, 'hostname' => 'resolver', 'ipaddress' => '10.0.0.53'],
		['id' => 3, 'hostname' => 'api.saas.io', 'ipaddress' => ''],
		['id' => 4, 'hostname' => 'NoSite.example.com', 'ipaddress' => ''],
	], [
		['hostname' => 'Web1.example.com', 'site_id' => 10],
		['hostname' => '10.0.0.53', 'site_id' => 11],
		['hostname' => 'nosite.example.com', 'site_id' => 0],
	]);

	expect($map)->toBe([1 => [10], 2 => [11], 3 => [], 4 => []])
		->and(servcheck_fleet_scope_ids([10], $map))->toBe([1])
		->and(servcheck_fleet_scope_ids([0], $map))->toBe([3, 4])
		->and(servcheck_fleet_scope_ids([0, 11], $map))->toBe([2, 3, 4])
		->and(servcheck_fleet_scope_ids([12], $map))->toBe([])
		->and(servcheck_fleet_scope([]))->toBe(['1=1', []]);
});

it('counts a device without a Site, or whose Site was deleted, as No Site', function () {
	$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql, array $params): array {
		$GLOBALS['__test_site_hosts_query'] = [$sql, $params];

		return [['hostname' => 'gone.example.com', 'site_id' => '0'], ['hostname' => 'kept.example.com', 'site_id' => '5']];
	};

	$hosts = servcheck_fleet_site_hosts(['gone.example.com', 'kept.example.com']);

	[$sql, $params] = $GLOBALS['__test_site_hosts_query'];

	expect($sql)->toContain('h.site_id = 0 OR NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id) THEN 0')
		->and($sql)->toContain('h.hostname IN (?, ?)')
		->and($params)->toBe(['', 'gone.example.com', 'kept.example.com'])
		->and(servcheck_fleet_site_hosts([]))->toBe([])
		->and(servcheck_fleet_test_sites([
			['id' => 1, 'hostname' => 'gone.example.com', 'ipaddress' => ''],
			['id' => 2, 'hostname' => 'kept.example.com', 'ipaddress' => ''],
		], $hosts))->toBe([1 => [], 2 => [5]]);

	unset($GLOBALS['__test_site_hosts_query']);
});

it('normalizes Site lists, legacy single values and the all Sites forms', function () {
	expect(servcheck_fleet_site_list('3,7,0,7'))->toBe([0, 3, 7])
		->and(servcheck_fleet_site_list([7, '3', 3]))->toBe([3, 7])
		->and(servcheck_fleet_site_list(5))->toBe([5])
		->and(servcheck_fleet_site_list(' 4 , x, 1.5, -2,'))->toBe([4])
		->and(servcheck_fleet_site_list('-1'))->toBe([])
		->and(servcheck_fleet_site_list('3,-1'))->toBe([])
		->and(servcheck_fleet_site_list(''))->toBe([])
		->and(servcheck_fleet_site_list(null))->toBe([])
		->and(servcheck_fleet_site_list([[1], '2']))->toBe([2])
		->and(servcheck_fleet_site_value([]))->toBe('-1')
		->and(servcheck_fleet_site_value([0, 3]))->toBe('0,3')
		->and(servcheck_fleet_placeholders(3))->toBe('?, ?, ?');
});

it('matches no check for a Site scope that holds none', function () {
	// the stub database holds no checks, so no check is in any Site
	expect(servcheck_fleet_scope([0, 10]))->toBe(['1=0', []]);
});

it('keeps only existing Sites and No Site, remembering the page selection', function () {
	$GLOBALS['__test_db_fetch_assoc_handler'] = function (string $sql, array $params): array {
		return str_contains($sql, 'FROM sites') ? array_values(array_map(function (int $id): array {
			return ['id' => $id, 'name' => 'Site ' . $id];
		}, array_intersect($params, [10, 12]))) : [];
	};

	$_REQUEST['site'] = '99,10,0';

	expect(servcheck_fleet_resolve_site())->toBe([0, 10])
		->and($GLOBALS['__test_user_settings']['servcheck_dash_site'])->toBe('0,10')
		->and(servcheck_fleet_site_options([10, 99]))->toBe([-1 => 'All Sites', 0 => 'No Site', 10 => 'Site 10']);

	$_REQUEST['site'] = '-1';

	expect(servcheck_fleet_resolve_site())->toBe([])
		->and($GLOBALS['__test_user_settings']['servcheck_dash_site'])->toBe('-1');

	// a single Site remembered before the filter took several is still honoured
	unset($_REQUEST['site']);
	$GLOBALS['__test_user_settings']['servcheck_dash_site'] = 12;

	expect(servcheck_fleet_resolve_site())->toBe([12]);

	$GLOBALS['__test_user_settings']['servcheck_dash_site'] = 99;

	expect(servcheck_fleet_resolve_site())->toBe([]);
});

it('renders the Site filter as a multiple select led by All Sites, with the selection kept', function () {
	$options = [-1 => 'All Sites', 0 => 'No Site', 2 => 'Branch', 9 => 'Lab'];
	$window  = ['begin' => 0, 'end' => 3600, 'custom' => false, 'preset' => 7];

	ob_start();
	servcheck_dash_toolbar(['options' => $options, 'selected' => [0, 9]], $window, [], [], 0);
	$some = (string) ob_get_clean();

	ob_start();
	servcheck_dash_toolbar(['options' => $options, 'selected' => []], $window, [], [], 0);
	$all = (string) ob_get_clean();

	$select2 = file_exists($GLOBALS['config']['base_path'] . '/include/js/select2.js');

	expect($some)->toContain('<select id="site" class="' . servcheck_dash_site_filter_class($select2) . '" multiple')
		->and($some)->toContain('data-select-all-value="-1" data-select-all-text="All Sites"')
		->and($some)->toMatch('~<option value="-1">All Sites</option><option value="0" selected>No Site</option><option value="2">Branch</option><option value="9" selected>Lab</option>~')
		->and($all)->toContain('<option value="-1" selected>All Sites</option><option value="0">No Site</option>');
});

it('uses core select2 where Cacti ships it and jquery.multiselect elsewhere', function () {
	expect(servcheck_dash_site_filter_class(true))->toBe('select2-multi-count servcheckSiteFilter')
		->and(servcheck_dash_site_filter_class(false))->toBe('multiselect servcheckSiteFilter');
});

it('lists every card in the catalogue and drops the optional ones that do not apply', function () {
	$catalog = servcheck_fleet_card_catalog();

	expect(array_keys($catalog))->toBe(['health', 'availability', 'certs', 'grid', 'protocols', 'mix', 'alerting', 'failures', 'latency', 'slowest', 'triggers', 'offenders', 'pollers'])
		->and(array_keys(servcheck_fleet_card_meta([0, 77])))->toBe(array_values(array_diff(array_keys($catalog), ['triggers', 'pollers'])));
});

it('draws the trend charts without core helpers', function () {
	expect(function_exists('card_columns'))->toBeFalse();

	$columns = servcheck_dash_columns([0, 2, null, 4], 'Failed runs per 1 hour', 'down');
	$lines   = servcheck_dash_multiline([['values' => [1, 2, 3], 'label' => 'api'], ['values' => [null, 5], 'label' => 'one sample']], 'Response time');
	$gapped  = servcheck_dash_multiline([['values' => [1, 2, null, 4, 5, null, 7], 'label' => 'gapped']], 'Response time');
	$spark   = servcheck_dash_sparkline([1, 3, 2], 'Failed runs of api', 'down');

	expect($columns)->toContain('aria-label="Failed runs per 1 hour"')
		->and(substr_count($columns, 'ccColsBar--down'))->toBe(3)
		->and(servcheck_dash_columns([], 'Nothing', 'up'))->toContain('ccCols--empty')
		->and(substr_count($lines, '<polyline'))->toBe(1)
		->and($lines)->toContain('>api</span>')->not->toContain('one sample')
		->and(substr_count($gapped, '<polyline'))->toBe(2)
		->and(servcheck_dash_runs([0 => 1.0, 1 => 2.0, 3 => 4.0]))->toBe([[0 => 1.0, 1 => 2.0], [3 => 4.0]])
		->and(servcheck_dash_multiline([], 'Nothing'))->toContain('ccSpark--empty')
		->and($spark)->toContain('ccSparkArea--down')
		->and(servcheck_dash_sparkline([1], 'One', 'up'))->toContain('ccSpark--empty');
});

it('shows the protocol mix as rows when core has no donut helper', function () {
	expect(servcheck_dash_donut([['count' => 0, 'label' => 'HTTP']], '0', 'checks'))->toBe('');

	$mix = servcheck_dash_donut([['count' => 3, 'label' => 'HTTP'], ['count' => 1, 'label' => 'DNS']], '4', 'checks');

	expect($mix)->toContain('ccDistLabel" title="HTTP"')->toContain('width:33.33%');
});

it('writes the geometry-free chart markup itself', function () {
	expect(servcheck_dash_ring(150.0, '100%', 'OK', 'good'))->toContain('ccRing--up')->toContain('--cc-pct:100.00')
		->and(substr_count(servcheck_dash_waffle(42.4, '42% notify', 'warn'), 'ccWaffleCell--warn'))->toBe(42)
		->and(servcheck_dash_gauge(0.0, 'No runs', '', 'none'))->not->toContain('ccGaugeValue--')
		->and(substr_count(servcheck_dash_gauge(50.0, '95%', '10 runs', 'warn', [90, 99]), 'ccGaugeTick'))->toBe(2)
		->and(servcheck_dash_stack([['count' => 0, 'severity' => 'up', 'label' => 'OK']]))->toBe('')
		->and(servcheck_dash_stack([['count' => 1, 'severity' => 'up', 'label' => 'OK'], ['count' => 0, 'severity' => 'down', 'label' => 'Error']]))->toContain('OK (1)')->not->toContain('Error (0)')
		->and(servcheck_dash_tiles([['value' => 'Ok', 'label' => '<b>', 'severity' => 'up', 'href' => '/h?id=1']]))->toContain('<a class="ccTile ccTile--up servcheckDashTileLink" href="/h?id=1"')->toContain('&lt;b&gt;')
		->and(servcheck_dash_bullet('api', 'avg', 1.0, 2.0, 3.0, 2.5, 5.0, 'warn', '0', '5'))->toContain('left:20.00%;width:40.00%')->toContain('ccBulletAvgMarker" style="left:50.00%')
		->and(servcheck_dash_box('HTTP', 'median', ['min' => 0.0, 'q1' => 1.0, 'median' => 2.0, 'q3' => 3.0, 'max' => 4.0], 4.0, 'none', '0', '4'))->toContain('ccBoxMedian" style="left:50.00%')
		->and(servcheck_dash_pill('Error', 'error'))->toBe('<span class="ccPill ccPill--down">Error</span>');
});

it('formats durations and percentages for the cards', function () {
	expect(servcheck_dash_duration(null))->toBe('No data')
		->and(servcheck_dash_duration(-1))->toBe('No data')
		->and(servcheck_dash_num('x'))->toBe('No data')
		->and(servcheck_dash_num(1234))->toBe('1,234')
		->and(servcheck_dash_pct(null))->toBe('No data')
		->and(servcheck_dash_pct(100.0))->toBe('100%')
		->and(servcheck_dash_pct(99.95))->toBe('99.95%')
		->and(servcheck_dash_pct(42.26))->toBe('42.3%');
});

it('keeps removed cards removed and appends newly available ones', function () {
	$available = ['health', 'grid', 'pollers'];

	expect(servcheck_dash_layout_normalize(null, $available))->toBe(['order' => $available, 'expanded' => []])
		->and(servcheck_dash_layout_normalize(['order' => ['grid', 'gone', 'grid'], 'removed' => ['health'], 'expanded' => ['grid' => true, 'gone' => true]], $available))
		->toBe(['order' => ['grid', 'pollers'], 'expanded' => ['grid' => true]]);
});

it('keeps the positions of cards outside the current Site when saving a layout', function () {
	$previous = ['order' => ['pollers', 'health', 'grid'], 'expanded' => ['pollers' => true], 'removed' => ['triggers']];
	$posted   = ['order' => ['grid', 'health'], 'expanded' => [], 'removed' => []];

	expect(servcheck_dash_layout_merge($posted, $previous, ['health', 'grid']))
		->toBe(['order' => ['pollers', 'grid', 'health'], 'expanded' => ['pollers' => true], 'removed' => ['triggers']])
		->and(servcheck_dash_layout_merge($posted, null, ['health', 'grid']))->toBe($posted);
});

it('accepts only an offered refresh interval from a validated POST', function () {
	expect(servcheck_dash_refresh_save('servcheck_dash_refresh'))->toContain('Invalid request');

	expect(array_keys(servcheck_dash_refresh_intervals()))->toBe([0, 30, 60, 300]);
});
