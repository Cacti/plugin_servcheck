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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// credential encryption: GCM for current data, CBC to read pre-1.0 data
if (!defined('SERVCHECK_CIPHER')) {
	define('SERVCHECK_CIPHER', 'aes-256-cbc');
}

if (!defined('SERVCHECK_CIPHER_GCM')) {
	define('SERVCHECK_CIPHER_GCM', 'aes-256-gcm');
	define('SERVCHECK_CIPHER_PREFIX', 'v2:');
	define('SERVCHECK_CIPHER_AAD', 'servcheck-credential');

	// raise when an upgrade step must also run on installs already at the INFO version
	define('SERVCHECK_UPGRADE_LEVEL', '1');
}

// the largest response of a cURL check in bytes
const SERVCHECK_MAX_DOWNLOAD = 10485760;

/**
 * Renders this plugin's shared tab bar (service checks, REST API,
 * credentials, proxies, CAs, etc.), adding a 'Log History' or 'Graphs'
 * tab when those views are currently displayed, and highlighting the
 * currently active tab. Called from each of this plugin's admin pages
 * before rendering their content.
 *
 * @param string $current_tab The currently active page's filename (e.g.
 *                            'servcheck_test.php'), used to determine
 *                            which tab to highlight.
 *
 * @return void Outputs the tab bar HTML directly.
 *
 * @global array $config          Cacti global configuration array; used
 *                                to build the tab link URLs.
 * @global array $servcheck_tabs  The set of tabs to render, keyed by
 *                                page URL; a 'Log History'/'Graphs'
 *                                entry may be added.
 */
function servcheck_show_tab(string $current_tab): void {
	global $config, $servcheck_tabs;

	if (get_request_var('action') == 'dashboard' && $current_tab == 'servcheck_test.php') {
		$current_tab = 'servcheck_test.php?action=dashboard';
	}

	if (get_request_var('action') == 'history') {
		if ($current_tab == 'servcheck_test.php') {
			$current_tab                  = 'servcheck_test.php?action=history&id=' . get_filter_request_var('id');
			$servcheck_tabs[$current_tab] = __('Log History', 'servcheck');
		}
	}

	if (get_request_var('action') == 'graph') {
		if ($current_tab == 'servcheck_test.php') {
			$current_tab                  = 'servcheck_web.php?action=graph&id=' . get_filter_request_var('id');
			$servcheck_tabs[$current_tab] = __('Graphs', 'servcheck');
		}
	}

	print "<div class='tabs'><nav><ul>";

	if (cacti_sizeof($servcheck_tabs)) {
		foreach ($servcheck_tabs as $url => $name) {
			print "<li><a class='" . (($url == $current_tab) ? 'pic selected' : 'pic') . "' href='" . $config['url_path'] .
				"plugins/servcheck/$url'>$name</a></li>";
		}
	}

	print '</ul></nav></div>';
}

/**
 * Enables debug output for this run when servcheck is selectively
 * enabled via Cacti's 'selective_plugin_debug' setting, without
 * overriding an already-enabled global debug flag. Called from
 * poller_servcheck.php's and servcheck_process.php's main flow at the
 * start of each run.
 *
 * @return void
 *
 * @global bool $debug Set to true when servcheck-specific debug output
 *                     is enabled.
 */
function servcheck_check_debug(): void {
	global $debug;

	if (!$debug) {
		$plugin_debug = read_config_option('selective_plugin_debug');

		if (preg_match('/(^|[, ]+)(servcheck)($|[, ]+)/', $plugin_debug, $matches)) {
			$debug = (cacti_sizeof($matches) == 4 && $matches[2] == 'servcheck');
		}
	}
}

/**
 * Log debug message
 *
 * Logs a message to the Cacti log when debug output is enabled. Called
 * throughout this plugin's poller/processor scripts to report progress
 * during a check run.
 *
 * @param string $message Text of the message that will be logged
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled; when false, this
 *                     function is a no-op.
 */
function servcheck_debug(string $message = ''): void {
	global $debug;

	if ($debug) {
		cacti_log('DEBUG: ' . trim($message), true, 'SERVCHECK');
	}
}

/**
 * Renders a billboard.js area chart of a service check test's response
 * duration over a given trailing time window, or a 'No data' message
 * when fewer than 5 log entries exist in that window. Called from
 * servcheck_show_graph() once per configured graph interval.
 *
 * @param int $id       The plugin_servcheck_test.id to chart.
 * @param int $interval The trailing time window to chart, in hours.
 *
 * @return void Outputs the chart's HTML/JavaScript (or a 'No data'
 *              message) directly.
 *
 * @global array $config         Cacti global configuration array
 *                               (declared but not directly used here).
 * @global array $graph_interval The configured graph time intervals,
 *                               used to derive a unique chart element
 *                               id.
 */
