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
 * Shared building blocks for the Service Check Dashboard: the Card API asset
 * loading, value formatters, the card chrome, the .cc* chart markup, layout
 * and refresh persistence and the toolbar. Cloned from the MikroTik and APC UPS
 * dashboards so every Card API dashboard behaves the same way.
 *
 * Charts that need no geometry (tiles, ring, waffle, statistic, pills, stacked
 * bar, bullet, box plot, gauge) are written as the stable .cc* markup, so they
 * render on every supported Cacti with the bundled stylesheet. The donut,
 * column and sparkline charts call the core helper when this Cacti ships it and
 * fall back to plugin markup otherwise; the multi-line chart is always drawn by
 * the plugin so a missing sample stays a gap.
 */

/**
 * Emit the dashboard stylesheets: the shared Card API chrome and chart widgets
 * (only when the running Cacti core does not ship them) and the dashboard's own
 * rules. The theme overrides load through the plugin's page_head hook.
 *
 * @return void
 */
function servcheck_dash_print_css(): void {
	global $config;

	if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
		print get_md5_include_css('plugins/servcheck/css/cards.css');
	}

	if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
		print get_md5_include_css('plugins/servcheck/css/card-widgets.css');
	}

	print get_md5_include_css('plugins/servcheck/css/dashboard.css');
}

/**
 * Emit the Card API controller (only when core does not ship it) and the
 * dashboard adapter.
 *
 * @return void
 */
function servcheck_dash_print_scripts(): void {
	global $config;

	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script type="text/javascript" ' . plugin_servcheck_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/servcheck/js/cards.js?v=' . filemtime($config['base_path'] . '/plugins/servcheck/js/cards.js') . '"></script>';
	}

	print '<script type="text/javascript" ' . plugin_servcheck_csp_nonce() . ' src="' . $config['url_path'] . 'plugins/servcheck/js/servcheck_dashboard.js?v=' . filemtime($config['base_path'] . '/plugins/servcheck/js/servcheck_dashboard.js') . '"></script>';
}

/**
 * Format a number with the user's locale.
 *
 * @param float|int|null $value    The value.
 * @param int            $decimals Decimal places.
 *
 * @return string The formatted number, or 'No data' for an unknown value.
 */
function servcheck_dash_num($value, int $decimals = 0): string {
	if ($value === null || !is_numeric($value) || !is_finite((float) $value)) {
		return __('No data', 'servcheck');
	}

	return number_format_i18n((float) $value, $decimals);
}

/**
 * Format a service check duration, stored in seconds, as milliseconds below
 * one second and as seconds above it.
 *
 * @param float|int|null $seconds The duration in seconds.
 *
 * @return string The formatted duration, or 'No data' when unknown.
 */
function servcheck_dash_duration($seconds): string {
	if ($seconds === null || !is_numeric($seconds) || !is_finite((float) $seconds) || $seconds < 0) {
		return __('No data', 'servcheck');
	}

	$seconds = (float) $seconds;

	if ($seconds < 1) {
		return __('%s ms', number_format_i18n($seconds * 1000, 0), 'servcheck');
	}

	return __('%s s', number_format_i18n($seconds, 2), 'servcheck');
}

/**
 * Format a percentage, keeping one decimal place unless the value is whole.
 * Availability needs the decimal: 99.9% and 99.0% are very different.
 *
 * @param float|null $pct The percentage.
 *
 * @return string The formatted percentage, or 'No data' when unknown.
 */
function servcheck_dash_pct(?float $pct): string {
	if ($pct === null || !is_finite($pct)) {
		return __('No data', 'servcheck');
	}

	$decimals = (floor($pct) == $pct) ? 0 : ($pct >= 99 && $pct < 100 ? 2 : 1);

	return number_format_i18n($pct, $decimals) . '%';
}

/**
 * Normalise a severity token to a shared .cc* modifier suffix, exactly as core
 * card_severity() does, so the plugin markup matches the core helpers.
 *
 * @param string $severity up|good, warn|warning|recovering, down|bad|error, or
 *                         anything else for neutral.
 *
 * @return string 'up', 'warn', 'down' or 'none'.
 */
function servcheck_dash_sev(string $severity): string {
	switch (strtolower(trim($severity))) {
		case 'up':
		case 'good':
			return 'up';
		case 'warn':
		case 'warning':
		case 'recovering':
			return 'warn';
		case 'down':
		case 'bad':
		case 'error':
			return 'down';
		default:
			return 'none';
	}
}

/**
 * Clamp a value to a 0-100 percentage; unknown values count as 0.
 *
 * @param mixed $value The value.
 *
 * @return float
 */
function servcheck_dash_clamp($value): float {
	$value = is_numeric($value) ? (float) $value : 0.0;

	return is_finite($value) ? max(0.0, min(100.0, $value)) : 0.0;
}

/**
 * Format a coordinate or percentage for inline CSS/SVG.
 *
 * @param float $value The value.
 *
 * @return string
 */
function servcheck_dash_fmt(float $value): string {
	return number_format($value, 2, '.', '');
}

/**
 * Render an empty-state message.
 *
 * @param string $message The message.
 *
 * @return string
 */
function servcheck_dash_empty(string $message): string {
	return '<p class="ccEmpty">' . html_escape($message) . '</p>';
}

/**
 * Wrap a card body in the shared card chrome (drag handle, title and the
 * expand/collapse/maximize/refresh/remove tools). The hint states what the card
 * measures and over which period, so a live snapshot is never mistaken for a
 * timespan figure.
 *
 * @param string $key        The card identifier (data-card).
 * @param string $title      The card title.
 * @param int    $span       The column span (out of 8).
 * @param bool   $expandable Whether the card clips with a "show more" control.
 * @param bool   $expanded   Whether it opens expanded.
 * @param string $state      Header severity accent.
 * @param string $hint       What the card shows and over which period.
 * @param string $body       The card body HTML.
 *
 * @return string The card HTML.
 */
