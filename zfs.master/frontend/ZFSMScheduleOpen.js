// The Schedules dialog and the dialogs it opens: Take Over and Folder Copy. Its form and what it sends: ZFSMScheduleDialog.js.

// $urlzmadmin in include/ZFSMBase.php; page_dialog_test.cjs checks that they match.
const zfsmAdminUrl = '/plugins/zfs.master/backend/ZFSMAdmin.php';

// typed (zfsmScheduleDialogTyped): what was typed there before it was opened again, put back over the fresh read. closed: called
// after Cancel, or once its Save's result or an error closes; a Save refused opens it again. The server checks the dataset again on Save.
function scheduleDataset(zdataset, typed = [], closed = () => {}) {
	const title = '<strong>Schedules<br>'+zfsmEscape(zdataset)+'</strong>';
	let sent = [];
	zfsmFetchReview(zfsmAdminUrl, {cmd: 'previewschedules', zdataset: zdataset}, function(preview) {
		if (preview.error) return Swal2.fire({title: title, icon: 'error', html: zfsmEscape(preview.error)}).then(closed);
		// The Server picked before, and the one saved, which Copy from can put back: listed though gone from Settings, so Save refuses it and never sends This server in its place.
		const picked = typed.find(([selector]) => selector === '#zfsm-copies-server');
		const shown = picked ? Object.assign({}, preview, {copies: Object.assign({}, preview.copies, {server: picked[2], servers: Array.from(new Set(preview.copies.servers.concat(preview.copies.server || [])))})}) : preview;
		zfsmFormDialog({
			title: title,
			html: zfsmScheduleDialogHtml(shown),
			showCancelButton: true,
			confirmButtonText: 'Save',
			didOpen: (popup) => {
				zfsmScheduleDialogCarry(popup, typed);
				const sync = () => zfsmScheduleDialogSync(popup, preview.copies.hosts, preview.others);
				// Only with a server to pick is there a Server select.
				['#zfsm-schedules-every', '#zfsm-schedules-datasets', '#zfsm-schedules-convert', '#zfsm-copies-every', '#zfsm-copies-datasets', '#zfsm-copies-sends', '#zfsm-copies-server'].forEach(id => {
					const field = popup.querySelector(id);
					if (field) field.addEventListener('change', sync);
				});
				const from = popup.querySelector('#zfsm-schedules-from');
				if (from) from.addEventListener('change', () => {
					zfsmScheduleDialogFill(popup, preview.others.find(other => other.dataset === from.value));
					sync();
				});
				// Schedules again, from a fresh read, with what is typed in it now: where Take Over and the Folder Copies buttons go back to.
				const again = () => {
					const now = zfsmScheduleDialogTyped(popup);
					return () => scheduleDataset(zdataset, now, closed);
				};
				const takeOver = popup.querySelector('#zfsm-schedules-take-over');
				if (takeOver) takeOver.addEventListener('click', () => takeOverDataset(zdataset, again()));
				folderCopyButtons(popup, zdataset, preview.folders, again);
				// A copy on this server goes to another pool.
				const pool = name => name.split('/')[0];
				zfsmOfferDatasets(popup.querySelector('#zfsm-copies-under'), popup.querySelector('#zfsm-copies-server'), names => names.filter(name => pool(name) !== pool(zdataset)));
				sync();
			},
			preConfirm: () => {
				sent = zfsmScheduleDialogTyped(Swal2.getPopup());
				return zfsmScheduleDialogChoices(Swal2.getPopup());
			}
		}).then((result) => {
			// No dismiss: one of its dialogs, which goes back to Schedules, or Schedules opened again took its place.
			if (!result.isConfirmed) return result.dismiss && closed();
			// Schedules again, with what Save had.
			const back = () => scheduleDataset(zdataset, sent, closed);
			scheduleConvertReview(zdataset, zfsmScheduleConvertAsks(result.value, preview), result.value, back, agreed => zfsmFetchReview(zfsmAdminUrl, $.extend({cmd: 'scheduledataset', zdataset: zdataset}, result.value, agreed), function(answer) {
				const text = [answer.said, answer.error].filter(Boolean).join('. ') || 'The answer could not be read.';
				Swal2.fire({title: 'Schedules Result', icon: answer.error || !answer.said ? 'error' : 'info', html: zfsmEscape(text)})
					.then(shut => zfsmScheduleRefused(answer) && (shut.isConfirmed || shut.dismiss) ? back() : closed());
			}, ' Reload the page and open Schedules to see what was saved.'));
		});
	}, '');
}

// save gets what the review of Convert New Folders as choices have it adds to Save, {} when it needs none (asked: zfsmScheduleConvertAsks);
// back runs when it is not agreed to.
function scheduleConvertReview(zdataset, asked, choices, back, save) {
	if (!asked) return save({});
	const title = '<strong>Convert New Folders<br>'+zfsmEscape(zdataset)+'</strong>';
	zfsmFetchReview(zfsmAdminUrl, {cmd: 'previewscheduleconvert', zdataset: zdataset, convert_out: choices.convert_out, convert_vms: choices.convert_vms}, function(review) {
		Swal2.fire({
			title: title,
			icon: review.error ? 'error' : 'warning',
			html: review.error ? zfsmEscape(review.error) : zfsmScheduleConvertHtml(zdataset, review),
			...(zfsmScheduleConvertVms(review) ? zfsmTickFirst('I accept this risk. Shut down the VMs that use a folder each time') : {}),
			showConfirmButton: !review.error,
			confirmButtonText: 'Save',
			showCancelButton: true,
			cancelButtonText: 'Back'
		}).then(result => result.isConfirmed ? save({reviewed: '1', turns_on: review.turns_on}) : back());
	}, ' Nothing was saved.');
}

