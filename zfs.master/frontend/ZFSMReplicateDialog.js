// The Replicate dialog: its form, its Repeat rows, what Copy goes to holds, and its plan.

// The Replicate dialog, from zfsmReplicatePreview in include/ZFSMReplicaPlan.php; zfsmReplicatePlanHtml fills its plan as the choices change.
function zfsmReplicateHtml(options, zdataset) {
	const esc = zfsmEscape;
	// The control inside its label names it for screen readers.
	const row = (label, field) => '<p style="margin:.5em 0"><label style="display:block">'+label+field+'</label></p>';
	const snapshots = (options.snapshots || []).map(name => '<option value="'+esc(name)+'">'+esc(name)+'</option>').join('');
	const say = text => '<p style="margin:.5em 0">'+text+'</p>';
	let html = (options.warning ? zfsmWarningHtml(options.warning, 'zfsm-replicate-warning') : '')
		+say('Only this dataset is copied, not any below it.'+(options.warning ? '' : ' To copy those too, use Replication in Schedules.'))
		+row('Snapshot:', '<select id="zfsm-replicate-snapshot" style="width:100%">'+snapshots+'<option value="">Take one now</option></select>');
	const servers = options.servers || [];
	const last = options.last_destination || null;
	// The last copy's server, while this one still trusts it.
	const server = last && servers.includes(last.server) ? last.server : '';
	if (servers.length) html += row('Server:', zfsmServerSelect('zfsm-replicate-server', servers, server, options.servers_error ? 'zfsm-replicate-server-error' : ''));
	if (options.servers_error) html += '<p id="zfsm-replicate-server-error" style="color:#e22828;margin:.5em 0">'+esc(options.servers_error)+'</p>';
	html += row('Copy goes to:', '<input id="zfsm-replicate-dest" type="text" style="width:100%" placeholder="'+zfsmReplicatePlaceholder(server, options.hosts)+'" value="'+esc(zfsmReplicateName(last, server, zdataset, options.hosts))+'">');
	// Only an encrypted dataset's copy can go either way (zfsmReplicaPlanCrypt).
	if (options.encrypted) html += '<p style="margin:.5em 0"><label style="display:block">Send:<select id="zfsm-replicate-send" aria-describedby="zfsm-replicate-send-hint" style="width:100%">'
		+'<option value="">Raw: the copy stays encrypted with this dataset\'s key</option><option value="1">Decrypted: the copy is plain, or takes the key of the dataset it goes into</option></select></label>'
		+zfsmHint('zfsm-replicate-send-hint', 'Decrypted needs this dataset\'s key loaded.', 'encrypted-datasets')+'</p>';
	html += zfsmRepeatHtml('zfsm-replicate', 'Repeat:', [['', 'Once'], ...zfsmRepeatChoicesThatRun()]) + zfsmKeepRowsHtml('zfsm-replicate', '', '', true);
	html += '<p id="zfsm-replicate-remake-row" style="margin:.5em 0;display:none">'+zfsmCheckbox('zfsm-replicate-remake', 'If the copy is gone, make it again (may send everything)')+'</p>';
	html += '<p id="zfsm-replicate-replace-row" style="margin:.5em 0'+(zfsmReplicateWhole(server, options.hosts) ? '' : ';display:none')+'">'+zfsmCheckbox('zfsm-replicate-replace', 'Replace a copy that no longer matches (it is renamed, not destroyed)')+'</p>';
	html += '<div id="zfsm-replicate-plan" aria-live="polite"></div>';
	return '<div style="text-align:left">'+html+'<p class="zfsm-replicate-now" style="margin:.5em 0">It runs in the background: the row shows how far it got, and a notification says when it finishes.</p>'
		+'<p id="zfsm-replicate-repeat-help" style="margin:.5em 0;display:none"><span class="zfsm-replicate-now">A repeat runs now, then as Repeat says.</span> Settings lists each repeat. A ZFS Master NG server\'s Keep Replicas decides what its copy keeps. '+zfsmGuideLink('replicate-repeats')+'</p></div>';
}