function servcheck_dash_card_chrome(string $key, string $title, int $span, bool $expandable, bool $expanded, string $state, string $hint, string $body): string {
	$tool = function (string $name, string $label, string $icon): string {
		return '<button type="button" class="ccTool" data-tool="' . $name . '" aria-label="' . html_escape($label) . '" title="' . html_escape($label) . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></button>';
	};

	$tools = '';

	if ($expandable) {
		$tools .= $tool('expand', __('Show more', 'servcheck'), 'fa-chevron-down');
		$tools .= $tool('collapse', __('Show less', 'servcheck'), 'fa-chevron-up');
	}

	$tools .= $tool('maximize', __('Open in a dialog', 'servcheck'), 'fa-window-maximize');
	$tools .= $tool('refresh', __('Refresh', 'servcheck'), 'fa-sync-alt');
	$tools .= $tool('remove', __('Remove from page', 'servcheck'), 'fa-times');

	$classes = 'ccCard ccW' . max(1, min(8, $span));

	if ($expandable) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . servcheck_dash_sev($state) . '"'
		. ($expandable ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'servcheck') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle" title="' . html_escape($hint) . '">' . html_escape($title) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">'
		. ($hint !== '' ? '<p class="servcheckDashHint">' . html_escape($hint) . '</p>' : '')
		. $body
		. '</div>'
		. '</section>';
}

/**
 * Render a grid of status tiles (.ccTiles). Each tile is an array of 'value',
 * 'label' and optional 'severity' and 'title' (a tooltip).
 *
 * @param array $tiles The tiles.
 *
 * @return string
 */
function servcheck_dash_tiles(array $tiles): string {
	$html = '<div class="ccTiles">';

	foreach ($tiles as $tile) {
		$title = isset($tile['title']) ? ' title="' . html_escape((string) $tile['title']) . '"' : '';
		$inner = '<span class="ccTileValue">' . html_escape((string) ($tile['value'] ?? '')) . '</span>'
			. '<span class="ccTileLabel">' . html_escape((string) ($tile['label'] ?? '')) . '</span>';

		if (isset($tile['href'])) {
			$html .= '<a class="ccTile ccTile--' . servcheck_dash_sev((string) ($tile['severity'] ?? '')) . ' servcheckDashTileLink" href="' . html_escape((string) $tile['href']) . '"' . $title . '>' . $inner . '</a>';
		} else {
			$html .= '<div class="ccTile ccTile--' . servcheck_dash_sev((string) ($tile['severity'] ?? '')) . '"' . $title . '>' . $inner . '</div>';
		}
	}

	return $html . '</div>';
}

/**
 * Render a radial progress ring (.ccRing). The ring is drawn by the stylesheet
 * from --cc-pct, so it needs no core helper.
 *
 * @param float  $percent      The value, 0-100.
 * @param string $center_label The large label inside the ring.
 * @param string $sub_label    Optional smaller label beneath it.
 * @param string $severity     Severity token colouring the arc.
 *
 * @return string
 */
function servcheck_dash_ring(float $percent, string $center_label, string $sub_label = '', string $severity = 'none'): string {
	return '<div class="ccRing ccRing--' . servcheck_dash_sev($severity) . '" style="--cc-pct:' . servcheck_dash_fmt(servcheck_dash_clamp($percent)) . '">'
		. '<span class="ccRingValue">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccRingSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div>';
}

/**
 * Render a 10x10 waffle (.ccWaffle): one filled cell per percent.
 *
 * @param float  $percent  The value, 0-100.
 * @param string $label    Accessible name, saying what is measured.
 * @param string $severity Severity token colouring the filled cells.
 *
 * @return string
 */
function servcheck_dash_waffle(float $percent, string $label, string $severity = 'none'): string {
	$filled = (int) round(servcheck_dash_clamp($percent));

	return '<div class="ccWaffle" role="img" aria-label="' . html_escape($label) . '">'
		. str_repeat('<span class="ccWaffleCell ccWaffleCell--' . servcheck_dash_sev($severity) . '"></span>', $filled)
		. str_repeat('<span class="ccWaffleCell"></span>', 100 - $filled)
		. '</div>';
}

/**
 * Render a statistic with an optional change since the previous period. The
 * verdict is given as a "Better"/"Worse" tooltip and as screen-reader text, so
 * it does not rest on colour alone.
 *
 * @param string     $value            The formatted value.
 * @param string     $label            The caption.
 * @param float|null $delta            Change in percent, or null for none.
 * @param bool       $higher_is_better Whether a rise is good.
 *
 * @return string
 */
function servcheck_dash_stat(string $value, string $label, ?float $delta = null, bool $higher_is_better = true): string {
	$html = '<div class="ccStat">'
		. '<span class="ccStatValue">' . html_escape($value) . '</span>'
		. '<span class="ccStatLabel">' . html_escape($label) . '</span>';

	if ($delta !== null && is_finite($delta)) {
		$change = number_format(abs($delta), 1, '.', '');

		if ($change === '0.0') {
			$html .= '<span class="ccStatDelta ccStatDelta--none">0.0%</span>';
		} else {
			$sev     = (($delta > 0) === $higher_is_better) ? 'up' : 'down';
			$verdict = ($sev === 'up') ? __('Better', 'servcheck') : __('Worse', 'servcheck');

			$html .= '<span class="ccStatDelta ccStatDelta--' . $sev . '" title="' . html_escape($verdict) . '">'
				. '<span aria-hidden="true">' . ($delta > 0 ? '&#9650;' : '&#9660;') . '</span> '
				. ($delta > 0 ? '+' : '-') . $change . '%'
				. '<span class="servcheckDashSrOnly"> ' . html_escape($verdict) . '</span></span>';
		}
	}

	return $html . '</div>';
}

