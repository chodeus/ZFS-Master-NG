// The Schedules dialog: its form, the rows each choice shows, and what it sends.

// The Schedules dialog, from zfsmScheduleDialogPreview in include/ZFSMScheduleDialog.php: its warning, with Take Over when that lifts it, or why no run takes it; for its
// snapshots and copies (preview.copies, here or on a server) Default (what it follows), None or its own; zfsmScheduleDialogSync shows those that fit.
function zfsmScheduleDialogHtml(preview) {
	const esc = zfsmEscape;
	const say = text => '<p style="margin:.5em 0">'+text+'</p>';
	const copies = preview.copies;
	const choices = [['default', 'Default'], ['none', 'None'], ['hourly', 'Every hour'], ['days', 'On days of the week'], ['cron', 'Custom (cron)'], ['start', 'When the array starts'], ['called', 'When a script starts it']];
	const skipped = preview.warning ? zfsmWarningHtml(preview.warning, 'zfsm-schedules-skipped')
		+(preview.take_over ? '<p style="margin:.5em 0"><button type="button" id="zfsm-schedules-take-over">Take Over</button></p>' : '')
		: preview.skipped ? '<p id="zfsm-schedules-skipped" style="margin:.5em 0"><b>'+esc(preview.skipped)+'.</b></p>' : '';
	const unsent = copies.skipped ? '<p id="zfsm-copies-skipped" style="margin:.5em 0"><b>Replication as saved: '+esc(copies.skipped)+'.</b></p>' : '';
	// Each part's line for None, then for Default: what it follows now (zfsmScheduleDialogSync shows the one picked).
	const choice = (part, none, inherited) => '<p id="zfsm-'+part+'-none" style="margin:.5em 0;display:none">None: '+none+' A repeat set in Replicate still runs.</p>'
		+'<p id="zfsm-'+part+'-default" style="margin:.5em 0;display:none">Default follows '+esc(inherited)+'.</p>';
	// Snapshots' Note, shown for a repeat (zfsmScheduleDialogSync).
	const note = '<p id="zfsm-schedules-note-row" style="margin:.5em 0;display:none"><label style="display:block">Note:<input id="zfsm-schedules-note" type="text" maxlength="255" style="width:100%" placeholder="No note" value="'+esc(preview.note)+'" aria-describedby="zfsm-schedules-note-hint"></label>'
		+zfsmHint('zfsm-schedules-note-hint', 'Each snapshot this schedule takes gets this note, shown in Snapshots Admin.', 'snapshot-notes')+'</p>';
	const section = (name, html) => '<div role="group" aria-label="'+name+'" style="margin:0 0 1em">'+html+'</div>';
	const error = copies.servers_error ? 'zfsm-copies-server-error' : '';
	const server = (copies.servers.length ? '<label style="display:block">Server:'+zfsmServerSelect('zfsm-copies-server', copies.servers, copies.server, error)+'</label>' : '')
		+(error ? '<span id="'+error+'" style="display:block;color:#e22828">'+esc(copies.servers_error)+'</span>' : '');
	// Where, above when: a server with ZFS Master NG picked hides Copy Keeps below it.
	const where = (server ? '<p id="zfsm-copies-server-row" style="margin:.5em 0;display:none">'+server+'</p>' : '')
		+'<p id="zfsm-copies-under-row" style="margin:.5em 0;display:none"><label style="display:block">Copy Under:<input id="zfsm-copies-under" type="text" maxlength="255" style="width:100%" placeholder="backup" value="'+esc(copies.under)+'" aria-describedby="zfsm-copies-under-hint"></label>'
		// Sync shows the one hint for the server picked; only a shown one is read out.
		+'<span id="zfsm-copies-under-hint">'+zfsmHint('zfsm-copies-under-here', 'A dataset already there, by its full name (here, in another pool): tank/data goes to backup/tank/data.', 'replication')
		+zfsmHint('zfsm-copies-under-there', 'Inside the dataset that server keeps for this server\'s copies; a run makes it if it is missing.', 'copies-on-another-server')+'</span></p>';
	return '<div style="text-align:left">'+skipped
		+section('Snapshots', zfsmRepeatHtml('zfsm-schedules', '<b>Snapshots:</b>', choices, preview)+note+choice('schedules', 'no scheduled snapshots of this dataset, or of those below it that follow it.', preview.inherited))
		+section('Replication', zfsmRepeatHtml('zfsm-copies', '<b>Replication:</b>', choices, copies, true, where)
			+choice('copies', 'no scheduled copies of this dataset, or of those below it that follow it.', copies.inherited)+unsent)
		+say('Datasets below this one follow its choice, unless they have their own. Read-only datasets, those mounted legacy and those with Sanoid or Syncoid snapshots are left out, the last until you take them over. '+zfsmGuideLink('datasets-left-out'))+'</div>';
}

