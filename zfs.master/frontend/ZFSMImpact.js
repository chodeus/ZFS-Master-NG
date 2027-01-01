// Everything a dialog shows from ZFS is escaped: dataset, snapshot and folder names are user-controlled.
function zfsmEscape(value) {
	return String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[char]));
}

// A checkbox in a dialog's own HTML, marked up as the library's so zfsm-dialogs.css sets both out alike; text is HTML.
function zfsmCheckbox(id, text, checked = false) {
	return '<label class="swal2-checkbox"><input type="checkbox" id="'+id+'"'+(checked ? ' checked' : '')+'><span class="swal2-label">'+text+'</span></label>';
}

// A review's list of names, the first 50 shown unless most says otherwise; total counts any that items leaves out.
function zfsmImpactList(items, most = 50, total = items.length) {
	const names = items.slice(0, most);
	const shown = names.map(item => '<li style="overflow-wrap:anywhere">'+zfsmEscape(item)+'</li>').join('');
	const more = total > names.length ? '<li>…and '+(total - names.length)+' more</li>' : '';
	return '<ul style="text-align:left;max-height:12em;overflow:auto;margin:.5em 0;padding-left:1.5em">'+shown+more+'</ul>';
}

// The review shown before a destroy or rollback. Names are user-controlled, so everything is escaped here.
function zfsmImpactHtml(preview, heading) {
	const esc = zfsmEscape;
	const warn = text => '<p style="color:#e22828;margin:.5em 0">'+text+'</p>';
	if (preview.error) return warn(esc(preview.error));
	let html = preview.boot_pool ? warn('This is on '+esc(preview.boot_pool)+', the pool Unraid boots from. A mistake here can stop the server from starting.') : '';
	html += heading ? '<p style="margin:.5em 0">'+esc(heading)+'</p>' : '';
	const items = preview.objects || preview.newer || [];
	if (items.length) html += zfsmImpactList(items);
	if (preview.automatic > 0) html += warn(esc(preview.automatic)+' of these '+(preview.automatic === 1 ? 'was' : 'were')+' made by Sanoid or Syncoid. Replication may need them.');
	const bases = preview.copy_bases || [];
	if (bases.length === 1) html += warn(esc(bases[0])+' is the newest snapshot of a Read Only dataset. If the dataset is a copy, the next copy into it builds on this snapshot and usually fails without it.');
	if (bases.length > 1) html += warn('These are the newest snapshots of Read Only datasets. If a dataset is a copy, the next copy into it builds on its newest snapshot and usually fails without it.')+zfsmImpactList(bases);
	if (preview.users) html += warn('In use now: '+esc(preview.users)+'. ZFS can refuse to destroy it while it is in use, so stop what uses it first.');
	if (preview.clones && preview.clones.length) html += warn('These clones depend on it. Promote or remove them first:')+zfsmImpactList(preview.clones);
	if (preview.held && preview.held.length) html += warn('These snapshots have a hold. Release them first:')+zfsmImpactList(preview.held);
	return html;
}

// A request that fails, an answer that can't be read and one with failed each end in show({unread, error}); an answer's own error goes to show as it is.
// A read-only caller passes '' for after: "Nothing was changed" would read as its answer.
function zfsmFetchReview(url, data, show, after = ' Nothing was changed.') {
	const failed = reason => show({unread: true, error: after === '' || /[.!?]$/.test(reason) ? reason+after : reason+'.'+after});
	$.post(url, data, function(answer) {
		let preview;
		try {
			preview = typeof answer === 'string' ? JSON.parse(answer) : answer;
		} catch (error) {
			return failed('The answer could not be read.');
		}
		if (!preview || preview.failed) return failed(Object.values((preview || {}).failed || {}).join(' ') || 'The answer could not be read.');
		show(preview);
	}).fail(() => failed('The request failed.'));
}

