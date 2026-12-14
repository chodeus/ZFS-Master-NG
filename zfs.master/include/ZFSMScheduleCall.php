<?php
// When a script starts it: another script's start of a schedule (scripts/schedule.php call), with Run Now's checks (zfsmScheduleStartNow).

// Why $job, when a script starts it, never runs: its start refuses a Snapshots Pattern with no seconds (zfsmScheduleStartNow). '' when not.
function zfsmScheduleCalledClash($job, $cfg, $now) {
	return $job['every'] === 'called' && !zfsmNewSnapshotNameHasSeconds($cfg, $now) ? 'a script starts this schedule only when Snapshots Pattern has seconds' : '';
}

// scripts/schedule.php call: another script's start of schedule $id at $now (zfsmScheduleStartNow); array(exit code, what to print).
function zfsmScheduleCall($id, $cfg, $now) {
	$why = zfsmScheduleStartNow($id, $cfg, $now, 'called', $clashed);
	// A script can't try again as a name clash asks: this waits and tries once more.
	if ($clashed) {
		sleep(ZFSM_SCHEDULE_AGAIN);
		$now = time();
		$why = zfsmScheduleStartNow($id, $cfg, $now, 'called');
	}
	if ($why !== '') {
		zfsmScheduleCallRefused($id, $why);
		return array(1, 'Not started: '.$why);
	}
	// Returns in the next second, so the next schedule a script starts gets another snapshot name: this run holds its lock only later.
	$left = $now + 1 - microtime(true);
	if ($left > 0) usleep((int)ceil($left * 1000000));
	return array(0, ZFSM_SCHEDULE_BY['called']['said']);
}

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

// A script's run (scripts/schedule.php called, zfsmScheduleCall): cron's, told as Schedule Notifications says.
function zfsmScheduleRunByScript($id, $cfg, $now) {
	zfsmLog('Schedule '.$id.': started by a script', LOG_NOTICE);
	return zfsmScheduleRun($id, $cfg, $now);
}