/**
 * The change between two counts as a percentage of the earlier one.
 *
 * @param int $current  The count in the current period.
 * @param int $previous The count in the previous period of the same length.
 *
 * @return float|null Null when there is no earlier figure to compare with.
 */
function servcheck_dash_delta(int $current, int $previous): ?float {
	if ($previous <= 0) {
		return null;
	}

	return ($current - $previous) / $previous * 100;
}

/**
 * Render a small status pill (.ccPill).
 *
 * @param string $text     The pill text.
 * @param string $severity Severity token.
 *
 * @return string
 */
function servcheck_dash_pill(string $text, string $severity): string {
	return '<span class="ccPill ccPill--' . servcheck_dash_sev($severity) . '">' . html_escape($text) . '</span>';
}

/**
 * Render a stacked proportion bar with a chip legend from counts. Each segment
 * is an array of 'count', 'severity' and 'label'; the legend carries the counts
 * so the bar does not rest on colour alone.
 *
 * @param array $segments The segments.
 *
 * @return string '' when every count is zero.
 */
function servcheck_dash_stack(array $segments): string {
	$total = 0;

	foreach ($segments as $segment) {
		$total += max(0, (int) $segment['count']);
	}

	if ($total === 0) {
		return '';
	}

	$bar   = '';
	$chips = '';

	foreach ($segments as $segment) {
		$count = max(0, (int) $segment['count']);
		$sev   = servcheck_dash_sev((string) $segment['severity']);
		$text  = $segment['label'] . ' (' . number_format_i18n($count, 0) . ')';

		if ($count > 0) {
			$bar   .= '<span class="ccStackSeg ccStackSeg--' . $sev . '" style="width:' . servcheck_dash_fmt($count / $total * 100) . '%" title="' . html_escape($text) . '"></span>';
			$chips .= '<span><span class="ccStackChip ccStackChip--' . $sev . '"></span>' . html_escape($text) . '</span>';
		}
	}

	return '<div class="ccStack">' . $bar . '</div><div class="ccStackLegend">' . $chips . '</div>';
}

/**
 * Place a value on a [0, $scale] track as a clamped percentage.
 *
 * @param float|null $value The value.
 * @param float      $scale The full-scale value.
 *
 * @return float|null Null when the value or scale is unusable.
 */
function servcheck_dash_position(?float $value, float $scale): ?float {
	if ($value === null || !is_finite($value) || $scale <= 0) {
		return null;
	}

	return max(0.0, min(100.0, $value / $scale * 100));
}

/**
 * Render a min/avg/max bullet (.ccBullet) on a 0..scale track, with an optional
 * threshold drawn as the dashed marker.
 *
 * @param string     $label     The row label.
 * @param string     $summary   The right-aligned summary text.
 * @param float|null $min       The minimum.
 * @param float|null $avg       The average (the solid marker).
 * @param float|null $max       The maximum.
 * @param float|null $threshold A threshold to mark, or null.
 * @param float      $scale     The full-scale value.
 * @param string     $severity  Severity token colouring the range.
 * @param string     $scale_lo  The left scale caption.
 * @param string     $scale_hi  The right scale caption.
 *
 * @return string
 */
function servcheck_dash_bullet(string $label, string $summary, ?float $min, ?float $avg, ?float $max, ?float $threshold, float $scale, string $severity, string $scale_lo, string $scale_hi): string {
	$left  = servcheck_dash_position($min, $scale);
	$right = servcheck_dash_position($max, $scale);
	$mark  = servcheck_dash_position($avg, $scale);
	$limit = servcheck_dash_position($threshold, $scale);

	$html = '<div class="ccBullet"><div class="ccBulletHead">'
		. '<span class="ccBulletLabel">' . html_escape($label) . '</span>'
		. '<span class="ccBulletAvg">' . html_escape($summary) . '</span>'
		. '</div><div class="ccBulletTrack">';

	if ($left !== null && $right !== null) {
		$html .= '<div class="ccBulletRange ccBulletRange--' . servcheck_dash_sev($severity) . '" style="left:' . servcheck_dash_fmt($left) . '%;width:' . servcheck_dash_fmt(max(0.75, $right - $left)) . '%"></div>';
	}

	if ($limit !== null) {
		$html .= '<div class="ccBulletAvgMarker" style="left:' . servcheck_dash_fmt($limit) . '%" title="' . __esc('Duration trigger', 'servcheck') . '"></div>';
	}

	if ($mark !== null) {
		$html .= '<div class="ccBulletMarker" style="left:' . servcheck_dash_fmt($mark) . '%"></div>';
	}

	return $html . '</div><div class="ccBulletScale"><span>' . html_escape($scale_lo) . '</span><span>' . html_escape($scale_hi) . '</span></div></div>';
}

/**
 * Render a box-and-whisker row (.ccBox) on a 0..scale track.
 *
 * @param string $label    The row label.
 * @param string $summary  The right-aligned summary text.
 * @param array  $stats    'min', 'q1', 'median', 'q3' and 'max'.
 * @param float  $scale    The full-scale value.
 * @param string $severity Severity token colouring the box.
 * @param string $scale_lo The left scale caption.
 * @param string $scale_hi The right scale caption.
 *
 * @return string
 */
