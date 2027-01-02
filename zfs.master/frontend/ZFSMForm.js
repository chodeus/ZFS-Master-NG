// What the Schedules, Folder Copy and Replicate forms share, and Settings' Edit of a repeat: the Server select, the Guide link, a warning, a hint, their wider dialog, Repeat's rows and Keep's.

// A Server select: This server, then each of servers (names), selected picked; error: the id of the line saying why the list is short.
function zfsmServerSelect(id, servers, selected, error = '') {
	const esc = zfsmEscape;
	return '<select id="'+id+'"'+(error ? ' aria-describedby="'+error+'"' : '')+' style="width:100%"><option value="">This server</option>'
		+servers.map(name => '<option value="'+esc(name)+'"'+(name === selected ? ' selected' : '')+'>'+esc(name)+'</option>').join('')+'</select>';
}

// The Server row's fields, id's select with its label (zfsmServerSelect; selected kept when servers lacks it) and, under it, why the list is short; '' for no server.
function zfsmServerField(id, servers, selected, why = '') {
	const names = selected === '' || servers.includes(selected) ? servers : servers.concat(selected);
	return (names.length ? '<label style="display:block">Server:'+zfsmServerSelect(id, names, selected, why ? id+'-error' : '')+'</label>' : '')
		+(why ? '<span id="'+id+'-error" style="display:block;color:#e22828">'+zfsmEscape(why)+'</span>' : '');
}

// A link to a section of a wiki page, opened in a new tab; frontend_impact_test lists Schedules' sections, schedule_snapshot_test Warnings'.
function zfsmGuideLink(section, page = 'Schedules') {
	return '<a href="https://github.com/chodeus/ZFS-Master-NG/wiki/'+page+'#'+section+'" target="_blank" rel="noopener noreferrer">Guide</a>';
}

// A state a dialog warns of, amber as only errors are red: what it is, what that does, and its section of the wiki's Warnings page.
function zfsmWarningHtml(warning, id) {
	return zfsmAmberHtml(id, warning.fact, '<br>'+zfsmEscape(warning.impact)+'. '+zfsmGuideLink(zfsmEscape(warning.guide), 'Warnings'));
}

// A field's one-line hint, with the guide's section on it (on page, Schedules without one); the field names it in aria-describedby.
function zfsmHint(id, text, section, page) {
	return '<span id="'+id+'" style="display:block;font-size:.9em;opacity:.8;margin-top:.2em">'+text+' '+zfsmGuideLink(section, page)+'</span>';
}

// Has field offer what offered makes of this server's datasets, in the browser's own list, while server (its Server select, if it has one) shows
// This server. Any name can still be typed, and a failed read offers none.
function zfsmOfferDatasets(field, server, offered = names => names) {
	zfsmFetchReview(zfsmAdminUrl, {cmd: 'datasetnames'}, answer => {
		if (!Array.isArray(answer.names)) return;
		const list = document.createElement('datalist');
		list.id = field.id+'-names';
		list.append(...offered(answer.names).map(name => new Option('', name)));
		field.after(list);
		const sync = () => zfsmServerHere(server) ? field.setAttribute('list', list.id) : field.removeAttribute('list');
		field.addEventListener('focus', sync);
		sync();
	}, '');
}

// Has a Folder field open Unraid's own folder picker under it while server, its Server select if it has one, shows This server; a path can still be typed.
function zfsmOfferFolders(field, server) {
	// Runs before the picker's own click, which it keeps from opening for a host.
	field.addEventListener('click', event => { if (!zfsmServerHere(server)) event.stopImmediatePropagation(); });
	// Folders only, and no user shares; Unraid 6.9 filters only files, so it lists those.
	$(field).fileTreeAttach({pickroot: '/mnt/', pickfolders: true, pickfilter: 'HIDE_FILES_FILTER', pickmatch: '^\\/mnt\\/(?!(user0?|rootshare)(\\/|$))'});
	// Inside the field's label, a click between folders would reach the field and close it.
	const tree = $(field).next('.fileTree').addClass('zfsm-folders').css(zfsmPageColours() || {}).on('click', () => false);
	tree.parent().css('position', 'relative');
	// After the picker's own click, whose left is for Unraid's layouts.
	field.addEventListener('click', () => tree.css({left: field.offsetLeft, top: field.offsetTop + field.offsetHeight}));
	// Unraid closes it on a click elsewhere only; left open it covers the fields below.
	field.addEventListener('keydown', event => { if (event.key === 'Tab') tree.hide(); });
}

function zfsmServerHere(server) {
	return !server || server.value === '';
}