// Repeat's rows, Copy Keeps and Replace a copy only for This server and a ZFS host (hosts), and its help and If the copy is gone for any
// repeat. A repeat picks its own snapshot, so Snapshot shows Take one now, and hides when Sends takes none.
function zfsmReplicateRepeatSync(root, hosts = []) {
	const server = root.querySelector('#zfsm-replicate-server');
	const here = zfsmServerHere(server);
	const whole = here || zfsmReplicateWhole(server.value, hosts);
	const every = zfsmRepeatSync(root, 'zfsm-replicate', whole);
	root.querySelector('#zfsm-replicate-replace-row').style.display = whole ? '' : 'none';
	root.querySelector('#zfsm-replicate-repeat-help').style.display = every !== '' ? '' : 'none';
	root.querySelector('#zfsm-replicate-remake-row').style.display = every !== '' ? '' : 'none';
	const snapshot = root.querySelector('#zfsm-replicate-snapshot');
	if (every !== '') snapshot.value = '';
	snapshot.disabled = every !== '';
	snapshot.closest('p').style.display = zfsmRepeatSends(root, 'zfsm-replicate') === 'newest' ? 'none' : '';
	return every;
}

// If the copy is gone, sent only ticked on a repeat (zfsmPostYes).
function zfsmReplicateRemake(root) {
	return root.querySelector('#zfsm-replicate-remake').checked && root.querySelector('#zfsm-replicate-remake-row').style.display !== 'none' ? {remake: '1'} : {};
}

// Replace a copy, sent only ticked for This server or a ZFS host (zfsmPostYes).
function zfsmReplicateReplace(root) {
	return root.querySelector('#zfsm-replicate-replace').checked && root.querySelector('#zfsm-replicate-replace-row').style.display !== 'none' ? {replace: '1'} : {};
}

// What Copy goes to holds for a server: the last copy's dataset here or on a ZFS host (hosts: their names), or its name inside the
// area on a trusted server, where a new copy is named for the dataset's last part.
function zfsmReplicateName(last, server, zdataset, hosts = []) {
	const whole = zfsmReplicateWhole(server, hosts);
	const dest = last && last.server === server ? last.dest : (whole ? '' : String(zdataset || ''));
	return whole ? dest : dest.slice(dest.lastIndexOf('/') + 1);
}

// What Copy goes to offers of this server's datasets: each with zdataset's last part added, but none in zdataset, and not it or one above it.
function zfsmReplicateOffered(names, zdataset) {
	const last = zdataset.slice(zdataset.lastIndexOf('/') + 1);
	return names.filter(name => !(name+'/').startsWith(zdataset+'/')).map(name => name+'/'+last).filter(name => !(zdataset+'/').startsWith(name+'/'));
}

// Whether Copy goes to takes a whole dataset name: here and on a ZFS host; a trusted server takes one name inside its area.
function zfsmReplicateWhole(server, hosts = []) {
	return server === '' || hosts.includes(server);
}

function zfsmReplicatePlaceholder(server, hosts = []) {
	return zfsmReplicateWhole(server, hosts) ? 'pool/dataset' : 'name';
}

// Puts plan in the dialog, with what a run now does unless the copy has it already (held).
function zfsmReplicatePlanShow(root, plan) {
	root.querySelector('#zfsm-replicate-plan').innerHTML = zfsmReplicatePlanHtml(plan);
	root.querySelectorAll('.zfsm-replicate-now').forEach(line => { line.style.display = plan.held ? 'none' : ''; });
}

// Whether Sends' older snapshots go first (zfsmReplicaPlanNext): the plan and its size are then of the first of them.
function zfsmReplicateOlder(plan) {
	return plan.mode !== 'resume' && plan.own !== undefined && plan.own !== plan.snapshot;
}

