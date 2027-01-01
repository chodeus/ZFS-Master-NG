// The Schedules dialog: its form, the rows each choice shows, and what it sends.

// The Schedules dialog, from zfsmScheduleDialogPreview in include/ZFSMScheduleDialog.php: its warning, with Take Over when that lifts it, or why no run takes it; for its
// snapshots and copies (preview.copies, here or on a server) Default (what it follows), None or its own (zfsmScheduleDialogSync), which Copy from fills in from another dataset's (zfsmScheduleDialogFill); its folder copies (folderCopyButtons).
function zfsmScheduleDialogHtml(preview) {
	const esc = zfsmEscape;
	const say = text => '<p style="margin:.5em 0">'+text+'</p>';
	const copies = preview.copies;
	const choices = [['default', 'Default (follow the schedule above)'], ['none', 'None'], ...zfsmRepeatChoicesThatRun()];
	const skipped = preview.warning ? zfsmWarningHtml(preview.warning, 'zfsm-schedules-skipped')
		+(preview.take_over ? '<p style="margin:.5em 0"><button type="button" id="zfsm-schedules-take-over">Take Over</button></p>' : '')
		: preview.skipped ? '<p id="zfsm-schedules-skipped" style="margin:.5em 0"><b>'+esc(preview.skipped)+'.</b></p>' : '';
	const unsent = copies.skipped ? '<p id="zfsm-copies-skipped" style="margin:.5em 0"><b>Replication as saved: '+esc(copies.skipped)+'.</b></p>' : '';
	// One taken over has no warning: its Take Over is here, for a copy or snapshots that stayed behind.
	const again = preview.take_over_again ? '<p style="margin:.5em 0"><button type="button" id="zfsm-schedules-take-over" aria-describedby="zfsm-schedules-again-hint">Take Over Again</button>'
		+zfsmHint('zfsm-schedules-again-hint', 'Use it after you set or change Replication. It moves a backup Syncoid made that stayed behind to where the scheduled copies go, if it can, and has Snapshots to keep in the source count the old Sanoid and Syncoid snapshots.', 'copies-on-this-server', 'Move-from-a-replication-script')+'</p>' : '';
	const from = preview.others.length ? '<p style="margin:.5em 0"><label style="display:block">Copy from:<select id="zfsm-schedules-from" style="width:100%" aria-describedby="zfsm-schedules-from-said"><option value="" disabled selected>Pick a dataset with its own schedule</option>'
		+preview.others.map(other => '<option value="'+esc(other.dataset)+'">'+esc(other.dataset)+'</option>').join('')+'</select></label><span id="zfsm-schedules-from-said" role="status" style="display:block"></span></p>' : '';
	const repeats = ' A repeat set in Replicate still runs.';
	// Each part's line for None, then for Default: what it follows now (zfsmScheduleDialogSync shows the one picked).
	const choice = (part, none, inherited) => '<p id="zfsm-'+part+'-none" style="margin:.5em 0;display:none">None: '+none+repeats+'</p>'
		+'<p id="zfsm-'+part+'-default" style="margin:.5em 0;display:none">Default follows '+esc(inherited)+'.</p>';
	// Each part's Datasets, shown for a repeat, below which fields (taken) what Default follows filled in, and what its choice leaves out (zfsmScheduleDialogSync).
	// -copied: whether Copy from filled the part in, a field so that zfsmScheduleDialogTyped carries it.
	const datasets = (prefix, part, what, taken, hint = '') => '<div id="'+prefix+'-datasets-row" style="margin:.5em 0;display:none">'+(part.filled ? '<p id="'+prefix+'-filled" style="margin:.5em 0">'+taken+', and when it runs if that fits the choice above, are filled in from '+esc(part.below)+'.</p>' : '')+'<input type="hidden" id="'+prefix+'-copied"><label style="display:block">Datasets:<select id="'+prefix+'-datasets" style="width:100%" aria-describedby="'+prefix+'-datasets-hint">'
		+[['', 'This dataset and those below'], ['below', 'This dataset only'], ['self', 'Only those below']].map(([value, text]) => '<option value="'+value+'"'+(value === part.datasets ? ' selected' : '')+'>'+text+'</option>').join('')+'</select></label>'
		+'<span id="'+prefix+'-datasets-hint">'+hint+'<span id="'+prefix+'-datasets-below" style="display:none">Datasets below without their own schedule follow '+esc(part.below)+'.</span>'
		+'<span id="'+prefix+'-datasets-self" style="display:none">This dataset gets no scheduled '+what+'.'+repeats+'</span></span></div>';
	// Snapshots' Note, shown for a repeat (zfsmScheduleDialogSync).
	const note = '<p id="zfsm-schedules-note-row" style="margin:.5em 0;display:none"><label style="display:block">Note:<input id="zfsm-schedules-note" type="text" maxlength="255" style="width:100%" placeholder="No note" value="'+esc(preview.note)+'" aria-describedby="zfsm-schedules-note-hint"></label>'
		+zfsmHint('zfsm-schedules-note-hint', 'Each snapshot this schedule takes gets this note, shown in Snapshots Admin.', 'snapshot-notes')+'</p>';
	// Snapshots' and Replication's commands, shown when either takes snapshots, folded away until one is set.
	const command = (id, name, example) => '<label style="display:block;margin:.3em 0">'+name+':<input id="zfsm-schedules-'+id+'" type="text" maxlength="1000" spellcheck="false" autocapitalize="off" autocomplete="off" style="width:100%" placeholder="such as '+example+'" value="'+esc(preview[id])+'" aria-describedby="zfsm-schedules-commands-hint"></label>';
	const commands = '<details id="zfsm-schedules-commands-row" style="margin:.5em 0;display:none"><summary style="cursor:pointer">Commands before and after the snapshots above</summary>'
		+command('before', 'Before', 'docker stop nextcloud')+command('after', 'After', 'docker start nextcloud')
		+zfsmHint('zfsm-schedules-commands-hint', 'Each runs as root, 5 minutes at most.', 'snapshots')+'</details>';
	const convert = '<div id="zfsm-schedules-convert-row" style="margin:.5em 0;display:none">'+zfsmCheckbox('zfsm-schedules-convert', 'Convert New Folders', preview.convert)
		+zfsmHint('zfsm-schedules-convert-hint', 'Each run turns folders directly here into datasets; containers using one stop meanwhile.', 'convert-new-folders')
		+'<div id="zfsm-schedules-convert-more" style="display:none">'+zfsmCheckbox('zfsm-schedules-convert-vms', 'Shut Down VMs', preview.convert_vms)+'<p style="margin:.5em 0"><label style="display:block">Leave Out Folders:<input id="zfsm-schedules-convert-out" type="text" maxlength="4095" style="width:100%" placeholder="such as downloads, backup_*" value="'+esc(preview.convert_out)+'"></label></p></div></div>';
	const section = (name, html) => '<div role="group" aria-label="'+name+'" style="margin:0 0 1em">'+html+'</div>';
	// A folder copy's line, red past it when its runs copy nothing of this dataset now, then its button, which the line describes; data-index: its place in its list.
	// One left out in Settings has no button.
	const folder = (kind, label, copy, index) => '<p style="margin:.5em 0"><span id="zfsm-folder-'+kind+'-'+index+'">'+esc(copy.text)
		+(copy.skipped ? '<span style="color:#e22828">. No run copies while '+esc(copy.skipped)+'</span>' : '')+'</span>'
		+(label ? ' <button type="button" class="zfsm-folder-'+kind+'" data-index="'+index+'" aria-describedby="zfsm-folder-'+kind+'-'+index+'">'+label+'</button>' : '')+'</p>';
	const folders = preview.folders.own.map((copy, index) => folder('edit', 'Edit', copy, index))
		.concat(preview.folders.above.map((copy, index) => copy.settings ? folder('set', '', copy, index) : copy.left_out ? folder('back', 'Put Back', copy, index) : folder('out', 'Leave Out', copy, index)));
	const server = zfsmServerField('zfsm-copies-server', copies.servers, copies.server, copies.servers_error);
	// Where, above when: a server with ZFS Master NG picked hides Copy Keeps below it.
	const where = (server ? '<p id="zfsm-copies-server-row" style="margin:.5em 0;display:none">'+server+'</p>' : '')
		+'<p id="zfsm-copies-under-row" style="margin:.5em 0;display:none"><label style="display:block">Copy Under:<input id="zfsm-copies-under" type="text" maxlength="255" style="width:100%" placeholder="backup" value="'+esc(copies.under)+'" aria-describedby="zfsm-copies-under-hint"></label>'
		// Sync shows the one hint for the server picked; only a shown one is read out.
		+'<span id="zfsm-copies-under-hint">'+zfsmHint('zfsm-copies-under-here', 'A dataset already there, by its full name (here, in another pool): tank/data goes to backup/tank/data.', 'replication')
		+zfsmHint('zfsm-copies-under-there', 'Inside the dataset that server keeps for this server\'s copies; a run makes it if missing.', 'copies-on-another-server')+'</span></p>';
	return '<div style="text-align:left">'+skipped+from
		+section('Snapshots', zfsmRepeatHtml('zfsm-schedules', '<b>Snapshots:</b>', choices, preview, datasets('zfsm-schedules', preview, 'snapshots', 'Snapshots to keep',
			zfsmHint('zfsm-schedules-datasets-files', 'A snapshot of this dataset does not include the files of the datasets below it: each needs its own.', 'default-and-none')))+zfsmKeepRowsHtml('zfsm-schedules', preview.keep, '', false)+note+choice('schedules', 'no scheduled snapshots of this dataset, or of those below that follow it.', preview.inherited))
		+section('Replication', zfsmRepeatHtml('zfsm-copies', '<b>Replication:</b>', choices, copies, datasets('zfsm-copies', copies, 'copies', 'Sends, what to keep, where the copies go')+where)+zfsmKeepRowsHtml('zfsm-copies', copies.keep, copies.copy_keeps, true, copies.sends)
			+choice('copies', 'no scheduled copies of this dataset, or of those below that follow it.', copies.inherited)+unsent+again)
		+convert+commands
		+section('Folder Copies', '<p style="margin:.5em 0"><b>Folder Copies:</b>'+zfsmHint('zfsm-folders-hint', 'Each copies this dataset and those below into a folder, as a mirror or dated versions.', 'folder-copies')+'</p>'
			+(folders.join('') || say('No folder copies.'))+'<p style="margin:.5em 0"><button type="button" id="zfsm-folder-add">Add Folder Copy</button></p>')
		+say('Read Only and legacy-mounted datasets are left out. Those with Sanoid or Syncoid snapshots are too until taken over, except by copies of the newest snapshot. '+zfsmGuideLink('datasets-left-out'))+'</div>';
}

