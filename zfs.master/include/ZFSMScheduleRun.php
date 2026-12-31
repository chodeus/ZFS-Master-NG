<?php
// Cron's, Run Now's and a script's run of one schedule (zfsmScheduleRun, from scripts/schedule.php) and its count of runs in a row with a problem;
// zfsmScheduleNameClash refuses a snapshot name, of Run Now or one taken by hand, that a scheduled run could take.

// A run's failures in a row, in RAM: a restart counts again from none.
function zfsmScheduleStateFile($id) {
	return zfsmJobDir('schedule').'/'.$id.'.json';
}

// Held while a run of the schedule goes, by cron, Run Now or a script (zfsmScheduleLockedRun).
function zfsmScheduleLockFile($id) {
	return zfsmJobDir('schedule').'/'.$id.'.lock';
}

// The runs in a row with a problem, and whether Unraid took the notification of the first; a record with no 'told' was told.
function zfsmScheduleState($id) {
	$state = json_decode((string)@file_get_contents(zfsmScheduleStateFile($id)), true);
	$failures = is_array($state) && is_int($state['failures'] ?? null) && $state['failures'] > 0 ? $state['failures'] : 0;
	return array('failures' => $failures, 'told' => ($state['told'] ?? true) !== false);
}

// As Settings and diagnostics show it: None never runs to clear a count that a run going as it was saved left.
function zfsmScheduleProblems($job) {
	return zfsmScheduleRepeats($job['every']) ? zfsmScheduleFailures($job['id']) : 0;
}

function zfsmScheduleFailures($id) {
	return zfsmScheduleState($id)['failures'];
}

// Settings' Schedule Notifications: 'problems', 'all' or 'none'.
function zfsmScheduleNotifyLevel() {
	return zfsmSavedConfig()['schedule_notify'];
}

// Whether a run at $level tells every result, and whether it tells none; by hand ($hand: Run Now) it tells every one.
function zfsmScheduleNotifyHow($level, $hand) {
	return array($hand || $level === 'all', !$hand && $level === 'none');
}

// $type 'skipped': a run that did not start, had nothing to do, or had its send held by a check; told only when every result is, as is 'unchanged',
// but after a problem that one tells that the schedule works again.
// Each result is saved as the Last Run of the run that started at $now, else when this is called (zfsmScheduleLastSave).
function zfsmScheduleNotifier($id, $hand = false, $now = null) {
	$level = zfsmScheduleNotifyLevel();
	list($every, $quiet) = zfsmScheduleNotifyHow($level, $hand);
	$started = $now ?? time();
	// A check that holds a send or folder copy tells it as 'skipped' in this run's process before the result (zfsmReplicateHeld, ZFSMFolder.php).
	$told = count(zfsmJobToldTypes());
	return function($title, $text, $type, $news = false, $notice = null) use ($id, $level, $hand, $every, $quiet, $started, $told) {
		// Told while its run goes on, a problem unless $news (zfsmScheduleCommandsTellNow, zfsmScheduleConvertRun), so no result: whether it needs no more telling.
		// Its callers decide what an array stop leaves to the log.
		if ($type === 'now') return $quiet || zfsmScheduleNotice($title, $text, $news ? 'normal' : 'warning', $notice, '', 'zfsmNotifySend');
		// An array stop's run (zfsmJobsStop) logs its own result: none is told or counted.
		if (zfsmJobStopping()) {
			zfsmScheduleLastSave($id, $started, 'stopped');
			return;
		}
		zfsmScheduleLastSave($id, $started, zfsmScheduleLastResult($type, in_array('skipped', array_slice(zfsmJobToldTypes(), $told), true)));
		zfsmJobTold($type);
		$state = zfsmScheduleState($id);
		if ($type === 'skipped' || ($type === 'unchanged' && $state['failures'] === 0)) {
			if ($every) zfsmScheduleNotice($title, $text, 'normal', $notice);
			return;
		}
		if ($type !== 'normal' && $type !== 'unchanged') {
			zfsmScheduleProblem($id, $state, $level, $hand, array($title, $text, $type, $notice));
			return;
		}
		if ($state['failures'] === 0 && ($every || ($news && !$quiet))) zfsmScheduleNotice($title, $text, 'normal', $notice);
		if ($state['failures'] === 0) return;
		@unlink(zfsmScheduleStateFile($id));
		if (!$quiet) zfsmScheduleNotice($title, $text, 'normal', $notice, 'It works again after '.$state['failures'].' run(s) with a problem.');
	};
}