function servcheck_dash_box(string $label, string $summary, array $stats, float $scale, string $severity, string $scale_lo, string $scale_hi): string {
	$low  = servcheck_dash_position($stats['min'], $scale);
	$box  = servcheck_dash_position($stats['q1'], $scale);
	$mid  = servcheck_dash_position($stats['median'], $scale);
	$top  = servcheck_dash_position($stats['q3'], $scale);
	$high = servcheck_dash_position($stats['max'], $scale);

	$html = '<div class="ccBox"><div class="ccBulletHead">'
		. '<span class="ccBulletLabel">' . html_escape($label) . '</span>'
		. '<span class="ccBulletAvg">' . html_escape($summary) . '</span>'
		. '</div><div class="ccBoxTrack">';

	if ($low !== null && $high !== null) {
		$html .= '<div class="ccBoxWhisker" style="left:' . servcheck_dash_fmt($low) . '%;width:' . servcheck_dash_fmt(max(0.0, $high - $low)) . '%"></div>';
	}

	if ($box !== null && $top !== null) {
		$html .= '<div class="ccBoxBody ccBoxBody--' . servcheck_dash_sev($severity) . '" style="left:' . servcheck_dash_fmt($box) . '%;width:' . servcheck_dash_fmt(max(0.75, $top - $box)) . '%"></div>';
	}

	if ($mid !== null) {
		$html .= '<div class="ccBoxMedian" style="left:' . servcheck_dash_fmt($mid) . '%"></div>';
	}

	return $html . '</div><div class="ccBulletScale"><span>' . html_escape($scale_lo) . '</span><span>' . html_escape($scale_hi) . '</span></div></div>';
}

/**
 * The five-number summary of a list of values, using linear interpolation
 * between the closest ranks for the quartiles.
 *
 * @param float[] $values The values, in any order.
 *
 * @return array{min: float, q1: float, median: float, q3: float, max: float}|null
 *               Null when there are no values.
 */
function servcheck_dash_quartiles(array $values): ?array {
	$values = array_values(array_filter(array_map('floatval', $values), 'is_finite'));

	if ($values === []) {
		return null;
	}

	sort($values);

	$quantile = function (float $q) use ($values): float {
		$pos  = (count($values) - 1) * $q;
		$base = (int) floor($pos);
		$next = min($base + 1, count($values) - 1);

		return $values[$base] + ($pos - $base) * ($values[$next] - $values[$base]);
	};

	return [
		'min'    => $values[0],
		'q1'     => $quantile(0.25),
		'median' => $quantile(0.5),
		'q3'     => $quantile(0.75),
		'max'    => $values[count($values) - 1],
	];
}

/**
 * Render a semicircular gauge (.ccGauge) with optional ticks, such as the
 * availability targets.
 *
 * @param float  $percent      The value, 0-100.
 * @param string $center_label The large centre text.
 * @param string $sub_label    An optional caption.
 * @param string $severity     Severity token colouring the arc.
 * @param array  $ticks        Percentages (0-100) to mark across the arc.
 *
 * @return string
 */
function servcheck_dash_gauge(float $percent, string $center_label, string $sub_label, string $severity, array $ticks = []): string {
	$dash = servcheck_dash_fmt(servcheck_dash_clamp($percent));

	$html = '<div class="ccGauge">'
		. '<svg class="ccGaugeSvg" viewBox="0 0 120 68" role="img" aria-label="' . html_escape(trim($center_label . ' ' . $sub_label)) . '">'
		. '<path class="ccGaugeTrack" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" />';

	// a zero-length dash still paints the round line cap as a dot
	if ($dash !== '0.00') {
		$html .= '<path class="ccGaugeValue ccGaugeValue--' . servcheck_dash_sev($severity) . '" d="M10 60 A50 50 0 0 1 110 60" fill="none" pathLength="100" stroke-dasharray="' . $dash . ' 100" />';
	}

	foreach ($ticks as $tick) {
		$angle = M_PI * (1 - servcheck_dash_clamp($tick) / 100);

		$html .= sprintf('<line class="ccGaugeTick" x1="%.2F" y1="%.2F" x2="%.2F" y2="%.2F" />',
			60 + 43 * cos($angle), 60 - 43 * sin($angle), 60 + 57 * cos($angle), 60 - 57 * sin($angle));
	}

	return $html . '</svg><div class="ccGaugeText">'
		. '<span class="ccGaugeValueText">' . html_escape($center_label) . '</span>'
		. ($sub_label !== '' ? '<span class="ccGaugeSub">' . html_escape($sub_label) . '</span>' : '')
		. '</div></div>';
}

/**
 * Render ranked distribution rows (.ccDist*): label, bar and value text.
 *
 * @param array $rows Each: 'label', 'value', optional 'display' and 'severity'.
 *
 * @return string
 */
function servcheck_dash_distribution(array $rows): string {
	$max = 0.0;

	foreach ($rows as $row) {
		$max = max($max, (float) $row['value']);
	}

	$max  = $max > 0 ? $max : 1.0;
	$html = '';

	foreach ($rows as $row) {
		$label = (string) $row['label'];
		$sev   = servcheck_dash_sev((string) ($row['severity'] ?? ''));

		$html .= '<div class="ccDistRow"><span class="ccDistLabel" title="' . html_escape($label) . '">' . html_escape($label) . '</span>'
			. '<span class="ccDistTrack"><span class="ccDistFill ccDistFill--' . $sev . '" style="width:' . servcheck_dash_fmt(max(0.0, (float) $row['value']) / $max * 100) . '%"></span></span>'
			. '<span class="ccDistValue">' . html_escape((string) ($row['display'] ?? $row['value'])) . '</span>'
			. '</div>';
	}

	return $html;
}