// The Schedules, Folder Copy and Replicate forms: wider than a message, for their fields and hints; a phone's screen still caps it.
function zfsmFormDialog(options) {
	return Swal2.fire(Object.assign({width: '44em'}, options));
}

// time (zfsmScheduleDialogFields) as Repeat's Starts at and Cron line: one with a space is a cron line.
function zfsmRepeatTimes(time) {
	return time && time.includes(' ') ? {time: '00:00', cron: time} : {time: time || '00:00', cron: ''};
}

// Repeat's select of choices ([value, text]), then after, then its rows (zfsmRepeatSync), ids starting with prefix; a form with Keep adds
// zfsmKeepRowsHtml. start: what they show first (zfsmScheduleDialogFields, zfsmRepeatTimes), else the first choice at 00:00 daily.
function zfsmRepeatHtml(prefix, label, choices, start = {}, after = '') {
	const esc = zfsmEscape;
	const starts = zfsmRepeatTimes(start.time);
	const ticked = start.days || [0, 1, 2, 3, 4, 5, 6];
	// Monday first; all seven ticked runs every day.
	const days = [1, 2, 3, 4, 5, 6, 0].map(day => '<label style="display:inline-block;margin-right:.8em;white-space:nowrap"><input type="checkbox" class="'+prefix+'-day" value="'+day+'"'+(ticked.includes(day) ? ' checked' : '')+'> '
		+['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][day]+'</label>').join('');
	// The days every month has.
	const dates = Array.from({length: 28}, (_, index) => '<option value="'+(index+1)+'"'+(index+1 === start.date ? ' selected' : '')+'>'+(index+1)+'</option>').join('');
	const options = choices.map(([value, text]) => '<option value="'+value+'"'+(value === start.every ? ' selected' : '')+'>'+text+'</option>').join('');
	return '<p style="margin:.5em 0"><label style="display:block">'+label+'<select id="'+prefix+'-every" style="width:100%">'+options+'</select></label></p>'+after
		+'<div id="'+prefix+'-days-row" role="group" aria-label="Days" style="margin:.5em 0;display:none">Days:<br>'+days+'</div>'
		+'<p id="'+prefix+'-date-row" style="margin:.5em 0;display:none"><label style="display:block">Day:<select id="'+prefix+'-date" style="width:100%">'+dates+'</select></label></p>'
		+'<p id="'+prefix+'-time-row" style="margin:.5em 0;display:none"><label style="display:block">Starts at (this server\'s time):<input id="'+prefix+'-time" type="time" value="'+esc(starts.time)+'" style="width:100%"></label></p>'
		+'<p id="'+prefix+'-cron-row" style="margin:.5em 0;display:none"><label style="display:block">Cron line:<input id="'+prefix+'-cron" type="text" maxlength="255" style="width:100%" placeholder="*/15 * * * *" value="'+esc(starts.cron)+'" aria-describedby="'+prefix+'-cron-hint"></label>'
		+zfsmHint(prefix+'-cron-hint', 'Minute, hour, day of the month, month and day of the week, as in User Scripts\' Custom schedule: <code>*/15 * * * *</code> runs every 15 minutes.', 'custom-times')+'</p>';
}

// Snapshots to keep; with copies, Sends, then those to keep in the source and in the copy (Copy Keeps): Repeat's rows (zfsmRepeatSync shows them).
function zfsmKeepRowsHtml(prefix, keep, copyKeeps, copies, sends = '') {
	const esc = zfsmEscape;
	const style = 'margin:.5em 0;display:none';
	const given = [['', 'A new snapshot'], ['all', 'A new snapshot, and all since the last copy'], ['newest', 'The newest snapshot, taking none']]
		.map(([value, text]) => '<option value="'+value+'"'+(value === sends ? ' selected' : '')+'>'+text+'</option>').join('');
	return (copies ? '<p id="'+prefix+'-sends-row" style="'+style+'"><label style="display:block">Sends:<select id="'+prefix+'-sends" style="width:100%">'+given+'</select></label></p>' : '')
		+'<p id="'+prefix+'-keep-row" style="'+style+'"><label style="display:block">Snapshots to keep'+(copies ? ' in the source' : '')+':<input id="'+prefix+'-keep" type="text" maxlength="40" style="width:100%" placeholder="all" value="'+esc(keep)+'" aria-describedby="'+prefix+'-keep-hint"></label>'
		+zfsmHint(prefix+'-keep-hint', '<code>10</code> keeps the newest 10; <code>7d 4w 12m</code> the newest of each of the last 7 days, 4 weeks and 12 months that have one. One snapshot can count for several. Empty keeps all.'+(copies ? ' Only those taken for copies, or taken over, count.' : ''), 'snapshots-to-keep')+'</p>'
		+(copies ? '<p id="'+prefix+'-copy-keeps-row" style="'+style+'"><label style="display:block">Snapshots to keep in the copy:<input id="'+prefix+'-copy-keeps" type="text" maxlength="40" style="width:100%" placeholder="same as source" value="'+esc(copyKeeps)+'" aria-describedby="'+prefix+'-copy-keeps-hint"></label>'
			+zfsmHint(prefix+'-copy-keeps-hint', '<span id="'+prefix+'-copy-keeps-same">Empty: loses what the rules above remove.</span><span id="'+prefix+'-copy-keeps-every">Empty: keeps all.</span> <code>all</code> keeps every snapshot; <code>30d 12m</code> counts every one.', 'copy-keeps')+'</p>' : '');
}

// Repeat's choices that run, as [value, text], after a form's own first ones (Default and None, Once).
function zfsmRepeatChoicesThatRun() {
	return [['hourly', 'Every hour'], ['days', 'On days of the week'], ['monthly', 'Monthly'], ['cron', 'Custom (cron)'], ['start', 'When the array starts'], ['called', 'When a script starts it']];
}

// Whether every, a value of Repeat, runs.
function zfsmRepeats(every) {
	return zfsmRepeatChoicesThatRun().some(([value]) => value === every);
}

// What Snapshots to keep in the copy shows while empty: what that means with Sends' choice sends (zfsmScheduleSendsKeeps).
function zfsmCopyKeepsEmpty(sends) {
	return sends === '' ? 'same as source' : 'all';
}

// Shows the rows that fit Repeat's choice and Sends', those the form has; local: this server keeps the copy (here or on a ZFS host), so Copy
// Keeps shows too. Repeat's value.
function zfsmRepeatSync(root, prefix, local = true) {
	const every = root.querySelector('#'+prefix+'-every').value;
	const show = (id, shown) => { const row = root.querySelector('#'+prefix+id); if (row) row.style.display = shown ? '' : 'none'; };
	const repeats = zfsmRepeats(every);
	const sends = zfsmRepeatSends(root, prefix);
	const keeps = root.querySelector('#'+prefix+'-copy-keeps');
	show('-cron-row', every === 'cron');
	show('-sends-row', repeats);
	show('-keep-row', repeats && sends !== 'newest');
	show('-copy-keeps-row', local && repeats);
	show('-copy-keeps-same', sends === '');
	show('-copy-keeps-every', sends !== '');
	if (keeps) keeps.placeholder = zfsmCopyKeepsEmpty(sends);
	show('-days-row', every === 'days');
	show('-date-row', every === 'monthly');
	show('-time-row', every === 'days' || every === 'monthly');
	return every;
}

// Repeat's choice every as the server reads it, field(id) giving the value of a row's field: Monthly is a cron line (zfsmScheduleMonthly shows it as Monthly
// again), or with no time, days of the week with none, which Save refuses for that.
function zfsmRepeatSent(every, field, days) {
	if (every !== 'monthly') return {every: every, time: field(every === 'cron' ? '-cron' : '-time'), days: days};
	const [hour, minute] = field('-time').split(':').map(Number);
	return minute === undefined ? {every: 'days', time: '', days: '0'} : {every: 'cron', time: [minute, hour, field('-date'), '*', '*'].join(' '), days: days};
}

// What Repeat's rows hold, as the server reads them (zfsmRepeatSent): a cron line as time; Keep '' in a form without it, Copy Keeps only while it shows, else '' (none);
// and Sends for a repeat with another than a new snapshot.
function zfsmRepeatChoices(root, prefix) {
	const field = id => root.querySelector('#'+prefix+id);
	const copy = field('-copy-keeps-row');
	const days = Array.from(root.querySelectorAll('.'+prefix+'-day:checked'), box => box.value).join(',');
	const sends = zfsmRepeatSends(root, prefix);
	return {...zfsmRepeatSent(field('-every').value, id => field(id).value, days), keep: field('-keep') ? field('-keep').value.trim() : '',
		copy_keeps: copy && copy.style.display !== 'none' ? field('-copy-keeps').value.trim() : '', ...(sends ? {sends: sends} : {})};
}

// Sends' choice for a repeat of copies; '' for a new snapshot, with no repeat and in a form without it.
function zfsmRepeatSends(root, prefix) {
	const sends = root.querySelector('#'+prefix+'-sends');
	return sends && zfsmRepeats(root.querySelector('#'+prefix+'-every').value) ? sends.value : '';
}
