<?php
// When a script starts it: another script's start of a schedule (scripts/schedule.php call), with Run Now's checks (zfsmScheduleStartNow).

// Why $job, when a script starts it, never runs: its start refuses a Snapshots Pattern with no seconds (zfsmScheduleStartNow). '' when not.
function zfsmScheduleCalledClash($job, $cfg, $now) {
	return $job['every'] === 'called' && !zfsmNewSnapshotNameHasSeconds($cfg, $now) ? 'a script starts this schedule only when Snapshots Pattern has seconds' : '';
}

// scripts/schedule.php call: another script's start of schedule $id at $now (zfsmScheduleStartNow), or with $wait its run waited for
// (zfsmScheduleCallRun); array(exit code, what to print).
function zfsmScheduleCall($id, $cfg, $now, $wait = false) {
	$start = $wait ? 'zfsmScheduleStartWhyNot' : 'zfsmScheduleStartNow';
	$why = $start($id, $cfg, $now, 'called', $clashed);
	// A script can't try again as a name clash asks: this waits and tries once more.
	if ($clashed) {
		sleep(ZFSM_SCHEDULE_AGAIN);
		$now = time();
		$why = $start($id, $cfg, $now, 'called');
	}
	list($why, $answer) = $why === '' && $wait ? zfsmScheduleCallRun($id, $now) : array($why, array(0, ZFSM_SCHEDULE_BY['called']['said']));
	if ($why !== '') {
		zfsmScheduleCallRefused($id, $why);
		return array(1, 'Not started: '.$why);
	}
	// Returns no sooner than the next second, so the next schedule a script starts gets another snapshot name, whether or not this run holds
	// its lock yet.
	$left = $now + 1 - microtime(true);
	if ($left > 0) usleep((int)ceil($left * 1000000));
	return $answer;
}

// The run a call with --wait starts: scripts/schedule.php called, as zfsmScheduleStartNow starts it, and waited for (zfsmRunJob).
// array(why it did not start, else ''; array(exit code, what to print)).
function zfsmScheduleCallRun($id, $now) {
	list($started, $code, $printed) = zfsmRunJob('schedule.php', array('called', $id, (string)$now));
	if (!$started) return array(zfsmScheduleNotLaunched($printed), null);
	if ($code === 0) return array('', array(0, 'Ended: /var/log/zfs.master.log has its result, and Schedule Notifications in Settings says which are notified'));
	$said = array(ZFSM_SCHEDULE_CALL_STOPPED => 'Ended early, as the array is stopping: /var/log/zfs.master.log says what it did',
		ZFSM_SCHEDULE_CALL_UNDONE => 'Ended, but not all of it was done: /var/log/zfs.master.log says why');
	return array('', array(1, $said[$code] ?? 'Ended with a problem: /var/log/zfs.master.log says why'));
}

// A script's run that an array stop ended (zfsmJobStopping), whatever it returned (zfsmRunReplicate's 1, zfsmScheduleSnapshotTell's 0),
// or that left work undone with no problem (zfsmJobToldTypes): not done, for a call that waits.
define('ZFSM_SCHEDULE_CALL_STOPPED', 3);
define('ZFSM_SCHEDULE_CALL_UNDONE', 4);

// A call of schedule $id that did not start, $why: logged, and told as a problem of its runs (zfsmScheduleNotifier); with no such
// schedule, or schedules.json unread, told each time unless Schedule Notifications is Off.
function zfsmScheduleCallRefused($id, $why) {
	$known = zfsmScheduleId($id);
	$label = $known ? 'schedule '.$id : 'a schedule';
	zfsmLog(ucfirst($label).' not started by a script: '.$why);
	$job = $known ? (zfsmScheduleRead()['valid'][$id] ?? null) : null;
	$said = 'A script asked for a run of '.($job !== null ? zfsmScheduleWhat($job) : $label).', but it did not start: '.zfsmSafeText($why);
	if ($job !== null) zfsmScheduleNotifier($id)('ZFS Schedule', $said, 'warning');
	elseif (!zfsmScheduleNotifyHow(zfsmScheduleNotifyLevel(), false)[1]) zfsnotify('ZFS Schedule', $said, '', 'warning');
}

// A script's run (scripts/schedule.php called, zfsmScheduleCall): cron's, told as Schedule Notifications says; its exit code is
// ZFSM_SCHEDULE_CALL_STOPPED when an array stop ended it, 1 when it told a problem, ZFSM_SCHEDULE_CALL_UNDONE when it left work undone
// with none.
function zfsmScheduleRunByScript($id, $cfg, $now) {
	zfsmLog('Schedule '.$id.': started by a script', LOG_NOTICE);
	zfsmJobTold(null);
	$code = zfsmScheduleRun($id, $cfg, $now);
	if (zfsmJobStopping()) return ZFSM_SCHEDULE_CALL_STOPPED;
	if ($code !== 0) return $code;
	$told = zfsmJobToldTypes();
	if (array_diff($told, array('normal', 'skipped'))) return 1;
	return in_array('skipped', $told, true) ? ZFSM_SCHEDULE_CALL_UNDONE : 0;
}
