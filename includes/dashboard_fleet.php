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
 * The Service Check Dashboard: fleet-wide cards over every service check, or
 * the checks of the selected Cacti Sites. Service checks are keyed by hostname/IP address
 * rather than by device, so a check belongs to a Site through the Cacti device
 * whose hostname matches its hostname (without a port or IPv6 brackets) or its
 * IP address, as the Monitor plugin matches them. Checks matching no device
 * with an existing Site fall under "No Site": a device without a Site, or whose
 * Site was deleted, counts as No Site.
 *
 * Cards marked live show the current state of the checks. The others read the
 * check log over the selected timespan, which is Cacti's own graph timespan
 * (a preset such as Last Day, or a custom From/To range).
 */

include_once(__DIR__ . '/dashboard_common.php');

/** The number of time buckets the trend cards split the timespan into. */
const SERVCHECK_DASH_BUCKETS = 24;

/** The most status tiles the status grid draws before it truncates. */
const SERVCHECK_DASH_GRID_MAX = 200;

/**
 * The host part of a service check hostname, as a Cacti device would record
 * it: lower case, without a ':port' suffix or the brackets around an IPv6
 * address ('Web1.example.com:8443' is 'web1.example.com', '[2001:db8::1]:443'
 * is '2001:db8::1'). A bare IPv6 address is left as it is.
 *
 * @param string $hostname The plugin_servcheck_test hostname or ipaddress.
 *
 * @return string
 */
function servcheck_fleet_normalize_host(string $hostname): string {
	$hostname = strtolower(trim($hostname));

	if (str_starts_with($hostname, '[')) {
		$end = strpos($hostname, ']');

		return $end === false ? substr($hostname, 1) : substr($hostname, 1, $end - 1);
	}

	if (substr_count($hostname, ':') === 1) {
		return (string) strstr($hostname, ':', true);
	}

	return $hostname;
}

/**
 * Map each service check to the Sites of the Cacti devices it matches.
 *
 * @param array $tests Rows with id, hostname and ipaddress.
 * @param array $hosts Rows with hostname and site_id (devices not deleted).
 *
 * @return array<int, int[]> Site ids (none for no Site) keyed by service check id.
 */
function servcheck_fleet_test_sites(array $tests, array $hosts): array {
	$by_name = [];

	foreach ($hosts as $host) {
		if ((int) $host['site_id'] > 0) {
			$by_name[strtolower(trim((string) $host['hostname']))][] = (int) $host['site_id'];
		}
	}

	$map = [];

	foreach ($tests as $test) {
		$sites = [];

		foreach ([(string) $test['hostname'], (string) $test['ipaddress']] as $name) {
			$name = servcheck_fleet_normalize_host($name);

			if ($name !== '' && isset($by_name[$name])) {
				$sites = array_merge($sites, $by_name[$name]);
			}
		}

		$map[(int) $test['id']] = array_values(array_unique($sites));
	}

	return $map;
}

/**
 * The Sites of every service check, from the Cacti devices they match.
 * Memoized for the request.
 *
 * @return array<int, int[]> Site ids keyed by service check id.
 */
function servcheck_fleet_site_map(): array {
	static $map = null;

	if ($map !== null) {
		return $map;
	}

	$tests = db_fetch_assoc('SELECT id, hostname, ipaddress
		FROM plugin_servcheck_test');

	$tests = is_array($tests) ? $tests : [];
	$names = [];

	foreach ($tests as $test) {
		foreach ([(string) $test['hostname'], (string) $test['ipaddress']] as $name) {
			$name = servcheck_fleet_normalize_host($name);

			if ($name !== '') {
				$names[$name] = true;
			}
		}
	}

	$hosts = [];

	foreach (array_chunk(array_keys($names), 1000) as $chunk) {
		$hosts = array_merge($hosts, servcheck_fleet_site_hosts($chunk));
	}

	$map = servcheck_fleet_test_sites($tests, $hosts);

	return $map;
}

/**
 * The Cacti devices (not deleted) with these hostnames and their Site. A
 * device whose Site no longer exists reports Site 0, so it counts as No Site
 * and never matches a selected Site, as in the other site-aware plugins.
 *
 * @param string[] $names Lower case hostnames, well under MySQL's placeholder limit.
 *
 * @return array Rows with hostname and site_id.
 */
function servcheck_fleet_site_hosts(array $names): array {
	if ($names === []) {
		return [];
	}

	$rows = db_fetch_assoc_prepared('SELECT h.hostname,
		CASE WHEN h.site_id = 0 OR NOT EXISTS (SELECT 1 FROM sites AS ns WHERE ns.id = h.site_id) THEN 0 ELSE h.site_id END AS site_id
		FROM host AS h
		WHERE h.deleted = ?
		AND h.hostname IN (' . servcheck_fleet_placeholders(cacti_sizeof($names)) . ')',
		array_merge([''], $names));

	return is_array($rows) ? $rows : [];
}

/**
 * Normalize a Site scope to a sorted list of unique site ids. Accepts an array
 * of ids or a comma separated list (a single legacy id included); -1 or an
 * empty value means all Sites (an empty list), 0 means checks without a Site,
 * and pieces that are not whole numbers are dropped.
 *
 * @param mixed $value The requested or remembered Site scope.
 *
 * @return int[] The site ids; empty for all Sites.
 */
function servcheck_fleet_site_list($value): array {
	$pieces = is_array($value) ? $value : explode(',', is_scalar($value) ? (string) $value : '');
	$sites  = [];

	foreach ($pieces as $piece) {
		if (!is_scalar($piece) || !preg_match('/^\s*-?[0-9]+\s*$/', (string) $piece)) {
			continue;
		}

		$site = (int) $piece;

		if ($site === -1) {
			return [];
		}

		if ($site >= 0) {
			$sites[$site] = $site;
		}
	}

	sort($sites);

	return array_values($sites);
}

/**
 * The request/setting value of a Site scope: the comma separated site ids, or
 * -1 for all Sites.
 *
 * @param int[] $sites The Site scope.
 *
 * @return string
 */
function servcheck_fleet_site_value(array $sites): string {
	return $sites === [] ? '-1' : implode(',', $sites);
}

/**
 * A comma separated list of $count prepared statement placeholders.
 *
 * @param int $count The number of placeholders.
 *
 * @return string
 */
function servcheck_fleet_placeholders(int $count): string {
	return implode(', ', array_fill(0, max(1, $count), '?'));
}

/**
 * The service checks in a Site scope: those matching a device of a selected
 * Site and, when 0 is selected, those matching no device with a Site.
 *
 * @param int[] $sites The site ids (0 for no Site); not empty.
 * @param array $map   A servcheck_fleet_site_map() value.
 *
 * @return int[] Service check ids.
 */
function servcheck_fleet_scope_ids(array $sites, array $map): array {
	$no_site = in_array(0, $sites, true);
	$ids     = [];

	foreach ($map as $id => $test_sites) {
		if (($no_site && $test_sites === []) || array_intersect($test_sites, $sites) !== []) {
			$ids[] = (int) $id;
		}
	}

	return $ids;
}

/**
 * The service check condition (over alias t) and bound values for a Site scope.
 *
 * @param int[] $sites The site ids (0 for no Site); empty for all Sites.
 *
 * @return array{0: string, 1: array}
 */
function servcheck_fleet_scope(array $sites): array {
	if ($sites === []) {
		return ['1=1', []];
	}

	$ids = servcheck_fleet_scope_ids($sites, servcheck_fleet_site_map());

	if ($ids === []) {
		return ['1=0', []];
	}

	return ['t.id IN (' . servcheck_fleet_placeholders(cacti_sizeof($ids)) . ')', $ids];
}

/**
 * The Site filter options: "All Sites" (-1) first, "No Site", each Site
 * holding a device that a service check matches, and any selected Site that
 * still exists, so a selection can always be cleared.
 *
 * @param int[] $selected The selected site ids.
 *
 * @return array<int, string>
 */
function servcheck_fleet_site_options(array $selected = []): array {
	static $cache = [];

	$key = servcheck_fleet_site_value($selected);

	if (isset($cache[$key])) {
		return $cache[$key];
	}

	$present = [];

	foreach (servcheck_fleet_site_map() as $test_sites) {
		foreach ($test_sites as $site) {
			$present[$site] = $site;
		}
	}

	foreach ($selected as $site) {
		if ($site > 0) {
			$present[$site] = $site;
		}
	}

	$options = [-1 => __('All Sites', 'servcheck'), 0 => __('No Site', 'servcheck')];

	if ($present !== []) {
		$ids  = array_values($present);
		$rows = db_fetch_assoc_prepared('SELECT id, name
			FROM sites
			WHERE id IN (' . servcheck_fleet_placeholders(cacti_sizeof($ids)) . ')
			ORDER BY name',
			$ids);

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$options[(int) $row['id']] = (string) $row['name'];
		}
	}

	$cache[$key] = $options;

	return $options;
}

