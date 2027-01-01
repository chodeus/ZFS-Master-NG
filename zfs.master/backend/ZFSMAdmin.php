<?php

$plugin = 'zfs.master';
$docroot = $docroot ?? ($_SERVER['DOCUMENT_ROOT'] ?? '/usr/local/emhttp');

require_once $docroot.'/webGui/include/Helpers.php';
require_once $docroot.'/plugins/'.$plugin.'/include/ZFSMBase.php';
require_once $docroot.'/plugins/'.$plugin.'/include/ZFSMError.php';
require_once $docroot.'/plugins/'.$plugin.'/include/ZFSMHelpers.php';
require_once $docroot.'/plugins/'.$plugin.'/backend/ZFSMOperations.php';
require_once $docroot.'/plugins/'.$plugin.'/include/ZFSMDiagJob.php';

$zfsm_cfg = loadConfig(parse_plugin_cfg($plugin, true));
$_POST = is_array($_POST ?? null) ? $_POST : array();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function zfsmPostString($key, $default = '') {
	$value = $_POST[$key] ?? $default;
	return is_string($value) ? $value : $default;
}

// $default, which no check accepts, unless the field holds a number of up to $digits digits.
function zfsmPostDigits($key, $digits, $default) {
	return zfsmDigits(zfsmPostString($key), $digits, $default);
}

// Snapshots to keep ($key) as zfsmKeepParse saves it; -1, which no check accepts, when it is no Keep.
function zfsmPostKeep($key = 'keep') {
	return zfsmKeepParse(zfsmPostString($key)) ?? -1;
}

// A choice Replicate sends as '' or '1' ($key; Send's Decrypted, zfsmReplicaPlanCrypt): false or true; why not, naming $field, for another string (zfsmPostString reads any other shape as '').
function zfsmPostYes($key, $field) {
	return array('' => false, '1' => true)[zfsmPostString($key)] ?? $field.' has no such choice now; reload the page';
}

// Replicate's ticks: 'decrypt', 'remake' and 'replace', each true or false (one not sent is false); why not, as zfsmPostYes says it. And 'sends', which zfsmScheduleWrong checks for a repeat it saves.
function zfsmPostChoices() {
	$choices = array();
	foreach (array('decrypt' => 'Send', 'remake' => 'If the copy is gone, make it again', 'replace' => 'Replace a copy that no longer matches') as $key => $field) $choices[$key] = zfsmPostYes($key, $field);
	$wrong = implode('; ', array_filter($choices, 'is_string'));
	return $wrong !== '' ? $wrong : $choices + array('sends' => zfsmPostString('sends'));
}

// Copy Keeps as zfsmCopyKeepsParse saves it.
function zfsmPostCopyKeeps() {
	return zfsmCopyKeepsParse(zfsmPostString('copy_keeps'));
}

// Leave Out as zfsmLeaveOutParse saves it.
function zfsmPostLeaveOut($field = 'leave_out') {
	return zfsmLeaveOutParse(zfsmPostString($field));
}

// A schedule Save's answer for the page: what it said or why not, and Settings' list once saved, even if the crontab step failed.
function zfsmScheduleSavedJson($saved, $cfg) {
	return zfsmJson(array_filter(array('said' => $saved['said'], 'error' => $saved['why'])) + ($saved['saved'] ? array('schedules_html' => zfsmSchedulesHtml($cfg)) : array()));
}

function zfsmResolveAnswerCodes($answer) {
	if (!is_array($answer)) return zfsmFailure('request', 'The operation returned no usable result');
	$answer['succeeded'] = is_array($answer['succeeded'] ?? null) ? $answer['succeeded'] : array();
	$answer['failed'] = is_array($answer['failed'] ?? null) ? $answer['failed'] : array();
	foreach ($answer['succeeded'] as $key => $value) $answer['succeeded'][$key] = resolve_error($value);
	foreach ($answer['failed'] as $key => $value) $answer['failed'][$key] = resolve_error($value);
	return $answer;
}

