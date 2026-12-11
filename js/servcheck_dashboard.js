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
*/

/* Service Check Dashboard adapter for the shared card chrome (js/cards.js),
 * cloned from the MikroTik and APC UPS dashboard adapters. The CactiCards
 * controller owns drag/keyboard reorder, the per-card tools and the debounced
 * layout save; this adapter maps those hooks to servcheck_test.php's endpoints
 * and adds the multi-select Site filter, Cacti's timespan (a preset or a custom From/To
 * range), the auto-refresh interval and a manual refresh-all. */

var servcheckDashPage = 'servcheck_test.php';

/* Build a POST payload, adding the CSRF token and the grid's Site scope. */
function servcheckDashPost(grid, extra) {
	var data = {__csrf_magic: csrfMagicToken, site: grid.dataset.scope || '-1'};

	for (var key in extra) {
		if (Object.prototype.hasOwnProperty.call(extra, key)) {
			data[key] = extra[key];
		}
	}

	return data;
}

/* Re-render the dashboard in place through Cacti's ajax page loader rather than
 * a full browser navigation. Forced so re-selecting a URL that matches the
 * current one (e.g. after changing the refresh interval) still reloads. */
function servcheckDashLoad(url) {
	var sep = url.indexOf('?') === -1 ? '?' : '&';

	loadPageNoHeader(url + sep + 'header=false', false, true);
}

/* Make a container's sortable headers focusable and screen-reader friendly. */
function servcheckDashPrepSortHeaders(container) {
	if (!container) {
		return;
	}

	container.querySelectorAll('th.servcheckDashSortable').forEach(function(th) {
		if (!th.hasAttribute('tabindex')) {
			th.setAttribute('tabindex', '0');
		}
		if (!th.hasAttribute('aria-sort')) {
			th.setAttribute('aria-sort', 'none');
		}
	});
}

/* Show (or clear) a layout-save error in the toolbar's live-region status span so
 * a rejected save is not silently lost on the next reload. */
function servcheckDashShowSaveStatus(message) {
	var el = document.querySelector('.servcheckDashSaveStatus');

	if (!el) {
		return;
	}

	if (message) {
		el.textContent = message;
		el.removeAttribute('hidden');
	} else {
		el.textContent = '';
		el.setAttribute('hidden', 'hidden');
	}
}

/* The sort key of a cell: its data-sort-value when set, else its text; numeric
 * columns parse to a number so 9 sorts below 10. */
function servcheckDashCellValue(cell, numeric) {
	if (!cell) {
		return numeric ? 0 : '';
	}

	var raw = cell.hasAttribute('data-sort-value') ? cell.getAttribute('data-sort-value') : cell.textContent;

	if (numeric) {
		var value = Number.parseFloat(raw);
		return Number.isNaN(value) ? 0 : value;
	}

	return (raw || '').trim().toLowerCase();
}

/* Sort a card table by the clicked column header, toggling asc/desc. */
function servcheckDashSortTable(th) {
	var table = th.closest('table');

	if (!table) {
		return;
	}

	var tbody   = table.tBodies[0];
	var headers = Array.prototype.slice.call(th.parentNode.children);
	var index   = headers.indexOf(th);
	var numeric = th.getAttribute('data-sort') === 'num';
	var asc     = th.getAttribute('aria-sort') !== 'ascending';

	headers.forEach(function(header) {
		if (header !== th && header.classList.contains('servcheckDashSortable')) {
			header.setAttribute('aria-sort', 'none');
		}
	});

	th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');

	var rows = Array.prototype.slice.call(tbody.rows);

	rows.sort(function(a, b) {
		var x = servcheckDashCellValue(a.cells[index], numeric);
		var y = servcheckDashCellValue(b.cells[index], numeric);

		if (x < y) {
			return asc ? -1 : 1;
		}
		if (x > y) {
			return asc ? 1 : -1;
		}
		return 0;
	});

	rows.forEach(function(row) {
		tbody.appendChild(row);
	});
}

/* Delegate clicks and keyboard activation on a container's sortable headers. */
function servcheckDashBindSort(container, namespace) {
	if (!container) {
		return;
	}

	servcheckDashPrepSortHeaders(container);

	$(container).off('click.' + namespace).on('click.' + namespace, 'th.servcheckDashSortable', function() {
		servcheckDashSortTable(this);
	});

	$(container).off('keydown.' + namespace).on('keydown.' + namespace, 'th.servcheckDashSortable', function(event) {
		if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			servcheckDashSortTable(this);
		}
	});
}

/* The value of a multi-select Site filter: the selected site ids in ascending
 * order joined by ',', or -1 (all Sites) when All Sites or nothing is
 * selected. */
function servcheckDashSiteValue(filter) {
	var values = ($(filter).val() || []).map(function(value) {
		return Number.parseInt(value, 10);
	}).filter(function(value) {
		return !Number.isNaN(value);
	}).sort(function(a, b) {
		return a - b;
	});

	return (!values.length || values.indexOf(-1) !== -1) ? '-1' : values.join(',');
}