/**
 * Resolve the Sites the dashboard is scoped to. A requested 'site' (a comma
 * separated list of site ids, -1 for all) wins; otherwise the remembered Sites
 * are used. Sites that no longer exist are dropped, so the filter always shows
 * the scope the cards are drawn for.
 *
 * @param bool $remember Whether requested Sites become the remembered ones.
 *                       Only the page does this: a card refresh or layout save
 *                       still in flight after the user picks other Sites must
 *                       not put the old Sites back.
 *
 * @return int[] The site ids (0 for checks without a Site); empty for all.
 */
function servcheck_fleet_resolve_site(bool $remember = true): array {
	if (isset_request_var('site')) {
		$sites = servcheck_fleet_site_list(get_filter_request_var('site', FILTER_VALIDATE_IS_NUMERIC_LIST));
		$sites = array_values(array_intersect($sites, array_keys(servcheck_fleet_site_options($sites))));
		$value = servcheck_fleet_site_value($sites);

		if ($remember && (string) read_user_setting('servcheck_dash_site', '-1') !== $value) {
			set_user_setting('servcheck_dash_site', $value);
		}

		return $sites;
	}

	$sites = servcheck_fleet_site_list(read_user_setting('servcheck_dash_site', '-1'));

	return array_values(array_intersect($sites, array_keys(servcheck_fleet_site_options($sites))));
}

/**
 * Classify a service check the way the Tests list colours its rows, except
 * that a check not tested yet is 'pending' rather than an error, and a check
 * without a duration trigger is never 'duration'.
 *
 * @param array $test A plugin_servcheck_test row.
 *
 * @return string A $servcheck_states key, or 'pending'.
 */
function servcheck_fleet_state(array $test): string {
	$result = (string) ($test['last_result'] ?? 'not yet');

	if (($test['enabled'] ?? '') === '') {
		return 'disabled';
	}

	if ($result === 'not yet') {
		return 'pending';
	}

	if ($result === 'ok' && (float) ($test['duration_trigger'] ?? 0) > 0 && (int) ($test['duration_count'] ?? 0) > 0 && (int) ($test['triggered_duration'] ?? 0) >= (int) $test['duration_count']) {
		return 'duration';
	}

	if ((int) ($test['failures'] ?? 0) > 0 && (int) $test['failures'] < (int) ($test['downtrigger'] ?? 0)) {
		return 'failing';
	}

	if ($result === 'ok' && ($test['last_result_search'] ?? '') === 'not ok') {
		return 'warning';
	}

	return $result === 'ok' ? 'ok' : 'error';
}

/**
 * The Card API severity of a service check state.
 *
 * @param string $state A servcheck_fleet_state() value.
 *
 * @return string 'up', 'warn', 'down' or 'none'.
 */
function servcheck_fleet_state_severity(string $state): string {
	switch ($state) {
		case 'ok':
			return 'up';
		case 'duration':
		case 'warning':
		case 'failing':
			return 'warn';
		case 'error':
			return 'down';
		default:
			return 'none';
	}
}

/**
 * The display labels of the service check states, worst first.
 *
 * @return array<string, string>
 */
function servcheck_fleet_state_labels(): array {
	return [
		'error'    => __('Error', 'servcheck'),
		'failing'  => __('Failing', 'servcheck'),
		'warning'  => __('Warning', 'servcheck'),
		'duration' => __('Long duration', 'servcheck'),
		'ok'       => __('Ok', 'servcheck'),
		'pending'  => __('Not tested yet', 'servcheck'),
		'disabled' => __('Disabled', 'servcheck'),
	];
}

/**
 * The protocol family of a service check type ('web_https' is 'web').
 *
 * @param string $type The plugin_servcheck_test.type value.
 *
 * @return string
 */
function servcheck_fleet_family(string $type): string {
	$family = strtok($type, '_');

	return ($family === false || $family === '') ? 'other' : $family;
}

/**
 * The display label of a protocol family.
 *
 * @param string $family A servcheck_fleet_family() value.
 *
 * @return string
 */
function servcheck_fleet_family_label(string $family): string {
	$labels = [
		'web'  => __('HTTP', 'servcheck'),
		'mail' => __('Mail', 'servcheck'),
		'dns'  => __('DNS', 'servcheck'),
		'ldap' => __('LDAP', 'servcheck'),
		'ftp'  => __('FTP/TFTP/SCP', 'servcheck'),
		'smb'  => __('SMB', 'servcheck'),
		'mqtt' => __('MQTT', 'servcheck'),
		'rest' => __('REST API', 'servcheck'),
		'snmp' => __('SNMP', 'servcheck'),
		'ssh'  => __('SSH/SFTP', 'servcheck'),
	];

	return $labels[$family] ?? __('Other', 'servcheck');
}

/**
 * Whether a service check would notify anyone when it fails, by the rules the
 * poller sends with (servcheck_process.php): notifications are not disabled
 * globally, the check's own notifications are on, and at least one recipient
 * resolves to an address: a Cacti account with an email address, a Thold
 * notification list with addresses (only while Thold is installed), or an
 * extra address.
 *
 * @param array $test       A plugin_servcheck_test row.
 * @param array $recipients A servcheck_fleet_recipients() value.
 *
 * @return string 'notifies', 'no_recipients' or 'off'.
 */
function servcheck_fleet_alerting(array $test, array $recipients): string {
	if ($recipients['suppressed'] || ($test['notify'] ?? '') === '') {
		return 'off';
	}

	foreach (explode(',', (string) ($test['notify_accounts'] ?? '')) as $account) {
		if (isset($recipients['accounts'][(int) $account])) {
			return 'notifies';
		}
	}

	if (isset($recipients['lists'][(int) ($test['notify_list'] ?? 0)])) {
		return 'notifies';
	}

	foreach (explode(',', (string) ($test['notify_extra'] ?? '')) as $address) {
		if (trim($address) !== '') {
			return 'notifies';
		}
	}

	return 'no_recipients';
}

/**
 * The recipients the poller can resolve: whether notifications are disabled
 * globally, the Cacti accounts with an email address and, while Thold is
 * installed, the notification lists with addresses. Memoized for the request.
 *
 * @return array{suppressed: bool, accounts: array<int, bool>, lists: array<int, bool>}
 */
