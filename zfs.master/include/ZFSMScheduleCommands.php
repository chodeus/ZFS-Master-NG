<?php
// The commands of a dataset's own schedule of snapshots or of copies under a dataset, run right before and right after its snapshots, such as
// docker stop and docker start: 'before' and 'after' on its record, a line each, as root.

// The most seconds a command may take, what an After gets once the array is stopping, and what one asked to end has before it is killed: a
// Before and an After cut short in an array stop take less than zfsmJobsStop's grace.
define('ZFSM_SCHEDULE_COMMAND_WAIT', 300);
define('ZFSM_SCHEDULE_COMMAND_STOP', 8);
define('ZFSM_SCHEDULE_COMMAND_KILL', 4);
// bash first closes what the run holds open, as its lock, and sets root's PATH, which cron and a page lack. A program the line leaves running prints to
// tee, which outlives the run: a closed pipe would end it. timeout puts what the line starts in one group, which it ends itself if this run is killed.
define('ZFSM_SCHEDULE_COMMAND_SHELL', 'for fd in /proc/self/fd/*; do fd=${fd##*/}; [ "$fd" -gt 2 ] && eval "exec $fd>&-"; done; '
	.'export HOME=/root PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin; cd /root 2>/dev/null || cd /; '
	.'exec > >(exec tee -p /dev/null) 2>&1; exec timeout -k 5 "$1" bash -c "$2"');

// $job with the commands Save got ($lines: before, after); an empty one is none, as each is with no repeat or one that takes no snapshots.
function zfsmScheduleCommandsSet($job, $lines) {
	if (!zfsmScheduleRepeats($job['every']) || !zfsmSchedulePatterned($job)) return $job;
	return $job + array_filter(array('before' => trim($lines['before'] ?? ''), 'after' => trim($lines['after'] ?? '')), 'strlen');
}

function zfsmScheduleCommandsOf($job) {
	return array_intersect_key($job, array('before' => 0, 'after' => 0));
}

// Whether $job is a dataset's own schedule of snapshots or of copies under a dataset, and repeats: what may have commands, or Convert New Folders.
function zfsmScheduleOwnRepeats($job) {
	return (zfsmScheduleSnapshotsOnly($job) || zfsmScheduleCopiesUnder($job)) && $job['dataset'] !== '' && zfsmScheduleRepeats($job['every']);
}

// Commands only where zfsmScheduleOwnRepeats, each as zfsmScheduleCommandsSet saves it: trimmed and not empty.
function zfsmScheduleCommandsValid($job) {
	$lines = zfsmScheduleCommandsOf($job);
	if ($lines === array()) return true;
	if (!zfsmScheduleOwnRepeats($job)) return false;
	foreach ($lines as $line) {
		if (!is_string($line) || $line !== trim($line) || zfsmScheduleCommandWhy($line) !== '') return false;
	}
	return true;
}

// Why $line can't be a command here; '' when it can. Text that is no UTF-8 matches no /u, so is refused by its length.
function zfsmScheduleCommandWhy($line) {
	if (preg_match('/[\x00-\x1F\x7F]/', $line) === 1) return 'write the command on one line, with no tabs or other control characters';
	return preg_match('/^.{1,1000}$/Du', $line) === 1 ? '' : 'keep the command to 1000 characters or fewer';
}

// What zfsmScheduleWrong asks of $job's commands; '' when it has none or each can run.
function zfsmScheduleCommandsWrong($job) {
	$wrong = array();
	foreach (zfsmScheduleCommandsOf($job) as $key => $line) {
		$why = zfsmScheduleCommandWhy($line);
		if ($why !== '') $wrong[] = 'under '.ucfirst($key).', '.$why;
	}
	return implode('; ', $wrong);
}

// zfsmScheduleCommandsBetween, with no other schedule's commands at the same time; neither command runs when an array stop came first.
function zfsmScheduleCommandsAround($job, $take) {
	$lock = zfsmScheduleCommandsLock($job);
	try {
		return zfsmJobStopping() ? array(null, array()) : zfsmScheduleCommandsBetween($job, $take);
	} finally {
		if ($lock !== null) zfsmJobUnlock($lock);
	}
}