/* The All Sites (-1) rules for a selection change: picking All Sites clears
 * every Site, picking a Site clears All Sites, and an empty selection becomes
 * All Sites. previous and current are arrays of option values. */
function servcheckDashSiteExclusive(previous, current) {
	var hadAll = previous.indexOf('-1') !== -1;
	var hasAll = current.indexOf('-1') !== -1;

	if (hasAll && !hadAll) {
		return ['-1'];
	}

	if (hasAll && current.length > 1) {
		return current.filter(function(value) {
			return value !== '-1';
		});
	}

	return current.length ? current : ['-1'];
}

/* Wire the multi-select Site filter (select#site.servcheckSiteFilter) and,
 * once a changed selection is closed, reload the dashboard for it. Cacti core
 * turns a select2-multi-count select into its "N Selected" select2 widget
 * itself (applySkin), so only its events are hooked here, delegated so they
 * hold whichever runs first. Older Cacti gets jquery.multiselect without its
 * header, or a native multiple select. */
function servcheckDashSiteFilter(grid) {
	var selector = 'select#site.servcheckSiteFilter';
	var filter   = $(selector);

	if (!filter.length) {
		return;
	}

	function apply() {
		var site = servcheckDashSiteValue(filter);

		if (site !== String($(grid).data('scope')) && filter.data('url')) {
			servcheckDashLoad(filter.data('url') + encodeURIComponent(site));
		}
	}

	if (filter.hasClass('select2-multi-count')) {
		// unselect and select through select2's own event bus so the open
		// dropdown's checkboxes redraw with the selection, as core does
		$(document).off('.servcheckSite', selector)
			.on('select2:select.servcheckSite', selector, function(event) {
				var select   = $(this);
				var instance = select.data('select2');

				if (!instance) {
					return;
				}

				if (String(event.params.data.id) === '-1') {
					select.find('option:selected').not('[value="-1"]').each(function() {
						instance.trigger('unselect', {data: {id: this.value, text: this.text, element: this}});
					});
				} else {
					select.find('option[value="-1"]:selected').each(function() {
						instance.trigger('unselect', {data: {id: '-1', text: this.text, element: this}});
					});
				}

				if (instance.results && instance.results.setClasses) {
					instance.results.setClasses();
				}
			})
			.on('select2:unselect.servcheckSite', selector, function() {
				var select   = $(this);
				var instance = select.data('select2');
				var all      = select.find('option[value="-1"]');

				if (instance && all.length && !select.find('option:selected').length) {
					instance.trigger('select', {data: {id: '-1', text: all.text(), element: all[0]}});
				}

				if (instance && instance.results && instance.results.setClasses) {
					instance.results.setClasses();
				}
			})
			.on('select2:close.servcheckSite', selector, function() {
				// defer past select2's own close teardown
				setTimeout(apply, 0);
			});

		return;
	}

	var previous = filter.val() || [];

	function enforce() {
		var next = servcheckDashSiteExclusive(previous, filter.val() || []);

		filter.val(next);
		previous = next;
	}

	if (typeof $.fn.multiselect === 'function') {
		filter.multiselect({
			selectedText: filter.data('selectedText'),
			selectedList: 2,
			header: false,
			height: 'auto',
			click: function() {
				// the widget updates the select after this callback
				setTimeout(function() {
					enforce();
					filter.multiselect('refresh');
				}, 0);
			},
			close: apply
		});
	} else {
		filter.off('change.servcheck').on('change.servcheck', function() {
			enforce();
			apply();
		});
	}
}