function servcheck_fleet_recipients(): array {
	static $recipients = null;

	if ($recipients !== null) {
		return $recipients;
	}

	$accounts = db_fetch_assoc("SELECT id
		FROM user_auth
		WHERE email_address != ''");

	$lists = [];

	if (api_plugin_installed('thold') && db_table_exists('plugin_notification_lists')) {
		$lists = db_fetch_assoc("SELECT id
			FROM plugin_notification_lists
			WHERE emails != ''");
	}

	$recipients = [
		'suppressed' => read_config_option('servcheck_disable_notification') == 'on',
		'accounts'   => array_fill_keys(array_map('intval', array_column(is_array($accounts) ? $accounts : [], 'id')), true),
		'lists'      => array_fill_keys(array_map('intval', array_column(is_array($lists) ? $lists : [], 'id')), true),
	];

	return $recipients;
}

/**
 * The expiry bucket of a certificate.
 *
 * @param int $expires The expiry time (Unix seconds).
 * @param int $now     The current time.
 *
 * @return string 'expired', 'd7', 'd30', 'd90' or 'later'.
 */
function servcheck_fleet_cert_bucket(int $expires, int $now): string {
	$days = ($expires - $now) / 86400;

	if ($days < 0) {
		return 'expired';
	}

	if ($days < 7) {
		return 'd7';
	}

	if ($days < 30) {
		return 'd30';
	}

	return $days < 90 ? 'd90' : 'later';
}

/**
 * The certificate expiry buckets: label and severity, most urgent first.
 *
 * @return array<string, array{0: string, 1: string}> Keyed like servcheck_fleet_cert_bucket().
 */
function servcheck_fleet_cert_labels(): array {
	return [
		'expired' => [__('Expired', 'servcheck'), 'down'],
		'd7'      => [__('Under 7 days', 'servcheck'), 'down'],
		'd30'     => [__('Under 30 days', 'servcheck'), 'warn'],
		'd90'     => [__('Under 90 days', 'servcheck'), 'up'],
		'later'   => [__('90 days or more', 'servcheck'), 'up'],
	];
}

/**
 * The Tests list State filter value of each dashboard state. Disabled is the
 * list's own Disabled state; the others are values only the dashboard uses.
 *
 * @return array<int, string> servcheck_fleet_state() values keyed by filter value.
 */
function servcheck_fleet_list_states(): array {
	return [
		2 => 'disabled',
		4 => 'error',
		5 => 'failing',
		6 => 'warning',
		7 => 'duration',
		8 => 'ok',
		9 => 'pending',
	];
}

/**
 * The Tests list Certificate filter value of each certificate expiry bucket.
 *
 * @return array<int, string> servcheck_fleet_cert_bucket() values keyed by filter value.
 */
function servcheck_fleet_list_certs(): array {
	return [1 => 'expired', 2 => 'd7', 3 => 'd30', 4 => 'd90', 5 => 'later'];
}

/**
 * The Tests list URL showing exactly the checks behind a dashboard tile. Every
 * filter is set, so a remembered search or page cannot hide any of them.
 *
 * @param int[]       $sites  The Site scope.
 * @param string|null $state  A servcheck_fleet_state() value, or null for any.
 * @param string|null $bucket A servcheck_fleet_cert_bucket() value, or null for any.
 *
 * @return string
 */
function servcheck_fleet_list_url(array $sites, ?string $state = null, ?string $bucket = null): string {
	global $config;

	$state_value = $state === null ? false : array_search($state, servcheck_fleet_list_states(), true);
	$cert_value  = $bucket === null ? false : array_search($bucket, servcheck_fleet_list_certs(), true);

	return $config['url_path'] . 'plugins/servcheck/servcheck_test.php?state=' . ($state_value === false ? -1 : $state_value)
		. '&cert=' . ($cert_value === false ? -1 : $cert_value)
		. '&site=' . servcheck_fleet_site_value($sites)
		. '&rfilter=&page=1';
}

/**
 * The checks the Tests list shows for its dashboard filters: the Site scope,
 * a dashboard State and a Certificate expiry bucket, classified exactly as the
 * dashboard tiles count them.
 *
 * @param int[] $sites The Site scope.
 * @param int   $state The State filter value.
 * @param int   $cert  The Certificate filter value.
 *
 * @return int[]|null The service check ids, or null when no filter applies.
 */
function servcheck_fleet_list_ids(array $sites, int $state, int $cert): ?array {
	$states  = servcheck_fleet_list_states();
	$buckets = servcheck_fleet_list_certs();

	// the list filters Disabled itself, so only a Site scope needs the ids then
	$by_state = $state !== 2 && isset($states[$state]);
	$by_cert  = isset($buckets[$cert]);

	if ($sites === [] && !$by_state && !$by_cert) {
		return null;
	}

	$ids = [];

	foreach (servcheck_fleet_tests($sites) as $id => $test) {
		if (!$by_state || $test['state'] === $states[$state]) {
			$ids[(int) $id] = (int) $id;
		}
	}

	if ($by_cert) {
		$now     = time();
		$matches = [];

		foreach (servcheck_fleet_cert_expiry($sites) as $id => $expires) {
			if (isset($ids[$id]) && servcheck_fleet_cert_bucket($expires, $now) === $buckets[$cert]) {
				$matches[$id] = $id;
			}
		}

		$ids = $matches;
	}

	return array_values($ids);
}

/**
 * The severity of an availability percentage against the 99% and 99.9% marks.
 *
 * @param float|null $pct The availability.
 *
 * @return string
 */
function servcheck_fleet_availability_severity(?float $pct): string {
	if ($pct === null) {
		return 'none';
	}

	return $pct >= 99.9 ? 'up' : ($pct >= 99 ? 'warn' : 'down');
}

/**
 * Place an availability on the gauge, which spans 90-100% so the 99% and 99.9%
 * marks stand apart; anything below 90% pins the needle at the left.
 *
 * @param float $pct The availability.
 *
 * @return float The gauge fill, 0-100.
 */
function servcheck_fleet_gauge_fill(float $pct): float {
	return max(0.0, min(100.0, ($pct - 90) * 10));
}

/**
 * Resolve the timespan the log-based cards cover from Cacti's graph timespan
 * session (a preset or a custom From/To range). A seed replaces it for the
 * rest of the request, for callers without a browser session (Intropage).
 *
 * @param array|null $seed A window to use instead of the session timespan.
 *
 * @return array{begin: int, end: int, custom: bool, preset: int}
 */
function servcheck_fleet_window(?array $seed = null): array {
	static $window = null;

	if ($seed !== null) {
		$window = $seed;
	}

	if ($window !== null) {
		return $window;
	}

	global $config;

	include($config['base_path'] . '/lib/timespan_settings.php');

	$end   = (int) ($_SESSION['sess_current_timespan_end_now'] ?? time());
	$begin = (int) ($_SESSION['sess_current_timespan_begin_now'] ?? ($end - 86400));

	$window = [
		'begin'  => min($begin, $end - 60),
		'end'    => $end,
		'custom' => (int) ($_SESSION['sess_current_timespan'] ?? -1) === 0,
		'preset' => (int) ($_SESSION['sess_current_timespan'] ?? 7),
	];

	return $window;
}

/**
 * The hint describing a timespan card: the timespan and, when the timespan
 * reaches back past the log retention, how far back the log goes.
 *
 * @param array  $window    A servcheck_fleet_window() value.
 * @param string $measure   What the card measures.
 * @param int    $retention The log retention in days (0 keeps logs forever).
 * @param int    $now       The current time.
 *
 * @return string
 */
function servcheck_fleet_window_hint(array $window, string $measure, int $retention, int $now): string {
	global $graph_timespans;

	if ($window['custom'] || !isset($graph_timespans[$window['preset']])) {
		$span = __('%s to %s', date('Y-m-d H:i', $window['begin']), date('Y-m-d H:i', $window['end']), 'servcheck');
	} else {
		$span = $graph_timespans[$window['preset']];
	}

	$hint = $measure . ' · ' . $span;

	if ($retention > 0 && $window['begin'] < $now - $retention * 86400) {
		$hint .= ' · ' . __('logs are kept for %d days', $retention, 'servcheck');
	}

	return $hint;
}

/**
 * The hint of a card showing the current state of the checks.
 *
 * @param string $measure What the card measures.
 *
 * @return string
 */
function servcheck_fleet_live_hint(string $measure): string {
	return $measure . ' · ' . __('now', 'servcheck');
}

/**
 * The number of trend buckets for a timespan: SERVCHECK_DASH_BUCKETS, or one
 * per minute for a timespan too short for that, so no bucket reaches past the
 * end of the timespan.
 *
 * @param array $window A servcheck_fleet_window() value.
 *
 * @return int
 */
function servcheck_fleet_bucket_count(array $window): int {
	return max(1, min(SERVCHECK_DASH_BUCKETS, intdiv($window['end'] - $window['begin'], 60)));
}

/**
 * The width of one trend bucket, in seconds.
 *
 * @param array $window A servcheck_fleet_window() value.
 *
 * @return int
 */
function servcheck_fleet_bucket_seconds(array $window): int {
	return max(1, (int) ceil(($window['end'] - $window['begin']) / servcheck_fleet_bucket_count($window)));
}

/**
 * Spread bucketed rows over every bucket of the timespan, leaving buckets
 * with no run as null so trend lines skip them rather than drop to zero.
 *
 * @param array  $rows    Rows with a 'bucket' index and the value column.
 * @param string $column  The value column.
 * @param mixed  $missing The value of a bucket with no row.
 * @param int    $count   The number of buckets (servcheck_fleet_bucket_count()).
 *
 * @return array The values, oldest first.
 */
function servcheck_fleet_series(array $rows, string $column, $missing, int $count): array {
	$series = array_fill(0, $count, $missing);

	foreach ($rows as $row) {
		$bucket = (int) $row['bucket'];

		if ($bucket >= 0 && $bucket < $count) {
			$series[$bucket] = is_numeric($row[$column]) ? (float) $row[$column] : $missing;
		}
	}

	return $series;
}

/**
 * A "nice" full-scale value at or above a maximum (1, 2 or 5 times a power of
 * ten), so the scale captions read well.
 *
 * @param float $max The largest value to show.
 *
 * @return float
 */
function servcheck_fleet_nice_scale(float $max): float {
	if ($max <= 0 || !is_finite($max)) {
		return 1.0;
	}

	$power = 10 ** floor(log10($max));

	foreach ([1, 2, 5, 10] as $step) {
		if ($max <= $step * $power) {
			return $step * $power;
		}
	}

	return 10 * $power;
}

/**
 * The scoped service checks with their dashboard state. Memoized per Site.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<int, array> Keyed by service check id.
 */
function servcheck_fleet_tests(array $sites): array {
	static $cache = [];

	$key = servcheck_fleet_site_value($sites);

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = servcheck_fleet_scope($sites);

		$rows = db_fetch_assoc_prepared("SELECT t.id, t.name, t.type, t.enabled, t.notify, t.notify_list,
			t.notify_accounts, t.notify_extra, t.poller_id, t.hostname, t.checkcert, t.last_check,
			t.last_result, t.last_result_search, t.last_error, t.last_duration, t.duration_trigger,
			t.duration_count, t.triggered_duration, t.failures, t.downtrigger
			FROM plugin_servcheck_test AS t
			WHERE $where
			ORDER BY t.name",
			$params);

		$cache[$key] = [];

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$row['state'] = servcheck_fleet_state($row);

			$cache[$key][(int) $row['id']] = $row;
		}
	}

	return $cache[$key];
}

/**
 * Count the scoped service checks per state.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<string, int> Keyed like servcheck_fleet_state_labels().
 */
function servcheck_fleet_state_counts(array $sites): array {
	$counts = array_fill_keys(array_keys(servcheck_fleet_state_labels()), 0);

	foreach (servcheck_fleet_tests($sites) as $test) {
		$counts[$test['state']]++;
	}

	return $counts;
}

/**
 * The log condition and bound values for a time range over the scoped checks,
 * joining the log (alias l) to its check (alias t).
 *
 * @param int[] $sites The Site scope.
 * @param int $begin The range start (Unix seconds, inclusive).
 * @param int $end   The range end (Unix seconds, exclusive).
 *
 * @return array{0: string, 1: array}
 */