// Waits, until an array stop, for the one lock of all schedules' commands: two may stop the same program, and the first to end would start it as the
// other takes its snapshots. null when $job has none, or it can't be had.
function zfsmScheduleCommandsLock($job) {
	if (zfsmScheduleCommandsOf($job) === array()) return null;
	while (($lock = zfsmJobLock(zfsmJobDir('schedule').'/commands.lock', false)) === false && !zfsmJobStopping()) usleep(200000);
	return $lock ?: null;
}

// $take (zfsmScheduleSnapshotTake's) between $job's commands: a Before that fails doesn't stop it, and After runs whatever they did. array(what $take
// gave, null when an array stop came before it; zfsmScheduleCommandWrong's for each command that failed).
function zfsmScheduleCommandsBetween($job, $take) {
	$before = zfsmScheduleCommandWrong($job, 'before');
	$took = $after = null;
	try {
		if (!zfsmJobStopping()) $took = $take();
	} finally {
		$after = zfsmScheduleCommandWrong($job, 'after');
	}
	if ($before && !empty($took[0])) $before[0] .= ', so files may have been in use as the snapshots were taken';
	if ($after && isset($job['before'])) $after[0] .= ', so what Before stopped may still be stopped';
	return array($took, array_values(array_filter(array($before, $after))));
}

// Runs $job's command $key: null when it has none or it did its work, else array(what went wrong; the last it printed, for the notification alone, or '';
// whether each such run is told, as a failed After is: a program may be left stopped).
function zfsmScheduleCommandWrong($job, $key) {
	if (!isset($job[$key])) return null;
	$began = microtime(true);
	list($code, $why, $printed) = zfsmScheduleCommandRun($job[$key], $key === 'after' ? ZFSM_SCHEDULE_COMMAND_STOP : 0);
	zfsmDebug('Schedule '.$job['id'].': its '.ucfirst($key).' command ended in '.number_format(microtime(true) - $began, 3, '.', '').' s: '.($why !== '' ? $why : 'exit '.$code));
	if ($why === '' && $code === 0) return null;
	$said = 'The '.ucfirst($key).' command '.($why !== '' ? $why : 'failed (exit code '.$code.')');
	return array($said, $printed === '' ? '' : 'The '.ucfirst($key).' command printed: '.$printed, $key === 'after');
}

// For copies under a dataset with commands, zfsmRunReplicate's 'takes', null without: the first copy's run to have its lock runs them, around $name of its
// dataset and of each of $left, those after it. Fills $taken and $failed (zfsmScheduleCommandsTake) and takes from $taken the dataset it answers for.
function zfsmScheduleCommandsTaker($job, $name, $notify, &$left, &$taken, &$failed) {
	if (zfsmScheduleCommandsOf($job) === array()) return null;
	return function($zdataset) use ($job, $name, $notify, &$left, &$taken, &$failed) {
		if ($taken === null) list($taken, $failed) = zfsmScheduleCommandsTake($job, array_merge(array($zdataset), $left), $name, $notify);
		if (zfsmJobStopping()) return ZFSM_JOBS_STOP_WHY;
		$why = $taken[$zdataset];
		unset($taken[$zdataset]);
		return $why;
	};
}

// $name of each of $datasets taken between $job's commands: array(for each, '' or why it could not be; zfsmScheduleCommandsTellNow's failed commands).
function zfsmScheduleCommandsTake($job, $datasets, $name, $notify) {
	list($made, $wrong) = zfsmScheduleCommandsAround($job, function() use ($job, $datasets, $name) { return zfsmScheduleSnapshotTake($datasets, $name, '', zfsmKeepTag($job['server'], $job['dest'])); });
	$taken = array_fill_keys($made[0] ?? array(), '');
	// Each reads 'dataset@name (why)'.
	foreach ($made[1] ?? array() as $not) $taken[strstr($not, '@', true)] = substr(strstr($not, ' ('), 2, -1);
	return array($taken, zfsmScheduleCommandsTellNow($job, $wrong, $notify));
}

// Logs and tells copies' failed commands ($wrong: zfsmScheduleCommandsBetween's) before the copies are sent, which can take hours, when After is one:
// a program may be left stopped. $wrong, with 'told' for its "told each time" once $notify (zfsmScheduleNotifier's) needs no more.
function zfsmScheduleCommandsTellNow($job, $wrong, $notify) {
	if (zfsmJobStopping() || !in_array(true, array_column($wrong, 2), true)) return $wrong;
	$said = 'Scheduled copies of '.$job['dataset'].' and below: still running'.zfsmScheduleCommandsSaid($wrong);
	zfsmLog('Schedule '.$job['id'].': '.$said, LOG_WARNING);
	if (!$notify('ZFS Replication', zfsmNotifyText($said.'.'), 'now', false, array($said, array_filter(array_column($wrong, 1), 'strlen')))) return $wrong;
	return array_map(function($command) { return array($command[0], $command[1], $command[2] ? 'told' : false); }, $wrong);
}

