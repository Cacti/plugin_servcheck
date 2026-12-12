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
 * Intropage integration: every Service Check Dashboard card is registered as
 * an Intropage panel through Intropage's registration API. Panels register on
 * install, re-sync from the poller (hash-checked, so cheap when unchanged) and
 * unregister on uninstall. Intropage includes this file to call
 * servcheck_intropage_update(), which renders the card body for the panel.
 * Everything here is a no-op when Intropage is not installed.
 */

include_once(__DIR__ . '/functions.php');
include_once(__DIR__ . '/dashboard_fleet.php');

/** The largest panel HTML Intropage's data column holds comfortably. */
const SERVCHECK_INTROPAGE_MAX_HTML = 60000;

/**
 * The Intropage panel width of a dashboard card. Intropage lays panels out on
 * three columns: quarter-panel takes one, as every core panel does, and any
 * other width takes two. Only the Status Grid, a wide tile table, takes two.
 *
 * @param string $key The card identifier.
 *
 * @return string
 */
function servcheck_intropage_width(string $key): string {
	return $key === 'grid' ? 'half-panel' : 'quarter-panel';
}

/**
 * Cut a text to a byte length, on a UTF-8 character boundary, marking a cut
 * with an ellipsis. Intropage caps names and descriptions in bytes, which a
 * translation may exceed.
 *
 * @param string $text The text.
 * @param int    $max  The largest length, in bytes.
 *
 * @return string
 */
function servcheck_intropage_clip(string $text, int $max): string {
	if (strlen($text) <= $max) {
		return $text;
	}

	return mb_strcut($text, 0, $max - 3, 'UTF-8') . '…';
}

/**
 * The Intropage panel definitions, one per dashboard card.
 *
 * @return array<int, array<string, mixed>>
 */
function servcheck_intropage_panels(): array {
	$panels = [];

	foreach (servcheck_fleet_card_catalog() as $key => $card) {
		$panels[] = [
			'panel_id'     => 'servcheck_fleet_' . $key,
			'plugin'       => 'servcheck',
			'name'         => servcheck_intropage_clip($card['title'], 30),
			'description'  => servcheck_intropage_clip(__('The %s card of the Service Check Dashboard.', $card['title'], 'servcheck'), 200),
			'class'        => 'servcheck',
			// PANEL_USER: each viewer gets their own render, checked against the Service Check Admin realm
			'level'        => 1,
			'width'        => servcheck_intropage_width($key),
			// users grow a panel with Intropage's height control; content fits its rows
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'update_func'  => 'servcheck_intropage_update',
			'include_file' => 'plugins/servcheck/includes/intropage.php',
			'enabled'      => true,
			'request_vars' => [
				['name' => 'site', 'type' => servcheck_intropage_site_var_type(), 'required' => false, 'default' => '-1'],
			],
		];
	}

	return $panels;
}

/**
 * The request variable type of the 'site' panel variable: numeric_list when
 * the installed Intropage supports it, otherwise string, which older Intropage
 * releases accept (they reject a registration with an unknown type). An
 * Intropage upgrade changes the definitions, and so the sync hash, which
 * re-registers the panels with the new type.
 *
 * @return string
 */
function servcheck_intropage_site_var_type(): string {
	return (function_exists('intropage_registration_request_var_types') && isset(intropage_registration_request_var_types()['numeric_list'])) ? 'numeric_list' : 'string';
}

/**
 * The installed plugin version, as recorded in plugin_config.
 *
 * @return string
 */
function servcheck_intropage_version(): string {
	return (string) db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		['servcheck']);
}

/**
 * The sync state of a set of panel definitions: a hash of the definitions and
 * the installed plugin version.
 *
 * @param array<int, array<string, mixed>> $panels The panel definitions.
 *
 * @return string
 */
function servcheck_intropage_hash(array $panels): string {
	$version = servcheck_intropage_version();

	return hash('sha256', (string) json_encode($panels) . '|' . $version);
}

/**
 * Register the panels with Intropage when their definitions changed since the
 * last sync, a registration is missing or $force is set, and withdraw panels
 * this plugin registered that are no longer defined.
 *
 * @param bool $force Re-register even when nothing changed.
 *
 * @return void
 */