function servcheck_graph(int $id, int $interval): void {
	global $config, $graph_interval;

	$result = db_fetch_assoc_prepared('SELECT
		last_check, duration FROM plugin_servcheck_log
		WHERE test_id = ? AND
		last_check > DATE_SUB(NOW(), INTERVAL ? HOUR)
		ORDER BY id', [$id, $interval]);

	if (cacti_sizeof($result) < 5) {
		print __('No data', 'servcheck');

		return;
	}

	$xid = 'xx' . substr(md5($graph_interval[$interval]), 0, 7);

	$last_check = [];
	$duration   = [];

	foreach ($result as $row) {
		$last_check[]      = $row['last_check'];
		$duration[]        = round($row['duration'], 5);
	}

	// Start chart attributes
	$chart = [
		'bindto' => "#line_$xid",
		'size'   => [
			'height' => 300,
			'width'  => 600
		],
		'point' => [
			'r' => 1.5
		],
		'data' => [
			'type'    => 'area',
			'x'       => 'x',
			'xFormat' => '%Y-%m-%d %H:%M:%S' // rikam mu, jaky je format te timeserie
		]
	];

	$columns = [];
	$axis    = [];
	$axes    = [];

	// Add the X Axis first
	$columns[] = array_merge(['x'], $last_check);
	$columns[] = array_merge(['Duration'], $duration);

	// Setup the Axis
	$axis['x'] = [
		'type' => 'timeseries',
		'tick' => [
			'format'  => '%m-%d %H:%M',
			'culling' => ['max' => 6],
		]
	];

	$axis['y'] = [
		'tick' => [
			'label' => [
				'text' => 'Response in ms',
			],
			'show' => true
		]
	];

	$chart['data']['axes']    = $axes;
	$chart['axis']            = $axis;
	$chart['data']['columns'] = $columns;

	$chart_data = json_encode($chart);

	$content  = '<div id="line_' . $xid . '"></div>';
	$content .= '<script type="text/javascript" ' . plugin_servcheck_csp_nonce() . '>';
	$content .= 'line_' . $xid . ' = bb.generate(' . $chart_data . ');';
	$content .= '</script>';

	print $content;
}

/**
 * Returns the 32-byte credential encryption key, creating and persisting a
 * random one when none exists and $create is true. The key is held in user
 * 1's settings, as the original key was.
 *
 * @param bool $create Whether to create the key when it is missing.
 *
 * @return string|null The raw key, or null when it is missing and not created.
 */
function servcheck_credential_key(bool $create): ?string {
	$key = servcheck_stored_credential_key();

	if ($key !== null || !$create) {
		return $key;
	}

	cacti_log('Creating new credential encryption key', false, 'SERVCHECK');

	// INSERT IGNORE keeps whichever key was stored first when two requests race; both then use it
	db_execute_prepared('INSERT IGNORE INTO settings_user (user_id, name, value)
		VALUES (1, ?, ?)',
		['servcheck_key_v2', base64_encode(random_bytes(32))]);

	$key = servcheck_stored_credential_key();

	if ($key === null) {
		throw new RuntimeException('Cannot store the servcheck credential encryption key');
	}

	return $key;
}

/**
 * The stored 32-byte credential encryption key, read from the database.
 *
 * @return string|null The raw key, or null when none is stored or it is invalid.
 */
function servcheck_stored_credential_key(): ?string {
	$stored = read_user_setting('servcheck_key_v2', null, true, 1);
	$key    = is_string($stored) ? base64_decode($stored, true) : false;

	return is_string($key) && strlen($key) === 32 ? $key : null;
}

/**
 * Encrypts a credential's fields for storage: JSON-encodes them and
 * encrypts them with AES-256-GCM under the per-installation key from
 * servcheck_credential_key(). The result is 'v2:' followed by the base64 of
 * the IV, the authentication tag and the ciphertext. Called from
 * servcheck_credential.php's form_save() when saving a credential.
 *
 * @param array $cred The credential fields to encrypt.
 *
 * @return string The encoded credential.
 */
function servcheck_encrypt_credential(array $cred): string {
	$key = (string) servcheck_credential_key(true);
	$iv  = random_bytes(12);
	$tag = '';

	$encrypted = openssl_encrypt((string) json_encode($cred), SERVCHECK_CIPHER_GCM, $key, OPENSSL_RAW_DATA, $iv, $tag, SERVCHECK_CIPHER_AAD, 16);

	return SERVCHECK_CIPHER_PREFIX . base64_encode($iv . $tag . $encrypted);
}

/**
 * Decrypts a stored credential's fields, reversing
 * servcheck_encrypt_credential(). Called from
 * servcheck_credential.php's servcheck_data_edit() and from the various
 * test functions when a test references a credential.
 *
 * @param int $cred_id The plugin_servcheck_credential.id to decrypt.
 *
 * @return array|false|null The decrypted credential fields, false if
 *                          the encryption key is missing, or null if
 *                          the stored data is missing, malformed or fails
 *                          authentication.
 */
function servcheck_decrypt_credential(int $cred_id) {
	$encrypted = db_fetch_cell_prepared('SELECT data FROM plugin_servcheck_credential
		WHERE id = ?',
		[$cred_id]);

	return servcheck_decrypt_credential_data((string) $encrypted);
}

/**
 * Decrypts stored credential data in either the current AES-256-GCM format
 * or the AES-256-CBC format releases before 1.0 wrote.
 *
 * @param string $data The stored credential data.
 *
 * @return array|false|null The decrypted credential fields, false if the
 *                          matching key is missing, or null if the data is
 *                          malformed or fails authentication.
 */
function servcheck_decrypt_credential_data(string $data) {
	if (str_starts_with($data, SERVCHECK_CIPHER_PREFIX)) {
		$key = servcheck_credential_key(false);

		if ($key === null) {
			cacti_log('Cannot decrypt credential, key is missing', false, 'SERVCHECK');

			return false;
		}

		$raw = base64_decode(substr($data, strlen(SERVCHECK_CIPHER_PREFIX)), true);

		if (!is_string($raw) || strlen($raw) <= 28) {
			return null;
		}

		$decrypted = openssl_decrypt(substr($raw, 28), SERVCHECK_CIPHER_GCM, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), SERVCHECK_CIPHER_AAD);

		return $decrypted === false ? null : json_decode($decrypted, true);
	}

	$servcheck_key = read_user_setting('servcheck_key', null, true, 1);

	if (is_null($servcheck_key)) {
		cacti_log('Cannot decrypt credential, key is missing', false, 'SERVCHECK');

		return false;
	}

	$servcheck_key = (string) base64_decode($servcheck_key, true);
	$encrypted     = (string) base64_decode($data, true);

	$iv_length     = intval(openssl_cipher_iv_length(SERVCHECK_CIPHER));

	if (strlen($encrypted) <= $iv_length) {
		return null;
	}

	$servcheck_iv  = substr($encrypted, 0, $iv_length);
	$encrypted     = substr($encrypted, $iv_length);

	$decrypted = openssl_decrypt($encrypted, SERVCHECK_CIPHER, $servcheck_key, OPENSSL_RAW_DATA, $servcheck_iv);

	return json_decode((string) $decrypted, true);
}