// Whether a Save's answer (zfsmScheduleSavedJson) says nothing was saved, so its dialog opens again with what was typed. One with no answer
// to read (zfsmFetchReview's unread) may have saved.
function zfsmScheduleRefused(answer) {
	return Boolean(answer.error) && !answer.schedules_html && !answer.unread;
}

// back opens Schedules again after. A copy Syncoid made that would stay for want of Replication (preview.unset): setting that is the first button.
function takeOverDataset(zdataset, back) {
	const title = '<strong>Take over '+zfsmEscape(zdataset)+'?</strong>';
	zfsmFetchReview(zfsmAdminUrl, {cmd: 'previewtakeover', zdataset: zdataset}, function(preview) {
		const unset = preview.can_proceed === true && Boolean(preview.unset);
		Swal2.fire({
			title: title,
			icon: preview.can_proceed === true ? 'warning' : 'error',
			html: zfsmTakeOverHtml(zdataset, preview),
			showConfirmButton: preview.can_proceed === true,
			confirmButtonText: unset ? 'Set Replication First' : 'Take Over',
			showDenyButton: unset,
			denyButtonText: 'Take Over Without It',
			showCancelButton: true
		}).then((result) => {
			if (!(unset ? result.isDenied : result.isConfirmed)) return back();
			zfsmFetchReview(zfsmAdminUrl, {cmd: 'takeover', zdataset: zdataset, plan: preview.plan}, function(answer) {
				// The first time, Schedules' warning goes; again, nothing there changes, so what moved is said.
				if (answer.said && !answer.error && !preview.again) return back();
				// Taken over, but a copy did not move: said as a warning.
				const icon = !answer.said ? 'error' : answer.error ? 'warning' : 'success';
				Swal2.fire({title: title, icon: icon, html: zfsmTakeOverHtml(zdataset, {error: answer.error || answer.said, said: answer.said})}).then(back);
			}, '');
		});
	});
}

// Schedules' Folder Copies (zfsmScheduleDialogHtml): Add and Edit open the Folder Copy dialog, Leave Out and Put Back act at once; each
// then opens Schedules again with what was typed there (again).
function folderCopyButtons(popup, zdataset, folders, again) {
	const on = (selector, act) => popup.querySelectorAll(selector).forEach(button => button.addEventListener('click', () => act(button.dataset.index, again())));
	on('#zfsm-folder-add', (index, back) => folderCopyDataset(zdataset, null, folders, back));
	on('.zfsm-folder-edit', (index, back) => folderCopyDataset(zdataset, folders.own[index], folders, back));
	on('.zfsm-folder-out', (index, back) => folderCopyAct({cmd: 'schedulefolderout', zdataset: zdataset, folder: folders.above[index].folder, server: folders.above[index].server}, back));
	on('.zfsm-folder-back', (index, back) => folderCopyAct({cmd: 'scheduleremove', id: folders.above[index].left_out}, back));
}

// Add (own null) or Edit a folder copy, Remove too for Edit. Open until Save's answer lands, as a host may take long; a refusal shows in it, any
// other answer after it, then Schedules.
function folderCopyDataset(zdataset, own, folders, back) {
	const idle = () => !Swal2.isLoading();
	zfsmFormDialog({
		title: '<strong>Folder Copy<br>'+zfsmEscape(zdataset)+'</strong>',
		html: zfsmFolderCopyHtml(own, folders.servers, folders.servers_error),
		showCancelButton: true,
		showDenyButton: own !== null,
		confirmButtonText: 'Save',
		denyButtonText: 'Remove',
		showLoaderOnConfirm: true,
		allowEscapeKey: idle,
		allowOutsideClick: idle,
		didOpen: (popup) => {
			popup.querySelectorAll('#zfsm-folder-server, #zfsm-folder-every, #zfsm-folder-copy').forEach(field => field.addEventListener('change', () => zfsmFolderCopySync(popup)));
			zfsmOfferFolders(popup.querySelector('#zfsm-folder-dest'), popup.querySelector('#zfsm-folder-server'));
			zfsmFolderCopySync(popup);
		},
		preConfirm: () => new Promise(resolve => {
			const sent = $.extend({cmd: 'schedulefolder', zdataset: zdataset, id: own ? own.id : ''}, zfsmFolderCopyChoices(Swal2.getPopup()));
			zfsmFetchReview(zfsmAdminUrl, sent, function(answer) {
				if (!zfsmScheduleRefused(answer)) return resolve(answer);
				Swal2.showValidationMessage(zfsmEscape(answer.error));
				resolve(false);
			}, '');
		})
	}).then((result) => {
		if (result.isDenied) return folderCopyAct({cmd: 'scheduleremove', id: own.id}, back);
		if (!result.isConfirmed) return back();
		folderCopyResult(result.value, back);
	});
}

// back runs once it is closed; not when another dialog took its place.
function folderCopyResult(answer, back) {
	const text = [answer.said, answer.error].filter(Boolean).join('. ') || 'The answer could not be read.';
	Swal2.fire({title: 'Folder Copy Result', icon: answer.error || !answer.said ? 'error' : 'info', html: zfsmEscape(text)}).then(shut => (shut.isConfirmed || shut.dismiss) && back());
}

// Leave Out, Put Back and Remove act at once, then go back to Schedules, once any error or note shown is closed.
function folderCopyAct(data, back) {
	zfsmFetchReview(zfsmAdminUrl, data, function(answer) {
		if (answer.error || answer.said) folderCopyResult(answer, back);
		else back();
	}, '');
}