function servcheck_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel')) {
		return;
	}

	$panels     = servcheck_intropage_panels();
	$hash       = servcheck_intropage_hash($panels);
	$registered = intropage_get_panel_registrations('servcheck');
	$defined    = array_column($panels, 'panel_id');
	$present    = array_column($registered, 'panel_id');

	sort($defined);
	sort($present);

	// the same ids, not just as many: a missing panel and a stale one balance out
	if (!$force && read_config_option('servcheck_intropage_sync', true) === $hash && $present === $defined) {
		return;
	}

	$synced   = true;
	$previous = array_column($registered, null, 'panel_id');

	foreach ($panels as $panel) {
		$old = $previous[$panel['panel_id']] ?? null;

		// keep a panel an administrator disabled in Intropage disabled
		if ($old !== null && array_key_exists('enabled', $old)) {
			$panel['enabled'] = !empty($old['enabled']);
		}

		$result = intropage_register_panel($panel);

		if ($result !== true) {
			$synced = false;

			cacti_log('WARNING: Unable to register the Intropage panel ' . $panel['panel_id'] . ': ' . implode(' ', (array) $result), false, 'SERVCHECK');

			continue;
		}

		// not only when the stored level was 0: after a failed move the level
		// is already 1, and the unsaved hash brings the retry here
		if ((int) $panel['level'] !== 0 && !servcheck_intropage_migrate_system_rows($panel['panel_id'])) {
			$synced = false;

			cacti_log('WARNING: Unable to move the shared result of the Intropage panel ' . $panel['panel_id'] . ' to per-user results, retrying on the next poll', false, 'SERVCHECK');
		}
	}

	foreach ($registered as $row) {
		if (!in_array($row['panel_id'], $defined, true)) {
			intropage_unregister_panel($row['panel_id']);
		}
	}

	if ($synced) {
		set_config_option('servcheck_intropage_sync', $hash);
	}
}

/**
 * Move a former system panel to per-user results. Its shared user 0 result
 * row would go on serving every viewer the old unchecked render, but users'
 * dashboards place the panel by that row's id. Each user placing it gets an
 * empty result row of their own, due at once so the poller fills it through
 * the realm-checked update, the placements move to it keeping their layout,
 * and the shared row goes. A failed step stops the move before the shared row
 * and its placements are removed, so the next sync can finish it.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return bool Whether no shared row is left (true when there was none).
 */
function servcheck_intropage_migrate_system_rows(string $panel_id): bool {
	$shared = db_fetch_assoc_prepared('SELECT id, priority, refresh_interval, trend_interval, height
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = 0',
		[$panel_id]);

	$own = db_fetch_assoc_prepared('SELECT id, user_id
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id > 0',
		[$panel_id]);

	$own = array_column(is_array($own) ? $own : [], 'id', 'user_id');

	foreach ((is_array($shared) ? $shared : []) as $row) {
		$users = db_fetch_assoc_prepared('SELECT DISTINCT user_id
			FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?
			AND user_id > 0',
			[$row['id']]);

		foreach ((is_array($users) ? $users : []) as $user) {
			$user_id = (int) $user['user_id'];

			if (!isset($own[$user_id])) {
				$inserted = db_execute_prepared("INSERT INTO plugin_intropage_panel_data
					(panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval, height, last_update)
					VALUES (?, ?, '', ?, 'grey', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
					[$panel_id, $user_id, $row['priority'], $row['refresh_interval'], $row['trend_interval'], $row['height'], (int) $row['refresh_interval'] + 1]);

				$id = $inserted ? (int) db_fetch_insert_id() : 0;

				if ($id <= 0) {
					return false;
				}

				$own[$user_id] = $id;
			}

			// IGNORE: the user may already place their own row on that dashboard
			if (!db_execute_prepared('UPDATE IGNORE plugin_intropage_panel_dashboard
				SET panel_id = ?
				WHERE panel_id = ?
				AND user_id = ?',
				[$own[$user_id], $row['id'], $user_id])) {
				return false;
			}
		}

		if (!db_execute_prepared('DELETE FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?',
			[$row['id']])) {
			return false;
		}

		if (!db_execute_prepared('DELETE FROM plugin_intropage_panel_data
			WHERE id = ?',
			[$row['id']])) {
			return false;
		}
	}

	return true;
}

/**
 * Withdraw every panel this plugin registered with Intropage and forget the
 * sync state.
 *
 * @return void
 */
function servcheck_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('servcheck');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['servcheck_intropage_sync']);
}