function servcheck_fleet_log_scope(array $sites, int $begin, int $end): array {
	[$where, $params] = servcheck_fleet_scope($sites);

	return ["l.last_check >= ? AND l.last_check < ? AND $where", array_merge([date('Y-m-d H:i:s', $begin), date('Y-m-d H:i:s', $end)], $params)];
}

/**
 * Per-check run totals and response times over a time range. Memoized.
 *
 * @param int[] $sites The Site scope.
 * @param int $begin The range start.
 * @param int $end   The range end.
 *
 * @return array<int, array> Keyed by service check id: ok, bad, runs, avg, min, max.
 */
function servcheck_fleet_log_totals(array $sites, int $begin, int $end): array {
	static $cache = [];

	$key = servcheck_fleet_site_value($sites) . '|' . $begin . '|' . $end;

	if (!array_key_exists($key, $cache)) {
		[$where, $params] = servcheck_fleet_log_scope($sites, $begin, $end);

		$rows = db_fetch_assoc_prepared("SELECT l.test_id, SUM(l.result = 'ok') AS ok, SUM(l.result = 'error') AS bad,
			COUNT(*) AS runs, AVG(l.duration) AS avg, MIN(l.duration) AS min, MAX(l.duration) AS max
			FROM plugin_servcheck_log AS l
			INNER JOIN plugin_servcheck_test AS t
			ON t.id = l.test_id
			WHERE $where
			GROUP BY l.test_id",
			$params);

		$cache[$key] = [];

		foreach ((is_array($rows) ? $rows : []) as $row) {
			$cache[$key][(int) $row['test_id']] = $row;
		}
	}

	return $cache[$key];
}

/**
 * Successful and failed runs summed over every scoped check in a time range.
 *
 * @param int[] $sites The Site scope.
 * @param int $begin The range start.
 * @param int $end   The range end.
 *
 * @return array{ok: int, bad: int}
 */
function servcheck_fleet_run_totals(array $sites, int $begin, int $end): array {
	$totals = ['ok' => 0, 'bad' => 0];

	foreach (servcheck_fleet_log_totals($sites, $begin, $end) as $row) {
		$totals['ok']  += (int) $row['ok'];
		$totals['bad'] += (int) $row['bad'];
	}

	return $totals;
}

/**
 * The availability of a set of runs: successful runs out of all decided runs.
 *
 * @param int $ok  Successful runs.
 * @param int $bad Failed runs.
 *
 * @return float|null Null when there were no runs.
 */
function servcheck_fleet_availability(int $ok, int $bad): ?float {
	return ($ok + $bad) > 0 ? $ok / ($ok + $bad) * 100 : null;
}

/**
 * Bucketed run figures over the timespan, for every scoped check together or
 * per check.
 *
 * @param int[] $sites    The Site scope.
 * @param array $window   A servcheck_fleet_window() value.
 * @param int[] $test_ids Limit to and group by these checks; [] for all, together.
 *
 * @return array Rows with test_id (when grouped), bucket, bad and avg.
 */
function servcheck_fleet_buckets(array $sites, array $window, array $test_ids = []): array {
	[$where, $params] = servcheck_fleet_log_scope($sites, $window['begin'], $window['end']);

	$group  = 'bucket';
	$select = '';

	if ($test_ids !== []) {
		$where .= ' AND l.test_id IN (' . implode(',', array_map('intval', $test_ids)) . ')';
		$group  = 'l.test_id, bucket';
		$select = 'l.test_id, ';
	}

	$rows = db_fetch_assoc_prepared("SELECT $select FLOOR((UNIX_TIMESTAMP(l.last_check) - UNIX_TIMESTAMP(?)) / ?) AS bucket,
		SUM(l.result = 'error') AS bad, AVG(l.duration) AS avg
		FROM plugin_servcheck_log AS l
		INNER JOIN plugin_servcheck_test AS t
		ON t.id = l.test_id
		WHERE $where
		GROUP BY $group",
		array_merge([date('Y-m-d H:i:s', $window['begin']), servcheck_fleet_bucket_seconds($window)], $params));

	return is_array($rows) ? $rows : [];
}

/**
 * The latest recorded certificate expiry of each scoped check that verifies
 * certificates, from the runs still in the log. Memoized per Site, as both the
 * card and its header accent need it.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<int, int> Expiry time (Unix seconds) keyed by service check id.
 */
function servcheck_fleet_cert_expiry(array $sites): array {
	static $cache = [];

	$key = servcheck_fleet_site_value($sites);

	if (array_key_exists($key, $cache)) {
		return $cache[$key];
	}

	$ids = [];

	foreach (servcheck_fleet_tests($sites) as $id => $test) {
		if ($test['enabled'] === 'on' && $test['checkcert'] === 'on') {
			$ids[] = (int) $id;
		}
	}

	$cache[$key] = [];

	if ($ids === []) {
		return $cache[$key];
	}

	$retention = servcheck_fleet_retention();

	// bounded by the retention so the scan stays within the rows still logged
	$rows = db_fetch_assoc_prepared("SELECT l.test_id, UNIX_TIMESTAMP(l.cert_expire) AS expires
		FROM plugin_servcheck_log AS l
		INNER JOIN (
			SELECT test_id, MAX(id) AS id
			FROM plugin_servcheck_log
			WHERE test_id IN (" . implode(',', $ids) . ")
			AND last_check >= ?
			AND cert_expire > '2000-01-01'
			GROUP BY test_id
		) AS latest
		ON latest.id = l.id",
		[date('Y-m-d H:i:s', $retention > 0 ? time() - $retention * 86400 : 0)]);

	foreach ((is_array($rows) ? $rows : []) as $row) {
		$cache[$key][(int) $row['test_id']] = (int) $row['expires'];
	}

	return $cache[$key];
}

/**
 * The log retention in effect, in days, or 0 when logs are kept indefinitely.
 *
 * @return int
 */
function servcheck_fleet_retention(): int {
	return servcheck_log_retention();
}

/**
 * Every dashboard card in its default order: title, column span (out of 8)
 * and whether the card clips with a "show more" control.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function servcheck_fleet_card_catalog(): array {
	return [
		'health'       => ['title' => __('Service Health', 'servcheck'),              'span' => 4, 'expandable' => false],
		'availability' => ['title' => __('Availability', 'servcheck'),                'span' => 2, 'expandable' => false],
		'certs'        => ['title' => __('Certificate Expiry', 'servcheck'),          'span' => 2, 'expandable' => true],
		'grid'         => ['title' => __('Status Grid', 'servcheck'),                 'span' => 8, 'expandable' => true],
		'protocols'    => ['title' => __('Results by Protocol', 'servcheck'),         'span' => 4, 'expandable' => true],
		'mix'          => ['title' => __('Protocol Mix', 'servcheck'),                'span' => 2, 'expandable' => false],
		'alerting'     => ['title' => __('Alert Coverage', 'servcheck'),              'span' => 2, 'expandable' => false],
		'failures'     => ['title' => __('Failed Runs', 'servcheck'),                 'span' => 4, 'expandable' => false],
		'latency'      => ['title' => __('Response Time by Protocol', 'servcheck'),   'span' => 4, 'expandable' => true],
		'slowest'      => ['title' => __('Slowest Checks', 'servcheck'),              'span' => 4, 'expandable' => false],
		'triggers'     => ['title' => __('Closest to Duration Trigger', 'servcheck'), 'span' => 4, 'expandable' => true],
		'offenders'    => ['title' => __('Top Offenders', 'servcheck'),               'span' => 8, 'expandable' => true],
		'pollers'      => ['title' => __('Checks by Data Collector', 'servcheck'),    'span' => 4, 'expandable' => true],
	];
}

/**
 * The dashboard's card registry for a Site scope, in default order. The poller
 * card appears only when the scoped checks run on more than one data
 * collector, and the duration card only when a scoped check has a duration
 * trigger.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<string, array{title: string, span: int, expandable: bool}>
 */
function servcheck_fleet_card_meta(array $sites): array {
	$pollers  = [];
	$triggers = false;

	foreach (servcheck_fleet_tests($sites) as $test) {
		$pollers[(int) $test['poller_id']] = true;
		$triggers = $triggers || ($test['enabled'] === 'on' && (float) $test['duration_trigger'] > 0);
	}

	$meta = servcheck_fleet_card_catalog();

	if (!$triggers) {
		unset($meta['triggers']);
	}

	if (cacti_sizeof($pollers) < 2) {
		unset($meta['pollers']);
	}

	return $meta;
}

/**
 * The items of a row-limited card that fit an Intropage panel. Everything is
 * kept when there is no limit or it all fits; otherwise as many as fit in the
 * rows left after the rows already used and one "+N more" row, at least one.
 *
 * @param array    $items     The items, in display order.
 * @param int|null $limit     The panel rows, or null for no limit.
 * @param int      $used      The rows the card already uses.
 * @param int      $per_line  Items sharing a row (tiles).
 * @param int      $item_rows Rows each item takes.
 *
 * @return array The items to show, keys kept.
 */
