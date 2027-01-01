<?php
// Snapshot schedules: schedules.json records with no copy (dest, server ''). Dataset '' is Settings' Snapshot Every Dataset; a
// dataset's own (Main, Actions, Schedules; Datasets: ZFSMScheduleScope.php) or None covers it and those below with none of their own (zfsmScheduleFollowed).
// Own, Followed, Covered (ZFSMScheduleCover.php), Put, the rename move and the locked run serve copies under a dataset (ZFSMScheduleCopies.php) too, by kind.

function zfsmScheduleSnapshotsOnly($job) {
	return $job['dest'] === '';
}

// The default runs every hour or on days; a dataset's own can also be None.
function zfsmScheduleSnapshotValid($job) {
	$every = $job['every'] ?? null;
	$dataset = $job['dataset'] ?? null;
	if (($job['server'] ?? null) !== '') return false;
	return $dataset === '' ? zfsmScheduleRepeats($every) : zfsmValidDatasetName($dataset) && (zfsmScheduleRepeats($every) || $every === 'none');
}

// A note (on each snapshot it takes) only on a snapshot schedule, as zfsmScheduleSnapshotRecord saves one: trimmed and not empty.
function zfsmScheduleNoteValid($job) {
	if (!array_key_exists('note', $job)) return true;
	$note = $job['note'];
	return zfsmScheduleSnapshotsOnly($job) && is_string($note) && $note !== '' && $note === trim($note) && zfsmSnapshotNoteWhy($note) === '';
}

// What zfsmScheduleWrong asks of $job's note; '' when it has none or one zfs can take.
function zfsmScheduleNoteWrong($job) {
	$why = isset($job['note']) ? zfsmSnapshotNoteWhy($job['note']) : '';
	return $why === '' ? '' : 'under Note, '.$why;
}

// Whether $job covers datasets below its own: a snapshot schedule, copies under a dataset or folder copies, not one copy's.
function zfsmScheduleCovers($job) {
	return zfsmScheduleSnapshotsOnly($job) || zfsmScheduleCopiesUnder($job) || zfsmScheduleFolders($job);
}

// The test of the kind of $job, one that covers (zfsmScheduleCovers): each dataset follows one of each kind, the folder copies into each folder one.
// Folder copies' is a closure: never compare two kinds with ===.
function zfsmScheduleKindOf($job) {
	if (zfsmScheduleFolders($job)) return zfsmFolderInto($job['dest'], $job['server']);
	return zfsmScheduleCopiesUnder($job) ? 'zfsmScheduleCopiesUnder' : 'zfsmScheduleSnapshotsOnly';
}

// $jobs' schedule of $kind of $zdataset itself, by id: one or none.
function zfsmScheduleOwn($jobs, $zdataset, $kind = 'zfsmScheduleSnapshotsOnly') {
	return array_filter($jobs, function($job) use ($zdataset, $kind) { return $kind($job) && $job['dataset'] === $zdataset; });
}

// Whether $job, a dataset's own schedule, is the one of its kind $jobs hold, but for what Save sets (the id, an hourly one's minute) and what
// changes nothing a run can take: its note, commands and Convert New Folders.
function zfsmScheduleAsSaved($job, $jobs) {
	$set = array('id' => 0, 'note' => 0, 'before' => 0, 'after' => 0) + ZFSM_SCHEDULE_CONVERT + ($job['every'] === 'hourly' ? array('minute' => 0) : array());
	foreach (zfsmScheduleOwn($jobs, $job['dataset'], zfsmScheduleKindOf($job)) as $was) return array_diff_key($was, $set) == array_diff_key($job, $set);
	return false;
}

// The schedule of $kind $zdataset ($below: a new dataset below it) follows: its own, else the one of the nearest dataset above it with one that takes
// those below (zfsmScheduleOutPart), else the default; null when none of these is there.
function zfsmScheduleFollowed($zdataset, $jobs, $kind = 'zfsmScheduleSnapshotsOnly', $below = false) {
	$by = array_column(array_filter($jobs, $kind), null, 'dataset');
	for ($name = $zdataset; $name !== ''; $name = (string)substr($name, 0, (int)strrpos($name, '/'))) {
		if (isset($by[$name]) && ((!$below && $name === $zdataset) || zfsmScheduleOutPart($by[$name]) !== 'below')) return $by[$name];
	}
	return $by[''] ?? null;
}