// Tells a run's $text, or its $notice instead: array(a short text, its lines, each told after "- ", as Unraid's notify drops what isn't ASCII on its
// way to an agent; whether a problem is told each time, or 'told' already: zfsmScheduleProblem). $more ends the text, or the short one, which is all most agents show. Whether Unraid took it.
function zfsmScheduleNotice($title, $text, $type, $notice, $more = '', $send = 'zfsnotify') {
	$said = $notice === null ? $text : zfsmNotifyText($notice[0].'.');
	$lines = implode("\n", array_map(function($line) { return '- '.zfsmNotifyText($line); }, $notice[1] ?? array()));
	if ($more !== '') $said .= (substr($said, -1) === '.' ? ' ' : '. ').$more;
	// Its link goes by the lines too, as $text may be cut before a problem they say.
	return $send($title, $said, $lines, $type, $text."\n".$lines);
}

// A run's notification (zfsmScheduleNotice). Its short text, all that Unraid's page and most agents show: $count, whether some could not be read,
// how many a $running $held, and the first of the datasets or snapshots $named under each heading. Its lines: five of each of $kinds, then $reasons.
function zfsmScheduleRunNotice($count, $named, $held, $unread, $kinds, $reasons, $running = 'parity operation') {
	$count .= ($unread ? '. Not every dataset could be read' : '').($held > 0 ? '. Waiting for a '.$running.' to end: '.$held : '');
	foreach (array_map('array_values', array_filter($named)) as $what => $names) $count .= '. '.$what.': '.$names[0].(count($names) > 1 ? ' and '.(count($names) - 1).' more' : '');
	$cut = array_map(function($lines) { return array_merge(array_slice($lines, 0, 5), count($lines) > 5 ? array('and '.(count($lines) - 5).' more') : array()); }, $kinds);
	return array($count, array_merge(...array_merge($cut, array($reasons))));
}

// Logged always, counted when its file can be written, and told as zfsmScheduleProblemSaid says.
function zfsmScheduleProblem($id, $state, $level, $hand, $said) {
	list($title, $text, $type, $notice) = $said;
	$file = zfsmScheduleStateFile($id);
	$failures = $state['failures'] + 1;
	$told = $failures > 1 && $state['told'];
	if (!is_dir(dirname($file))) @mkdir(dirname($file), 0700, true);
	$save = function($told) use ($file, $failures) { return zfsmWriteFileAtomic($file, zfsmJson(array('failures' => $failures, 'told' => $told))."\n"); };
	$kept = $save($told);
	zfsmLog('Schedule '.$id.': '.$failures.' run(s) in a row with a problem');
	$each = $notice[2] ?? false;
	$later = zfsmScheduleProblemSaid($level, $hand, $kept, $told || $each === 'told', $each === true);
	if ($later === null) return;
	if (zfsmScheduleNotice($title, $text, $type, $notice, $later) && $later !== '') $save(true);
}

// What a problem's notification adds; null: not told. Never at 'none' (not by hand); each when every result is, $each (zfsmScheduleNotice's) or it isn't
// counted, else the first in a row not yet told, which at 'problems' says later ones are only logged (the next says it, if Unraid didn't take it).
function zfsmScheduleProblemSaid($level, $hand, $kept, $told, $each) {
	list($every, $quiet) = zfsmScheduleNotifyHow($level, $hand);
	if ($quiet || (!$every && !$each && $kept && $told)) return null;
	return $kept && !$told && !$each && $level === 'problems' ? 'Later problems of this schedule are only logged until a run works again; Run Now still notifies.' : '';
}

// Of $datasets, each $listed (zfsmScheduleCoverRead) shows has the name of a run cron starts at $now again, as the clock went back.
function zfsmScheduleTakenBefore($cfg, $now, $datasets, $listed) {
	if (!zfsmNewSnapshotNameRepeats($cfg, $now)) return array();
	$names = array_fill_keys(zfsmLines($listed['output']), true);
	$snapshot = '@'.zfsmNewSnapshotName($cfg, $now);
	return array_values(array_filter($datasets, function($zdataset) use ($names, $snapshot) { return isset($names[$zdataset.$snapshot]); }));
}

// Datasets in a run's line: in brackets and commas, where diagnostics end a name.
function zfsmScheduleNamesSaid($datasets) {
	return '('.zfsmKeepFirst($datasets, ', ').')';
}