function servcheck_fleet_take(array $items, ?int $limit, int $used, int $per_line = 1, int $item_rows = 1): array {
	if ($limit === null || $used + (int) ceil(cacti_sizeof($items) / $per_line) * $item_rows <= $limit) {
		return $items;
	}

	return array_slice($items, 0, max(1, intdiv($limit - $used - 1, $item_rows)) * $per_line, true);
}

/**
 * The muted "+N more" row of a row-limited card, linking to the dashboard.
 *
 * @param int   $hidden The items left out.
 * @param int[] $sites  The Site scope.
 *
 * @return string '' when nothing was left out.
 */
function servcheck_fleet_more(int $hidden, array $sites): string {
	global $config;

	if ($hidden <= 0) {
		return '';
	}

	$url = $config['url_path'] . 'plugins/servcheck/servcheck_test.php?action=dashboard&site=' . servcheck_fleet_site_value($sites);

	return '<p class="servcheckDashNote"><a href="' . html_escape($url) . '">' . __esc('+%s more', number_format_i18n($hidden, 0), 'servcheck') . '</a></p>';
}

/**
 * Service Health: the share of tested checks that are OK and a tile per state.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_health(array $sites, ?int $limit = null): string {
	$counts = servcheck_fleet_state_counts($sites);
	$total  = array_sum($counts);

	if ($total === 0) {
		return servcheck_dash_empty(__('No service checks in this scope.', 'servcheck'));
	}

	$tested = $total - $counts['disabled'] - $counts['pending'];
	$pct    = $tested > 0 ? $counts['ok'] / $tested * 100 : null;
	$tiles  = [];

	foreach (servcheck_fleet_state_labels() as $state => $label) {
		// a row-limited panel shows only the states that hold checks
		if ($limit !== null && $counts[$state] === 0) {
			continue;
		}

		$tiles[] = [
			'value'    => number_format_i18n($counts[$state], 0),
			'label'    => $label,
			'severity' => $counts[$state] > 0 ? servcheck_fleet_state_severity($state) : 'none',
			'title'    => __('List these service checks', 'servcheck'),
			'href'     => servcheck_fleet_list_url($sites, $state),
		];
	}

	$ring = servcheck_dash_ring($pct ?? 0.0, servcheck_dash_pct($pct), __('%s of %s OK', number_format_i18n($counts['ok'], 0), number_format_i18n($tested, 0), 'servcheck'), $pct === null ? 'none' : ($pct >= 100 ? 'up' : ($counts['error'] > 0 ? 'down' : 'warn')));

	if ($limit !== null && 3 + (int) ceil(cacti_sizeof($tiles) / 2) > $limit) {
		$ring = '';
	}

	$shown = servcheck_fleet_take($tiles, $limit, $ring === '' ? 0 : 3, 2);

	return '<div class="servcheckDashSplit">'
		. $ring
		. servcheck_dash_tiles($shown)
		. '</div>'
		. servcheck_fleet_more(cacti_sizeof($tiles) - cacti_sizeof($shown), $sites);
}

/**
 * Availability: successful runs out of all runs over the timespan on a gauge
 * spanning 90-100%, and the failed runs compared with the previous timespan.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_availability(array $sites, ?int $limit = null): string {
	$window  = servcheck_fleet_window();
	$current = servcheck_fleet_run_totals($sites, $window['begin'], $window['end']);
	$pct     = servcheck_fleet_availability($current['ok'], $current['bad']);

	if ($pct === null) {
		return servcheck_dash_empty(__('No runs were logged in this timespan.', 'servcheck'));
	}

	$html = servcheck_dash_gauge(servcheck_fleet_gauge_fill($pct), servcheck_dash_pct($pct),
		__('%s runs', number_format_i18n($current['ok'] + $current['bad'], 0), 'servcheck'),
		servcheck_fleet_availability_severity($pct), [90, 99]);

	// the gauge takes three rows and the failed runs one more
	if ($limit === null || $limit >= 4) {
		$html .= servcheck_dash_stat(number_format_i18n($current['bad'], 0), __('Failed runs', 'servcheck'), servcheck_fleet_failure_delta($sites, $window, $current['bad']), false);
	}

	return $html;
}

/**
 * Certificate Expiry: the checks verifying certificates per expiry bucket and
 * those expiring within 30 days.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_certs(array $sites, ?int $limit = null): string {
	$expiry = servcheck_fleet_cert_expiry($sites);

	if ($expiry === []) {
		return servcheck_dash_empty(__('No enabled check has recorded a certificate.', 'servcheck'));
	}

	$now     = time();
	$labels  = servcheck_fleet_cert_labels();
	$counts  = array_fill_keys(array_keys($labels), 0);
	$tests   = servcheck_fleet_tests($sites);
	$soonest = [];

	foreach ($expiry as $id => $expires) {
		$bucket = servcheck_fleet_cert_bucket($expires, $now);
		$counts[$bucket]++;

		if (in_array($bucket, ['expired', 'd7', 'd30'], true)) {
			$soonest[$id] = $expires;
		}
	}

	$tiles = [];

	foreach ($labels as $bucket => $label) {
		// a row-limited panel shows only the buckets that hold certificates
		if ($limit !== null && $counts[$bucket] === 0) {
			continue;
		}

		$tiles[] = [
			'value'    => number_format_i18n($counts[$bucket], 0),
			'label'    => $label[0],
			'severity' => $counts[$bucket] > 0 ? $label[1] : 'none',
			'title'    => __('List these service checks', 'servcheck'),
			'href'     => servcheck_fleet_list_url($sites, null, $bucket),
		];
	}

	if ($limit !== null && $soonest !== []) {
		// keep the table header, one certificate and the "+N more" row; the
		// summary gives up its least urgent buckets (listed last) to make room
		$table = 2 + (cacti_sizeof($soonest) > 1 ? 1 : 0);
		$tiles = array_slice($tiles, 0, max(0, $limit - $table) * 2);
	}

	$html = servcheck_dash_tiles($tiles);

	if ($soonest !== []) {
		asort($soonest);

		// the tile rows and the table header come first
		$shown = servcheck_fleet_take($soonest, $limit, (int) ceil(cacti_sizeof($tiles) / 2) + 1);

		$html .= '<table class="servcheckDashTable"><thead><tr>' . servcheck_dash_th(__('Service Check', 'servcheck')) . servcheck_dash_th(__('Days Left', 'servcheck'), true) . '</tr></thead><tbody>';

		foreach ($shown as $id => $expires) {
			$days = (int) floor(($expires - $now) / 86400);

			$html .= '<tr><td><a class="linkEditMain" href="' . html_escape(servcheck_dash_history_url($id)) . '">' . html_escape($tests[$id]['name']) . '</a></td>'
				. servcheck_dash_num_td(number_format_i18n($days, 0), $days) . '</tr>';
		}

		$html .= '</tbody></table>' . servcheck_fleet_more(cacti_sizeof($soonest) - cacti_sizeof($shown), $sites);
	}

	return $html;
}

/**
 * Status Grid: one tile per check, worst state first, linked to its history.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_grid(array $sites, ?int $limit = null): string {
	$tests = servcheck_fleet_tests($sites);

	if ($tests === []) {
		return servcheck_dash_empty(__('No service checks in this scope.', 'servcheck'));
	}

	$labels = servcheck_fleet_state_labels();
	$rank   = array_flip(array_keys($labels));

	uasort($tests, function (array $a, array $b) use ($rank): int {
		return [$rank[$a['state']], strtolower($a['name'])] <=> [$rank[$b['state']], strtolower($b['name'])];
	});

	// four tiles a row in the two-column Intropage panel
	$shown = $limit === null ? array_slice($tests, 0, SERVCHECK_DASH_GRID_MAX, true) : servcheck_fleet_take($tests, $limit, 0, 4);
	$tiles = [];

	foreach ($shown as $id => $test) {
		$detail  = servcheck_fleet_family_label(servcheck_fleet_family((string) $test['type'])) . ' · ' . $test['hostname'];
		$detail .= ($test['state'] === 'error' && (string) $test['last_error'] !== '') ? ' · ' . $test['last_error'] : '';

		$tiles[] = [
			'value'    => $labels[$test['state']],
			'label'    => $test['name'],
			'severity' => servcheck_fleet_state_severity($test['state']),
			'title'    => $detail,
			'href'     => servcheck_dash_history_url((int) $id),
		];
	}

	$html = '<div class="servcheckDashGrid">' . servcheck_dash_tiles($tiles) . '</div>';

	if ($limit !== null) {
		return $html . servcheck_fleet_more(cacti_sizeof($tests) - cacti_sizeof($shown), $sites);
	}

	if (cacti_sizeof($tests) > SERVCHECK_DASH_GRID_MAX) {
		$html .= '<p class="servcheckDashNote">' . __esc('Showing the %d worst of %d checks. Use the Tests tab for the rest.', SERVCHECK_DASH_GRID_MAX, cacti_sizeof($tests), 'servcheck') . '</p>';
	}

	return $html;
}

/**
 * Group the scoped checks by protocol family, largest family first.
 *
 * @param int[] $sites The Site scope.
 *
 * @return array<string, array> Each family's checks keyed by id.
 */