// Take Over's review of zdataset, from zfsmTakeOverPreview in include/ZFSMScheduleTakeOver.php: what runs then no longer skip, the copies it sets Read Only,
// whose Keep their snapshots join, the copies Syncoid made here or on a ZFS host that stay for want of Replication (first), move (those it rolls back too), stay or go along, and the zfs allow a
// host's user without sudo needs; or why it can't, in red unless it was taken over (said).
function zfsmTakeOverHtml(zdataset, preview) {
	const say = text => '<p style="margin:.5em 0">'+zfsmEscape(text)+'</p>';
	if (preview.can_proceed !== true) {
		const why = preview.error || 'The answer could not be read.';
		return '<p style="'+(preview.said ? '' : 'color:#e22828;')+'margin:.5em 0">'+zfsmEscape(/[.!?]$/.test(why) ? why : why+'.')+'</p>';
	}
	const below = preview.below ? 'these below it with Sanoid or Syncoid snapshots: '+preview.below : '';
	return '<div style="text-align:left">'+(preview.unset ? zfsmAmberHtml('zfsm-take-over-unset', 'These backups Syncoid made would stay behind: '+preview.unset, '<br>Replication does not copy their datasets yet. Set it first, and Take Over moves each one it can to where the scheduled copies go. '
			+'If you set it later, press Take Over Again before its first run, or that run may send everything again. '+zfsmGuideLink('copies-on-this-server', 'Move-from-a-replication-script')) : '')
		+(preview.again ? say(zdataset+' was taken over before.'+(below ? ' Scheduled snapshots and copies no longer skip '+below+'.' : ''))
			: say('Scheduled snapshots and copies no longer skip '+zdataset+(below ? ', or '+below : '')+'.'))
		+(preview.read_only ? say('These below it are copies Syncoid made of other datasets here, so they are set Read Only and the schedules leave them out: '+preview.read_only+'.') : '')
		+(preview.keep ? say(preview.keep+' Stop whatever takes them first: one taken after this has the schedules skip it again.') : '')
		+(preview.moves ? say('Copies Syncoid made here or on a host move to where this dataset\'s scheduled copies go, unmounted and Read Only as copies made here are, so the scheduled copies can add to them: '+preview.moves+'.') : '')
		+(preview.rollbacks ? say('These changed after their newest snapshot: '+preview.rollbacks+'. Take Over rolls each back to that snapshot first, as Syncoid\'s next run would. Those changes are lost.') : '')
		+(preview.stays ? say('These stay where they are: '+preview.stays+'.') : '')
		+(preview.along ? say('These move with the copy above them: '+preview.along+'.') : '')
		+preview.allow.map(say).join('')
		+say('Copies on ZFS Master NG servers, and on hosts this dataset\'s scheduled copies don\'t go to, stay where they are. A scheduled copy sends only the changes onto a copy that still matches, and may send everything where there is none.')+'</div>';
}