// A run's $problem, but null (skipped, no problem: no run that works again) when it did nothing but leave out $again, or hold copies (zfsmArrayHold).
function zfsmScheduleTakenBeforeProblem($again, $done, $problem) {
	return $again && !$done && !$problem ? null : $problem;
}

// What a run's line says of $again (zfsmScheduleTakenBefore); '' for none.
function zfsmScheduleTakenBeforeSaid($again) {
	return $again ? '. Left out, as each has a snapshot of the name this run gives, from before the clock went back '.zfsmScheduleNamesSaid($again) : '';
}

// Cron's run of one schedule: the job read by its id; a copy's run takes its snapshot first, as Replicate's "Take one now" does.
// $notify: zfsmScheduleNotifier's, null for cron's.
function zfsmScheduleRun($id, $cfg, $now, $wait = ZFSM_SCHEDULE_WAIT, $notify = null) {
	$notify = $notify ?? zfsmScheduleNotifier($id, false, $now);
	$read = zfsmScheduleRead();
	if ($read === null) {
		zfsmLog('Schedule '.$id.' not started: '.zfsmScheduleUnreadable());
		$notify('ZFS Schedule', 'Scheduled run not started: '.zfsmNotifyText(zfsmScheduleUnreadable()), 'warning');
		return 1;
	}
	$job = $read['valid'][$id] ?? null;
	list($not, $level) = zfsmScheduleNotNow($job);
	if ($not !== '') {
		$not = 'Schedule '.$id.' not started: '.$not;
		zfsmLog($not, $level);
		$notify('ZFS Schedule', $not, 'skipped');
		return 0;
	}
	$copy = !zfsmScheduleCovers($job);
	$what = $copy ? 'Replication of '.$job['dataset'].' to '.zfsmReplicaTargetWhere(array('server' => $job['server']), $job['dest'])
		: (zfsmScheduleSnapshotsOnly($job) ? 'Scheduled snapshots' : (zfsmScheduleFolders($job) ? zfsmFolderHead($job) : 'Scheduled copies'));
	try {
		zfsmScheduleConvertLeft($id, $notify);
		// As zfsmScheduleTakenBefore, for the one dataset a copy's run takes.
		if ($copy && zfsmSchedulePatterned($job) && zfsmNewSnapshotNameRepeats($cfg, $now) && zfsmSnapshotExists($job['dataset'].'@'.zfsmNewSnapshotName($cfg, $now))) {
			$not = 'Schedule '.$id.' not started: its dataset has a snapshot of the name this run gives, from before the clock went back';
			zfsmLog($not, LOG_NOTICE);
			$notify('ZFS Replication', $not, 'skipped');
			return 0;
		}
		if (zfsmScheduleCopiesUnder($job)) return zfsmScheduleCopiesRun($job, $read['valid'], $cfg, $now, $notify, $wait);
		if (zfsmScheduleFolders($job)) return zfsmScheduleFolderRun($job, $read['valid'], $cfg, $now, $notify, $wait);
		if (!$copy) return zfsmScheduleSnapshotRun($job, $read['valid'], $cfg, $now, $notify);
		return zfsmScheduleLockedRun($job, 'ZFS Replication', $what.' not started: ', $notify, function() use ($job, $read, $cfg, $now, $notify, $wait, $what) {
			return zfsmScheduleRepeatRun($job, $read['valid'], $cfg, $now, $notify, $wait, $what.' not started: ');
		}, ZFSM_SCHEDULE_COPIES_GRACE, $now);
	} catch (Throwable $error) {
		// Cron drops what PHP prints: an error that ends a run is a problem like any other.
		zfsmLog($what.' failed: '.zfsmOneLine($error->getMessage()));
		$notify(zfsmScheduleSnapshotsOnly($job) ? 'ZFS Snapshot' : (zfsmScheduleFolders($job) ? ZFSM_FOLDER_TITLE : 'ZFS Replication'), $what.' failed: '.zfsmNotifyText(zfsmOneLine($error->getMessage())), 'warning');
		return 1;
	}
}