// What following $job means for $zdataset ($below: for those below it), for the dialog's Default and Datasets, and Save's answer.
function zfsmScheduleFollowedText($job, $zdataset, $below = false) {
	if ($job === null) return 'Snapshot Every Dataset, which is off: no scheduled snapshots';
	$out = zfsmScheduleDefaultOutFollowed($job, $zdataset, 'no scheduled snapshots', $below);
	if ($out !== '') return $out;
	$whose = zfsmScheduleWhat($job);
	return $job['every'] === 'none' ? $whose.', None: no scheduled snapshots' : $whose.', '.zfsmScheduleWhen($job).'; it '.zfsmScheduleKeepText($job).zfsmScheduleLeaveOutBelow($job, $zdataset);
}

// What Settings' row of the default of $kind shows: it (an hourly one with Off's Starts At, which it doesn't use), or Off when there
// is none or schedules.json can't be read (the list under it says so).
function zfsmScheduleShown($kind = 'zfsmScheduleSnapshotsOnly') {
	$off = array('every' => 'off', 'dest' => '', 'server' => '', 'minute' => 0, 'hour' => 3, 'days' => range(0, 6), 'keep' => 0);
	$job = zfsmScheduleFollowed('', zfsmScheduleRead()['valid'] ?? array(), $kind);
	if ($job === null) return $off;
	return $job['every'] === 'hourly' ? array('minute' => $off['minute'], 'hour' => $off['hour']) + $job : zfsmScheduleMonthly($job) + $job;
}