// A running rewrite on its row (zfsmRewriteProgress): how many files, where they could not all be counted first.
function zfsmRewriteRow(run) {
	if (run.settling) return 'Rewriting files… '+Number(run.files)+' done, waiting for the pool to write them';
	if (!run.total) return 'Rewriting files… '+Number(run.files)+' done';
	const minutes = Math.round(run.left / 60);
	const time = minutes < 60 ? minutes+' min' : Math.floor(minutes / 60)+' h '+(minutes % 60)+' min';
	const left = run.left === null ? '' : minutes < 1 ? ', less than a minute left' : ', about '+time+' left';
	return 'Rewriting… '+zfsmSize(run.bytes)+' of '+zfsmSize(run.total)+' ('+Number(run.percent)+'%)'+left;
}

// How the row's last rewrite went (zfsmRewriteLast), with the files and folders it could not do.
function zfsmRewriteLastHtml(last) {
	if (!last) return '';
	const how = {stopped: 'stopped after ', failed: 'failed after '}[last.ended] || '';
	let said = 'Last rewrite, '+last.at_text+': '+how+last.files+(last.files === 1 ? ' file' : ' files')+' rewritten'+(last.failed > 0 ? ', '+last.failed+(last.failed === 1 ? ' file or folder not' : ' files or folders not') : '')+(last.why ? ': '+last.why : '')+'.';
	if (last.free) said += ' Free space: '+zfsmSize(last.free[0])+' before, '+zfsmSize(last.free[1])+' after.';
	const missed = last.failed > 0 ? zfsmImpactList(last.list.map(([path, why]) => path+': '+why), last.list.length, last.failed) : '';
	return '<p style="margin:.5em 0">'+zfsmEscape(said)+'</p>'+missed;
}

// The review shown before a rewrite, from zfsmRewritePreview in include/ZFSMRewrite.php.
function zfsmRewriteHtml(preview) {
	const say = text => '<p style="margin:.5em 0">'+text+'</p>';
	const warn = (text, id) => '<p'+(id ? ' id="'+id+'"' : '')+' style="color:#e22828;margin:.5em 0">'+text+'</p>';
	if (preview.error) return warn(zfsmEscape(preview.error))+zfsmRewriteLastHtml(preview.last);
	const held = preview.snapshot_space === null || preview.snapshot_space === undefined ? 'an amount that could not be read' : zfsmSize(preview.snapshot_space);
	let html = zfsmRewriteLastHtml(preview.last)+say('This writes every file in '+(preview.folder ? 'this folder' : 'the dataset')+' again, in place, so a changed compression, checksum, dedup or copies setting applies to the data already there. A changed record size is not applied.'+(preview.folder ? ' Datasets inside the folder are left out.' : ' Any datasets below it are left out.'));
	html += warn('Snapshots and clones keep the old blocks, so the pool can use up to the size of these files again until those snapshots are deleted. The dataset\'s snapshots hold '+held+' now.');
	// -P is the user's choice: its first use turns the pool's feature on for good (zfsmRewriteFeature).
	if (preview.physical_feature) {
		html += say(zfsmCheckbox('zfsm-rewrite-physical', 'Keep blocks\' birth times (-P), so the next incremental send stays small', preview.physical_feature === 'active'));
		if (preview.physical_feature === 'enabled') html += warn('This turns the pool\'s physical_rewrite feature on for good: Unraid before 7.3 (OpenZFS before 2.4) could then import this pool read-only only.', 'zfsm-rewrite-activate');
	}
	html += warn('Without kept birth times, the next incremental send of the dataset carries all of '+(preview.folder ? 'this folder\'s' : 'its')+' data again.', 'zfsm-rewrite-resend');
	return html+say('It runs in the background. Its row shows how far it is, and a notification says when it finishes.');
}

// Shows the warning that fits the box: the feature turned on for good when ticked, a full next send when not.
function zfsmRewriteSync(root) {
	const box = root.querySelector('#zfsm-rewrite-physical');
	const keep = !!(box && box.checked);
	const activate = root.querySelector('#zfsm-rewrite-activate');
	if (activate) activate.style.display = keep ? '' : 'none';
	const resend = root.querySelector('#zfsm-rewrite-resend');
	if (resend) resend.style.display = keep ? 'none' : '';
	return keep;
}