// The run, under its lock, of a dataset's own copy (a repeat set in Replicate), unless nothing was written to it since its last. $not starts what one
// that does not start says. 0, or 1 after a problem.
function zfsmScheduleRepeatRun($job, $jobs, $cfg, $now, $notify, $wait, $not) {
	$pools = array(explode('/', $job['dataset'])[0] => array($job['dataset']));
	list($left, $maybe) = zfsmUnchangedStill($job, $jobs, $cfg, $now);
	list($why, $problem) = $left ? array('', null) : zfsmScheduleRepeatNot($job, $cfg);
	if ($why !== '') return zfsmScheduleSnapshotTell($job, $not.$why, $problem, $notify, 'ZFS Replication');
	if (!$left) $left = zfsmUnchangedSplit($pools, $maybe)[1];
	if ($left) {
		zfsmUnchangedKeep($job, $jobs, $cfg, $left);
		return zfsmScheduleSnapshotTell($job, $not.'the dataset did not change since its last copy', 'unchanged', $notify, 'ZFS Replication');
	}
	$take = zfsmSchedulePatterned($job);
	$name = $take ? zfsmNewSnapshotName($cfg, $now) : '';
	$type = '';
	$tell = function(...$said) use ($notify, &$type) {
		$type = $said[2];
		$notify(...$said);
	};
	$code = zfsmRunReplicate($job['dataset'], $name, $job['dest'], null, $take, $job['server'], array('notify' => $tell, 'wait' => $wait, 'gone' => 'remove its schedule in Settings', 'copy_keeps' => zfsmScheduleSendsKeeps($job), 'remake' => ($job['remake'] ?? false) === true), $job['keep'],
		array('decrypt' => ($job['decrypted'] ?? false) === true, 'replace' => ($job['replace'] ?? false) === true, 'sends' => $job['sends'] ?? ''));
	// A check that held it told 'skipped'.
	zfsmUnchangedKeep($job, $jobs, $cfg, zfsmUnchangedDid($pools, $type === 'normal' ? array($job['dataset']) : array(), $now, '@'.$name));
	return $code;
}

// Why the run of $job, a dataset's own copy, does not start, and whether that is a problem (as zfsmScheduleSnapshotTell takes it); '' when it does.
function zfsmScheduleRepeatNot($job, $cfg) {
	$repeat = zfsmScheduleRepeatRead($job['dataset'], $cfg, ZFSM_SCHEDULE_COVER_WAIT, $job);
	if ($repeat['warning'] !== null) return array(zfsmScheduleSkippedText($repeat['warning']).'. '.zfsmTakeOverFix(zfsmTakeOverLifts($job['dataset'], $repeat['row'])), true);
	return $repeat['unread'] !== null ? array($repeat['unread'], true) : zfsmSwitchCopyWaits($job['dataset'], $repeat['row'] ?? array());
}

// Why zfsmScheduleRun leaves $job's run, and its log level; '' when it starts. Gone ($job null) or None: a crontab line Unraid didn't
// rebuild. The array comes before zfs is asked, as Unraid exports every pool while it is stopped.
function zfsmScheduleNotNow($job) {
	if ($job === null) return array('Settings has no such schedule', LOG_ERR);
	if (!zfsmScheduleRepeats($job['every'])) return array('it is None now', LOG_ERR);
	$array = zfsmScheduleArrayWhyNot($job);
	return array($array !== '' ? 'the array '.$array : '', LOG_NOTICE);
}

// Why $job's run can't start now (zfsmArrayWhyNot); '' when it can.
function zfsmScheduleArrayWhyNot($job) {
	return zfsmArrayWhyNot(zfsmArrayVar(), $job['every'] === 'start');
}

// What Settings' Run Now (now) and a script (called, zfsmScheduleCall) say of a schedule gone or None, and once its run started; each key is
// the scripts/schedule.php verb of the run it starts.
define('ZFSM_SCHEDULE_BY', array(
	'now' => array('gone' => 'no such schedule; it may have been removed already. Reload the page', 'none' => 'this schedule is None now. Reload the page',
		'said' => 'Started: a notification says when it is done.'),
	'called' => array('gone' => 'no such schedule; it may have been removed. Settings, Schedules shows each Script Line', 'none' => 'this schedule is None now',
		'said' => 'Started: /var/log/zfs.master.log has its result, and Schedule Notifications in Settings says which are notified'),
));

// Settings' Run Now (zfsmScheduleStartNow). array('said' => what to show, 'why' => '') once it started, else array('said' => '', 'why' => why not).
function zfsmScheduleRunNow($id, $cfg, $now) {
	$why = zfsmScheduleStartNow($id, $cfg, $now, 'now');
	return $why === '' ? array('said' => ZFSM_SCHEDULE_BY['now']['said'], 'why' => '') : array('said' => '', 'why' => 'Not started: '.$why);
}