// Removes $name of each of $taken (zfsmScheduleCommandsTake's) that no copy's run got, as a copy that doesn't start leaves none. An array stop
// has no time for that: they stay for Keep, as those a check holds do.
function zfsmScheduleCommandsDrop($taken, $name) {
	foreach (array_keys($taken ?? array(), '', true) as $zdataset) {
		if (zfsmJobStopping()) return;
		runProcess('zfs', array('destroy', $zdataset.'@'.$name));
	}
}

// What a run's text says of the commands that failed ($wrong: zfsmScheduleCommandsBetween's), after what it took or copied.
function zfsmScheduleCommandsSaid($wrong) {
	return implode('', array_map(function($command) { return '. '.$command[0]; }, $wrong));
}

// A run's notification (zfsmScheduleRunNotice's arguments) with $wrong: what each printed, first of its lines, and that it is told each time after a
// failed After, or 'told' when that was told already (zfsmScheduleCommandsTellNow) and the run had no $other problem.
function zfsmScheduleCommandsNotice($wrong, $other, $count, $named, $held, $unread, $kinds, $reasons) {
	array_unshift($kinds, array_filter(array_column($wrong, 1), 'strlen'));
	$each = array_filter(array_column($wrong, 2));
	return zfsmScheduleRunNotice($count, $named, $held, $unread, $kinds, $reasons) + ($each ? array(2 => $other || in_array(true, $each, true) ? true : 'told') : array());
}

// Runs $line, for $stop seconds at most once the array is stopping: array(its exit code, null when it was not seen; why it was cut short or
// did not start, else ''; the last it printed).
function zfsmScheduleCommandRun($line, $stop) {
	$command = array('/bin/bash', '-c', ZFSM_SCHEDULE_COMMAND_SHELL, 'bash', (string)(ZFSM_SCHEDULE_COMMAND_WAIT + 10), $line);
	$process = @proc_open($command, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, null, null, array('bypass_shell' => true));
	if (!is_resource($process)) return array(null, 'could not be started', '');
	stream_set_blocking($pipes[1], false);
	$until = microtime(true) + ($GLOBALS['zfsm_command_wait'] ?? ZFSM_SCHEDULE_COMMAND_WAIT);
	$printed = $cut = '';
	$stopping = false;
	while ($cut === '' && ($status = proc_get_status($process))['running']) {
		if (zfsmJobStopping() && !$stopping) {
			$stopping = true;
			$until = min($until, microtime(true) + $stop);
		}
		if (microtime(true) >= $until) $cut = zfsmScheduleCommandCut($process, $status['pid'], $stopping);
		$new = (string)stream_get_contents($pipes[1], 65536);
		$printed = substr($printed.$new, -300);
		if ($new === '') usleep(50000);
	}
	// The last of it may still be in tee, which closes its end only once no program the line left running has it open.
	for ($until = microtime(true) + 0.5; !feof($pipes[1]) && microtime(true) < $until; usleep(10000)) $printed = substr($printed.stream_get_contents($pipes[1], 65536), -300);
	fclose($pipes[1]);
	proc_close($process);
	return array($cut !== '' ? null : ($status['signaled'] ? 128 + $status['termsig'] : $status['exitcode']), $cut, zfsmOneLine($printed));
}

// Ends $process (timeout, $pid) and its group: asked to, then killed. One stuck on a disk or a dead share outlives that, as does a program in a group
// of its own, such as under a timeout in the line. Why, for the run to say.
function zfsmScheduleCommandCut($process, $pid, $stopping) {
	proc_terminate($process);
	for ($until = microtime(true) + ZFSM_SCHEDULE_COMMAND_KILL; posix_kill(-$pid, 0) && microtime(true) < $until; usleep(50000)) proc_get_status($process);
	posix_kill(-$pid, 9);
	return $stopping ? 'was stopped, as '.ZFSM_JOBS_STOP_WHY : 'did not end within '.intdiv(ZFSM_SCHEDULE_COMMAND_WAIT, 60).' minutes and was stopped';
}