function zfsmImpactSummary(preview, verb) {
	if (!preview.objects || !preview.objects.length) return '';
	const frees = preview.reclaim === null || preview.reclaim === undefined ? '' : ' and frees about '+zfsmSize(preview.reclaim);
	return 'This permanently '+verb+' '+preview.objects.length+' item(s)'+frees+':';
}

// What a pool's first clone turns on, unraid (zfsmCloneTurnsOn) the first that still imports the pool read-write after; '' for none.
function zfsmConvertTurnsOnHtml(unraid) {
	return !unraid ? '' : '<p id="zfsm-convert-turns-on">This pool hasn\'t cloned files before, so this can turn on its block cloning. While cloned blocks remain, for example while a snapshot holds the original files, Unraid before '+zfsmEscape(unraid)+' can import this pool read-only only. Copying files within the pool, such as with cp, does the same.</p>';
}

// The Convert dialog: what happens to the folder, whether the files are cloned, and what a first clone turns on (zfsmConvertPreview).
function zfsmConvertHtml(preview) {
	var html = 'The files are copied into a new dataset, and every one is checked. <b>Until then the folder stays as it is, so no data is lost.</b> Then the dataset takes its place, and the folder is deleted. Let nothing use this folder until it is done, over the network too. ';
	const why = {'encrypted': 'the dataset will be encrypted', 'switched off': 'block cloning is switched off on this server (zfs_bclone_enabled)'};
	html += preview.clones
		? 'The files are cloned, which usually needs almost no extra space; a file that can\'t be cloned is copied, and needs free space for its copy.'
		: 'The files are copied, not cloned, because '+(why[preview.blocker] || 'this pool has no block cloning')+', so the pool needs free space for a second copy while this runs.';
	html += zfsmConvertTurnsOnHtml(preview.turns_on);
	return html+zfsmStopsHtml(preview, 'folder', 'the convert', 'again');
}

// What comes of what stops for action, for a VM and as the end of a dialog's tick, many: for more than one. then: it starts 'again', only if its files are
// 'kept', or stays 'off'.
function zfsmStopsThen(then, action, many) {
	const them = many ? 'them' : 'it', starts = 'It starts again after '+action;
	if (then === 'off') return {vm: 'It stays off until you start it after Unlock.', tick: ', and leave '+them+' off. I start '+them+' again after Unlock'};
	if (then === 'again') return {vm: starts+'.', tick: ', then start '+them+' again'};
	return {vm: starts+', if its files are still there.', tick: ', then start '+(many ? 'again those whose files are still there' : 'it again if its files are still there')};
}

// What has to stop for action, as it uses what (zfsmStopsOffer); '' for nothing. then: zfsmStopsThen's.
function zfsmStopsHtml(preview, what, action, then = 'kept') {
	const stop = Object.values(preview.stop || {}), vms = Object.values(preview.vms || {});
	const html = stop.length ? '<p id="zfsm-stops">The '+what+' is in use, so '+(stop.length > 1 ? 'these containers have' : 'this container has')+' to stop: <b>'+zfsmEscape(stop.join(', '))+'</b></p>' : '';
	return vms.length ? html+zfsmVmRiskHtml((vms.length > 1 ? 'These VMs use the ' : 'This VM uses the ')+what+': '+vms.join(', '), preview.vm_seconds, zfsmStopsThen(then, action).vm) : html;
}

// What a shut down does to a VM, and what that can cost: forced off after seconds. then: what comes of it after.
function zfsmVmRiskHtml(heading, seconds, then) {
	return zfsmAmberHtml('zfsm-stops-vms', heading, '<br>A VM is asked to shut down. One that still runs after '+Number(seconds)+' seconds is forced off, as if its power was cut: it loses what it has not saved, and its disk can be damaged. '+then);
}

// A dialog's tick when something has to stop for action, which is stopped only once that is ticked. then: zfsmStopsThen's.
function zfsmStopsOptions(preview, action, then = 'kept') {
	const vms = Object.keys(preview.vms || {}).length, all = vms+Object.keys(preview.stop || {}).length;
	if (!all) return {};
	return zfsmTickFirst((vms ? 'I accept this risk. ' : '')+'Stop '+(all > 1 ? 'them' : 'it')+' for '+action+zfsmStopsThen(then, action, all > 1).tick);
}