// Puts every field of each part that other (one of preview.others) sets itself, a repeat or None, into Schedules; a part it has on Default goes back to this dataset's,
// as preview has it, when an earlier pick filled it in, so a wrong pick leaves nothing behind.
function zfsmScheduleDialogFill(root, other, preview) {
	for (const [prefix, theirs, here] of [['zfsm-schedules', other.schedules, preview], ['zfsm-copies', other.copies, preview.copies]]) {
		const part = theirs || (root.querySelector('#'+prefix+'-copied').value && here);
		if (!part) continue;
		const fields = Object.assign({every: part.every, date: part.date, keep: part.keep, datasets: part.datasets, sends: part.sends, 'copy-keeps': part.copy_keeps, under: part.under, server: part.server, copied: theirs ? '1' : ''}, zfsmRepeatTimes(part.time));
		for (const [id, value] of Object.entries(fields)) {
			// Snapshots has none of the copies' fields, and Server is there only with one to pick.
			const field = root.querySelector('#'+prefix+'-'+id);
			if (field) field.value = value;
		}
		root.querySelectorAll('.'+prefix+'-day').forEach(box => { box.checked = part.days.includes(Number(box.value)); });
	}
}

// Says under Copy from what its pick of others (preview.others) filled in, which part that left and why, and what is never copied; nothing before a pick.
function zfsmScheduleDialogFromSync(root, others) {
	const from = root.querySelector('#zfsm-schedules-from');
	const other = from && others.find(other => other.dataset === from.value);
	if (!other) return;
	const parts = [['Snapshots', other.schedules, ''], ['Replication', other.copies, other.copies_not]];
	const filled = parts.filter(([, part]) => part).map(([name]) => name);
	const left = parts.filter(([, part]) => !part).map(([name, , not]) => name+' stays as it is here: '+(not || other.dataset+' has it on Default')+'. ');
	root.querySelector('#zfsm-schedules-from-said').textContent = filled.join(' and ')+(filled.length > 1 ? ' are' : ' is')+' filled in from '+other.dataset+'. '+left.join('')
		+'Its note, commands, Convert New Folders and folder copies are not copied.';
}