/**
 * Re-encrypts every credential still stored in the pre-1.0 AES-256-CBC
 * format with the current format, and removes the old low-entropy key only
 * once the database confirms no credential still needs it. Called from
 * plugin_servcheck_upgrade().
 *
 * @return int The number of credentials that could not be re-encrypted.
 */
function servcheck_reencrypt_credentials(): int {
	$rows = db_fetch_assoc('SELECT id, data FROM plugin_servcheck_credential');

	if (!is_array($rows)) {
		cacti_log('WARNING: Cannot read the credentials to re-encrypt them', false, 'SERVCHECK');

		return 1;
	}

	$failed = 0;

	foreach ($rows as $row) {
		if (str_starts_with((string) $row['data'], SERVCHECK_CIPHER_PREFIX)) {
			continue;
		}

		$cred = servcheck_decrypt_credential_data((string) $row['data']);

		try {
			// only replace the row if no one saved the credential since it was read
			$saved = is_array($cred) && db_execute_prepared('UPDATE plugin_servcheck_credential
				SET data = ?
				WHERE id = ?
				AND data = ?',
				[servcheck_encrypt_credential($cred), $row['id'], $row['data']]);
		} catch (RuntimeException $e) {
			$saved = false;
		}

		if (!$saved) {
			cacti_log('WARNING: Cannot re-encrypt credential ' . $row['id'] . ', re-enter it on the Credentials page', false, 'SERVCHECK');
			$failed++;
		}
	}

	$remaining = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM plugin_servcheck_credential
		WHERE data NOT LIKE ?',
		[SERVCHECK_CIPHER_PREFIX . '%']);

	if ($failed === 0 && (string) $remaining === '0') {
		db_execute_prepared('DELETE FROM settings_user
			WHERE user_id = 1
			AND name = ?',
			['servcheck_key']);
	}

	return $failed;
}

/**
 * Renders a color-coded legend row showing each possible test state
 * label. Called from the Tests list view to explain its status
 * color-coding.
 *
 * @return void Outputs the legend HTML directly.
 *
 * @global array $servcheck_states Map of test state codes to their
 *                                display labels/styling.
 */