// What a run sends as stop: the IDs of what its review (zfsmStopsOffer) said it stops.
function zfsmStopsSent(review) {
	return Object.keys({...review.stop, ...review.vms}).join(',');
}

// Shown from a popup, which has no row that says it, while what a run stops (zfsmStopsSent) stops: its result takes this one's place.
function zfsmStopsWait(title, stop) {
	if (stop) Swal2.fire({title, html: 'What uses the dataset stops first. This can take a few minutes, and a notification says when it is done.', showConfirmButton: false, allowOutsideClick: false, allowEscapeKey: false, didOpen: () => Swal2.showLoading()});
}

// What the Rollback dialog has for who uses the dataset (zfsmRollbackReview): its HTML, its tick, and what Rollback sends for that.
function zfsmRollbackUse(preview) {
	const stop = zfsmStopsSent(preview);
	if (stop) return {html: zfsmStopsHtml(preview, 'dataset', 'the rollback'), options: zfsmStopsOptions(preview, 'the rollback'), send: {stop}};
	if (!preview.used) return {html: '', options: {}, send: {}};
	const risk = '<br>A rollback puts back older content while a program uses it, and the program does not notice. What it writes after that can be lost or mixed with the older content. That damages a database, or the disk in a volume. Stop what uses the dataset first.';
	// What starts with a bracket is what could not be looked at.
	return {html: zfsmAmberHtml('zfsm-rollback-used', (preview.used[0] === '(' ? 'Could not check all that may use it: ' : 'In use now: ')+preview.used, risk), options: zfsmTickFirst('I accept this risk. Roll back while it is in use'), send: {in_use: 1}};
}

// For a Swal2 dialog whose button stays greyed out until the tick text is set.
function zfsmTickFirst(text, tick_in = '.swal2-checkbox input') {
	return {input: 'checkbox', inputPlaceholder: text, didOpen: popup => {
		const tick = popup.querySelector(tick_in), button = popup.querySelector('.swal2-confirm');
		const sync = () => { button.disabled = !tick.checked; };
		tick.addEventListener('change', sync);
		sync();
	}};
}

// An amber box, as only errors are red: its bold first line, then rest (HTML, escaped by the caller).
function zfsmAmberHtml(id, heading, rest) {
	return '<div id="'+id+'" style="border-left:4px solid #f0a30a;padding:.2em .6em;margin:.5em 0"><b><i class="fa fa-exclamation-triangle" style="color:#f0a30a" aria-hidden="true"></i> '
		+zfsmEscape(heading)+'</b>'+rest+'</div>';
}

// The review of a Switch (zfsmSwitchReview) or, with back, of a Switch Back (zfsmSwitchBackReview).
function zfsmSwitchHtml(review, back) {
	const say = text => '<p style="margin:.5em 0">'+zfsmEscape(text)+'</p>';
	if (review.error) return '<p style="color:#e22828;margin:.5em 0">'+zfsmEscape(review.error)+'</p>';
	const listed = (heading, items) => items.length ? say(heading)+zfsmImpactList(items) : '';
	const below = (review.switched || []).filter(name => name !== review.dataset);
	// Switch's review gives each one moved across with why; Switch Back's, the names alone.
	const across = back ? review.across || [] : Object.entries(review.across || {}).map(([name, why]) => name+' ('+why+')');
	let html = back
		? say(review.dataset+' gets back what it held before the switch to '+review.snapshot+'. What it holds now is kept as the snapshot preview '+review.preview+'. Keep as Dataset or Discard Preview on the Main tab.')
		: say(review.dataset+' goes back to this snapshot. What it holds now is kept in '+review.aside+', outside your shares. Switch Back on the Main tab returns it; Make Permanent there destroys it.');
	html += listed(back ? 'These switch back too:' : 'These go back to the snapshot too:', below);
	html += listed(back ? 'These move back unchanged:' : 'These move across unchanged:', across);
	html += listed('These use its key. They are unmounted and mounted again:', review.sharing || []);
	return back ? html : html+say('Scheduled ZFS copies of each dataset switched wait until you switch back or make it permanent.');
}