/**
 * Render a donut of proportions with core card_donut() when this Cacti ships
 * it, otherwise as distribution rows that carry the same breakdown.
 *
 * @param array  $segments     Each: 'count' and 'label'.
 * @param string $center_label The large label inside the ring.
 * @param string $sub_label    The caption beneath it.
 *
 * @return string
 */
function servcheck_dash_donut(array $segments, string $center_label, string $sub_label): string {
	$total = 0;

	foreach ($segments as $segment) {
		$total += max(0, (int) $segment['count']);
	}

	if ($total === 0) {
		return '';
	}

	if (function_exists('card_donut')) {
		$parts = [];

		foreach ($segments as $segment) {
			$parts[] = [
				'percent' => max(0, (int) $segment['count']) / $total * 100,
				'label'   => $segment['label'] . ' (' . number_format_i18n((int) $segment['count'], 0) . ')',
			];
		}

		// Cacti's loadPageNoHeader() treats any response containing <title> as a
		// full page and keeps only its #main, so the donut's SVG segment tooltips
		// would blank the dashboard on a Site or timespan change. The legend and
		// the chart's accessible name carry the same breakdown.
		return (string) preg_replace('#<title>.*?</title>#s', '', card_donut($parts, $center_label, $sub_label, true));
	}

	$rows = [];

	foreach ($segments as $segment) {
		$rows[] = ['label' => $segment['label'], 'value' => (int) $segment['count'], 'display' => number_format_i18n((int) $segment['count'], 0)];
	}

	return servcheck_dash_distribution($rows);
}

/**
 * Keep the finite numeric samples of a series, keyed by their position so a
 * gap keeps its width.
 *
 * @param array $values The samples.
 *
 * @return array<int, float>
 */
function servcheck_dash_samples(array $values): array {
	$samples = [];

	foreach (array_values($values) as $index => $value) {
		if (is_numeric($value) && is_finite((float) $value)) {
			$samples[$index] = (float) $value;
		}
	}

	return $samples;
}

/**
 * The SVG points of a trend line across a 100x28 viewBox.
 *
 * @param array<int, float> $points The samples keyed by position.
 * @param float             $min    The scale start.
 * @param float             $span   The scale width; zero draws a flat line.
 * @param int               $slots  The number of positions across the plot.
 *
 * @return string
 */
function servcheck_dash_polyline(array $points, float $min, float $span, int $slots): string {
	$last = max(1, $slots - 1);
	$line = [];

	foreach ($points as $index => $value) {
		$y      = ($span == 0) ? 14 : 26 - (($value - $min) / $span) * 24;
		$line[] = servcheck_dash_fmt($index / $last * 100) . ',' . servcheck_dash_fmt($y);
	}

	return implode(' ', $line);
}

/**
 * Render a column chart with core card_columns() when available, otherwise the
 * same .ccCols markup drawn by the plugin. Counts are never negative here, so
 * the bars rise from a zero baseline.
 *
 * @param array  $values   The samples, oldest first.
 * @param string $label    Accessible name: what is counted and over which period.
 * @param string $severity Severity token colouring the bars.
 *
 * @return string
 */
function servcheck_dash_columns(array $values, string $label, string $severity): string {
	if (function_exists('card_columns')) {
		return card_columns($values, $label, $severity);
	}

	$points = servcheck_dash_samples($values);

	if ($points === []) {
		return '<div class="ccCols ccCols--empty" role="img" aria-label="' . html_escape($label) . '"></div>';
	}

	$sev  = servcheck_dash_sev($severity);
	$high = max(1.0, max($points));
	$slot = 100 / count($values);
	$bars = '';

	foreach ($points as $index => $value) {
		$height = max(0.0, $value) / $high * 27;

		$bars .= '<rect class="ccColsBar ccColsBar--' . $sev . '" x="' . servcheck_dash_fmt(($index + 0.15) * $slot) . '" y="' . servcheck_dash_fmt(28 - $height)
			. '" width="' . servcheck_dash_fmt($slot * 0.7) . '" height="' . servcheck_dash_fmt($height) . '" />';
	}

	return '<div class="ccCols"><svg class="ccColsSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape($label) . '">'
		. $bars . '<line class="ccColsBase" x1="0" y1="28" x2="100" y2="28" vector-effect="non-scaling-stroke" /></svg></div>';
}

/**
 * Render several trend lines on one scale as the .ccSpark markup. A missing
 * sample stays a gap: here it means a check did not run, while core
 * card_multiline() joins a line across a missing sample by design, so this
 * chart is always drawn by the plugin.
 *
 * @param array  $series Each: 'values' (oldest first) and 'label'.
 * @param string $label  Accessible name of the chart.
 *
 * @return string
 */
function servcheck_dash_multiline(array $series, string $label): string {
	$lines = [];
	$slots = 0;
	$low   = INF;
	$high  = -INF;

	foreach ($series as $tone => $entry) {
		$points = servcheck_dash_samples($entry['values']);
		$slots  = max($slots, count($entry['values']));

		if (count($points) >= 2) {
			$lines[] = ['points' => $points, 'class' => 's' . (($tone % 6) + 1), 'label' => (string) $entry['label']];
			$low     = min($low, min($points));
			$high    = max($high, max($points));
		}
	}

	if ($lines === []) {
		return '<div class="ccSpark ccSpark--empty" role="img" aria-label="' . html_escape($label) . '"></div>';
	}

	$svg   = '<svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape($label) . '">';
	$chips = '';

	foreach ($lines as $line) {
		// a bucket with no run is a gap, so each unbroken run of samples is its
		// own line rather than one line drawn across the missing time
		foreach (servcheck_dash_runs($line['points']) as $run) {
			if (cacti_sizeof($run) >= 2) {
				$svg .= '<polyline class="ccSparkLine ccSparkLine--' . $line['class'] . '" points="' . servcheck_dash_polyline($run, $low, $high - $low, $slots) . '" fill="none" vector-effect="non-scaling-stroke" />';
			}
		}

		$chips .= '<span><span class="ccStackChip ccStackChip--' . $line['class'] . '"></span>' . html_escape($line['label']) . '</span>';
	}

	return '<div class="ccSpark">' . $svg . '</svg></div><div class="ccStackLegend">' . $chips . '</div>';
}