function zfsmReturnAnswer($ret, $title, $success_text, $failed_text, $unraid_notify = false) {
	$answer = zfsmResolveAnswerCodes($ret);
	foreach (zfsmActionLogLines($title, $answer) as $line) zfsmLog($line, LOG_NOTICE);
	$forced = $answer['said'][ZFSM_VMS_FORCED] ?? '';
	if ($forced !== '') zfsnotify($title, ZFSM_VMS_FORCED.': '.$forced, '', 'warning');
	if ($unraid_notify) zfsmNotifyAnswer($title, $answer, $success_text, $failed_text);
	echo zfsmJson($answer, JSON_UNESCAPED_SLASHES);
}

// zfsmReturnAnswer for a run that stops the containers and VMs with the IDs in $stop, '' for none, for $what (ZFSM_STOPS_TITLES): as that can take minutes, it is
// told by a notification too. One that was done can still name a container that stays off.
function zfsmReturnStops($answer, $what, $success_text, $failed_text, $stop) {
	zfsmReturnAnswer($answer, ZFSM_STOPS_TITLES[$what], $success_text, $answer['succeeded'] ? 'Look at this after '.$what : $failed_text, $stop !== '');
}

// A dry run can still block on a slow pool, so it shares the inventory time limit.
function zfsmWithReadLimit($read) {
	return zfsmWithDeadline(45, $read);
}

function zfsmRequireDestructiveMode($config, $subject) {
	return zfsmDestructiveMode($config) ? null : zfsmFailure($subject, ZFSM_DESTRUCTIVE_OFF);
}