// What Sends adds to the plan: the older snapshots that go first, and those that can't go.
function zfsmReplicateOlderHtml(plan) {
	const say = text => '<p style="margin:.5em 0">'+text+'</p>';
	return (zfsmReplicateOlder(plan) ? say('Every snapshot'+(plan.base ? ' since then' : '')+' that the copy is to keep goes before the new one, oldest to newest.') : '')
		+(plan.twins && plan.twins.length ? say('Left out, as the copy has another snapshot of that name: '+zfsmEscape(plan.twins.join(', '))+'.') : '');
}

function zfsmReplicatePlanHtml(plan) {
	const esc = zfsmEscape;
	const say = text => '<p style="margin:.5em 0">'+text+'</p>';
	// One the wiki says what to do about (zfsmReplicaRefusal) is amber; the rest stay red.
	if (plan.refusal) return zfsmWarningHtml(plan.refusal, 'zfsm-replicate-refusal');
	// A repeat of the newest whose copy has it (held) can start all the same.
	if (plan.error && !plan.held) return '<p style="color:#e22828;margin:.5em 0">'+esc(plan.error)+'</p>';
	// A trusted server's area, from its hello: the copy is one name inside it.
	const area = plan.area ? say('On '+esc(plan.server)+', copies go inside '+esc(plan.area)+'.') : '';
	if (plan.held) return area+say(esc(plan.error)+', so nothing is sent now.');
	if (plan.can_proceed !== true) return area;
	const size = zfsmReplicateOlder(plan) || plan.size === null || plan.size === undefined ? '' : ', about '+zfsmSize(plan.size);
	let html = say(plan.replace ? (plan.newer ? esc(plan.newer) : 'The copy there no longer matches this dataset')+'. It is renamed to '+esc(plan.replace)+' (named for the time the run starts), and everything is sent again'+size+'.'
		: plan.mode === 'resume' ? 'Carries on from where the last run to this copy stopped'+size+'.'
		: plan.mode === 'incremental' ? 'Sends only the changes since '+esc(plan.since)+size+'.'
		: plan.mode === 'clone' ? 'Sends only the changes since '+esc(plan.base)+', which this dataset was made from'+size+'. The copy is a clone of '+esc(plan.origin)+(plan.server ? ' on '+esc(plan.server) : '')+', which can\'t be removed while this copy is there.'
		: 'The first replication sends everything'+size+'.');
	html += zfsmReplicateOlderHtml(plan);
	// Make Permanent's mark (zfsmReplicaPlanRoll): the copy goes back first.
	if (plan.rollback) html = say('First it rolls the copy back to '+esc(plan.rollback.to)+', destroying '+esc(plan.rollback.gone)+' there, which this dataset does not have.')+html;
	// How an encrypted dataset goes: as picked, as the copy was made, or as the stopped run went (zfsmReplicaPlanCrypt).
	const way = plan.raw ? 'raw' : 'decrypted';
	const how = {choice: plan.raw ? 'Sent raw: the copy stays locked with this dataset\'s key.' : '', copy: 'Sent '+way+', as this copy was made; to change that, replicate to a new name.',
		token: 'Sent '+way+', as the run that stopped was.', old: esc(plan.server)+' runs an older ZFS Master NG, so this copy goes as Send says: keep Raw for a copy this plugin made, or update the plugin there.'}[plan.how];
	if (how) html += say(how);
	if (plan.holder) html += say('It replaces the empty dataset there, made to hold the copies below it, which stay.');
	html = area+html;
	// An incremental or resumed receive into a copy here that has a /dev/zvol device removes it (volmode=none, zfsmReplicateReceiveArgs);
	// one on another server never had one (zfsmReplicaAreaProps).
	return html+say(plan.type === 'volume' ? 'The copy is read-only and has no /dev/zvol device'+(!['full', 'clone'].includes(plan.mode) && !plan.server ? ' (one it has now is removed)' : '')+', so nothing changes it between replications.'
		: 'The copy is unmounted and read-only, so nothing changes it between replications.');
}