// Starts schedule $id's run (scripts/schedule.php $by, a key of ZFSM_SCHEDULE_BY) in a session of its own, named from $now; '' once it
// started, else why not (zfsmScheduleStartWhyNot).
function zfsmScheduleStartNow($id, $cfg, $now, $by, &$clashed = false) {
	$why = zfsmScheduleStartWhyNot($id, $cfg, $now, $by, $clashed);
	if ($why !== '') return $why;
	list($state, $printed) = zfsmStartJob('schedule.php', array($by, $id, (string)$now), null);
	return $state === 'started' ? '' : zfsmScheduleNotLaunched($printed);
}

function zfsmScheduleNotLaunched($printed) {
	return 'schedule.php could not be started'.($printed !== '' ? ' ('.$printed.')' : '');
}

// Why schedule $id's run, named from $now, can't start now (zfsmScheduleStartNow); '' when it can. $clashed: why not is a name clash
// (zfsmScheduleNameClash), gone ZFSM_SCHEDULE_AGAIN seconds on.
function zfsmScheduleStartWhyNot($id, $cfg, $now, $by, &$clashed = false) {
	$gone = ZFSM_SCHEDULE_BY[$by]['gone'];
	if (!zfsmScheduleId($id)) return $gone;
	$read = zfsmScheduleRead();
	if ($read === null) return zfsmScheduleUnreadable();
	$job = $read['valid'][$id] ?? null;
	if ($job === null) return $gone;
	if (!zfsmScheduleRepeats($job['every'])) return ZFSM_SCHEDULE_BY[$by]['none'];
	$array = zfsmScheduleArrayWhyNot($job);
	if ($array !== '') return 'the array '.$array;
	$named = zfsmSchedulePatterned($job);
	if ($named && !zfsmNewSnapshotNameHasSeconds($cfg, $now)) return 'Snapshots Pattern has no seconds, so this run could take the snapshot name a scheduled run needs: add the seconds (s) to Snapshots Pattern';
	$theirs = array_filter($read['valid'], function($other) use ($job, $read, $named) { return $named && ($other['id'] === $job['id'] || zfsmScheduleShare($job, $other, $read['valid'])); });
	$clash = zfsmScheduleNameClash($theirs, $cfg, $now);
	$clashed = $clash !== '';
	if ($clashed) return $clash;
	// Last: a cron run of it that meets the probe waits up to a second for it (zfsmScheduleLockedRun), and one starting now is refused above.
	return zfsmJobRunning(zfsmScheduleLockFile($id)) ? 'a run of this schedule is still going' : '';
}

// The seconds a name clash's Try again asks for: past the 8 a cron run names its snapshot in (zfsmScheduleNameTaker).
define('ZFSM_SCHEDULE_AGAIN', 10);

// Why a snapshot named from $now ($what: this run, or this snapshot) could get the snapshot name of a run of one of $theirs
// (zfsmScheduleNameTaker); '' when none.
function zfsmScheduleNameClash($theirs, $cfg, $now, $what = 'this run') {
	$taker = zfsmScheduleNameTaker($theirs, $cfg, $now);
	if ($taker === null) return '';
	$said = 'Snapshots Pattern could give the run at '.date('D j M H:i', $taker[0]).' of '.zfsmScheduleWhat($taker[1]).' the same snapshot name as '.$what.'. ';
	if (zfsmNewSnapshotNameHasSeconds($cfg, $now)) return $said.'Try again in '.ZFSM_SCHEDULE_AGAIN.' seconds';
	$add = 'add the seconds (s) to Snapshots Pattern';
	// A minute helps only when it changes the name: a run before holds its name for as long as the pattern gives it.
	$later = zfsmNewSnapshotName($cfg, $now + 60) !== zfsmNewSnapshotName($cfg, $now) && zfsmScheduleNameTaker($theirs, $cfg, $now + 60) === null;
	return $said.($later ? 'Try again in a minute, or '.$add : ucfirst($add));
}

// The start and schedule of a run of one of $theirs that could name its snapshot as $now does: a cron run from just before $now to
// zfsmScheduleClashAhead on, taken as naming from its minute to 7 seconds on, or one still going, named from its lock's time; null when none.
function zfsmScheduleNameTaker($theirs, $cfg, $now) {
	$mine = zfsmNewSnapshotName($cfg, $now);
	// A copy's run can read zfs (zfsmSnapshotExists) before its lock tells its name; till then only its start does.
	$back = 3 * ZFSM_SCHEDULE_COVER_WAIT + 30;
	$until = $now + zfsmScheduleClashAhead($theirs);
	foreach ($theirs as $other) {
		foreach (zfsmScheduleRuns($other, $now - $back, $until) as $at) {
			foreach (range($at, $at + 7) as $named) if (zfsmNewSnapshotName($cfg, $named) === $mine) return array($at, $other);
		}
	}
	// Last, and only when the name matches: a cron run that meets a probe waits up to a second for it; one starting now is found above.
	foreach ($theirs as $other) {
		$file = zfsmScheduleLockFile($other['id']);
		$started = @filemtime($file);
		if ($started !== false && zfsmNewSnapshotName($cfg, $started) === $mine && zfsmJobRunning($file)) return array($started, $other);
	}
	return null;
}