function servcheck_fleet_by_family(array $sites): array {
	$families = [];

	foreach (servcheck_fleet_tests($sites) as $id => $test) {
		$families[servcheck_fleet_family((string) $test['type'])][$id] = $test;
	}

	uksort($families, function (string $a, string $b) use ($families): int {
		return [cacti_sizeof($families[$b]), $a] <=> [cacti_sizeof($families[$a]), $b];
	});

	return $families;
}

/**
 * Results by Protocol: a stacked bar of the check states of each family.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_protocols(array $sites, ?int $limit = null): string {
	$families = servcheck_fleet_by_family($sites);

	if ($families === []) {
		return servcheck_dash_empty(__('No service checks in this scope.', 'servcheck'));
	}

	// each family takes two rows: its heading and bar, then the legend
	$shown = servcheck_fleet_take($families, $limit, 0, 1, 2);
	$html  = '';

	foreach ($shown as $family => $tests) {
		$counts = ['up' => 0, 'warn' => 0, 'down' => 0, 'none' => 0];

		foreach ($tests as $test) {
			$counts[servcheck_fleet_state_severity($test['state'])]++;
		}

		$html .= '<div class="servcheckDashFamily"><div class="ccBarHead"><span>' . html_escape(servcheck_fleet_family_label($family)) . '</span>'
			. '<span>' . __esc('%s of %s OK', number_format_i18n($counts['up'], 0), number_format_i18n(cacti_sizeof($tests), 0), 'servcheck') . '</span></div>'
			. servcheck_dash_stack([
				['count' => $counts['up'],   'severity' => 'up',   'label' => __('OK', 'servcheck')],
				['count' => $counts['warn'], 'severity' => 'warn', 'label' => __('Warning', 'servcheck')],
				['count' => $counts['down'], 'severity' => 'down', 'label' => __('Error', 'servcheck')],
				['count' => $counts['none'], 'severity' => 'none', 'label' => __('Disabled or not tested', 'servcheck')],
			])
			. '</div>';
	}

	return $html . servcheck_fleet_more(cacti_sizeof($families) - cacti_sizeof($shown), $sites);
}

/**
 * Protocol Mix: the share of checks per protocol family.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_mix(array $sites, ?int $limit = null): string {
	$segments = [];
	$total    = 0;

	foreach (servcheck_fleet_by_family($sites) as $family => $tests) {
		$segments[] = ['count' => cacti_sizeof($tests), 'label' => servcheck_fleet_family_label($family)];
		$total     += cacti_sizeof($tests);
	}

	if ($total === 0) {
		return servcheck_dash_empty(__('No service checks in this scope.', 'servcheck'));
	}

	// the shared series palette has six colours, so fold the smallest families
	// into one segment rather than repeat a colour; without core's donut each
	// segment is a row, so a row-limited panel folds down to its rows
	$most = ($limit === null || function_exists('card_donut')) ? 6 : max(2, $limit);

	if (cacti_sizeof($segments) > $most) {
		$rest       = array_slice($segments, $most - 1);
		$segments   = array_slice($segments, 0, $most - 1);
		$segments[] = ['count' => array_sum(array_column($rest, 'count')), 'label' => __('Other', 'servcheck')];
	}

	return servcheck_dash_donut($segments, number_format_i18n($total, 0), __('checks', 'servcheck'));
}

/**
 * Alert Coverage: the share of enabled checks that notify someone on failure.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_alerting(array $sites, ?int $limit = null): string {
	$counts     = ['notifies' => 0, 'no_recipients' => 0, 'off' => 0];
	$recipients = servcheck_fleet_recipients();

	foreach (servcheck_fleet_tests($sites) as $test) {
		if ($test['enabled'] === 'on') {
			$counts[servcheck_fleet_alerting($test, $recipients)]++;
		}
	}

	$total = array_sum($counts);

	if ($total === 0) {
		return servcheck_dash_empty(__('No enabled service checks in this scope.', 'servcheck'));
	}

	$pct  = $counts['notifies'] / $total * 100;
	$note = $recipients['suppressed'] ? '<p class="servcheckDashNote">' . __esc('Notifications are disabled for all service checks in the Servcheck settings.', 'servcheck') . '</p>' : '';

	// the filled cells are the checks that notify, so they are always drawn as
	// good; checks without recipients raise the card's header accent instead
	$waffle = servcheck_dash_waffle($pct, __('%s of enabled checks notify someone when they fail', servcheck_dash_pct($pct), 'servcheck'), 'up');

	// a row-limited panel keeps the bar and its legend (two rows) and the note
	if ($limit !== null && 3 + 2 + ($note === '' ? 0 : 1) > $limit) {
		$waffle = '';
	}

	return $waffle
		. servcheck_dash_stack([
			['count' => $counts['notifies'],      'severity' => 'up',   'label' => __('Notifies', 'servcheck')],
			['count' => $counts['no_recipients'], 'severity' => 'down', 'label' => __('No recipients', 'servcheck')],
			['count' => $counts['off'],           'severity' => 'none', 'label' => __('Notifications off', 'servcheck')],
		])
		. $note;
}

/**
 * Whether the log still holds the whole timespan before the selected one, so
 * a comparison with it is fair. With logs kept for eight days, Last Week's
 * previous week is mostly pruned and would read as a sharp rise.
 *
 * @param array $window    A servcheck_fleet_window() value.
 * @param int   $retention The log retention in days (0 keeps logs forever).
 * @param int   $now       The current time.
 *
 * @return bool
 */
function servcheck_fleet_previous_logged(array $window, int $retention, int $now): bool {
	return $retention <= 0 || 2 * $window['begin'] - $window['end'] >= $now - $retention * 86400;
}

/**
 * The change in failed runs since the previous timespan, or null when the
 * previous timespan is not fully logged or had no failures to compare with.
 *
 * @param int[] $sites   The Site scope.
 * @param array $window  A servcheck_fleet_window() value.
 * @param int   $current The failed runs in the timespan.
 *
 * @return float|null
 */
function servcheck_fleet_failure_delta(array $sites, array $window, int $current): ?float {
	if (!servcheck_fleet_previous_logged($window, servcheck_fleet_retention(), time())) {
		return null;
	}

	$previous = servcheck_fleet_run_totals($sites, 2 * $window['begin'] - $window['end'], $window['begin']);

	return servcheck_dash_delta($current, $previous['bad']);
}

/**
 * Failed Runs: failed runs per time bucket over the timespan, with the total
 * compared with the previous timespan.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_failures(array $sites, ?int $limit = null): string {
	$window  = servcheck_fleet_window();
	$current = servcheck_fleet_run_totals($sites, $window['begin'], $window['end']);

	if ($current['ok'] + $current['bad'] === 0) {
		return servcheck_dash_empty(__('No runs were logged in this timespan.', 'servcheck'));
	}

	$series = servcheck_fleet_series(servcheck_fleet_buckets($sites, $window), 'bad', 0, servcheck_fleet_bucket_count($window));

	// the total and the chart take four rows; the note needs a fifth
	return servcheck_dash_stat(number_format_i18n($current['bad'], 0), __('Failed runs', 'servcheck'), servcheck_fleet_failure_delta($sites, $window, $current['bad']), false)
		. servcheck_dash_columns($series, __('Failed runs per %s', servcheck_fleet_bucket_label($window), 'servcheck'), $current['bad'] > 0 ? 'down' : 'up')
		. ($limit === null || $limit >= 5 ? '<p class="servcheckDashNote">' . __esc('Each column is %s; oldest on the left.', servcheck_fleet_bucket_label($window), 'servcheck') . '</p>' : '');
}

/**
 * A readable width of one trend bucket ('1 h', '15 min'), abbreviated so it
 * needs no plural forms.
 *
 * @param array $window A servcheck_fleet_window() value.
 *
 * @return string
 */
function servcheck_fleet_bucket_label(array $window): string {
	$seconds = servcheck_fleet_bucket_seconds($window);

	if ($seconds >= 86400) {
		return __('%s d', number_format_i18n($seconds / 86400, $seconds % 86400 === 0 ? 0 : 1), 'servcheck');
	}

	if ($seconds >= 3600) {
		return __('%s h', number_format_i18n($seconds / 3600, $seconds % 3600 === 0 ? 0 : 1), 'servcheck');
	}

	return __('%s min', number_format_i18n($seconds / 60, 0), 'servcheck');
}

