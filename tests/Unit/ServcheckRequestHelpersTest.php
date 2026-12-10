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
 | about.php and/or the AUTHORS file for specific developer information.    |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * servcheck_log_retention() and servcheck_valid_post().
 *
 * csrf_check() is stubbed the way Cacti 1.2.x provides it (csrf-magic, with
 * no csrf_guard()), so the enable, disable and purge gate is exercised on the
 * oldest supported core.
 */

if (!function_exists('csrf_check')) {
	function csrf_check($fatal = true) {
		return $GLOBALS['__test_csrf_valid'] ?? false;
	}
}

beforeAll(function () {
	servcheck_test_load(__DIR__ . '/../../includes/arrays.php');
	servcheck_test_load(__DIR__ . '/../../includes/functions.php');
});

afterEach(function () {
	unset($GLOBALS['__test_config_options']['servcheck_data_retention'], $GLOBALS['__test_csrf_valid'], $_SERVER['REQUEST_METHOD']);
});

it('keeps logs for the configured retention, including Never', function (string $stored, int $expected) {
	$GLOBALS['__test_config_options']['servcheck_data_retention'] = $stored;

	expect(servcheck_log_retention())->toBe($expected);
})->with([
	'never'    => ['0', 0],
	'one day'  => ['1', 1],
	'90 days'  => ['90', 90],
	'one year' => ['365', 365],
]);

it('falls back to 90 days for an unset or unlisted retention', function (string $stored) {
	$GLOBALS['__test_config_options']['servcheck_data_retention'] = $stored;

	expect(servcheck_log_retention())->toBe(90);
})->with(['', '8', '30', 'abc']);

it('accepts only a POST with a valid CSRF token without csrf_guard()', function () {
	expect(function_exists('csrf_guard'))->toBeFalse();

	$_SERVER['REQUEST_METHOD']    = 'GET';
	$GLOBALS['__test_csrf_valid'] = true;
	$get = servcheck_valid_post();

	$_SERVER['REQUEST_METHOD']    = 'POST';
	$GLOBALS['__test_csrf_valid'] = false;
	$bad_token = servcheck_valid_post();

	$GLOBALS['__test_csrf_valid'] = true;

	expect($get)->toBeFalse()
		->and($bad_token)->toBeFalse()
		->and(servcheck_valid_post())->toBeTrue();
});