// Shows the rows that fit each choice, Copy Keeps for copies here or on one of hosts (the ZFS hosts' names), and Copy from's line (zfsmScheduleDialogFromSync); Snapshots' value.
function zfsmScheduleDialogSync(root, hosts = [], others = []) {
	const show = (id, shown) => { root.querySelector(id).style.display = shown ? '' : 'none'; };
	const every = zfsmRepeatSync(root, 'zfsm-schedules');
	show('#zfsm-schedules-none', every === 'none');
	show('#zfsm-schedules-default', every === 'default');
	show('#zfsm-schedules-note-row', zfsmRepeats(every));
	for (const prefix of ['zfsm-schedules', 'zfsm-copies']) {
		const part = zfsmScheduleDialogDatasets(root, prefix);
		show('#'+prefix+'-datasets-row', zfsmRepeats(root.querySelector('#'+prefix+'-every').value));
		show('#'+prefix+'-datasets-below', part === 'below');
		show('#'+prefix+'-datasets-self', part === 'self');
		if (root.querySelector('#'+prefix+'-filled')) show('#'+prefix+'-filled', root.querySelector('#'+prefix+'-copied').value === '');
	}
	zfsmScheduleDialogFromSync(root, others);
	const server = root.querySelector('#zfsm-copies-server');
	const here = zfsmServerHere(server);
	const host = !here && hosts.includes(server.value);
	const copies = zfsmRepeatSync(root, 'zfsm-copies', here || host);
	const repeats = zfsmRepeats(copies);
	show('#zfsm-copies-none', copies === 'none');
	show('#zfsm-copies-default', copies === 'default');
	show('#zfsm-copies-under-row', repeats);
	show('#zfsm-schedules-commands-row', zfsmRepeats(every) || (repeats && zfsmRepeatSends(root, 'zfsm-copies') !== 'newest'));
	show('#zfsm-schedules-convert-row', zfsmRepeats(every) || repeats);
	show('#zfsm-schedules-convert-more', root.querySelector('#zfsm-schedules-convert').checked);
	// Here and on a ZFS host, Copy Under is a dataset there by its full name.
	show('#zfsm-copies-under-here', here || host);
	show('#zfsm-copies-under-there', !here && !host);
	const row = root.querySelector('#zfsm-copies-server-row');
	if (row) row.style.display = repeats ? '' : 'none';
	return every;
}

