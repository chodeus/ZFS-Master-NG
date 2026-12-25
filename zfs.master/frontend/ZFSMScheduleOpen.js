// The Schedules dialog and the dialogs it opens: Take Over and Folder Copy. Its form and what it sends: ZFSMScheduleDialog.js.

// $urlzmadmin in include/ZFSMBase.php; page_dialog_test.cjs checks that they match.
const zfsmAdminUrl = '/plugins/zfs.master/backend/ZFSMAdmin.php';

// The server checks the dataset again on Save, and answers what it follows or takes now. typed (zfsmScheduleDialogTyped): what was typed
// there before a folder copy's dialog or Take Over, put back over the fresh read.
function scheduleDataset(zdataset, typed = []) {
	const title = '<strong>Schedules<br>'+zfsmEscape(zdataset)+'</strong>';
	zfsmFetchReview(zfsmAdminUrl, {cmd: 'previewschedules', zdataset: zdataset}, function(preview) {
		if (preview.error) return Swal2.fire({title: title, icon: 'error', html: zfsmEscape(preview.error)});
		zfsmFormDialog({
			title: title,
			html: zfsmScheduleDialogHtml(preview),
			showCancelButton: true,
			confirmButtonText: 'Save',
			didOpen: (popup) => {
				zfsmScheduleDialogCarry(popup, typed);
				// Only with a server to pick is there a Server select.
				['#zfsm-schedules-every', '#zfsm-copies-every', '#zfsm-copies-server'].forEach(id => {
					const field = popup.querySelector(id);
					if (field) field.addEventListener('change', () => zfsmScheduleDialogSync(popup, preview.copies.hosts));
				});
				const takeOver = popup.querySelector('#zfsm-schedules-take-over');
				if (takeOver) takeOver.addEventListener('click', () => takeOverDataset(zdataset, zfsmScheduleDialogTyped(popup)));
				folderCopyButtons(popup, zdataset, preview.folders);
				zfsmScheduleDialogSync(popup, preview.copies.hosts);
			},
			preConfirm: () => zfsmScheduleDialogChoices(Swal2.getPopup())
		}).then((result) => {
			if (!result.isConfirmed) return;
			zfsmFetchReview(zfsmAdminUrl, $.extend({cmd: 'scheduledataset', zdataset: zdataset}, result.value), function(answer) {
				const text = [answer.said, answer.error].filter(Boolean).join('. ') || 'The answer could not be read.';
				Swal2.fire({title: 'Schedules Result', icon: answer.error || !answer.said ? 'error' : 'info', html: zfsmEscape(text)});
			}, ' Reload the page and open Schedules to see what was saved.');
		});
	}, '');
}

// Schedules opens again after, from a fresh read, with what was typed there (typed).
function takeOverDataset(zdataset, typed) {
	const title = '<strong>Take over '+zfsmEscape(zdataset)+'?</strong>';
	zfsmFetchReview(zfsmAdminUrl, {cmd: 'previewtakeover', zdataset: zdataset}, function(preview) {
		Swal2.fire({
			title: title,
			icon: preview.can_proceed === true ? 'warning' : 'error',
			html: zfsmTakeOverHtml(zdataset, preview),
			showConfirmButton: preview.can_proceed === true,
			confirmButtonText: 'Take Over',
			showCancelButton: true
		}).then((result) => {
			if (!result.isConfirmed) return scheduleDataset(zdataset, typed);
			zfsmFetchReview(zfsmAdminUrl, {cmd: 'takeover', zdataset: zdataset, plan: preview.plan}, function(answer) {
				if (answer.said && !answer.error) return scheduleDataset(zdataset, typed);
				// Taken over, but a copy did not move: said as a warning.
				Swal2.fire({title: title, icon: answer.said ? 'warning' : 'error', html: zfsmTakeOverHtml(zdataset, {error: answer.error, said: answer.said})}).then(() => scheduleDataset(zdataset, typed));
			}, '');
		});
	});
}

// Schedules' Folder Copies (zfsmScheduleDialogHtml): Add and Edit open the Folder Copy dialog, Leave Out and Put Back act at once; each
// then opens Schedules again with what was typed there.
function folderCopyButtons(popup, zdataset, folders) {
	const on = (selector, act) => popup.querySelectorAll(selector).forEach(button => button.addEventListener('click', () => act(button.dataset.index, zfsmScheduleDialogTyped(popup))));
	on('#zfsm-folder-add', (index, typed) => folderCopyDataset(zdataset, null, typed));
	on('.zfsm-folder-edit', (index, typed) => folderCopyDataset(zdataset, folders.own[index], typed));
	on('.zfsm-folder-out', (index, typed) => folderCopyAct(zdataset, {cmd: 'schedulefolderout', zdataset: zdataset, folder: folders.above[index].folder}, typed));
	on('.zfsm-folder-back', (index, typed) => folderCopyAct(zdataset, {cmd: 'scheduleremove', id: folders.above[index].left_out}, typed));
}

// Add (own null) or Edit a folder copy, Remove too for Edit; Save's answer, then Schedules again with typed.
function folderCopyDataset(zdataset, own, typed) {
	const back = () => scheduleDataset(zdataset, typed);
	zfsmFormDialog({
		title: '<strong>Folder Copy<br>'+zfsmEscape(zdataset)+'</strong>',
		html: zfsmFolderCopyHtml(own),
		showCancelButton: true,
		showDenyButton: own !== null,
		confirmButtonText: 'Save',
		denyButtonText: 'Remove',
		didOpen: (popup) => {
			popup.querySelectorAll('#zfsm-folder-every, #zfsm-folder-copy').forEach(field => field.addEventListener('change', () => zfsmFolderCopySync(popup)));
			zfsmFolderCopySync(popup);
		},
		preConfirm: () => zfsmFolderCopyChoices(Swal2.getPopup())
	}).then((result) => {
		if (result.isDenied) return folderCopyAct(zdataset, {cmd: 'scheduleremove', id: own.id}, typed);
		if (!result.isConfirmed) return back();
		zfsmFetchReview(zfsmAdminUrl, $.extend({cmd: 'schedulefolder', zdataset: zdataset, id: own ? own.id : ''}, result.value), function(answer) {
			folderCopyResult(answer, back);
		}, '');
	});
}

function folderCopyResult(answer, back) {
	const text = [answer.said, answer.error].filter(Boolean).join('. ') || 'The answer could not be read.';
	Swal2.fire({title: 'Folder Copy Result', icon: answer.error || !answer.said ? 'error' : 'info', html: zfsmEscape(text)}).then(back);
}

// Leave Out, Put Back and Remove act at once, then Schedules opens again with typed, once any error or note shown is closed.
function folderCopyAct(zdataset, data, typed) {
	zfsmFetchReview(zfsmAdminUrl, data, function(answer) {
		const back = () => scheduleDataset(zdataset, typed);
		if (answer.error || answer.said) folderCopyResult(answer, back);
		else back();
	}, '');
}