/**
 * Split samples keyed by position into runs of consecutive positions.
 *
 * @param array<int, float> $points The samples keyed by position, in order.
 *
 * @return array<int, array<int, float>> The runs, each keeping its positions.
 */
function servcheck_dash_runs(array $points): array {
	$runs = [];
	$last = null;

	foreach ($points as $index => $value) {
		if ($last === null || $index !== $last + 1) {
			$runs[] = [];
		}

		$runs[array_key_last($runs)][$index] = $value;
		$last = $index;
	}

	return $runs;
}

/**
 * Render a sparkline with core card_sparkline() when available, otherwise the
 * same .ccSpark markup drawn by the plugin.
 *
 * @param array  $values   The samples, oldest first.
 * @param string $label    Accessible name: what is measured and over which period.
 * @param string $severity Severity token colouring the line.
 *
 * @return string
 */
function servcheck_dash_sparkline(array $values, string $label, string $severity): string {
	if (function_exists('card_sparkline')) {
		return card_sparkline($values, $label, $severity);
	}

	$points = array_values(servcheck_dash_samples($values));

	if (count($points) < 2) {
		return '<div class="ccSpark ccSpark--empty" role="img" aria-label="' . html_escape($label) . '"></div>';
	}

	$sev  = servcheck_dash_sev($severity);
	$min  = min($points);
	$line = servcheck_dash_polyline($points, $min, max($points) - $min, count($points));

	return '<div class="ccSpark"><svg class="ccSparkSvg" viewBox="0 0 100 28" preserveAspectRatio="none" role="img" aria-label="' . html_escape($label) . '">'
		. '<polygon class="ccSparkArea ccSparkArea--' . $sev . '" points="0,28 ' . $line . ' 100,28" />'
		. '<polyline class="ccSparkLine ccSparkLine--' . $sev . '" points="' . $line . '" fill="none" vector-effect="non-scaling-stroke" />'
		. '</svg></div>';
}

/**
 * Render a sortable table header cell (sorted client-side by the adapter).
 *
 * @param string $label   The header text.
 * @param bool   $numeric Sort numerically by data-sort-value.
 *
 * @return string
 */
function servcheck_dash_th(string $label, bool $numeric = false): string {
	return '<th class="servcheckDashSortable' . ($numeric ? ' servcheckDashNum' : '') . '"' . ($numeric ? ' data-sort="num"' : '') . '>' . html_escape($label) . '</th>';
}

/**
 * Render a numeric table cell carrying its raw sort value.
 *
 * @param string $display The formatted text.
 * @param mixed  $raw     The numeric sort value.
 *
 * @return string
 */
function servcheck_dash_num_td(string $display, $raw): string {
	$sort = ($raw !== null && is_numeric($raw)) ? (string) (float) $raw : '';

	return '<td class="servcheckDashNum" data-sort-value="' . $sort . '">' . html_escape($display) . '</td>';
}

/**
 * The Log History URL of a service check.
 *
 * @param int $test_id The service check.
 *
 * @return string
 */
function servcheck_dash_history_url(int $test_id): string {
	global $config;

	return $config['url_path'] . 'plugins/servcheck/servcheck_test.php?action=history&id=' . $test_id;
}

/**
 * Whether the current request is a CSRF-validated POST.
 *
 * @return bool
 */
function servcheck_dash_valid_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && function_exists('csrf_check') && csrf_check(false);
}

/**
 * Encode a JSON response document.
 *
 * @param array $data The document.
 *
 * @return string
 */
function servcheck_dash_json(array $data): string {
	return (string) json_encode($data);
}

/**
 * Validate a saved layout against the cards currently available. With no
 * usable saved layout every available card is shown in its default order.
 * Cards that were not available when the layout was saved are appended unless
 * the user removed them.
 *
 * @param mixed    $saved     The decoded saved layout (order, expanded, removed).
 * @param string[] $available The available card keys in default order.
 *
 * @return array{order: string[], expanded: array<string, bool>}
 */
function servcheck_dash_layout_normalize($saved, array $available): array {
	if (!is_array($saved) || !isset($saved['order']) || !is_array($saved['order'])) {
		return ['order' => $available, 'expanded' => []];
	}

	$order = [];

	foreach ($saved['order'] as $key) {
		if (is_string($key) && in_array($key, $available, true) && !in_array($key, $order, true)) {
			$order[] = $key;
		}
	}

	if (isset($saved['removed']) && is_array($saved['removed'])) {
		foreach ($available as $key) {
			if (!in_array($key, $order, true) && !in_array($key, $saved['removed'], true) && !in_array($key, $saved['order'], true)) {
				$order[] = $key;
			}
		}
	}

	$expanded = [];

	if (isset($saved['expanded']) && is_array($saved['expanded'])) {
		foreach ($saved['expanded'] as $key => $on) {
			if ($on && in_array((string) $key, $order, true)) {
				$expanded[(string) $key] = true;
			}
		}
	}

	return ['order' => $order, 'expanded' => $expanded];
}

/**
 * Read the posted layout (card order and expanded state), validated against
 * the available cards. Every available card missing from the posted order is
 * recorded as removed.
 *
 * @param string[] $available The available card keys.
 *
 * @return array{order: string[], expanded: array<string, bool>, removed: string[]}
 */