// Datasets' choice for the repeat of a part, as the scheduledataset route reads it; '' for this dataset and those below, and with no repeat.
function zfsmScheduleDialogDatasets(root, prefix) {
	return zfsmRepeats(root.querySelector('#'+prefix+'-every').value) ? root.querySelector('#'+prefix+'-datasets').value : '';
}

// Whether Convert New Folders is ticked, and shown, as a repeat's.
function zfsmScheduleDialogConverts(root) {
	return root.querySelector('#zfsm-schedules-convert').checked && root.querySelector('#zfsm-schedules-convert-row').style.display !== 'none';
}

// What the dialog holds, as the scheduledataset route reads it: Snapshots' rows, note and commands, Replication's as copy_*, sends, under and server, each part's
// Datasets, and Convert New Folders with what goes with it only when ticked (zfsmPostYes).
function zfsmScheduleDialogChoices(root) {
	const copies = zfsmRepeatChoices(root, 'zfsm-copies');
	const server = root.querySelector('#zfsm-copies-server');
	return Object.assign(zfsmRepeatChoices(root, 'zfsm-schedules'), {note: root.querySelector('#zfsm-schedules-note').value,
		before: root.querySelector('#zfsm-schedules-before').value, after: root.querySelector('#zfsm-schedules-after').value, copy_every: copies.every, copy_time: copies.time, copy_days: copies.days, copy_keep: copies.keep,
		datasets: zfsmScheduleDialogDatasets(root, 'zfsm-schedules'), copy_datasets: zfsmScheduleDialogDatasets(root, 'zfsm-copies'), copy_keeps: copies.copy_keeps, under: root.querySelector('#zfsm-copies-under').value, server: server ? server.value : ''},
		copies.sends ? {sends: copies.sends} : {}, zfsmScheduleDialogConverts(root) ? {convert: '1', convert_out: root.querySelector('#zfsm-schedules-convert-out').value, convert_vms: root.querySelector('#zfsm-schedules-convert-vms').checked ? '1' : ''} : {});
}