/**
 * Response Time by Protocol: the spread of each check's average response time
 * over the timespan, as one box plot per protocol family.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_latency(array $sites, ?int $limit = null): string {
	$window = servcheck_fleet_window();
	$totals = servcheck_fleet_log_totals($sites, $window['begin'], $window['end']);
	$tests  = servcheck_fleet_tests($sites);
	$groups = [];

	foreach ($totals as $id => $row) {
		if (isset($tests[$id]) && is_numeric($row['avg'])) {
			$groups[servcheck_fleet_family((string) $tests[$id]['type'])][] = (float) $row['avg'];
		}
	}

	if ($groups === []) {
		return servcheck_dash_empty(__('No runs were logged in this timespan.', 'servcheck'));
	}

	$stats = [];
	$high  = 0.0;

	foreach ($groups as $family => $values) {
		$stats[$family] = servcheck_dash_quartiles($values);
		$high           = max($high, $stats[$family]['max']);
	}

	uasort($stats, function (array $a, array $b): int {
		return $b['median'] <=> $a['median'];
	});

	$scale = servcheck_fleet_nice_scale($high);
	$shown = servcheck_fleet_take($stats, $limit, 0);
	$html  = '';

	foreach ($shown as $family => $stat) {
		$html .= servcheck_dash_box(servcheck_fleet_family_label($family),
			__('median %s · %d checks', servcheck_dash_duration($stat['median']), cacti_sizeof($groups[$family]), 'servcheck'),
			$stat, $scale, 'none', servcheck_dash_duration(0), servcheck_dash_duration($scale));
	}

	return $html . servcheck_fleet_more(cacti_sizeof($stats) - cacti_sizeof($shown), $sites);
}

/**
 * Slowest Checks: the average response time trend of the five checks with the
 * highest average over the timespan.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_slowest(array $sites, ?int $limit = null): string {
	$window = servcheck_fleet_window();
	$totals = servcheck_fleet_log_totals($sites, $window['begin'], $window['end']);
	$tests  = servcheck_fleet_tests($sites);

	uasort($totals, function (array $a, array $b): int {
		return (float) $b['avg'] <=> (float) $a['avg'];
	});

	$top = array_slice(array_keys(array_filter($totals, function (array $row): bool {
		return is_numeric($row['avg']);
	})), 0, 5);

	if ($top === []) {
		return servcheck_dash_empty(__('No runs were logged in this timespan.', 'servcheck'));
	}

	// a row-limited panel drops the chart (three rows) before cutting the table
	$chart = $limit === null || 3 + 1 + cacti_sizeof($top) <= $limit;
	$shown = servcheck_fleet_take($top, $limit, 1);
	$html  = '';

	if ($chart) {
		$per_test = [];

		foreach (servcheck_fleet_buckets($sites, $window, $top) as $row) {
			$per_test[(int) $row['test_id']][] = $row;
		}

		$series = [];

		foreach ($top as $id) {
			$series[] = ['values' => servcheck_fleet_series($per_test[$id] ?? [], 'avg', null, servcheck_fleet_bucket_count($window)), 'label' => $tests[$id]['name']];
		}

		$html .= servcheck_dash_multiline($series, __('Average response time of the slowest checks per %s', servcheck_fleet_bucket_label($window), 'servcheck'));
	}

	$rows = '';

	foreach ($shown as $id) {
		$rows .= '<tr><td><a class="linkEditMain" href="' . html_escape(servcheck_dash_history_url($id)) . '">' . html_escape($tests[$id]['name']) . '</a></td>'
			. servcheck_dash_num_td(servcheck_dash_duration($totals[$id]['avg']), $totals[$id]['avg'])
			. servcheck_dash_num_td(servcheck_dash_duration($totals[$id]['max']), $totals[$id]['max']) . '</tr>';
	}

	return $html
		. '<table class="servcheckDashTable"><thead><tr>' . servcheck_dash_th(__('Service Check', 'servcheck')) . servcheck_dash_th(__('Average', 'servcheck'), true) . servcheck_dash_th(__('Maximum', 'servcheck'), true) . '</tr></thead><tbody>' . $rows . '</tbody></table>'
		. servcheck_fleet_more(cacti_sizeof($top) - cacti_sizeof($shown), $sites);
}

/**
 * Closest to Duration Trigger: the response time range of the checks with a
 * duration trigger, nearest the trigger first, with the trigger marked.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_triggers(array $sites, ?int $limit = null): string {
	$window = servcheck_fleet_window();
	$totals = servcheck_fleet_log_totals($sites, $window['begin'], $window['end']);
	$rows   = [];

	foreach (servcheck_fleet_tests($sites) as $id => $test) {
		$trigger = (float) $test['duration_trigger'];

		if ($test['enabled'] === 'on' && $trigger > 0 && isset($totals[$id]) && is_numeric($totals[$id]['max'])) {
			$rows[$id] = ['test' => $test, 'trigger' => $trigger, 'ratio' => (float) $totals[$id]['max'] / $trigger] + $totals[$id];
		}
	}

	if ($rows === []) {
		return servcheck_dash_empty(__('No check with a duration trigger ran in this timespan.', 'servcheck'));
	}

	uasort($rows, function (array $a, array $b): int {
		return $b['ratio'] <=> $a['ratio'];
	});

	$shown = $limit === null ? array_slice($rows, 0, 10, true) : servcheck_fleet_take($rows, $limit, 0);
	$html  = '';

	foreach ($shown as $row) {
		$scale = servcheck_fleet_nice_scale(max($row['trigger'] * 1.25, (float) $row['max']));
		$sev   = (float) $row['max'] > $row['trigger'] ? 'down' : ((float) $row['avg'] > $row['trigger'] * 0.8 ? 'warn' : 'up');

		$html .= servcheck_dash_bullet($row['test']['name'],
			__('avg %s · max %s · trigger %s', servcheck_dash_duration($row['avg']), servcheck_dash_duration($row['max']), servcheck_dash_duration($row['trigger']), 'servcheck'),
			(float) $row['min'], (float) $row['avg'], (float) $row['max'], $row['trigger'], $scale, $sev,
			servcheck_dash_duration(0), servcheck_dash_duration($scale));
	}

	return $html . ($limit === null ? '' : servcheck_fleet_more(cacti_sizeof($rows) - cacti_sizeof($shown), $sites));
}

/**
 * Top Offenders: the checks with failed runs in the timespan, most failures
 * first, with each one's failed runs over time.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_offenders(array $sites, ?int $limit = null): string {
	$window = servcheck_fleet_window();
	$totals = array_filter(servcheck_fleet_log_totals($sites, $window['begin'], $window['end']), function (array $row): bool {
		return (int) $row['bad'] > 0;
	});

	if ($totals === []) {
		return servcheck_dash_empty(__('No failed runs in this timespan.', 'servcheck'));
	}

	uasort($totals, function (array $a, array $b): int {
		return (int) $b['bad'] <=> (int) $a['bad'];
	});

	// the table header takes a row of a row-limited panel
	$offenders = cacti_sizeof($totals);
	$totals    = $limit === null ? array_slice($totals, 0, 25, true) : servcheck_fleet_take($totals, $limit, 1);
	$tests     = servcheck_fleet_tests($sites);
	$labels   = servcheck_fleet_state_labels();
	$per_test = [];

	foreach (servcheck_fleet_buckets($sites, $window, array_keys($totals)) as $row) {
		$per_test[(int) $row['test_id']][] = $row;
	}

	$html = '<table class="servcheckDashTable"><thead><tr>'
		. servcheck_dash_th(__('Service Check', 'servcheck'))
		. servcheck_dash_th(__('Protocol', 'servcheck'))
		. servcheck_dash_th(__('Status', 'servcheck'))
		. servcheck_dash_th(__('Failed Runs', 'servcheck'), true)
		. servcheck_dash_th(__('Availability', 'servcheck'), true)
		. '<th>' . __esc('Failed Runs over Time', 'servcheck') . '</th>'
		. servcheck_dash_th(__('Last Error', 'servcheck'))
		. '</tr></thead><tbody>';

	foreach ($totals as $id => $row) {
		$test = $tests[$id];
		$pct  = servcheck_fleet_availability((int) $row['ok'], (int) $row['bad']);

		$html .= '<tr>'
			. '<td><a class="linkEditMain" href="' . html_escape(servcheck_dash_history_url($id)) . '">' . html_escape($test['name']) . '</a></td>'
			. '<td>' . html_escape(servcheck_fleet_family_label(servcheck_fleet_family((string) $test['type']))) . '</td>'
			. '<td>' . servcheck_dash_pill($labels[$test['state']], servcheck_fleet_state_severity($test['state'])) . '</td>'
			. servcheck_dash_num_td(number_format_i18n((int) $row['bad'], 0), $row['bad'])
			. servcheck_dash_num_td(servcheck_dash_pct($pct), $pct)
			. '<td class="servcheckDashSpark">' . servcheck_dash_sparkline(servcheck_fleet_series($per_test[$id] ?? [], 'bad', 0, servcheck_fleet_bucket_count($window)), __('Failed runs of %s per %s', $test['name'], servcheck_fleet_bucket_label($window), 'servcheck'), 'down') . '</td>'
			. '<td>' . html_escape((string) $test['last_error']) . '</td>'
			. '</tr>';
	}

	return $html . '</tbody></table>' . ($limit === null ? '' : servcheck_fleet_more($offenders - cacti_sizeof($totals), $sites));
}

/**
 * Checks by Data Collector: the scoped checks and failing checks per poller.
 *
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_body_pollers(array $sites, ?int $limit = null): string {
	$names  = array_column((array) db_fetch_assoc('SELECT id, name FROM poller'), 'name', 'id');
	$counts = [];

	foreach (servcheck_fleet_tests($sites) as $test) {
		$poller = (int) $test['poller_id'];
		$counts[$poller] ??= ['total' => 0, 'failing' => 0];
		$counts[$poller]['total']++;

		if (servcheck_fleet_state_severity($test['state']) === 'down') {
			$counts[$poller]['failing']++;
		}
	}

	uasort($counts, function (array $a, array $b): int {
		return $b['total'] <=> $a['total'];
	});

	$rows = [];

	foreach ($counts as $poller => $count) {
		$rows[] = [
			'label'    => $names[$poller] ?? __('Data Collector %d', $poller, 'servcheck'),
			'value'    => $count['total'],
			'display'  => __('%s checks · %s in error', number_format_i18n($count['total'], 0), number_format_i18n($count['failing'], 0), 'servcheck'),
			'severity' => $count['failing'] > 0 ? 'down' : 'up',
		];
	}

	$shown = servcheck_fleet_take($rows, $limit, 0);

	return servcheck_dash_distribution($shown) . servcheck_fleet_more(cacti_sizeof($rows) - cacti_sizeof($shown), $sites);
}

/**
 * The hint of a card: what it measures and over which period.
 *
 * @param string $key The card identifier.
 *
 * @return string
 */