/* Wire the dashboard grid to the shared card chrome plus the plugin's extras. */
function initServcheckDashboard() {
	$(function() {
		var grid = document.getElementById('servcheck_dashboard');

		if (!grid || !window.CactiCards) {
			return;
		}

		var reload = grid.dataset.reload || 'servcheck_test.php?action=dashboard';

		function syncAddOptions() {
			var add = document.getElementById('servcheck_dashboard_add');

			if (!add || typeof servcheckDashCatalog === 'undefined') {
				return;
			}

			var present = {};

			grid.querySelectorAll('.ccCard').forEach(function(card) {
				if (card.dataset.card) {
					present[card.dataset.card] = true;
				}
			});

			while (add.options.length > 1) {
				add.remove(1);
			}

			Object.keys(servcheckDashCatalog).forEach(function(key) {
				if (!present[key]) {
					var option = document.createElement('option');
					option.value = key;
					option.textContent = servcheckDashCatalog[key];
					add.appendChild(option);
				}
			});
		}

		// Every card request (the controller's per-card refresh, Add card and
		// Refresh all) goes through fetchCard(), which tags it with the card's
		// next generation. A response that a newer request for the same card has
		// superseded resolves to null, which leaves the live card as it is, so an
		// older response can never overwrite a newer one from either path.
		var cardGeneration = {};

		function fetchCard(id, expanded) {
			var generation = (cardGeneration[id] || 0) + 1;

			cardGeneration[id] = generation;

			return $.post(servcheckDashPage, servcheckDashPost(grid, {action: 'dashboard_card', card: id, expanded: expanded ? '1' : '0'}), null, 'json').then(function(d) {
				if (cardGeneration[id] !== generation) {
					return null;
				}

				return d && d.html ? d.html : null;
			});
		}

		function maximize(card) {
			var dialog = document.getElementById('servcheck_dashboard_dialog');

			if (!dialog) {
				return;
			}

			var title = card.querySelector('.ccTitle');
			var body  = card.querySelector('.ccCardBody');

			dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';

			servcheckDashBindSort(dialog, 'servcheckdlgsort');

			$(dialog).dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: title ? title.textContent : ''
			});
		}

		var adapter = {
			addControl: 'servcheck_dashboard_add',

			// The shared controller calls applyTheme after every swap (refresh,
			// resize, add and manual refresh-all), which re-enhances the sort
			// headers of the freshly inserted, server-rendered markup.
			applyTheme: function(g) {
				servcheckDashPrepSortHeaders(g);
			},

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded);
			},

			onAddCard: function(id) {
				return fetchCard(id, false);
			},

			onLayoutChange: function(state) {
				var expanded = {};

				state.order.forEach(function(id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				$.post(servcheckDashPage, servcheckDashPost(grid, {
					action: 'dashboard_layout',
					layout: JSON.stringify({order: state.order, expanded: expanded})
				}), null, 'json').done(function(d) {
					servcheckDashShowSaveStatus(d && d.error ? d.error : '');
				});

				syncAddOptions();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		syncAddOptions();
		servcheckDashBindSort(grid, 'servchecksort');

		// Cacti 1.2.x upgrades the Add card <select> to Select2, which emits a
		// jQuery 'change' but not the native event the shared controller listens
		// for. Forward the jQuery change to a native one (guarding re-entry and
		// the controller's own value reset).
		var addSelect = document.getElementById('servcheck_dashboard_add');
		if (addSelect && window.jQuery) {
			$(addSelect).on('change', function() {
				if (addSelect.__ccBridging || !addSelect.value) {
					return;
				}
				addSelect.__ccBridging = true;
				addSelect.dispatchEvent(new Event('change', {bubbles: true}));
				addSelect.__ccBridging = false;
			});
		}

		// The Site filter re-renders the dashboard for the selected Sites.
		servcheckDashSiteFilter(grid);

		// A timespan preset goes through Cacti's session timespan, shared with the
		// graph pages. 'Custom' is only shown while a custom range is active.
		var timespan = document.getElementById('servcheck_dashboard_timespan');
		if (timespan) {
			$(timespan).off('change.servcheck').on('change.servcheck', function() {
				if (this.value !== '0') {
					servcheckDashLoad(reload + '&predefined_timespan=' + encodeURIComponent(this.value));
				}
			});
		}

		// A custom From/To range: Cacti's timespan code treats posted dates that
		// differ from the session (or the 'custom' flag) as a custom range.
		var range = document.getElementById('servcheck_dashboard_range');
		if (range) {
			$(range).off('click.servcheck').on('click.servcheck', function() {
				var from = $('#servcheck_dashboard_date1').val();
				var to   = $('#servcheck_dashboard_date2').val();

				if (from && to) {
					servcheckDashLoad(reload + '&custom=1&date1=' + encodeURIComponent(from) + '&date2=' + encodeURIComponent(to));
				}
			});

			$('#servcheck_dashboard_date1, #servcheck_dashboard_date2').off('keydown.servcheck').on('keydown.servcheck', function(event) {
				if (event.key === 'Enter') {
					event.preventDefault();
					$(range).trigger('click');
				}
			});
		}

		// Changing the interval persists the preference through a CSRF-protected
		// POST, then re-renders so Cacti's page refresh arms the new interval.
		var interval = document.getElementById('servcheck_dashboard_refresh');
		if (interval) {
			$(interval).off('change.servcheck').on('change.servcheck', function() {
				$.post(servcheckDashPage, servcheckDashPost(grid, {action: 'dashboard_refresh', refresh: this.value}), null, 'json').always(function() {
					servcheckDashLoad(reload);
				});
			});
		}

		var refreshNow = document.getElementById('servcheck_dashboard_refresh_now');
		if (refreshNow) {
			$(refreshNow).off('click.servcheck').on('click.servcheck', function() {
				var icon    = this.querySelector('.fa, .fas');
				var cards   = Array.prototype.slice.call(grid.querySelectorAll('.ccCard'));
				var pending = cards.length;

				if (!pending) {
					return;
				}

				if (icon) {
					icon.classList.add('fa-spin');
				}

				cards.forEach(function(card) {
					var wasExpanded = card.classList.contains('ccCardExpanded');

					fetchCard(card.dataset.card, wasExpanded).then(function(html) {
						// replaceCard() re-resolves a card an earlier refresh swapped
						// out, and wasExpanded (the state the request was made for)
						// lets it keep a toggle made while the request was pending
						if (html && window.CactiCards) {
							CactiCards.replaceCard(grid, adapter, card, html, wasExpanded);
						}
					}).always(function() {
						pending--;
						if (pending <= 0 && icon) {
							icon.classList.remove('fa-spin');
						}
					});
				});
			});
		}
	});
}