function servcheck_dash_layout_posted(array $available): array {
	$posted = json_decode(isset_request_var('layout') ? (string) get_nfilter_request_var('layout') : '', true);

	if (!is_array($posted) || !isset($posted['order']) || !is_array($posted['order'])) {
		$layout = ['order' => [], 'expanded' => []];
	} else {
		$layout = servcheck_dash_layout_normalize(['order' => $posted['order'], 'expanded' => $posted['expanded'] ?? []], $available);
	}

	$layout['removed'] = array_values(array_diff($available, $layout['order']));

	return $layout;
}

/**
 * Merge a layout posted for one Site into the saved layout shared by every
 * Site. Some cards (the poller card) exist only for some Sites, so cards
 * outside the current scope keep their positions, expanded state and removal.
 *
 * @param array $layout    The posted layout.
 * @param mixed $previous  The decoded saved layout.
 * @param array $available The current scope's card keys.
 *
 * @return array{order: string[], expanded: array<string, bool>, removed: string[]}
 */
function servcheck_dash_layout_merge(array $layout, $previous, array $available): array {
	if (!is_array($previous)) {
		return $layout;
	}

	$list = function (string $name) use ($previous): array {
		return array_values(array_filter(isset($previous[$name]) && is_array($previous[$name]) ? $previous[$name] : [], 'is_string'));
	};

	$order = [];
	$next  = 0;

	foreach (array_unique($list('order')) as $key) {
		if (!in_array($key, $available, true)) {
			$order[] = $key;
		} elseif ($next < cacti_sizeof($layout['order'])) {
			$order[] = $layout['order'][$next++];
		}
	}

	$order    = array_merge($order, array_slice($layout['order'], $next));
	$expanded = $layout['expanded'];

	foreach ((isset($previous['expanded']) && is_array($previous['expanded']) ? $previous['expanded'] : []) as $key => $on) {
		if ($on && !in_array((string) $key, $available, true) && in_array((string) $key, $order, true)) {
			$expanded[(string) $key] = true;
		}
	}

	$removed = $layout['removed'];

	foreach ($list('removed') as $key) {
		if (!in_array($key, $available, true) && !in_array($key, $removed, true)) {
			$removed[] = $key;
		}
	}

	return ['order' => $order, 'expanded' => $expanded, 'removed' => $removed];
}

/**
 * Persist a posted layout under a settings_user name.
 *
 * @param string   $setting   The settings_user name.
 * @param string[] $available The available card keys.
 *
 * @return string A JSON status document.
 */
function servcheck_dash_layout_store(string $setting, array $available): string {
	$merged = servcheck_dash_layout_merge(servcheck_dash_layout_posted($available), json_decode((string) read_user_setting($setting, '', true), true), $available);
	$value  = (string) json_encode($merged);

	if (strlen($value) > 2000) {
		return servcheck_dash_json(['error' => __('This dashboard has too many cards to save its layout.', 'servcheck')]);
	}

	set_user_setting($setting, $value);

	return servcheck_dash_json(['ok' => true]);
}

/**
 * Persist the posted auto-refresh interval for the current user. Accepts only
 * a CSRF-validated POST carrying an interval the picker offers (0 = off).
 *
 * @param string $setting The settings_user name.
 *
 * @return string A JSON status document.
 */
function servcheck_dash_refresh_save(string $setting): string {
	if (!servcheck_dash_valid_post()) {
		return servcheck_dash_json(['error' => __('Invalid request. Please try again.', 'servcheck')]);
	}

	$posted  = isset_request_var('refresh') ? (string) get_nfilter_request_var('refresh') : '';
	$allowed = array_map('intval', array_keys(servcheck_dash_refresh_intervals()));

	if (!preg_match('/^[0-9]+$/', $posted) || !in_array((int) $posted, $allowed, true)) {
		return servcheck_dash_json(['error' => __('Invalid refresh interval.', 'servcheck')]);
	}

	set_user_setting($setting, (int) $posted);

	return servcheck_dash_json(['ok' => true]);
}

/**
 * The auto-refresh intervals the picker offers: Cacti's page refresh intervals
 * when available, plus 0 for no refresh.
 *
 * @return array<int, string>
 */
function servcheck_dash_refresh_intervals(): array {
	global $page_refresh_interval;

	$intervals = [0 => __('No Refresh', 'servcheck')];
	$source    = (is_array($page_refresh_interval) && cacti_sizeof($page_refresh_interval)) ? $page_refresh_interval : [
		30  => __('%d Seconds', 30, 'servcheck'),
		60  => __('1 Minute', 'servcheck'),
		300 => __('%d Minutes', 5, 'servcheck'),
	];

	foreach ($source as $seconds => $text) {
		if ((int) $seconds > 0) {
			$intervals[(int) $seconds] = (string) $text;
		}
	}

	return $intervals;
}

/**
 * Arm Cacti's page refresh for the dashboard (refreshed in place by the adapter).
 *
 * @param int    $seconds The interval; 0 or less leaves Cacti's default timer.
 * @param string $page    The URL Cacti re-fetches on each tick.
 *
 * @return void
 */
function servcheck_dash_print_refresh(int $seconds, string $page): void {
	if ($seconds <= 0 || !function_exists('set_page_refresh')) {
		return;
	}

	set_page_refresh([
		'seconds' => $seconds,
		'page'    => $page,
		'logout'  => 'false'
	]);
}

/**
 * The classes of the Site filter: Cacti core's "N Selected" select2 widget
 * (select2-multi-count, set up by core itself) where core ships select2, else
 * jquery.multiselect (multiselect, which core's select styling skips).
 *
 * @param bool $select2 Whether this Cacti ships select2.
 *
 * @return string
 */