// The record Save makes of what the page sent: None runs at no time, keeps all and has no note; an empty note is none.
function zfsmScheduleSnapshotRecord($zdataset, $every, $time, $days, $keep, $note = '') {
	$at = $every === 'none' ? array('minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0) : zfsmScheduleAt($every, $time, $days) + array('keep' => $keep);
	$note = $every === 'none' ? '' : trim($note);
	return array('id' => '00000000', 'dataset' => $zdataset, 'dest' => '', 'server' => '', 'every' => $every) + $at + ($note === '' ? array() : array('note' => $note));
}

// What the user fixes for Save to make $job (or $remove it), as zfsmScheduleWrong says it; None only for a dataset.
function zfsmScheduleSnapshotWrong($job, $remove) {
	if ($job['dataset'] !== '' && !zfsmValidDatasetName($job['dataset'])) return 'that is no dataset name';
	return $remove || ($job['every'] === 'none' && $job['dataset'] !== '') ? '' : zfsmScheduleWrong($job);
}

// Saves Snapshot Every Dataset ($zdataset '', with $leave_out: zfsmLeaveOutParse's) or a dataset's own in place (zfsmScheduleSnapshotPut),
// with $note for each snapshot it takes; 'off' or 'default' removes it. Nothing is taken now. As zfsmScheduleChange answers, and 'said'.
function zfsmScheduleSnapshotSave($zdataset, $every, $time, $days, $keep, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT, $leave_out = array(), $note = '') {
	$remove = $every === ($zdataset === '' ? 'off' : 'default');
	$job = zfsmScheduleLeaveOutSet(zfsmScheduleSnapshotRecord($zdataset, $every, $time, $days, $keep, $note), $zdataset === '' && !$remove ? $leave_out : array());
	$wrong = zfsmScheduleSnapshotWrong($job, $remove);
	if ($wrong !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$wrong, 'said' => '');
	// One zfsmScheduleCoverRead: a dataset's own must be one a run can take, and the answer counts what a schedule that runs takes.
	$listed = $remove || $every === 'none' ? null : zfsmScheduleCoverRead($cfg, $wait);
	$not = $zdataset === '' || $listed === null ? '' : zfsmScheduleSnapshotNot($zdataset, $listed);
	if ($not !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$not, 'said' => '');
	$after = array();
	$changed = zfsmScheduleSnapshotChange(function($all) use (&$job, $remove, $cfg) { return zfsmScheduleSnapshotPut($all, $job, $remove, $cfg); }, $after);
	if (!$changed['saved']) return $changed + array('said' => '');
	return $changed + array('said' => zfsmScheduleSnapshotSaid($job, $remove, $after, $listed, zfsmScheduleSavedNow($changed)));
}

// zfsmScheduleChange for snapshot records and copies under a dataset, $after as saved: one that goes or is None (it never runs)
// loses its count of runs with a problem.
function zfsmScheduleSnapshotChange($change, &$after = array()) {
	$stale = array();
	$changed = zfsmScheduleChange(function($before) use ($change, &$after, &$stale) {
		$after = $change($before);
		if (is_array($after)) $stale = array_keys(array_diff_key($before, $after) + array_filter($after, function($job) { return $job['every'] === 'none'; }));
		return $after;
	});
	if ($changed['saved']) foreach ($stale as $id) @unlink(zfsmScheduleStateFile($id));
	return $changed;
}

// $jobs once zfs renamed $from to $to, or destroyed it ($to ''): the schedules of it and below, Replicate repeats too, follow it, or go.
function zfsmScheduleOwnMoved($jobs, $from, $to) {
	$under = function($root) use ($jobs) { return array_filter($jobs, function($job) use ($root) { return zfsmUnderAny($job['dataset'], array($root)); }); };
	$moved = $under($from);
	// zfs made $to new: one at or under it is left by a dataset destroyed before, and gives way.
	$jobs = array_diff_key($jobs, $moved, $to === '' ? array() : $under($to));
	foreach ($to === '' ? array() : $moved as $id => $job) {
		$job['dataset'] = $to.substr($job['dataset'], strlen($from));
		$jobs[$id] = $job;
	}
	return $jobs;
}

// zfsmScheduleOwnMoved, saved. As zfsmScheduleChange answers, with 'before' and 'after' it (as it would leave them unsaved, null
// unread); 'why' '' when it has none.
function zfsmScheduleOwnMove($from, $to) {
	$move = function($jobs) use ($from, $to) { return zfsmScheduleOwnMoved($jobs, $from, $to); };
	$read = zfsmScheduleRead();
	if ($read !== null && $move($read['valid']) === $read['valid']) return array('saved' => false, 'why' => '', 'before' => $read['valid'], 'after' => $read['valid']);
	$before = $after = array();
	$changed = zfsmScheduleSnapshotChange(function($jobs) use ($move, &$before) { $before = $jobs; return $move($jobs); }, $after);
	if (!$changed['saved'] && $read === null) return $changed + array('before' => null, 'after' => null);
	if (!$changed['saved']) $after = $move($before = $read['valid']);
	return $changed + array('before' => $before, 'after' => $after);
}

// Once zfs renamed $from to $to, or destroyed it ($to ''), as $answer says: its own schedules follow (zfsmScheduleOwnMove), and on a
// rename a clash they meet ($cfg names the snapshots) and its copies (zfsmScheduleCopiesMove). $answer gains each that did not, and under said Leave Out's change, where folder copies go and whose dated versions stay.
function zfsmScheduleOwnFollow($answer, $from, $to, $cfg = array()) {
	// zfs renames a dataset to its own name by doing nothing.
	if ($from === $to || ($answer['failed'] && !($to !== '' && zfsmRenameLanded($from, $to)))) return $answer;
	$moved = zfsmScheduleOwnMove($from, $to);
	$left = $to === '' ? 'not removed ('.$moved['why'].'): Remove them in Settings'
		: 'not moved to '.$to.' ('.$moved['why'].'): Remove them in Settings and set them again under Actions, Schedules or Replicate';
	if ($moved['why'] !== '') $answer['failed']['Schedules of '.$from] = $moved['saved'] ? $moved['why'] : $left;
	if ($to === '') {
		if ($moved['saved'] || $moved['why'] === '') foreach (zfsmFolderGone($moved['before'], $moved['after'], $from) as $what => $said) $answer['said'][$what] = $said;
		return $answer;
	}
	if ($moved['before'] === null) {
		$answer['failed']['Copies of '.$from] = 'not renamed with it, as the schedules that say where they go could not be read';
		return $answer;
	}
	// Read once the repeats followed their copies: until then a Copy Under no longer leaves $to out (zfsmScheduleCopiesOwnRepeat).
	$after = $moved['after'];
	$copies = zfsmScheduleCopiesMove($from, $to, $moved['before'], $after, $cfg);
	$clash = $moved['saved'] ? zfsmScheduleNewClash($moved['before'], $after, $cfg) : '';
	if ($clash !== '') $answer['failed']['Schedules of '.$to] = 'moved with it, but '.$clash;
	foreach (zfsmScheduleLeaveOutMoved($moved['before'], $after, $from, $to) as $what => $said) $answer['said'][$what] = $said;
	// Copy Every Dataset to a Folder may have a line of Leave Out's (zfsmScheduleLeaveOutMoved) too, and one when no schedule moved.
	if ($moved['saved'] || $moved['why'] === '') foreach (zfsmFolderMoved($moved['before'], $after, $from, $to, $cfg) as $what => $said) {
		$answer['said'][$what] = isset($answer['said'][$what]) ? $answer['said'][$what].'; '.$said : $said;
	}
	foreach ($copies as $copy => $why) $answer['failed']['Copy '.$copy] = $why;
	return $answer;
}

// zfsmScheduleSnapshotPlace, or why it can't be (zfsmScheduleSnapshotCheck).
function zfsmScheduleSnapshotPut($jobs, &$job, $remove, $cfg) {
	$jobs = zfsmScheduleSnapshotPlace($jobs, $job, $remove);
	$why = $remove ? '' : zfsmScheduleSnapshotCheck($jobs, $job, $cfg);
	if ($why === '' && !$remove && zfsmScheduleRepeats($job['every'])) $why = zfsmSchedulePatternWhy($job, $cfg, time());
	return $why === '' ? $jobs : 'Nothing was saved: '.$why;
}

// $jobs with $job in place of its dataset's schedule of its kind (none with $remove), keeping that one's id and an hourly one's
// minute while no other there starts in it.
function zfsmScheduleSnapshotPlace($jobs, &$job, $remove) {
	$old = zfsmScheduleOwn($jobs, $job['dataset'], zfsmScheduleKindOf($job));
	$jobs = array_diff_key($jobs, $old);
	if ($remove) return $jobs;
	$was = reset($old);
	$job['id'] = $was ? $was['id'] : zfsmScheduleNewId($old + $jobs);
	if ($job['every'] === 'hourly') $job['minute'] = zfsmScheduleFreeMinute($jobs, $job, $was && $was['every'] === 'hourly' ? $was['minute'] : null);
	return $jobs + array($job['id'] => $job);
}

// Why $job, placed in $jobs, can't run beside the others there but $aside (still nearer, as zfsmScheduleShare reads them): one starts
// in its minute, or Snapshots Pattern names two runs alike. '' when it can.
function zfsmScheduleSnapshotCheck($jobs, $job, $cfg, $aside = array()) {
	$others = array_diff_key($jobs, array($job['id'] => 0));
	foreach (array_keys(array_intersect_key($others, $aside)) as $id) $others[$id]['every'] = 'none';
	$same = zfsmScheduleSame($others, $job);
	if ($same !== '') return $same;
	$clash = zfsmScheduleClash($job, $others, $cfg, time(), false);
	return $clash === '' ? '' : $clash.'; add the time to Snapshots Pattern';
}

// The first clash (zfsmScheduleSnapshotCheck) a schedule in $after has with one it did not clash with in $before (the same schedules by
// id before a change), with the schedule it stops; '' when none. One there before stays the owner's to change.
function zfsmScheduleNewClash($before, $after, $cfg) {
	foreach (array_intersect_key($after, $before) as $id => $job) {
		if (zfsmScheduleSnapshotCheck($after, $job, $cfg) === '') continue;
		// One other at a time, the rest set aside (None, still nearer): with all aside ('') it finds its own, which no caller changes.
		$check = function($jobs, $with) use ($id, $cfg) { return zfsmScheduleSnapshotCheck($jobs, $jobs[$id], $cfg, array_diff_key($jobs, array($id => 0, $with => 0))); };
		$own = array($check($after, ''), $check($before, ''));
		foreach (array_keys(array_diff_key($after, array($id => 0))) as $with) {
			$why = $check($after, $with);
			if (!in_array($why, array('', $own[0]), true) && in_array($check($before, $with), array('', $own[1]), true)) return 'for '.zfsmScheduleWhat($job).', '.$why;
		}
	}
	return '';
}

// Save's answer: what $job does now, with $jobs as saved; one that runs is counted in $listed, a cron line's next run from $now.
function zfsmScheduleSnapshotSaid($job, $remove, $jobs, $listed, $now) {
	if ($remove && $job['dataset'] === '') return 'Snapshot Every Dataset is off; the snapshots it took stay';
	if ($remove) return 'Saved: '.$job['dataset'].' follows '.zfsmScheduleFollowedText(zfsmScheduleFollowed($job['dataset'], $jobs), $job['dataset']);
	if ($job['every'] === 'none') return 'Saved: no scheduled snapshots of '.$job['dataset'].' and below, but for datasets with their own; the snapshots taken stay';
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	$count = ($unread !== '' && !$pools ? 'each dataset' : 'each of '.array_sum(array_map('count', $pools)).' dataset(s)').($job['dataset'] !== '' ? ' ('.zfsmScheduleWhose($job).')' : '');
	$leave = zfsmScheduleLeaveOutSaid($job, $jobs, $listed);
	return 'Saved: a snapshot of '.$count.' '.zfsmScheduleWhenNext($job, $now).'; it '.zfsmScheduleKeepText($job).($unread !== '' ? '; not every dataset could be read: '.$unread : '').($leave !== '' ? '. '.$leave : '')
		.zfsmScheduleOutSaid($job, zfsmScheduleFollowedText(zfsmScheduleFollowed($job['dataset'], $jobs, 'zfsmScheduleSnapshotsOnly', true), $job['dataset'], true));
}

// Takes $name of each of $datasets (one pool's) with $tag, the snapshots' or a copy's, and $note in one command; when that fails (one name taken
// fails all), one at a time; one that $name makes too long (zfsmValidSnapshotPart) is skipped. The datasets taken, each not taken with why.
function zfsmScheduleSnapshotTake($datasets, $name, $note = '', $tag = ZFSM_KEEP_SNAPSHOTS) {
	$long = array_values(array_filter($datasets, function($zdataset) use ($name) { return !zfsmValidSnapshotPart($name, $zdataset); }));
	$failed = array_map(function($zdataset) use ($name) { return $zdataset.'@'.$name.' (with its dataset and @ a name may be up to 255 long)'; }, $long);
	$datasets = array_values(array_diff($datasets, $long));
	if (!$datasets) return array(array(), $failed);
	$props = array_merge(array('-o', ZFSM_KEEP_TAG.'='.$tag), $note === '' ? array() : array('-o', ZFSM_SNAPSHOT_NOTE.'='.$note));
	$take = function($snapshots) use ($props) { return runProcess('zfs', array_merge(array('snapshot'), $props, $snapshots)); };
	$all = $take(array_map(function($zdataset) use ($name) { return $zdataset.'@'.$name; }, $datasets));
	if (($all['code'] ?? 1) === 0) return array($datasets, $failed);
	$taken = array();
	foreach ($datasets as $zdataset) {
		$one = $take(array($zdataset.'@'.$name));
		if (($one['code'] ?? 1) === 0) $taken[] = $zdataset;
		else $failed[] = $zdataset.'@'.$name.' ('.zfsmCommandError($one, 'zfs snapshot failed').')';
	}
	return array($taken, $failed);
}

// After a run took a snapshot of $taken (datasets of $pool): of each one's snapshots with the snapshots tag, up to ZFSM_KEEP_PER_RUN
// that $keep doesn't keep go (zfsmKeepPast, zfsmKeepRemove). Each that stayed, and why.
function zfsmScheduleSnapshotKeep($pool, $taken, $keep) {
	if (!zfsmKeepRules($keep) || !$taken) return array();
	$by = zfsmKeepSnapshotsOf($taken);
	if (is_string($by)) return array('the snapshots of '.$pool.' (they could not be read: '.$by.')');
	$stayed = array();
	foreach ($taken as $zdataset) {
		$stayed = array_merge($stayed, zfsmKeepRemove(zfsmKeepPast($by[$zdataset] ?? array(), $keep, ZFSM_KEEP_SNAPSHOTS), array(), zfsmKeepWhy($keep, 'its schedule')));
	}
	return $stayed;
}

// A snapshot run's start while the run before still goes is no problem for an hour (zfsmScheduleLockedSkip).
define('ZFSM_SCHEDULE_SNAPSHOT_GRACE', 3600);

// Cron's run of a snapshot schedule ($jobs: all of them, which share the datasets out): a snapshot of every dataset it covers, then its
// Keep; logged, and given to $notify. 0, or 1 after a problem.
function zfsmScheduleSnapshotRun($job, $jobs, $cfg, $now, $notify, $wait = ZFSM_SCHEDULE_COVER_WAIT) {
	return zfsmScheduleLockedRun($job, 'ZFS Snapshot', 'Scheduled snapshots not taken: ', $notify, function() use ($job, $jobs, $cfg, $now, $notify, $wait) {
		zfsmScheduleConvertRun($job, $notify);
		$made = zfsmScheduleSnapshotsTaken($job, $jobs, $cfg, $now, $wait);
		return zfsmScheduleSnapshotTell($job, $made[0], $made[1], $notify, 'ZFS Snapshot', false, $made[2] ?? null);
	}, ZFSM_SCHEDULE_SNAPSHOT_GRACE, $now);
}

// $run of $job (it tells its own result, and gives 0, or 1 after a problem) under the job's lock; $not starts what a run that can't
// start says. One at a time: a run still going at the next one's time stops that one (zfsmScheduleLockedSkip).
function zfsmScheduleLockedRun($job, $title, $not, $notify, $run, $grace, $now) {
	$file = zfsmScheduleLockFile($job['id']);
	$lock = zfsmJobLock($file);
	// A probe (zfsmJobRunning) that lets go within about a second is waited out; one held longer counts as a run still going.
	for ($try = 0; $lock === false && $try < 10; $try++) {
		usleep(100000);
		$lock = zfsmJobLock($file);
	}
	if ($lock === null) return zfsmScheduleSnapshotTell($job, $not.'the lock file could not be opened', true, $notify, $title);
	if ($lock === false) return zfsmScheduleLockedSkip($job, $title, $not, $notify, $file, $grace, $now);
	if (zfsmJobStopNow()) {
		zfsmJobUnlock($lock);
		return zfsmScheduleSnapshotTell($job, $not.ZFSM_JOBS_STOP_WHY, null, $notify, $title);
	}
	// Its time is this run's start, which the next start reads.
	@touch($file, $now);
	try {
		return $run();
	} finally {
		zfsmJobUnlock($lock);
	}
}

// A start while the run before still goes: skipped, no problem, until that run, which started at $file's time, has gone on $grace seconds.
// In clock minutes between the two starts ($now), as cron starts runs on the minute; one before that run's minute (a clock set back) counts at once.
function zfsmScheduleLockedSkip($job, $title, $not, $notify, $file, $grace, $now) {
	$minutes = intdiv($now, 60) - intdiv((int)@filemtime($file), 60);
	if ($minutes >= 0 && $minutes * 60 < $grace) {
		zfsmLog('Schedule '.$job['id'].': '.$not.'the run before is still going', LOG_NOTICE);
		$notify($title, zfsmNotifyText($not.'the run before is still going'), 'skipped');
		return 0;
	}
	return zfsmScheduleSnapshotTell($job, $not.'the run before is still going'.($minutes >= 0 ? ', '.(int)round($minutes / 60).' hour(s) after it started' : '').'. This run was skipped', true, $notify, $title);
}

// What a run took and kept, its problem (null when zfs read every pool and the default had none to take, or it only left out; zfsmUnchangedAll's), and
// its notification (zfsmScheduleSnapshotNotice); without one, as when there was none to take, the first is told.
function zfsmScheduleSnapshotsTaken($job, $jobs, $cfg, $now, $wait) {
	$name = zfsmNewSnapshotName($cfg, $now);
	$untaken = zfsmNewSnapshotNameWhy($name);
	if ($untaken !== '') return array('Scheduled snapshots not taken: '.$untaken, true);
	list($listed, $pools, $unread, $unchanged) = zfsmUnchangedCovered($job, $jobs, $cfg, $now, $wait);
	$all = zfsmUnchangedAll($job, $jobs, $cfg, $pools, $unread, $unchanged, 'Scheduled snapshots'.($job['dataset'] === '' ? '' : ' of '.$job['dataset']).' not taken: ');
	if ($all !== null) return $all;
	if (!$pools) return zfsmScheduleSnapshotNone($job, $jobs, $listed, $unread);
	$self = zfsmScheduleSnapshotSelf($job, $listed);
	$again = zfsmScheduleTakenBefore($cfg, $now, array_merge(...array_values($pools)), $listed);
	list($taken, $left, $failed, $stayed, $wrong) = zfsmScheduleSnapshotsEach($job, $pools, $again, $name);
	$commands = zfsmScheduleCommandsSaid($wrong);
	$count = 'Scheduled snapshots of '.$taken.' of '.($taken + count($failed) + $left);
	$of = ($job['dataset'] === '' ? '' : ' ('.zfsmScheduleWhose($job).')').' taken'.zfsmScheduleLeaveOutRan($listed, $job, $jobs);
	// Kept after a problem or an array stop too: zfsmUnchangedRead ignores it after the one, and a dataset without its snapshot is taken after the other.
	zfsmUnchangedKeep($job, $jobs, $cfg, $unchanged + zfsmUnchangedDid($pools, array_merge(...array_values($pools)), $now, '@'.$name));
	$same = zfsmUnchangedSaid($unchanged);
	return array($count.' dataset(s)'.$of.$commands.($same !== '' ? '. '.$same : '').zfsmScheduleTakenBeforeSaid($again).($self !== '' ? '. Not taken: '.$self : '')
		.($unread !== '' ? '. Not every dataset could be read: '.$unread : '').($failed ? '. Could not take '.zfsmKeepFirst($failed) : '')
		.($stayed ? '. '.zfsmKeepStayed('Keep', $stayed, 'run') : '').($left ? '. Stopped: '.ZFSM_JOBS_STOP_WHY.'. The next run takes the rest' : ''), zfsmScheduleTakenBeforeProblem($again, $taken, $self !== '' || $unread !== '' || $failed || $stayed || $wrong),
		zfsmScheduleSnapshotNotice($count.' datasets'.$of.$commands, $self === '' ? array() : array($job['dataset'] => $self), $failed, $stayed, $again, $unread, $wrong));
}

// $job's snapshots, named $name, of the datasets in $pools but $again, a pool at a time between its commands, then its Keep: how many it took, how many an
// array stop left, those it could not take, those its Keep could not remove, and each command that failed.
function zfsmScheduleSnapshotsEach($job, $pools, $again, $name) {
	$taken = $left = 0;
	$failed = $stayed = $wrong = array();
	foreach ($pools as $pool => $datasets) {
		$todo = array_values(array_diff($datasets, $again));
		if (!$todo) continue;
		// An array stop (zfsmJobStopping) leaves the pools after it to the next run; what came before is still told.
		list($made, $said) = zfsmScheduleCommandsAround($job, function() use ($todo, $name, $job) { return zfsmScheduleSnapshotTake($todo, $name, $job['note'] ?? ''); });
		$wrong = array_merge($wrong, $said);
		if ($made === null) {
			$left += count($todo);
			continue;
		}
		$taken += count($made[0]);
		$failed = array_merge($failed, $made[1]);
		$stayed = array_merge($stayed, zfsmScheduleSnapshotKeep($pool, $made[0], $job['keep']));
	}
	return array($taken, $left, $failed, $stayed, $wrong);
}

// A run's notification (zfsmScheduleRunNotice): $count; a line for why its own dataset was not taken ($self, by name) and each snapshot not taken
// ($failed), and for each its Keep could not remove ($stayed); those left out ($again), the datasets not read and what the failed commands ($wrong) printed.
function zfsmScheduleSnapshotNotice($count, $self, $failed, $stayed, $again, $unread, $wrong) {
	$before = function($items, $end) { return array_map(function($item) use ($end) { return (string)strstr($item, $end, true); }, $items); };
	$named = array('Not taken' => array_merge(array_keys($self), $before($failed, '@')), 'Keep could not remove' => $before($stayed, ' ('), 'Skipped' => $again);
	$untaken = array_merge(array_values($self), array_map(function($snapshot) { return 'Could not take '.$snapshot; }, $failed));
	$kept = array_map(function($snapshot) { return zfsmKeepStayed('Keep', array($snapshot), 'run'); }, $stayed);
	return zfsmScheduleCommandsNotice($wrong, true, $count, $named, 0, $unread !== '', array($untaken, $kept),
		array_values(array_filter(array(substr(zfsmScheduleTakenBeforeSaid($again), 2), $unread !== '' ? 'Not every dataset could be read: '.$unread : ''), 'strlen')));
}

// Why a dataset's own run, which took datasets below its dataset, did not take that one; '' when it did, was not read, leaves it out (zfsmScheduleOutSelf),
// or is the default.
function zfsmScheduleSnapshotSelf($job, $listed) {
	$row = zfsmScheduleListed($listed)[0][$job['dataset']] ?? null;
	return $row === null || zfsmScheduleOutSelf($job, $job['dataset']) ? '' : zfsmScheduleSkipped($job['dataset'], $row);
}

// A run that took nothing: why, and whether that is a problem. The default with nothing to take is no problem; a dataset's own
// schedule whose dataset no run can take asks for it to go, or for Take Over when that lifts what leaves it out; one of only those below: zfsmScheduleOutNone.
function zfsmScheduleSnapshotNone($job, $jobs, $listed, $unread) {
	if ($unread !== '') return array('Scheduled snapshots not taken: the datasets could not be read: '.$unread, true);
	if ($job['dataset'] === '') return array('Scheduled snapshots not taken: no pool has a dataset it takes', null);
	// A stopped array exports its pools: no problem, as for the default.
	$rows = zfsmScheduleListed($listed)[0];
	$not = 'Scheduled snapshots of '.$job['dataset'].' not taken: ';
	if (!isset($rows[explode('/', $job['dataset'])[0]])) return array($not.'its pool is not imported', null);
	if (isset($rows[$job['dataset']]) && zfsmScheduleOutSelf($job, $job['dataset'])) {
		list($why, $problem) = zfsmScheduleOutNone($job, $jobs, $listed);
		return array($not.$why, $problem);
	}
	return array($not.zfsmScheduleSnapshotNot($job['dataset'], $listed).'. '.zfsmTakeOverFix(zfsmTakeOverLiftsListed($job['dataset'], $listed)), true);
}

// Logs a run's $text and has $notify tell it, or $notice, under $title, as $news (zfsmScheduleNotifier); 1 for a problem. A null $problem (each caller says
// when) is told as 'skipped', and 'unchanged' (zfsmUnchangedAll) as itself: no run that works again.
function zfsmScheduleSnapshotTell($job, $text, $problem, $notify, $title = 'ZFS Snapshot', $news = false, $notice = null) {
	// A run an array stop ended (zfsmJobsStop) is no problem.
	if (zfsmJobStopping()) $problem = null;
	$type = $problem === 'unchanged' ? $problem : ($problem === null ? 'skipped' : ($problem ? 'warning' : 'normal'));
	zfsmLog('Schedule '.$job['id'].': '.$text, $type === 'warning' ? LOG_WARNING : LOG_NOTICE);
	$notify($title, zfsmNotifyText($text.'.'), $type, $news, $notice);
	return $type === 'warning' ? 1 : 0;
}