/**
 * The dashboard card a panel renders, or '' for an unknown panel.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return string
 */
function servcheck_intropage_card_key(string $panel_id): string {
	$prefix = 'servcheck_fleet_';

	if (strncmp($panel_id, $prefix, strlen($prefix)) !== 0) {
		return '';
	}

	$key = substr($panel_id, strlen($prefix));

	return array_key_exists($key, servcheck_fleet_card_catalog()) ? $key : '';
}

/**
 * Map a card severity to an Intropage alarm color.
 *
 * @param string $state The card severity ('up', 'warn', 'down', ...).
 *
 * @return string 'red', 'yellow', 'green' or 'grey'.
 */
function servcheck_intropage_alarm(string $state): string {
	switch ($state) {
		case 'down':
		case 'crit':
		case 'error':
			return 'red';
		case 'warn':
		case 'warning':
			return 'yellow';
		case 'up':
		case 'ok':
			return 'green';
	}

	return 'grey';
}

/**
 * The timespan the log-based panels cover: the last day. Panels render from
 * the poller without a browser session, so they cannot follow a user's graph
 * timespan.
 *
 * @param int $now The current time.
 *
 * @return array{begin: int, end: int, custom: bool, preset: int}
 */
function servcheck_intropage_window(int $now): array {
	return [
		'begin'  => $now - 86400,
		'end'    => $now,
		'custom' => false,
		'preset' => defined('GT_LAST_DAY') ? GT_LAST_DAY : 7,
	];
}

/**
 * The link to the plugin stylesheet the card bodies need inside Intropage,
 * which loads only the shared Card API stylesheet. css/dashboard.css scopes
 * every selector to a servcheck class or id, so it cannot restyle the rest of
 * the Intropage page.
 *
 * @return string
 */
function servcheck_intropage_css_link(): string {
	global $config;

	return "<link rel='stylesheet' href='" . html_escape($config['url_path'] . 'plugins/servcheck/css/dashboard.css?v=' . rawurlencode(servcheck_intropage_version())) . "'>";
}

/**
 * Prefix panel HTML with the plugin stylesheet link when it uses a plugin
 * class; HTML built from Card API classes alone needs no link.
 *
 * @param string $html The panel HTML.
 *
 * @return string
 */
function servcheck_intropage_styled(string $html): string {
	if (!preg_match('/class=(?:"[^"]*|\'[^\']*)\bservcheck/', $html)) {
		return $html;
	}

	return servcheck_intropage_css_link() . $html;
}

/**
 * A short panel notice.
 *
 * @param string $message The message.
 *
 * @return string
 */
function servcheck_intropage_notice(string $message): string {
	return servcheck_intropage_styled(servcheck_dash_empty($message));
}

/**
 * The short stand-in for a card too large for an Intropage panel: a link to
 * the dashboard, after the Service Health summary for the Status Grid.
 *
 * @param string $key   The card identifier.
 * @param int[]  $sites The Site scope.
 *
 * @return string
 */
function servcheck_intropage_fallback(string $key, array $sites): string {
	global $config;

	$url = $config['url_path'] . 'plugins/servcheck/servcheck_test.php?action=dashboard&site=' . servcheck_fleet_site_value($sites);

	return servcheck_intropage_styled(($key === 'grid' ? servcheck_fleet_body_health($sites) : '')
		. '<p class="servcheckDashNote">' . __esc('This card holds too much data to show here.', 'servcheck')
		. ' <a href="' . html_escape($url) . '">' . __esc('Open the Service Check Dashboard', 'servcheck') . '</a></p>');
}