function servcheck_fleet_card_hint(string $key): string {
	$live = [
		'health'    => __('Share of tested checks that are OK, and checks per state', 'servcheck'),
		'certs'     => __('Latest certificate expiry of each enabled check that verifies certificates', 'servcheck'),
		'grid'      => __('One tile per check, worst first; select a tile for its log history', 'servcheck'),
		'protocols' => __('Check states per protocol', 'servcheck'),
		'mix'       => __('Checks per protocol; beyond five protocols the smallest are grouped as Other', 'servcheck'),
		'alerting'  => __('Enabled checks that notify someone when they fail', 'servcheck'),
		'pollers'   => __('Checks and checks in error per data collector', 'servcheck'),
	];

	if (isset($live[$key])) {
		return servcheck_fleet_live_hint($live[$key]);
	}

	$timespan = [
		'availability' => __('Successful runs out of all runs; the gauge spans 90-100% with marks at 99% and 99.9%', 'servcheck'),
		'failures'     => __('Failed runs, compared with the previous timespan', 'servcheck'),
		'latency'      => __('Spread of each check\'s average response time, per protocol', 'servcheck'),
		'slowest'      => __('Average response time of the five slowest checks', 'servcheck'),
		'triggers'     => __('Response time range against each check\'s duration trigger (dashed)', 'servcheck'),
		'offenders'    => __('Checks with failed runs, most first', 'servcheck'),
	];

	// only the timespan cards read Cacti's timespan
	return isset($timespan[$key]) ? servcheck_fleet_window_hint(servcheck_fleet_window(), $timespan[$key], servcheck_fleet_retention(), time()) : '';
}

/**
 * Render the body of a dashboard card.
 *
 * @param string   $key   The card identifier.
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The Intropage panel rows to fit, or null for no limit.
 *
 * @return string
 */
function servcheck_fleet_card_body(string $key, array $sites, ?int $limit = null): string {
	$bodies = [
		'health'       => 'servcheck_fleet_body_health',
		'availability' => 'servcheck_fleet_body_availability',
		'certs'        => 'servcheck_fleet_body_certs',
		'grid'         => 'servcheck_fleet_body_grid',
		'protocols'    => 'servcheck_fleet_body_protocols',
		'mix'          => 'servcheck_fleet_body_mix',
		'alerting'     => 'servcheck_fleet_body_alerting',
		'failures'     => 'servcheck_fleet_body_failures',
		'latency'      => 'servcheck_fleet_body_latency',
		'slowest'      => 'servcheck_fleet_body_slowest',
		'triggers'     => 'servcheck_fleet_body_triggers',
		'offenders'    => 'servcheck_fleet_body_offenders',
		'pollers'      => 'servcheck_fleet_body_pollers',
	];

	return isset($bodies[$key]) ? $bodies[$key]($sites, $limit) : '';
}

/**
 * The header severity accent of a card.
 *
 * @param string $key  The card identifier.
 * @param int[]  $sites The Site scope.
 *
 * @return string
 */
function servcheck_fleet_card_state(string $key, array $sites): string {
	switch ($key) {
		case 'health':
		case 'grid':
		case 'protocols':
			$counts = servcheck_fleet_state_counts($sites);

			return $counts['error'] > 0 ? 'down' : (($counts['failing'] + $counts['warning'] + $counts['duration']) > 0 ? 'warn' : ($counts['ok'] > 0 ? 'up' : ''));
		case 'availability':
			$window = servcheck_fleet_window();
			$totals = servcheck_fleet_run_totals($sites, $window['begin'], $window['end']);

			return servcheck_fleet_availability_severity(servcheck_fleet_availability($totals['ok'], $totals['bad']));
		case 'certs':
			$worst = '';

			foreach (servcheck_fleet_cert_expiry($sites) as $expires) {
				$bucket = servcheck_fleet_cert_bucket($expires, time());

				if ($bucket === 'expired' || $bucket === 'd7') {
					return 'down';
				}

				$worst = $bucket === 'd30' ? 'warn' : ($worst === '' ? 'up' : $worst);
			}

			return $worst;
		case 'alerting':
			$recipients = servcheck_fleet_recipients();

			if ($recipients['suppressed']) {
				return 'warn';
			}

			foreach (servcheck_fleet_tests($sites) as $test) {
				if ($test['enabled'] === 'on' && servcheck_fleet_alerting($test, $recipients) === 'no_recipients') {
					return 'warn';
				}
			}

			return '';
	}

	return '';
}

/**
 * Render a complete dashboard card.
 *
 * @param string $key      The card identifier.
 * @param int[]  $sites    The Site scope.
 * @param bool   $expanded Whether the card opens expanded.
 *
 * @return string '' for an unknown key.
 */
function servcheck_fleet_render_card(string $key, array $sites, bool $expanded = false): string {
	$meta = servcheck_fleet_card_meta($sites);

	if (!isset($meta[$key])) {
		return '';
	}

	return servcheck_dash_card_chrome($key, $meta[$key]['title'], $meta[$key]['span'], $meta[$key]['expandable'], $expanded,
		servcheck_fleet_card_state($key, $sites), servcheck_fleet_card_hint($key), servcheck_fleet_card_body($key, $sites));
}

/**
 * AJAX: render one dashboard card.
 *
 * @return string A JSON document with the card key and HTML.
 */
function servcheck_fleet_card_ajax(): string {
	if (!servcheck_dash_valid_post()) {
		return servcheck_dash_json(['error' => __('Invalid request. Please try again.', 'servcheck')]);
	}

	$sites = servcheck_fleet_resolve_site(false);
	$key   = isset_request_var('card') ? (string) get_nfilter_request_var('card') : '';

	if (!isset(servcheck_fleet_card_meta($sites)[$key])) {
		return servcheck_dash_json(['error' => __('Unknown card.', 'servcheck')]);
	}

	$expanded = isset_request_var('expanded') && get_nfilter_request_var('expanded') === '1';

	return servcheck_dash_json(['card' => $key, 'html' => servcheck_fleet_render_card($key, $sites, $expanded)]);
}

/**
 * AJAX: persist the posted dashboard layout for the current user.
 *
 * @return string A JSON status document.
 */
function servcheck_fleet_layout_save(): string {
	if (!servcheck_dash_valid_post()) {
		return servcheck_dash_json(['error' => __('Invalid request. Please try again.', 'servcheck')]);
	}

	return servcheck_dash_layout_store('servcheck_dash_layout', array_keys(servcheck_fleet_card_meta(servcheck_fleet_resolve_site(false))));
}

/**
 * AJAX: persist the posted auto-refresh interval for the current user.
 *
 * @return string A JSON status document.
 */
function servcheck_fleet_refresh_save(): string {
	return servcheck_dash_refresh_save('servcheck_dash_refresh');
}

/**
 * Render the dashboard page. Called from servcheck_test.php for
 * action=dashboard, after the page header and the tab bar.
 *
 * @return void
 */
function servcheck_fleet_dashboard(): void {
	global $config;

	$sites     = servcheck_fleet_resolve_site();
	$scope     = servcheck_fleet_site_value($sites);
	$window    = servcheck_fleet_window();
	$meta      = servcheck_fleet_card_meta($sites);
	$available = array_keys($meta);
	$layout    = servcheck_dash_layout_normalize(json_decode((string) read_user_setting('servcheck_dash_layout', '', true), true), $available);
	$absent    = array_values(array_diff($available, $layout['order']));
	$refresh   = (int) read_user_setting('servcheck_dash_refresh', 0);
	$reload    = 'servcheck_test.php?action=dashboard&site=' . $scope;

	servcheck_dash_print_css();
	servcheck_dash_print_scripts();
	servcheck_dash_print_refresh($refresh, $config['url_path'] . 'plugins/servcheck/' . $reload . '&header=false');

	servcheck_dash_toolbar(['options' => servcheck_fleet_site_options($sites), 'selected' => $sites], $window, $absent, $meta, $refresh);

	print '<div id="servcheck_dashboard" class="ccGrid"'
		. ' data-scope="' . html_escape($scope) . '"'
		. ' data-reload="' . html_escape($reload) . '">';

	foreach ($layout['order'] as $key) {
		print servcheck_fleet_render_card($key, $sites, !empty($layout['expanded'][$key]));
	}

	print '</div>';

	servcheck_dash_print_init($meta, $available);
}