try {
	$command = zfsmPostString('cmd');
	zfsmDebug('request '.$command);
	switch ($command) {
		case 'inventory':
		case 'inventorysnapshots':
			// Use the existing authenticated, CSRF-protected plugin endpoint.
			$pool = $command === 'inventorysnapshots' ? zfsmPostString('pool') : '';
			if ($command === 'inventorysnapshots' && $pool === '') throw new InvalidArgumentException('Missing pool name');
			$answer = zfsmReadInventory($zfsm_cfg, $command === 'inventorysnapshots' || !$zfsm_cfg['lazy_load'], $pool);
			$answer['config'] = $zfsm_cfg;
			$answer['publishing_paused'] = is_file('/tmp/publishPaused');
			echo zfsmJson($answer, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
			break;

		case 'refresh':
			// Only a browser tab left open across an upgrade still sends this.
			zfsmReturnAnswer(zfsmFailure('refresh', 'Reload the updated ZFS Master NG page to use direct inventory.'), 'Refresh', '', '');
			break;

		case 'createdataset':
			$data = is_array($_POST['data'] ?? null) ? $_POST['data'] : array();
			$pool = is_string($data['zpool'] ?? null) ? $data['zpool'] : '';
			$name = is_string($data['name'] ?? null) ? trim($data['name'], '/') : '';
			$dataset = $pool.($name !== '' ? '/'.$name : '');
			// Anything but a clear yes or no used to create the dataset unencrypted.
			$valid_choice = in_array($data['encryption'] ?? 'no', array('yes', 'no'), true);
			zfsmReturnAnswer($valid_choice ? createDataset($dataset, cleanZFSCreateDatasetParams($data)) : zfsmFailure($dataset, 'Encryption must be Yes or No.'), 'ZFS Dataset Creation', 'Dataset created successfully', 'Unable to create dataset');
			break;

		case 'editdatasetproperty':
			$dataset = zfsmPostString('zdataset');
			$blocked = zfsmRequireDestructiveMode($zfsm_cfg, $dataset);
			zfsmReturnAnswer($blocked ?? setDatasetProperty($dataset, zfsmPostString('property'), zfsmPostString('value')), 'ZFS Dataset Edit', 'Dataset edited successfully', 'Unable to edit dataset');
			break;

		case 'getdatasetproperties':
			echo zfsmJson(getAllDatasetProperties(zfsmPostString('zdataset'), $zfsm_cfg['znapzend_data'] ?? 0), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewdestroy':
			$target = zfsmPostString('target');
			echo zfsmJson(zfsmWithReadLimit(function() use ($target) { return zfsmDestroyReview($target, zfsmPostString('force')); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewrollback':
			$snapshot = zfsmPostString('snapshot');
			echo zfsmJson(zfsmWithReadLimit(function() use ($snapshot) { return zfsmRollbackReview($snapshot); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewswitch':
			$snapshot = zfsmPostString('snapshot');
			echo zfsmJson(zfsmWithReadLimit(function() use ($snapshot) { return zfsmSwitchReview($snapshot, time()); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewswitchback':
			$aside = zfsmPostString('zdataset');
			echo zfsmJson(zfsmWithReadLimit(function() use ($aside) { return zfsmSwitchBackReview($aside); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewpermanent':
			$aside = zfsmPostString('zdataset');
			echo zfsmJson(zfsmWithReadLimit(function() use ($aside) { return zfsmSwitchPermanentReview($aside); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewconvert':
			$directory = zfsmPostString('directory');
			$pool = zfsmPostString('pool');
			echo zfsmJson(zfsmWithReadLimit(function() use ($directory, $pool) { return zfsmConvertPreview($directory, $pool); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'diffsnapshot':
			$snapshot = zfsmPostString('snapshot');
			echo zfsmJson(zfsmWithReadLimit(function() use ($snapshot) { return zfsmSnapshotDiff($snapshot); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'validateexclusion':
			echo zfsmJson(array('valid' => zfsmExclusionIsValid(zfsmPostString('pattern'))));
			break;

		case 'diagnosticsstart':
			list($state, $why) = zfsmStartDiagnostics(zfsmPostString('unraid', '1') === '1', zfsmPostString('report'));
			echo zfsmJson(array('state' => $state, 'why' => $why));
			break;

		case 'diagnosticsstatus':
			echo zfsmJson(zfsmDiagJobState());
			break;

		case 'validateaccept':
			// Trimmed as loadConfig trims the saved setting. missing is null for a name that isn't valid, or when ZFS could not be read.
			$dataset = trim(zfsmPostString('dataset'));
			$valid = zfsmReplicaAcceptValid($dataset);
			$missing = $valid ? zfsmWithReadLimit(function() use ($dataset) { return zfsmDatasetMissing($dataset); }) : null;
			echo zfsmJson(array('valid' => $valid, 'missing' => $missing));
			break;

		case 'datasetnames':
			echo zfsmJson(array('names' => zfsmWithReadLimit(function() use ($zfsm_cfg) { return zfsmDatasetNames($zfsm_cfg['dataset_exclusion']); })), JSON_UNESCAPED_SLASHES);
			break;

		case 'validatekeep':
			echo zfsmJson(array('warning' => zfsmKeepReplicaWarning(zfsmPostString('keep'))));
			break;

		case 'validatesnapname':
			// Read as loadConfig reads them once saved: a blank pattern is the default.
			$named = loadConfig(array('general' => array('snap_pattern' => zfsmPostString('pattern'), 'snap_prefix' => zfsmPostString('prefix'), 'snap_utc' => zfsmPostString('utc'))));
			echo zfsmJson(array('warning' => zfsmNewSnapshotNamesWhy($named, time(), true)));
			break;

		case 'replicakey':
			$made = zfsmReplicaKeyMake();
			echo zfsmJson(isset($made['error']) ? $made : array('key_html' => zfsmReplicaKeyHtml(), 'servers_html' => zfsmReplicaServersHtml()));
			break;

		case 'replicascan':
			$host = zfsmPostString('host');
			$port = zfsmPostDigits('port', 5, 0);
			echo zfsmJson(zfsmWithReadLimit(function() use ($host, $port) { return zfsmReplicaScan($host, $port); }));
			break;

		case 'replicaadd':
		case 'replicaremove':
			$list = zfsmPostString('list');
			$name = zfsmPostString('name');
			if (!isset(ZFSM_REPLICA_LISTS[$list])) $why = ZFSM_REPLICA_NO_LIST;
			elseif ($command === 'replicaremove') $why = zfsmReplicaRemoteRemove($name, $list);
			elseif ($list === 'hosts') $why = zfsmReplicaHostAdd($name, zfsmPostString('host'), zfsmPostDigits('port', 5, 0), zfsmPostString('user'), zfsmPostString('key'), zfsmPostString('fingerprint'));
			else $why = zfsmReplicaRemoteAdd($name, zfsmPostString('host'), zfsmPostDigits('port', 5, 0), zfsmPostString('key'), zfsmPostString('fingerprint'));
			// Each Server's options keep what the page has chosen there; folder copies go to hosts only.
			echo zfsmJson($why !== '' ? array('error' => $why) : array('servers_html' => zfsmReplicaServersHtml(), 'server_options' => zfsmReplicaServerOptions(zfsmPostString('server')),
				'folder_options' => zfsmReplicaServerOptions(zfsmPostString('folder_server'), array('hosts'))));
			break;

		case 'replicatest':
			$list = zfsmPostString('list');
			$remote = isset(ZFSM_REPLICA_LISTS[$list]) ? zfsmReplicaRemote(zfsmPostString('name'), $list) : ZFSM_REPLICA_NO_LIST;
			echo zfsmJson(is_string($remote) ? array('error' => $remote) : zfsmWithReadLimit(function() use ($remote) { return zfsmReplicaTestSaid($remote); }));
			break;

		case 'adddirectortlisting':
			zfsmReturnAnswer(addToDirectoryListing(zfsmPostString('zdataset')), 'Directory Listing', 'Dataset added successfully', 'Unable to add dataset');
			break;

		case 'removedirectorylisting':
			zfsmReturnAnswer(removeFromDirectoryListing(zfsmPostString('zdataset')), 'Directory Listing', 'Dataset removed successfully', 'Unable to remove dataset');
			break;

		case 'renamedataset':
			$dataset = zfsmPostString('zdataset');
			$blocked = zfsmRequireDestructiveMode($zfsm_cfg, $dataset);
			zfsmReturnAnswer($blocked ?? renameDataset($dataset, zfsmPostString('newname'), zfsmPostString('force'), $zfsm_cfg), 'ZFS Dataset Rename', 'Dataset renamed successfully', 'Unable to rename dataset');
			break;

		case 'destroydataset':
			$dataset = zfsmPostString('zdataset');
			$blocked = zfsmRequireDestructiveMode($zfsm_cfg, $dataset);
			$stop = zfsmPostString('stop');
			$answer = $blocked ?? zfsmDestroyReviewed($dataset, zfsmPostString('force'), zfsmPostString('token'), $stop);
			zfsmReturnStops($answer, 'the destroy', 'Dataset destroyed successfully', 'Unable to destroy dataset', $stop);
			break;

		case 'previewlock':
			$dataset = zfsmPostString('zdataset');
			echo zfsmJson(zfsmWithReadLimit(function() use ($dataset) { return zfsmLockReview($dataset); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'lockdataset':
			$stop = zfsmPostString('stop');
			zfsmReturnStops(zfsmLockReviewed(zfsmPostString('zdataset'), $stop), 'the lock', 'Dataset locked successfully', 'Unable to lock dataset', $stop);
			break;

		case 'unlockdataset':
			zfsmReturnAnswer(unlockDataset(zfsmPostString('zdataset'), zfsmPostString('passphrase')), 'ZFS Dataset Unlock', 'Dataset unlocked successfully', 'Unable to unlock dataset');
			break;

		case 'promotedataset':
			zfsmReturnAnswer(promoteDataset(zfsmPostString('zdataset')), 'ZFS Dataset Promote', 'Dataset promoted successfully', 'Unable to promote dataset');
			break;

		case 'movedirectory':
			zfsmReturnAnswer(moveDirectory(zfsmPostString('directory'), zfsmPostString('newname')), 'ZFS Directory Move', 'Directory moved successfully', 'Unable to move directory');
			break;

		case 'previewrewrite':
			$what = zfsmPostString('directory') ?: zfsmPostString('zdataset');
			echo zfsmJson(zfsmWithReadLimit(function() use ($what) { return zfsmRewritePreview($what); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'rewritedataset':
			zfsmReturnAnswer(zfsmStartRewrite(zfsmPostString('directory') ?: zfsmPostString('zdataset'), zfsmPostString('physical') === '1'), 'ZFS Dataset Rewrite', 'Rewrite started', 'Unable to start the rewrite');
			break;

		case 'previewreplicate':
			$zdataset = zfsmPostString('zdataset');
			$snapshot = zfsmPostString('snapshot');
			$zdest = zfsmPostString('destination');
			$server = zfsmPostString('server');
			$opening = zfsmPostString('opening') === '1';
			$choices = zfsmPostChoices();
			if (is_string($choices)) {
				echo zfsmJson(array('can_proceed' => false, 'error' => $choices));
				break;
			}
			echo zfsmJson(zfsmWithReadLimit(function() use ($zdataset, $snapshot, $zdest, $zfsm_cfg, $server, $opening, $choices) { return zfsmReplicatePreview($zdataset, $snapshot, $zdest, $zfsm_cfg, $server, $opening, $choices); }), JSON_UNESCAPED_SLASHES);
			break;

		case 'replicatedataset':
			// Repeat (every) is empty for Once.
			$zdataset = zfsmPostString('zdataset');
			$every = zfsmPostString('every');
			$keep = zfsmPostKeep();
			$choices = zfsmPostChoices();
			$answer = is_string($choices) ? zfsmFailure($zdataset, ($every === '' ? '' : 'Nothing was scheduled: ').$choices) : ($every === '' ? zfsmStartReplicate($zdataset, zfsmPostString('snapshot'), zfsmPostString('destination'), $zfsm_cfg, zfsmPostString('server'), null, $choices)
				: zfsmScheduleAdd($zdataset, zfsmPostString('snapshot'), zfsmPostString('destination'), zfsmPostString('server'), $every, zfsmPostString('time'), zfsmPostString('days'), $keep, $zfsm_cfg, zfsmPostCopyKeeps(), $choices));
			zfsmReturnAnswer($answer, 'ZFS Replication', 'Replication started', 'Unable to start the replication');
			break;

		case 'previewschedules':
			echo zfsmJson(zfsmScheduleDialogPreview(zfsmPostString('zdataset'), $zfsm_cfg), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewtakeover':
			echo zfsmJson(zfsmTakeOverPreview(zfsmPostString('zdataset'), $zfsm_cfg), JSON_UNESCAPED_SLASHES);
			break;

		case 'previewscheduleconvert':
			// The Schedules dialog's Save with Convert New Folders ticked, when it needs a review (zfsmScheduleConvertAsks).
			echo zfsmJson(zfsmRequireDestructiveMode($zfsm_cfg, zfsmPostString('zdataset')) ?? zfsmScheduleConvertReview(zfsmPostString('zdataset'), zfsmPostLeaveOut('convert_out'), zfsmPostString('convert_vms') === '1'));
			break;

		case 'takeover':
			echo zfsmJson(zfsmTakeOver(zfsmPostString('zdataset'), zfsmPostString('plan'), $zfsm_cfg), JSON_UNESCAPED_SLASHES);
			break;

		case 'schedulesnapshots':
			// zdataset: '' (Settings) for the default.
			echo zfsmScheduleSavedJson(zfsmScheduleSnapshotSave(zfsmPostString('zdataset'), zfsmPostString('every'), zfsmPostString('time'), zfsmPostString('days'), zfsmPostKeep(), $zfsm_cfg,
				ZFSM_SCHEDULE_COUNT_WAIT, zfsmPostLeaveOut(), zfsmPostString('note')), $zfsm_cfg);
			break;

		case 'scheduledataset':
			// The Schedules dialog: a dataset's own snapshot schedule and its own copies (copy_*, under, server) at once.
			echo zfsmScheduleSavedJson(zfsmScheduleDialogSave(zfsmPostString('zdataset'),
				array('every' => zfsmPostString('every'), 'time' => zfsmPostString('time'), 'days' => zfsmPostString('days'), 'keep' => zfsmPostKeep(), 'datasets' => zfsmPostString('datasets'), 'note' => zfsmPostString('note'),
					'before' => zfsmPostString('before'), 'after' => zfsmPostString('after'), 'convert' => zfsmPostYes('convert', 'Convert New Folders'), 'convert_out' => zfsmPostLeaveOut('convert_out'),
					'convert_vms' => zfsmPostYes('convert_vms', 'Shut Down VMs'), 'reviewed' => zfsmPostYes('reviewed', 'Convert New Folders'), 'turns_on' => zfsmPostString('turns_on')),
				array('every' => zfsmPostString('copy_every'), 'time' => zfsmPostString('copy_time'), 'days' => zfsmPostString('copy_days'), 'keep' => zfsmPostKeep('copy_keep'), 'copy_keeps' => zfsmPostCopyKeeps(), 'under' => zfsmPostString('under'), 'server' => zfsmPostString('server'), 'sends' => zfsmPostString('sends'),
					'datasets' => zfsmPostString('copy_datasets')), $zfsm_cfg), $zfsm_cfg);
			break;

		case 'schedulefolder':
			// The Schedules dialog's Folder Copy: a dataset's folder copy, a new one or the one id names; copy: 'mirror' or 'versions', with keep.
			echo zfsmScheduleSavedJson(zfsmScheduleFolderSave(zfsmPostString('zdataset'), zfsmPostString('id'), zfsmPostString('every'), zfsmPostString('folder'), zfsmPostString('time'),
				zfsmPostString('days'), zfsmPostString('copy'), zfsmPostKeep(), $zfsm_cfg, ZFSM_SCHEDULE_COUNT_WAIT, zfsmPostString('server')), $zfsm_cfg);
			break;

		case 'schedulefolderout':
			// The Schedules dialog's Leave Out: a dataset and those below out of the folder copies from above into one folder. Put Back is scheduleremove.
			echo zfsmScheduleSavedJson(zfsmScheduleFolderLeaveOut(zfsmPostString('zdataset'), zfsmPostString('folder'), $zfsm_cfg, zfsmPostString('server')), $zfsm_cfg);
			break;

		case 'schedulefolders':
			// Settings' Copy Every Dataset to a Folder.
			echo zfsmScheduleSavedJson(zfsmScheduleFoldersSave(zfsmPostString('folder'), zfsmPostString('every'), zfsmPostString('time'), zfsmPostString('days'), zfsmPostString('copy'),
				zfsmPostKeep(), $zfsm_cfg, ZFSM_SCHEDULE_COUNT_WAIT, zfsmPostLeaveOut(), zfsmPostString('server')), $zfsm_cfg);
			break;

		case 'schedulecopies':
			// Settings' Replicate Every Dataset.
			echo zfsmScheduleSavedJson(zfsmScheduleCopiesSave(zfsmPostString('under'), zfsmPostString('every'), zfsmPostString('time'), zfsmPostString('days'), zfsmPostKeep(), $zfsm_cfg, zfsmPostCopyKeeps(),
				zfsmPostString('server'), ZFSM_SCHEDULE_COUNT_WAIT, zfsmPostLeaveOut(), zfsmPostString('sends')), $zfsm_cfg);
			break;

		case 'scheduleremove':
			// Saved with only its cron step failed, the list changed all the same: the answer has both.
			echo zfsmScheduleSavedJson(zfsmScheduleRemove(zfsmPostString('id'), $zfsm_cfg), $zfsm_cfg);
			break;

		case 'schedulelist':
			// Settings' list as it is now, once the Schedules dialog its Edit opened has closed.
			echo zfsmJson(array('schedules_html' => zfsmSchedulesHtml($zfsm_cfg)));
			break;

		case 'schedulerun':
			$ran = zfsmScheduleRunNow(zfsmPostString('id'), $zfsm_cfg, time());
			echo zfsmJson(array_filter(array('said' => $ran['said'], 'error' => $ran['why'])));
			break;

		case 'schedulerepeat':
			// Settings' Edit of a repeat set in Replicate.
			echo zfsmScheduleSavedJson(zfsmScheduleRepeatChange(zfsmPostString('id'), zfsmPostString('when'), zfsmPostString('every'), zfsmPostString('time'), zfsmPostString('days'), zfsmPostKeep(),
				zfsmPostCopyKeeps(), $zfsm_cfg, zfsmPostString('sends')) + array('said' => ''), $zfsm_cfg);
			break;

		case 'convertdirectory':
			$directory = zfsmPostString('directory');
			$blocked = zfsmRequireDestructiveMode($zfsm_cfg, $directory);
			$answer = $blocked ?? convertDirectory($directory, zfsmPostString('pool'), zfsmPostString('clone', '1') !== '0', zfsmPostString('stop'));
			// What did not start again fails beside a convert that worked.
			zfsmReturnAnswer($answer, ZFSM_CONVERT_TITLE, 'Directory converted successfully', $answer['succeeded'] ? 'Look at this after a convert' : 'Unable to convert directory', true);
			break;

		case 'deletedirectory':
			$directory = zfsmPostString('directory');
			$blocked = zfsmRequireDestructiveMode($zfsm_cfg, $directory);
			zfsmReturnAnswer($blocked ?? deleteDirectory($directory, zfsmPostString('force')), 'ZFS Directory Delete', 'Directory deleted successfully', 'Unable to delete directory');
			break;

		case 'rollbacksnapshot':
			$snapshot = zfsmPostString('snapshot');
			$blocked = zfsmPostString('destroy_newer') === '1' ? zfsmRequireDestructiveMode($zfsm_cfg, $snapshot) : null;
			$stop = zfsmPostString('stop');
			$answer = $blocked ?? zfsmRollbackReviewed($snapshot, zfsmPostString('destroy_newer'), zfsmPostString('token'), $stop, zfsmPostString('in_use') === '1');
			zfsmReturnStops($answer, 'the rollback', 'Snapshot rolled back successfully', 'Unable to rollback snapshot', $stop);
			break;

		case 'renamesnapshot':
			$snapshot = zfsmPostString('snapshot');
			$pool = explode('/', explode('@', $snapshot, 2)[0], 2)[0];
			zfsmReturnAnswer(renameDatasetSnapshot($pool, $snapshot, zfsmPostString('newname')), 'ZFS Snapshot Rename', 'Snapshot renamed successfully', 'Unable to rename snapshot');
			break;

		case 'snapshotnote':
			zfsmReturnAnswer(zfsmSnapshotNoteSet(zfsmPostString('snapshot'), zfsmPostString('note')), 'ZFS Snapshot Note', 'Snapshot note saved', 'Unable to save the note');
			break;

		case 'holdsnapshot':
			zfsmReturnAnswer(holdDatasetSnapshot(zfsmPostString('snapshot')), 'ZFS Snapshot Reference', 'Snapshot reference added successfully', 'Unable to add reference');
			break;

		case 'releasesnapshot':
			zfsmReturnAnswer(releaseDatasetSnapshot(zfsmPostString('snapshot')), 'ZFS Snapshot Release', 'Snapshot reference removed successfully', 'Unable to remove reference');
			break;

		case 'previewsnapshot':
			$children = zfsmPostYes('children', 'Include child datasets');
			zfsmReturnAnswer(is_string($children) ? zfsmFailure(zfsmPostString('snapshot'), $children) : zfsmSnapshotPreview(zfsmPostString('snapshot'), $children, time()), 'ZFS Snapshot Preview', 'Preview ready', 'Unable to preview snapshot');
			break;

		case 'switchsnapshot':
			$snapshot = zfsmPostString('snapshot');
			$stop = zfsmPostString('stop');
			$answer = zfsmSwitchRun($snapshot, zfsmPostString('token'), time(), zfsmPostString('passphrase'), $stop);
			zfsmReturnStops($answer, 'the switch', 'Switched to the snapshot', 'Unable to switch to the snapshot', $stop);
			break;

		case 'switchback':
			$stop = zfsmPostString('stop');
			$answer = zfsmSwitchBackRun(zfsmPostString('zdataset'), zfsmPostString('token'), time(), zfsmPostString('passphrase'), $stop);
			zfsmReturnStops($answer, 'the switch back', 'Switched back', 'Unable to switch back', $stop);
			break;

		case 'makepermanent':
			$aside = zfsmPostString('zdataset');
			$blocked = zfsmRequireDestructiveMode($zfsm_cfg, $aside);
			$stop = zfsmPostString('stop');
			$answer = $blocked ?? zfsmSwitchPermanentRun($aside, zfsmPostString('token'), $stop);
			zfsmReturnStops($answer, 'Make Permanent', 'Made permanent', 'Unable to make permanent', $stop);
			break;

		case 'discardpreview':
			zfsmReturnAnswer(zfsmDiscardPreview(zfsmPostString('zdataset')), 'ZFS Discard Preview', 'Preview discarded', 'Unable to discard preview');
			break;

		case 'keeppreview':
			zfsmReturnAnswer(zfsmKeepPreview(zfsmPostString('zdataset')), 'ZFS Keep Preview', 'Preview kept as a dataset', 'Unable to keep preview');
			break;

		case 'clonesnapshot':
			zfsmReturnAnswer(cloneDatasetSnapshot(zfsmPostString('snapshot'), zfsmPostString('clone')), 'ZFS Snapshot Clone', 'Snapshot cloned successfully', 'Unable to clone snapshot');
			break;

		case 'destroysnapshot':
			$snapshot = zfsmPostString('snapshot');
			$blocked = zfsmPostString('recursive') === '1' ? zfsmRequireDestructiveMode($zfsm_cfg, $snapshot) : null;
			zfsmReturnAnswer($blocked ?? zfsmDeleteSnapshotsReviewed($snapshot, zfsmPostString('recursive'), zfsmPostString('token')), 'ZFS Snapshot Destroy', 'Snapshot destroyed successfully', 'Unable to destroy snapshot');
			break;

		case 'snapshotdataset':
			zfsmReturnAnswer(zfsmSnapshotByHand(zfsmPostString('zdataset'), zfsmPostString('recursive'), $zfsm_cfg, time(), zfsmPostString('note')), 'ZFS Snapshot Create', 'Snapshot created successfully', 'Unable to create snapshot');
			break;

		default:
			zfsmReturnAnswer(zfsmFailure('request', 'Unknown or missing command'), 'Request', '', '');
	}
} catch (Throwable $error) {
	zfsmLog('ZFS Master NG backend exception: '.$error->getMessage());
	zfsmReturnAnswer(zfsmFailure('request', $error->getMessage()), 'Request', '', '');
}

?>