// Whether Save first shows what Convert New Folders does (zfsmScheduleConvertAsks in include/ZFSMScheduleConvert.php): a new tick, there or on Shut Down VMs, or
// a name saved under Leave Out Folders that choices no longer have.
function zfsmScheduleConvertAsks(choices, preview) {
	const names = text => text.split(',').map(name => name.trim()).filter(Boolean);
	return Boolean(choices.convert) && (!preview.convert || (Boolean(choices.convert_vms) && !preview.convert_vms) || names(preview.convert_out).some(name => !names(choices.convert_out).includes(name)));
}

// What Schedules' fields hold, shown or not: each by its id, a day's box, which has none, by its class and value; not Swal2's own fields. zfsmScheduleDialogCarry puts them back.
function zfsmScheduleDialogTyped(root) {
	return Array.from(root.querySelectorAll('input[id^="zfsm-"], select[id^="zfsm-"], input[type="checkbox"][class^="zfsm-"]'), field => field.type !== 'checkbox'
		? ['#'+field.id, 'value', field.value] : [field.id ? '#'+field.id : '.'+field.className+'[value="'+field.value+'"]', 'checked', field.checked]);
}

// Puts typed (zfsmScheduleDialogTyped) back into Schedules opened again from a fresh read, after a dialog of its own or a Save refused, and unfolds
// the commands when one is set.
function zfsmScheduleDialogCarry(root, typed) {
	for (const [selector, key, value] of typed) {
		const field = root.querySelector(selector);
		if (field) field[key] = value;
	}
	if (['before', 'after'].some(id => root.querySelector('#zfsm-schedules-'+id).value !== '')) root.querySelector('#zfsm-schedules-commands-row').open = true;
}

// Save's review of Convert New Folders ticked anew, from zfsmScheduleConvertReview in include/ZFSMScheduleConvert.php: what its first run converts, the
// containers it stops, the VMs it shuts down and that risk, what it leaves alone and why, and what a first clone turns on.
function zfsmScheduleConvertHtml(zdataset, review) {
	const say = text => '<p style="margin:.5em 0">'+zfsmEscape(text)+'</p>';
	const listed = (heading, items) => items.length ? say(heading)+zfsmImpactList(items) : '';
	return '<div style="text-align:left">'+(review.folders.length ? '' : say('No folder in '+zdataset+' can be converted now.'))
		+listed('The next run converts these folders in '+zdataset+' to datasets, before its snapshots or copies:', review.folders)
		+listed('It stops these containers meanwhile, and starts them again after:', review.stop)
		+(zfsmScheduleConvertVms(review) ? zfsmVmRiskHtml(review.vms.length ? 'It shuts down these VMs meanwhile: '+review.vms.join(', ') : 'It shuts down the VMs that use one of its folders; there is none to shut down now', review.vm_seconds, zfsmStopsThen('again', 'the convert').vm+' This is also so for VMs added later.') : '')
		+listed('It leaves these alone:', Object.entries(review.left).map(([name, why]) => name+': '+why))
		+say('Each later run does the same with every new folder.'+(review.clones ? '' : ' The files are copied, not cloned, so the pool needs free space for a second copy of each folder.'))
		+zfsmConvertTurnsOnHtml(review.turns_on)+'</div>';
}

// Whether review is of Shut Down VMs too, whose risk has to be accepted before Save.
function zfsmScheduleConvertVms(review) {
	return Boolean(review.vm_seconds);
}