function servcheck_legend(): void {
	global $servcheck_states;

	html_start_box('', '100%', false, 3, 'center', '');

	$chip_min = 0;

	foreach ($servcheck_states as $state) {
		$chip_min = max($chip_min, mb_strlen($state));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="servcheck_legend" style="--servcheck-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($servcheck_states as $index => $state) {
		print '<div class="servcheck_legend_item servcheck_' . $index . '">' . html_escape($state) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

// check if summer/winter time changed in last few hours. We need to know it because of expired/renew certificates

/**
 * Detects whether the system's UTC offset (e.g. due to a DST
 * transition) changed within the last several hours. We need to know it
 * because of expired/renew certificates - a DST shift can otherwise be
 * mistaken for a certificate expiry-related time anomaly. Called from
 * the certificate-expiry notification logic to avoid false positives
 * around DST transitions.
 *
 * @return bool True if the UTC offset changed within the lookback
 *              window, false otherwise (including when no timezone is
 *              configured).
 */
function servcheck_summer_time_changed(): bool {
	$hours = 8;

	if (date_default_timezone_get() === '') {
		return false;
	}

	$now  = new DateTime('now');
	$past = (clone $now)->modify("-{$hours} hours");

	$offsetNow  = $now->getOffset();
	$offsetPast = $past->getOffset();

	$diff = $offsetNow - $offsetPast;

	if ($diff !== 0) {
		return true;
	} else {
		return false;
	}
}

/**
 * The log retention, in days, from the 'servcheck_data_retention' setting.
 * A value that is not one of the setting's options, including the unsaved
 * default older releases used, falls back to the 90-day default.
 *
 * @return int Days to keep logs, or 0 to keep them indefinitely.
 */
function servcheck_log_retention(): int {
	$retention = read_config_option('servcheck_data_retention');

	if (!in_array((string) $retention, ['0', '1', '7', '90', '180', '365'], true)) {
		return 90;
	}

	return (int) $retention;
}

/**
 * Whether a test type runs over TLS, so its Check Certificate and
 * certificate expiration settings apply.
 *
 * @param string $type The test type, e.g. 'web_https'.
 *
 * @return bool
 */
function servcheck_uses_tls(string $type): bool {
	return in_array($type, ['web_https', 'mail_smtptls', 'mail_smtps', 'mail_imaptls', 'mail_imaps', 'mail_pop3tls', 'mail_pop3s', 'dns_doh', 'ldap_ldaps', 'smb_smbs'], true)
		|| str_starts_with($type, 'rest_');
}

/**
 * Whether the current request is a POST carrying a valid CSRF token. Uses
 * csrf_check(), which Cacti 1.2.x (csrf-magic) and later releases (the CSRF
 * guard) both provide.
 *
 * @return bool True for a validated POST, false otherwise.
 */
function servcheck_valid_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && function_exists('csrf_check') && csrf_check(false);
}

/**
 * Turns a state-changing action (save, bulk actions, enable, disable,
 * purge) that did not arrive as a CSRF-checked POST into the default list
 * view, so a forged GET changes nothing. Called by each page before it
 * dispatches on 'action'.
 *
 * @return void
 */
function servcheck_guard_post_actions(): void {
	if (in_array(get_request_var('action'), ['save', 'actions', 'enable', 'disable', 'purge'], true) && !servcheck_valid_post()) {
		set_request_var('action', '');
	}
}

/**
 * Fetches one page of a list page's rows, filtered by the 'filter' request
 * value bound as a LIKE parameter on the given columns, and sorted and paged
 * from the request.
 *
 * @param string $table   The table to list.
 * @param string $select  The SELECT expression list.
 * @param array  $columns The columns the filter matches.
 * @param int    $rows    Rows per page.
 *
 * @return array{0: array, 1: int} The page's rows and the total row count.
 */
function servcheck_fetch_list(string $table, string $select, array $columns, int $rows): array {
	$sql_where  = '';
	$sql_params = [];

	if (get_request_var('filter') != '') {
		$sql_where  = 'WHERE (' . implode(' OR ', array_map(static fn($column) => $column . ' LIKE ?', $columns)) . ')';
		$sql_params = array_fill(0, cacti_sizeof($columns), '%' . get_request_var('filter') . '%');
	}

	$total_rows = (int) db_fetch_cell_prepared("SELECT COUNT(id)
		FROM $table
		$sql_where",
		$sql_params);

	$result = db_fetch_assoc_prepared("SELECT $select
		FROM $table
		$sql_where
		" . get_order_string() . '
		LIMIT ' . ($rows * ((int) get_request_var('page') - 1)) . ',' . $rows,
		$sql_params);

	return [is_array($result) ? $result : [], $total_rows];
}


// mask password, for debug messages
function mask_string($string, $all = false) {
	if ($all == true) {
    		return str_pad('X', 10, 'X', STR_PAD_LEFT);
	} else {
    		return str_pad(substr($string, -2), 10, 'X', STR_PAD_LEFT);
	}
}

/**
 * Builds the login part of a URL. Characters with a meaning in a URL, such
 * as / ? # @ : and %, are encoded, as they would otherwise end the login
 * early and make cURL contact a different host. cURL decodes them again
 * before it logs in. Called from the FTP and MQTT checks.
 *
 * @param string $username The username.
 * @param string $password The password.
 *
 * @return string The encoded "username:password@".
 */
function servcheck_url_credential(string $username, string $password): string {
	return rawurlencode($username) . ':' . rawurlencode($password) . '@';
}

/**
 * Runs one network operation, capturing only warnings and notices from the
 * listed functions. PHP reports some socket failures, such as an fwrite()
 * to a peer that closed the connection (Broken pipe), as E_NOTICE rather
 * than E_WARNING. Other errors are passed to the previous handler. Always
 * restores it.
 *
 * @param callable $operation The operation to run.
 * @param array $functions PHP function names whose warnings are expected.
 * @param string|null $warning Receives the first warning, or an empty string.
 * @return mixed The operation's return value. Exceptions propagate to the caller.
 */
function servcheck_network_call(callable $operation, array $functions, &$warning) {
	$warning = '';
	$previous = null;
	$previous = set_error_handler(
		static function ($severity, $message, $file, $line) use ($functions, &$warning, &$previous) {
			foreach ($functions as $function) {
				if (($severity === E_WARNING || $severity === E_NOTICE) && str_starts_with($message, $function . '():')) {
					if ($warning === '') {
						$warning = $message;
					}

					return true;
				}
			}

			return is_callable($previous) ? $previous($severity, $message, $file, $line) : false;
		},
		E_ALL
	);

	try {
		return $operation();
	} finally {
		restore_error_handler();
	}
}

/**
 * Loads and decrypts a test's stored credential, reporting lookup or
 * decryption failures. Centralises the credential handling shared by the
 * service-check runners so each one validates the credential the same way.
 *
 * @param array $test        The plugin_servcheck_test row; 'cred_id' selects
 *                           the credential to load.
 * @param mixed $cred        Receives the raw plugin_servcheck_credential row
 *                           (by reference), or null.
 * @param mixed $credential  Receives the decrypted credential (by reference),
 *                           or null.
 * @param string $error      Receives a human-readable error on failure (by
 *                           reference), or an empty string.
 *
 * @return bool True when no credential is configured or it was loaded
 *              successfully, false when it is configured but missing or empty.
 */
function servcheck_load_credential(array $test, &$cred, &$credential, &$error): bool {
	$cred       = null;
	$credential = null;
	$error      = '';

	if ($test['cred_id'] <= 0) {
		return true;
	}

	$cred = db_fetch_row_prepared('SELECT * FROM plugin_servcheck_credential WHERE id = ?',
		[$test['cred_id']]);

	if (!$cred) {
		servcheck_debug('Credential is set but not found!');
		cacti_log('Credential not found');
		$error = 'Credential not found';

		return false;
	}

	servcheck_debug('Decrypting credential');
	$credential = servcheck_decrypt_credential($test['cred_id']);

	if (empty($credential)) {
		servcheck_debug('Credential is empty!');
		cacti_log('Credential is empty');
		$error = 'Credential is empty';

		return false;
	}

	return true;
}

/**
 * Evaluates a test's failure, success and maintenance search strings against
 * the response text and records the resulting 'result_search' state.
 * Centralises the pattern evaluation shared by every service-check runner.
 *
 * If a failed-search string is configured it takes precedence; otherwise the
 * expected search string is checked, and the maintenance search string when
 * the expected one is not found. When none are configured the result array is
 * returned unchanged.
 *
 * @param array  $test    The plugin_servcheck_test row holding the search
 *                        strings ('search_failed', 'search', 'search_maint').
 * @param string $data    The response text to search.
 * @param array  $results The in-progress result array.
 *
 * @return array The result array with 'result_search' updated.
 */
function servcheck_evaluate_search(array $test, string $data, array $results): array {
	// If we have set a failed search string, then ignore the normal searches and only alert on it
	if ($test['search_failed'] != '') {
		servcheck_debug('Processing search_failed');

		if (str_contains($data, $test['search_failed'])) {
			servcheck_debug('Search failed string success');
			$results['result_search'] = 'failed ok';

			return $results;
		}
	}

	servcheck_debug('Processing search');

	if ($test['search'] != '') {
		if (str_contains($data, $test['search'])) {
			servcheck_debug('Search string success');
			$results['result_search'] = 'ok';

			return servcheck_note_unsearched($test, $results, ['search_failed']);
		}

		servcheck_debug('String not found');
		$results['result_search'] = 'not ok';
	}

	if ($test['search_maint'] != '') {
		servcheck_debug('Processing search maint');

		if (str_contains($data, $test['search_maint'])) {
			servcheck_debug('Search maint string success');
			$results['result_search'] = 'maint ok';

			return servcheck_note_unsearched($test, $results, ['search_failed']);
		}
	}

	return servcheck_note_unsearched($test, $results, ['search_failed', 'search', 'search_maint']);
}

/**
 * Says in the result and in the log that a search string was not found in a
 * response that was longer than the part that was read.
 *
 * @param array<string, mixed> $test     The plugin_servcheck_test row.
 * @param array<string, mixed> $results  The result; 'truncated' is set when a part was not read.
 * @param string[]             $searched The search string fields that were not found.
 *
 * @return array<string, mixed> The result.
 */
function servcheck_note_unsearched(array $test, array $results, array $searched): array {
	if (!empty($results['truncated']) && implode('', array_intersect_key($test, array_flip($searched))) != '') {
		$results['error'] .= ', only the first ' . (SERVCHECK_MAX_DOWNLOAD / 1048576) . ' MB were searched';

		cacti_log('WARNING: Only the first ' . (SERVCHECK_MAX_DOWNLOAD / 1048576) . ' MB of the reply of test ' . $test['name'] . ' were searched, a search string was not found there', false, 'SERVCHECK');
	}

	return $results;
}

/**
 * Validates that a test has a hostname to check, recording an error on the
 * result when it does not. Centralises the empty-hostname guard shared by the
 * service-check runners.
 *
 * @param array $test    The plugin_servcheck_test row.
 * @param array $results The result array, updated on failure (by reference).
 *
 * @return bool True when a hostname is present, false otherwise.
 */
function servcheck_require_hostname(array $test, array &$results): bool {
	if (empty($test['hostname'])) {
		cacti_log('Empty hostname, nothing to test');
		$results['result'] = 'error';
		$results['error']  = 'Empty hostname';

		return false;
	}

	return true;
}

/**
 * Builds the cURL options shared by the HTTP-based service-check runners
 * (web, FTP/SCP and DNS-over-HTTPS). Centralises the common transfer, redirect,
 * timeout and CA settings so every cURL check starts from the same baseline.
 *
 * @param array  $test       The plugin_servcheck_test row; 'duration_trigger'
 *                           sets the per-test timeout.
 * @param string $user_agent The User-Agent string to send.
 * @param string $ca_info    Path to the default CA bundle.
 *
 * @return array<int, mixed> The cURL option map keyed by CURLOPT_* constant.
 */
function servcheck_curl_base_options(array $test, string $user_agent, string $ca_info): array {
	return [
		CURLOPT_HEADER         => true,
		CURLOPT_USERAGENT      => $user_agent,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS      => 4,
		CURLOPT_TIMEOUT        => $test['duration_trigger'] > 0 ? ($test['duration_trigger'] + 2) : read_config_option('servcheck_test_max_duration'),
		CURLOPT_CAINFO         => $ca_info,
	];
}

/**
 * Runs a cURL request and returns the response. A response that is larger
 * than SERVCHECK_MAX_DOWNLOAD is stopped there; the part received so far is
 * used, and that is not an error.
 *
 * @param \CurlHandle $process The prepared request.
 *
 * @return array{string, int, bool} The headers with the body, the cURL error number, 0 when there was
 *                                  none, and whether the response was longer.
 */
function servcheck_curl_fetch(\CurlHandle $process): array {
	$data = '';

	curl_setopt($process, CURLOPT_WRITEFUNCTION, static function ($process, string $part) use (&$data): int {
		$part  = substr($part, 0, SERVCHECK_MAX_DOWNLOAD - strlen($data));
		$data .= $part;

		return strlen($part); // less than received ends the transfer
	});

	curl_exec($process);

	$errno     = curl_errno($process);
	$truncated = $errno == CURLE_WRITE_ERROR && strlen($data) == SERVCHECK_MAX_DOWNLOAD;

	return [$data, $truncated ? 0 : $errno, $truncated];
}

/**
 * Whether a redirect stays on the server that a credential is meant for: the
 * same scheme, host and port, or from http to https on the same host.
 *
 * @param string $from The address of the request.
 * @param string $to   The address of the redirect.
 *
 * @return bool
 */
function servcheck_same_server(string $from, string $to): bool {
	[$from, $to] = array_map(static function (string $url): array {
		$parts  = parse_url($url) ?: [];
		$scheme = strtolower($parts['scheme'] ?? '');

		return [strtolower($parts['host'] ?? ''), $scheme, $parts['port'] ?? ($scheme == 'https' ? 443 : 80)];
	}, [$from, $to]);

	return $from[0] != '' && ($from === $to || ($from[0] === $to[0] && $from[1] == 'http' && $to[1] == 'https'));
}

/**
 * Names the error an HTTP status stands for. Used by the HTTP based
 * service-check runners, so that each one treats the same statuses as errors.
 * A maintenance page often has status 503, so a response with the
 * maintenance search string is not an error.
 *
 * @param int                  $status The HTTP status of the last response.
 * @param array<string, mixed> $test   The plugin_servcheck_test row, for its search strings.
 * @param string               $data   The response.
 *
 * @return string The error, or an empty string when there is none.
 */
function servcheck_http_error(int $status, array $test, string $data): string {
	if ($status >= 400 && servcheck_evaluate_search($test, $data, ['result_search' => ''])['result_search'] == 'maint ok') {
		return '';
	}

	if ($status == 404) {
		return '404 - Not found';
	}

	return $status >= 400 ? 'The requested URL returned error: ' . $status : '';
}

/**
 * Describes an HTTP status in a notification mail. A status without a known
 * description is shown as its number.
 *
 * @param int $status The HTTP status of the response.
 *
 * @return string The description.
 *
 * @global array $httperrors Map of HTTP status codes to their descriptions.
 */
function servcheck_http_status_text(int $status): string {
	global $httperrors;

	return $httperrors[$status] ?? (string) $status;
}

/**
 * Checks that a URL is an http or https URL, as the REST API credential's
 * login and data URLs must be.
 *
 * @param mixed $url The URL; a request value may also be an array.
 *
 * @return bool True for a valid http or https URL.
 */
function servcheck_http_url_valid(mixed $url): bool {
	return is_string($url)
		&& filter_var($url, FILTER_VALIDATE_URL) !== false
		&& in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
}

/**
 * Copies a credential URL from the request when it is an http or https URL,
 * and otherwise marks the form field in error.
 *
 * @param array  $cred  The credential being saved.
 * @param string $field The request variable and credential key.
 *
 * @return void
 */
function servcheck_credential_url(array &$cred, string $field): void {
	$url = isset_request_var($field) ? get_nfilter_request_var($field) : '';

	if (servcheck_http_url_valid($url)) {
		$cred[$field] = $url;
	} else {
		$_SESSION['sess_error_fields'][$field] = $field;
		raise_message(3);
	}
}

/**
 * Builds the cURL options that limit a transfer, and every redirect it
 * follows, to HTTP and HTTPS.
 *
 * @return array<int, int> The cURL option map keyed by CURLOPT_* constant.
 */
function servcheck_curl_http_protocols(): array {
	return [
		CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
	];
}

/**
 * Runs the common service-check preamble: validates the hostname, loads and
 * decrypts the stored credential, and appends the default port for the test
 * type when the hostname does not already specify one. Centralises the setup
 * shared by the socket-based runners so they all behave identically.
 *
 * @param array $test        The plugin_servcheck_test row; 'hostname' may be
 *                           updated with the default port (by reference).
 * @param array $results     The result array, updated on failure (by reference).
 * @param mixed $cred        Receives the raw credential row (by reference).
 * @param mixed $credential  Receives the decrypted credential (by reference).
 *
 * @return bool True when the test is ready to run, false when it failed
 *              validation (with the error recorded on $results).
 *
 * @global array $service_types_ports Default port numbers per service type.
 */
function servcheck_prepare_test(array &$test, array &$results, &$cred, &$credential): bool {
	global $service_types_ports;

	if (!servcheck_require_hostname($test, $results)) {
		return false;
	}

	if (!servcheck_load_credential($test, $cred, $credential, $error)) {
		$results['result'] = 'error';
		$results['error']  = $error;

		return false;
	}

	$parsed = parse_url('//' . $test['hostname']);

	if (!isset($parsed['port'])) {
		$test['hostname'] .= ':' . $service_types_ports[$test['type']];
	}

	return true;
}

/**
 * Render the bulk-action confirmation row and return the submit/cancel button markup.
 *
 * @param string $prompt    Translated confirmation prompt.
 * @param string $title     Translated and HTML-escaped Continue button title.
 * @param string $item_list Pre-rendered list items (<li>...</li>).
 *
 * @return string Save-row button HTML.
 */
function servcheck_render_action_confirm(string $prompt, string $title, string $item_list): string {
	print "	<tr>
			<td class='topBoxAlt'>
				<p>" . $prompt . "</p>
				<div class='itemlist'><ul>$item_list</ul></div>
			</td>
		</tr>";

	return "<input class='cactiReturnTo' type='button' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' value='" . __esc('Continue') . "' title='" . $title . "'>";
}

/**
 * Render the bulk-action confirmation page for a servcheck admin view.
 *
 * @param array      $actions_menu Map of drp_action IDs to action labels.
 * @param int|string $action       Selected drp_action identifier.
 * @param array      $items_array  Validated selected item IDs.
 * @param string     $item_list    Pre-rendered list items (<li>...</li>).
 * @param array      $confirm_map  Map of drp_action IDs to [prompt, title] pairs.
 *
 * @return bool True when the confirmation form was rendered, false when no items were selected.
 */
function servcheck_render_action_form(array $actions_menu, $action, array $items_array, string $item_list, array $confirm_map): bool {
	$self = htmlspecialchars(basename($_SERVER['PHP_SELF'] ?? ''));

	top_header();

	form_start($self);

	html_start_box($actions_menu[$action] ?? '', '60%', false, 3, 'center', '');

	if (!cacti_sizeof($items_array)) {
		raise_message(40);

		return false;
	}

	$save_html = '';

	if (isset($confirm_map[$action])) {
		$save_html = servcheck_render_action_confirm($confirm_map[$action][0], $confirm_map[$action][1], $item_list);
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($items_array) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape((string) $action) . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();

	return true;
}

/**
 * Collect selected chk_<id> items from POST and build their confirmation list markup.
 *
 * @param string $entity Admin entity key ('ca', 'proxy', 'credential', 'test').
 * @param array  $post   POST input map.
 *
 * @return array Pair of rendered <li> HTML and validated item IDs.
 */
function servcheck_collect_selected_items(string $entity, array $post): array {
	$queries = [
		'ca'         => 'SELECT name FROM plugin_servcheck_ca WHERE id = ?',
		'proxy'      => 'SELECT name FROM plugin_servcheck_proxy WHERE id = ?',
		'credential' => 'SELECT name FROM plugin_servcheck_credential WHERE id = ?',
		'test'       => 'SELECT name FROM plugin_servcheck_test WHERE id = ?',
	];

	$query       = $queries[$entity];
	$item_list   = '';
	$items_array = [];

	foreach ($post as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', (string) $var, $matches)) {
			input_validate_input_number($matches[1]);
			$name = html_escape((string) db_fetch_cell_prepared($query, [$matches[1]]));

			$item_list    .= '<li>' . $name . '</li>';
			$items_array[] = $matches[1];
		}
	}

	return [$item_list, $items_array];
}

/**
 * Return the bulk-action confirmation prompt/title map for a servcheck entity.
 *
 * @param string $entity Admin entity key ('ca', 'proxy', 'credential', 'test').
 * @param int    $count  Number of selected items.
 *
 * @return array Map of drp_action ID to [prompt, title].
 */
function servcheck_action_confirm_defs(string $entity, int $count): array {
	$delete = [
		__n('Click \'Continue\' to delete the following item.', 'Click \'Continue\' to delete the following items.', $count, 'servcheck'),
		__esc_n('Delete item', 'Delete items', $count, 'servcheck'),
	];

	if ($entity === 'credential') {
		return [
			1 => $delete,
			2 => [
				__n('Click \'Continue\' to Duplicate the following Credential.', 'Click \'Continue\' to Duplicate the following Credentials.', $count, 'servcheck'),
				__esc_n('Duplicate Credential', 'Duplicate Credentials', $count, 'servcheck'),
			],
		];
	}

	if ($entity === 'test') {
		return [
			1 => $delete,
			2 => [__n('Click \'Continue\' to disable the following item.', 'Click \'Continue\' to disable the following items.', $count, 'servcheck'), __esc_n('Disable item', 'Disable items', $count, 'servcheck')],
			3 => [__n('Click \'Continue\' to enable the following item.', 'Click \'Continue\' to enable the following items.', $count, 'servcheck'), __esc_n('Enable item', 'Enable items', $count, 'servcheck')],
			4 => [__n('Click \'Continue\' to duplicate the following item.', 'Click \'Continue\' to duplicate the following items.', $count, 'servcheck'), __esc_n('Duplicate item', 'Duplicate items', $count, 'servcheck')],
			5 => [__n('Click \'Continue\' to clear statistics of the following item.', 'Click \'Continue\' to clear statistics of the following items.', $count, 'servcheck'), __esc('Clear statistics', 'servcheck')],
			6 => [__n('Click \'Continue\' to clear log of the following item.', 'Click \'Continue\' to clear log of the following items.', $count, 'servcheck'), __esc('Clear log', 'servcheck')],
		];
	}

	return [1 => $delete];
}

/**
 * Collect selected items and render the bulk-action confirmation page for an entity.
 *
 * @param string     $entity       Admin entity key ('ca', 'proxy', 'credential', 'test').
 * @param array      $actions_menu Map of drp_action IDs to action labels.
 * @param int|string $action       Selected drp_action identifier.
 * @param array      $post         POST input map.
 *
 * @return bool True when rendered, false when no items were selected.
 */
function servcheck_handle_action_confirm(string $entity, array $actions_menu, $action, array $post): bool {
	[$item_list, $items_array] = servcheck_collect_selected_items($entity, $post);
	$confirm_map               = servcheck_action_confirm_defs($entity, cacti_sizeof($items_array));

	return servcheck_render_action_form($actions_menu, $action, $items_array, $item_list, $confirm_map);
}
