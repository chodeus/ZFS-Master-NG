// Snapshots Admin list: filter, sort and what is ticked. A row the filter hides is unticked, so Delete never acts on one you can't see.
function zfsmSnapshotsShown() {
	return $('.snapl-check').filter(function() { return !$(this).closest('tr').hasClass('zfsm-hidden'); });
}

function updateStatus(text) {
	$('#zfs_status').text(text);
}

// The ticked snapshots, each dataset's as ds@a,b: zfs destroys one dataset's per call, all or none.
function zfsmTickedSnapshots() {
	const names = new Map();
	$('.snapl-check:checked').each(function() {
		const [dataset, name] = this.value.split('@');
		names.set(dataset, (names.get(dataset) || []).concat(name));
	});
	return Array.from(names, ([dataset, list]) => dataset+'@'+list.join(','));
}

// Counts what is ticked now, so Delete and Select all stay right with no rows, after a change or under a filter.
function syncSelection() {
	const shown = zfsmSnapshotsShown();
	const ticked = $('.snapl-check:checked').length;
	const datasets = zfsmTickedSnapshots().length;
	$('#delete-snaps').prop('disabled', ticked === 0).text(ticked ? 'Delete selected ('+ticked+')' : 'Delete selected');
	$('#checkAll').prop({checked: shown.length > 0 && ticked === shown.length, disabled: shown.length === 0});
	updateStatus(ticked ? ticked+' selected'+(datasets > 1 ? ' in '+datasets+' datasets' : '') : (shown.length ? 'Tick snapshots to delete them together.' : ''));
}

// The same list with or without the child datasets' snapshots.
function zfsmChildrenUrl(href, children) {
	const url = new URL(href);
	if (children) url.searchParams.set('children', '1');
	else url.searchParams.delete('children');
	return url.href;
}

function zfsmShowChildren(children) {
	window.location.replace(zfsmChildrenUrl(window.location.href, children));
}

function zfsmFilterSnapshots() {
	// A / or @ means a dataset or snapshot path, and ZFS names differ by case: tank/Media is not tank/media. A note matches in any case,
	// its line breaks as the spaces the table shows.
	const typed = String($('#zfsm-snap-filter').val() || '');
	const exact = /[\/@]/.test(typed);
	const text = exact ? typed : typed.toLowerCase();
	const automatic = String($('#zfsm-automatic').val() || '');
	const rows = $('#zpools tr[data-snapshot]');
	let shown = 0;
	rows.each(function() {
		const row = $(this);
		const name = String(row.attr('data-snapshot'));
		const found = (exact ? name : name.toLowerCase()).indexOf(text) !== -1 || String(row.attr('data-note') || '').replace(/\s+/g, ' ').toLowerCase().indexOf(typed.toLowerCase()) !== -1;
		const hide = (text !== '' && !found) || (automatic !== '' && row.attr('data-automatic') !== automatic);
		row.toggleClass('zfsm-hidden', hide);
		if (hide) row.find('.snapl-check').prop('checked', false);
		else shown++;
	});
	$('#zfsm-snap-shown').text(shown === rows.length ? '' : shown+' of '+rows.length+' shown');
	syncSelection();
}

// Unraid's own tablesorter (in dynamix.js since 6.9); cells carry raw values in data-text. Starts oldest first, as listed.
// Delegated: tablesorter rebuilds each header cell, which replaces the Select all box.
function zfsmInitSnapshotList() {
	$(document).on('click', '#checkAll', function() {
		zfsmSnapshotsShown().prop('checked', this.checked);
		syncSelection();
	});
	$(document).on('change', '.snapl-check', syncSelection);
	$('#zfsm-snap-filter').on('input', zfsmFilterSnapshots);
	$('#zfsm-automatic').on('change', zfsmFilterSnapshots);
	$('#zfsm-children').on('change', function() { zfsmShowChildren(this.checked); });
	if ($.fn.tablesorter && $('#zpools tr[data-snapshot]').length) {
		// Created, then Actions, end each row; whether Kept as is there moves both.
		const actions = $('.zfsm-snap-table thead th').length - 1;
		$('.zfsm-snap-table').tablesorter({sortList: [[actions - 1, 0]], headers: {0: {sorter: false}, [actions]: {sorter: false}}});
	}
	zfsmFilterSnapshots();
}