// The review of a Make Permanent (zfsmSwitchPermanentReview): what it destroys, then the copies a run may roll back and those rolled back by hand.
function zfsmSwitchPermanentHtml(review) {
	const say = (text, link = '') => '<p style="margin:.5em 0">'+zfsmEscape(text)+link+'</p>';
	if (review.error) return '<p style="color:#e22828;margin:.5em 0">'+zfsmEscape(review.error)+'</p>';
	const listed = (heading, items, link) => items.length ? say(heading, link)+zfsmImpactList(items) : '';
	const objects = (review.datasets || []).concat(review.snapshots || []);
	return say(review.dataset+' stays as it is, switched to '+review.snapshot+'. What it held before the switch, kept in '+review.aside+', is destroyed.')
		+listed(zfsmImpactSummary({objects, reclaim: review.reclaim}, 'destroys'), objects)
		+listed('These ZFS copies got snapshots taken after '+review.snapshot+'. The next run of each may roll it back first, destroying those there:', review.copies || [])
		+listed('These are on a server with ZFS Master NG, which rolls back nothing it is sent. Their runs stop until you roll each back there.', review.by_hand || [],
			' '+zfsmGuideLink('roll-a-copy-back-on-its-server', 'Warnings'));
}

// A passphrase box that takes any passphrase ZFS does: 512 bytes at most (libzfs_crypto.c MAX_PASSPHRASE_LEN), spaces at its ends kept, as Create
// Dataset sends them.
function zfsmPassphraseOptions(placeholder) {
	return {input: 'password', inputPlaceholder: placeholder, inputAutoTrim: false, inputAttributes: {maxlength: 512, autocapitalize: 'off', autocorrect: 'off'}};
}

// A Switch or Switch Back review's own dialog options: its passphrase, when zfs asks for the key of the dataset switched.
function zfsmSwitchKeyOptions(review) {
	if (review.error || review.key !== 'prompt') return {};
	return Object.assign(zfsmPassphraseOptions('Passphrase of '+review.dataset), {inputValidator: value => value ? undefined : 'Enter its passphrase'});
}

// The html and own options of the dialog of a Switch, a Switch Back or a Make Permanent, with html for its review: what of uses it stops for action behind a
// tick (zfsmStopsOptions), and the passphrase box. A dialog has one input, so with both the tick is in the html.
function zfsmSwitchOptions(review, html, of, action) {
	const key = zfsmSwitchKeyOptions(review), stops = zfsmStopsOptions(review, action), shown = html+zfsmStopsHtml(review, of, action);
	if (!key.input || !stops.input) return {html: shown, ...key, ...stops};
	return {html: shown+'<p><label><input type="checkbox" id="zfsm-switch-stops"> '+zfsmEscape(stops.inputPlaceholder)+'</label></p>', ...key, didOpen: zfsmTickFirst('', '#zfsm-switch-stops').didOpen};
}

// What a Switch or Switch Back run sends as the passphrase: the one typed, when zfsmSwitchKeyOptions asked for it.
function zfsmSwitchPassphrase(review, result) {
	return review.key === 'prompt' ? result.value : '';
}

// A Switch, Switch Back or Make Permanent answer's dialog: its sentence and what runs again, then in amber what failed beside it (Make Permanent's schedules
// not removed, a container not started) and what else it said (a key still loaded, a VM forced off); a failure, as fallback shows it.
function zfsmSwitchAnswer(answer, fallback) {
	const done = Object.values(answer.succeeded || {});
	if (!done.length) return {icon: 'error', html: fallback(answer)};
	const again = what => /^(Containers|VMs) running again$/.test(what), said = Object.entries(answer.said || {}), line = ([what, text]) => what+': '+text;
	const left = Object.entries(answer.failed || {}).map(line).concat(said.filter(([what]) => !again(what)).map(one => one[0] in answer.succeeded ? one[1] : line(one)));
	return {icon: left.length ? 'warning' : 'info', html: done.concat(said.filter(([what]) => again(what)).map(line)).map(zfsmEscape).join('<br>')+left.map(text => zfsmAmberHtml('zfsm-switch-said', text, '')).join('')};
}