// zfsmScheduleNameClash for a snapshot of $zdataset ($below: and of each dataset below it) named from $now by hand; '' too when
// schedules.json can't be read, as no cron run starts then.
function zfsmScheduleHandClash($zdataset, $below, $cfg, $now, $what) {
	$read = zfsmScheduleRead();
	if ($read === null) return '';
	return zfsmScheduleNameClash(zfsmScheduleTaking($read['valid'], $zdataset, $below, zfsmNewSnapshotName($cfg, $now)), $cfg, $now, $what);
}

// Take Snapshot's: named from $now, with $note when it has one; none is taken for a note that can't be saved, or a name a scheduled
// run could take (zfsmScheduleHandClash).
function zfsmSnapshotByHand($zdataset, $recursive, $cfg, $now, $note = '') {
	$note = trim((string)$note);
	$why = zfsmSnapshotNoteWhy($note);
	if ($why !== '') return zfsmFailure($zdataset, 'No snapshot was taken: '.$why);
	$clash = zfsmScheduleHandClash($zdataset, (string)$recursive === '1', $cfg, $now, 'this snapshot');
	return $clash !== '' ? zfsmFailure($zdataset, $clash) : createDatasetSnapshot($zdataset, zfsmNewSnapshotName($cfg, $now), $recursive, $note !== '' ? array(ZFSM_SNAPSHOT_NOTE => $note) : array());
}

// Run Now's run (scripts/schedule.php now): cron's, with each result notified (zfsmScheduleNotifier).
function zfsmScheduleRunByHand($id, $cfg, $now) {
	zfsmLog('Schedule '.$id.': started by Run Now in Settings', LOG_NOTICE);
	zfsmUnchangedForget($id);
	zfsmScheduleConvertForget(zfsmScheduleRead()['valid'][$id]['dataset'] ?? '');
	return zfsmScheduleRun($id, $cfg, $now, ZFSM_SCHEDULE_WAIT, zfsmScheduleNotifier($id, true, $now));
}

// Unraid runs it at each array start (emhttp_event disks_mounted); it starts zfsmScheduleStartRuns. Must stay executable: pkg_build.sh.
function zfsmScheduleStartHook() {
	return ($GLOBALS['docroot'] ?? '/usr/local/emhttp').'/plugins/zfs.master/event/disks_mounted';
}

// At each array start (scripts/schedule.php start): each When the array starts schedule's run, in a session of its own as cron starts
// one; none in Maintenance mode (var.ini unread: as Normal). One that can't start is its schedule's problem; schedules.json unread: logged, notified unless Off. 0, else 1.
function zfsmScheduleStartRuns() {
	if ((zfsmArrayVar()['startMode'] ?? '') === 'Maintenance') {
		zfsmLog('Schedules not started when the array started: it started in Maintenance mode', LOG_NOTICE);
		return 0;
	}
	$read = zfsmScheduleRead();
	if ($read === null) {
		$not = 'Schedules not read when the array started, so no run for When the array starts started: ';
		zfsmLog($not.zfsmScheduleUnreadable());
		if (!zfsmScheduleNotifyHow(zfsmScheduleNotifyLevel(), false)[1]) zfsnotify('ZFS Schedule', $not.zfsmNotifyText(zfsmScheduleUnreadable()), '', 'warning');
		return 1;
	}
	$code = 0;
	foreach ($read['valid'] as $id => $job) {
		if ($job['every'] !== 'start') continue;
		list($state, $printed) = zfsmStartJob('schedule.php', array('run', $id), null);
		if ($state === 'started') continue;
		$code = 1;
		zfsmLog('Schedule '.$id.' not started when the array started: could not start schedule.php'.($printed !== '' ? ' ('.$printed.')' : ''));
		zfsmScheduleNotifier($id)('ZFS Schedule', 'Scheduled run not started when the array started: could not start schedule.php', 'warning');
	}
	return $code;
}