// The Folder Copy dialog: own (one of preview.folders.own) to edit, else a new mirror every day at 00:00; Server, of hosts (their names; why: when
// they can't be read), Folder, Copy, then Repeat's rows and Versions to keep (zfsmFolderCopySync).
function zfsmFolderCopyHtml(own, hosts = [], why = '') {
	const copy = own ? own.copy : 'mirror';
	const kinds = [['mirror', 'Mirror'], ['versions', 'Dated versions']].map(([value, text]) => '<option value="'+value+'"'+(value === copy ? ' selected' : '')+'>'+text+'</option>').join('');
	const server = zfsmServerField('zfsm-folder-server', hosts, own ? own.server : '', why);
	return '<div style="text-align:left">'+(server ? '<p style="margin:.5em 0">'+server+'</p>' : '')+'<p style="margin:.5em 0"><label style="display:block">Folder:<input id="zfsm-folder-dest" type="text" maxlength="4095" style="width:100%" placeholder="/mnt/disk1/backup" value="'
		+zfsmEscape(own ? own.folder : '')+'" aria-describedby="zfsm-folder-dest-hint"></label>'
		+'<span id="zfsm-folder-dest-hint">'+zfsmHint('zfsm-folder-dest-here', 'A folder already there under /mnt, on a disk or pool: tank/data goes into &lt;folder&gt;/tank_data.', 'folder-copies')
		+zfsmHint('zfsm-folder-dest-there', 'A folder already on that host, by its full path. Give each server that copies there its own.', 'folder-copies-to-a-host')+'</span></p>'
		+'<p style="margin:.5em 0"><label style="display:block">Copy:<select id="zfsm-folder-copy" style="width:100%" aria-describedby="zfsm-folder-copy-hint">'+kinds+'</select></label>'
		+zfsmHint('zfsm-folder-copy-hint', 'Mirror: matches the dataset, but dated versions and anything mounted stay where it has none. Dated versions: each run adds a folder named by server date and time, sharing unchanged files with the last.', 'folder-copies')+'</p>'
		+zfsmRepeatHtml('zfsm-folder', 'Repeat:', zfsmRepeatChoicesThatRun(), own || {every: 'days'})
		+'<p id="zfsm-folder-keep-row" style="margin:.5em 0;display:none"><label style="display:block">Versions to keep:<input id="zfsm-folder-keep" type="text" maxlength="40" style="width:100%" placeholder="all" value="'
		+zfsmEscape(own ? own.keep : '')+'" aria-describedby="zfsm-folder-keep-hint"></label>'
		+zfsmHint('zfsm-folder-keep-hint', 'As Snapshots to keep, counted by the date in each version\'s name. Empty keeps all. The newest always stays.', 'dated-versions')+'</p></div>';
}

// Shows the Folder Copy dialog's rows that fit Repeat (zfsmRepeatSync), Folder's hint for the server picked, and Versions to keep only for Dated versions.
function zfsmFolderCopySync(root) {
	const there = zfsmFolderCopyServer(root) !== '';
	root.querySelector('#zfsm-folder-dest-here').style.display = there ? 'none' : 'block';
	root.querySelector('#zfsm-folder-dest-there').style.display = there ? 'block' : 'none';
	zfsmRepeatSync(root, 'zfsm-folder');
	root.querySelector('#zfsm-folder-keep-row').style.display = root.querySelector('#zfsm-folder-copy').value === 'versions' ? '' : 'none';
}

// The host picked in the Folder Copy dialog, '' for this server; it has no Server select when there is no host to pick.
function zfsmFolderCopyServer(root) {
	const server = root.querySelector('#zfsm-folder-server');
	return server ? server.value : '';
}

// What the Folder Copy dialog holds, as the schedulefolder route reads it: Server, Folder as typed, Copy, Repeat's rows and, for Dated versions, Versions to keep.
function zfsmFolderCopyChoices(root) {
	const repeat = zfsmRepeatChoices(root, 'zfsm-folder');
	const copy = root.querySelector('#zfsm-folder-copy').value;
	return {server: zfsmFolderCopyServer(root), folder: root.querySelector('#zfsm-folder-dest').value, copy: copy, every: repeat.every, time: repeat.time, days: repeat.days, keep: copy === 'versions' ? repeat.keep : ''};
}