/**
 * Keep panel HTML within Intropage's data column, using the fallback when the
 * HTML is too large.
 *
 * @param string $html     The panel HTML.
 * @param string $fallback The short stand-in.
 * @param int    $limit    The largest HTML size, in bytes.
 *
 * @return string
 */
function servcheck_intropage_fit(string $html, string $fallback, int $limit = SERVCHECK_INTROPAGE_MAX_HTML): string {
	return strlen($html) < $limit ? $html : $fallback;
}

/**
 * The rows a panel's content may take, as Intropage core panels size theirs:
 * the user's "Number of lines" setting, doubled or tripled for a double or
 * triple height panel; 5 when Intropage does not provide the count.
 *
 * @param array $panel   The Intropage panel (height, ...).
 * @param int   $user_id The Intropage user.
 *
 * @return int
 */
function servcheck_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? get_panel_lines_count((string) ($panel['height'] ?? 'normal'), (int) $user_id) : 5;
}

/**
 * Render a panel: the card body (no card chrome) fitted to the panel's rows
 * and its alarm, a "not in use" notice for an optional card that does not
 * apply to the Site scope, or a notice for an unknown panel.
 *
 * @param string   $key   The card identifier ('' when unknown).
 * @param int[]    $sites The Site scope.
 * @param int|null $limit The panel rows, or null for the dashboard's full card.
 *
 * @return array{data: string, alarm: string}
 */
function servcheck_intropage_render(string $key, array $sites, ?int $limit = null): array {
	if ($key === '') {
		return ['data' => servcheck_intropage_notice(__('This Service Check panel is no longer available.', 'servcheck')), 'alarm' => 'grey'];
	}

	if (!isset(servcheck_fleet_card_meta($sites)[$key])) {
		return ['data' => servcheck_intropage_notice(__('Not in use: no service check in the selected Sites needs this card.', 'servcheck')), 'alarm' => 'grey'];
	}

	$html = servcheck_intropage_styled(servcheck_fleet_card_body($key, $sites, $limit));

	return [
		'data'  => servcheck_intropage_fit($html, servcheck_intropage_fallback($key, $sites)),
		'alarm' => servcheck_intropage_alarm(servcheck_fleet_card_state($key, $sites)),
	];
}

/**
 * Whether a user holds the Service Check Admin realm (servcheck_test.php),
 * directly or through a user group. Works without a session, so the poller
 * can check any user.
 *
 * @param int $user_id The user to check.
 *
 * @return bool
 */
function servcheck_intropage_realm_allowed(int $user_id): bool {
	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND FIND_IN_SET(?, file) > 0',
		['servcheck', 'servcheck_test.php']);

	if ($realm <= 0 || $user_id <= 0) {
		return false;
	}

	// plugin realms are stored in the auth tables offset by 100
	return (bool) is_realm_allowed($realm + 100, $user_id);
}

/**
 * Intropage update function for every Service Check panel. The Site scope
 * comes from the panel's 'site' variable (all Sites when absent). A user
 * without the Service Check Admin realm, user 0 included, gets a short notice
 * instead. The result is always handed to save_panel_result(); Intropage
 * decides whether to persist it.
 *
 * @param array $panel   The Intropage panel (panel_id, id, vars, ...).
 * @param int   $user_id The Intropage user.
 *
 * @return void
 */
function servcheck_intropage_update(array $panel, int $user_id): void {
	if (!servcheck_intropage_realm_allowed($user_id)) {
		$panel['data']  = servcheck_intropage_notice(__('You do not have permission to view the Service Checks.', 'servcheck'));
		$panel['alarm'] = 'grey';

		save_panel_result($panel, $user_id);

		return;
	}

	servcheck_fleet_window(servcheck_intropage_window(time()));

	$result = servcheck_intropage_render(servcheck_intropage_card_key((string) ($panel['panel_id'] ?? '')), servcheck_fleet_site_list($panel['vars']['site'] ?? '-1'), servcheck_intropage_lines($panel, $user_id));

	$panel['data']  = $result['data'];
	$panel['alarm'] = $result['alarm'];

	save_panel_result($panel, $user_id);
}