// Take Over's review of zdataset, from zfsmTakeOverPreview in include/ZFSMScheduleTakeOver.php: what runs then no longer skip, the copies it sets Read Only,
// whose Keep their snapshots join, the copies Syncoid made here or on a ZFS host that move (those it rolls back too), stay or go along, and the zfs allow a
// host's user without sudo needs; or why it can't, in red unless it was taken over (said).
function zfsmTakeOverHtml(zdataset, preview) {
	const say = text => '<p style="margin:.5em 0">'+zfsmEscape(text)+'</p>';
	if (preview.can_proceed !== true) {
		const why = preview.error || 'The answer could not be read.';
		return '<p style="'+(preview.said ? '' : 'color:#e22828;')+'margin:.5em 0">'+zfsmEscape(/[.!?]$/.test(why) ? why : why+'.')+'</p>';
	}
	return '<div style="text-align:left">'+say('Scheduled snapshots and copies no longer skip '+zdataset+(preview.below ? ', or these below it with Sanoid or Syncoid snapshots: '+preview.below : '')+'.')
		+(preview.read_only ? say('These below it are copies Syncoid made of other datasets here, so they are set Read Only and the schedules leave them out: '+preview.read_only+'.') : '')
		+say(preview.keep+' Stop whatever takes them first: one taken after this has the schedules skip it again.')
		+(preview.moves ? say('Copies Syncoid made here or on a ZFS host move to where this dataset\'s scheduled copies go, unmounted and Read Only as copies made here are, so the scheduled copies can add to them: '+preview.moves+'.') : '')
		+(preview.rollbacks ? say('These changed after their newest snapshot: '+preview.rollbacks+'. Take Over rolls each back to that snapshot first, as Syncoid\'s next run would. Those changes are lost.') : '')
		+(preview.stays ? say('These stay where they are: '+preview.stays+'.') : '')
		+(preview.along ? say('These move with the copy above them: '+preview.along+'.') : '')
		+preview.allow.map(say).join('')
		+say('Copies on ZFS Master NG servers, and on ZFS hosts this dataset\'s scheduled copies don\'t go to, stay where they are. A scheduled copy sends only the changes onto a copy that still matches, and in full where there is none.')+'</div>';
}

// Shows the rows that fit each choice, Copy Keeps for copies here or on one of hosts (the ZFS hosts' names); Snapshots' value.
function zfsmScheduleDialogSync(root, hosts = []) {
	const show = (id, shown) => { root.querySelector(id).style.display = shown ? '' : 'none'; };
	const every = zfsmRepeatSync(root, 'zfsm-schedules');
	show('#zfsm-schedules-none', every === 'none');
	show('#zfsm-schedules-default', every === 'default');
	show('#zfsm-schedules-note-row', zfsmRepeats(every));
	const server = root.querySelector('#zfsm-copies-server');
	const here = !server || server.value === '';
	const host = !here && hosts.includes(server.value);
	const copies = zfsmRepeatSync(root, 'zfsm-copies', here || host);
	const repeats = zfsmRepeats(copies);
	show('#zfsm-copies-none', copies === 'none');
	show('#zfsm-copies-default', copies === 'default');
	show('#zfsm-copies-under-row', repeats);
	// Here and on a ZFS host, Copy Under is a dataset there by its full name.
	show('#zfsm-copies-under-here', here || host);
	show('#zfsm-copies-under-there', !here && !host);
	const row = root.querySelector('#zfsm-copies-server-row');
	if (row) row.style.display = repeats ? '' : 'none';
	return every;
}

// What the dialog holds, as the scheduledataset route reads it: Snapshots' rows and note, and Replication's as copy_*, under and server.
function zfsmScheduleDialogChoices(root) {
	const copies = zfsmRepeatChoices(root, 'zfsm-copies');
	const server = root.querySelector('#zfsm-copies-server');
	return Object.assign(zfsmRepeatChoices(root, 'zfsm-schedules'), {note: root.querySelector('#zfsm-schedules-note').value, copy_every: copies.every, copy_time: copies.time, copy_days: copies.days, copy_keep: copies.keep,
		copy_keeps: copies.copy_keeps, under: root.querySelector('#zfsm-copies-under').value, server: server ? server.value : ''});
}