function servcheck_dash_site_filter_class(bool $select2): string {
	return ($select2 ? 'select2-multi-count' : 'multiselect') . ' servcheckSiteFilter';
}

/**
 * Print the toolbar above the grid: the multi-select Site filter, the timespan
 * presets and custom From/To range, the add-card catalogue and the refresh
 * controls.
 *
 * @param array    $site     The Site filter: options (value => label, All
 *                           Sites -1 first) and the selected site ids (none
 *                           for all Sites).
 * @param array    $window   The resolved timespan window (see servcheck_fleet_window()).
 * @param string[] $absent   Card keys not currently on the page.
 * @param array    $meta     The card registry (key => title, ...).
 * @param int      $refresh  The current auto-refresh interval.
 *
 * @return void
 */
function servcheck_dash_toolbar(array $site, array $window, array $absent, array $meta, int $refresh): void {
	global $config, $graph_timespans;

	print '<div class="ccToolbar servcheckDashToolbar">';

	print '<label class="ccToolbarLabel" for="site">' . __esc('Site', 'servcheck') . '</label>';

	// a multiple select led by All Sites (-1), selected when no Site is; Cacti
	// core's "N Selected" select2 widget where it ships select2, otherwise
	// jquery.multiselect, wired by the dashboard adapter
	$selected = array_map('strval', is_array($site['selected']) ? $site['selected'] : [$site['selected']]);
	$selected = $selected === [] ? ['-1'] : $selected;

	print '<select id="site" class="' . servcheck_dash_site_filter_class(file_exists($config['base_path'] . '/include/js/select2.js')) . '" multiple data-url="servcheck_test.php?action=dashboard&amp;site="'
		. ' data-select-all-value="-1"'
		. ' data-select-all-text="' . __esc('All Sites', 'servcheck') . '"'
		. ' data-select-count-text="' . __esc('Selected', 'servcheck') . '"'
		. ' data-selected-text="' . __esc('# Selected', 'servcheck') . '">';

	foreach ($site['options'] as $value => $label) {
		print '<option value="' . html_escape((string) $value) . '"' . (in_array((string) $value, $selected, true) ? ' selected' : '') . '>' . html_escape($label) . '</option>';
	}

	print '</select>';

	print '<label class="ccToolbarLabel" for="servcheck_dashboard_timespan">' . __esc('Timespan', 'servcheck') . '</label>';
	print '<select id="servcheck_dashboard_timespan" class="servcheckDashTimespan">';

	if ($window['custom']) {
		print '<option value="0" selected>' . __esc('Custom', 'servcheck') . '</option>';
	}

	foreach ((is_array($graph_timespans) ? $graph_timespans : []) as $key => $text) {
		print '<option value="' . (int) $key . '"' . (!$window['custom'] && $window['preset'] === (int) $key ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select>';

	print '<span class="servcheckDashRange">';
	print '<label class="ccToolbarLabel" for="servcheck_dashboard_date1">' . __esc('From', 'servcheck') . '</label>';
	print '<input type="text" id="servcheck_dashboard_date1" class="servcheckDashDate" size="16" value="' . html_escape(date('Y-m-d H:i', $window['begin'])) . '">';
	print '<label class="ccToolbarLabel" for="servcheck_dashboard_date2">' . __esc('To', 'servcheck') . '</label>';
	print '<input type="text" id="servcheck_dashboard_date2" class="servcheckDashDate" size="16" value="' . html_escape(date('Y-m-d H:i', $window['end'])) . '">';
	print '<button type="button" id="servcheck_dashboard_range" class="ui-button ui-corner-all ui-widget">' . __esc('Apply', 'servcheck') . '</button>';
	print '</span>';

	print '<label class="ccToolbarLabel" for="servcheck_dashboard_add">' . __esc('Add card', 'servcheck') . '</label>';
	print '<select id="servcheck_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'servcheck') . '</option>';

	foreach ($absent as $key) {
		print '<option value="' . html_escape($key) . '">' . html_escape($meta[$key]['title']) . '</option>';
	}

	print '</select>';

	print '<div class="ccRefresh">';
	print '<label class="ccToolbarLabel" for="servcheck_dashboard_refresh">' . __esc('Refresh', 'servcheck') . '</label>';
	print '<select id="servcheck_dashboard_refresh" class="ccRefreshInterval">';

	foreach (servcheck_dash_refresh_intervals() as $seconds => $text) {
		print '<option value="' . $seconds . '"' . ($refresh === $seconds ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select>';
	print '<button type="button" id="servcheck_dashboard_refresh_now" class="ccTool" aria-label="' . __esc('Refresh all cards', 'servcheck') . '" title="' . __esc('Refresh all cards', 'servcheck') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button>';
	print '</div>';
	print '<span class="servcheckDashSaveStatus" role="status" aria-live="polite" hidden></span>';
	print '</div>';
}

/**
 * Print the add-card catalogue and start the adapter.
 *
 * @param array    $meta      The card registry.
 * @param string[] $available The available card keys.
 *
 * @return void
 */
function servcheck_dash_print_init(array $meta, array $available): void {
	$catalog = [];

	foreach ($available as $key) {
		$catalog[$key] = $meta[$key]['title'];
	}

	print '<div id="servcheck_dashboard_dialog" style="display:none"></div>';

	// JSON_HEX_* keeps a card title from breaking out of the inline <script>.
	print '<script type="text/javascript" ' . plugin_servcheck_csp_nonce() . '>var servcheckDashCatalog = ' . json_encode($catalog, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '; initServcheckDashboard();</script>';
}
