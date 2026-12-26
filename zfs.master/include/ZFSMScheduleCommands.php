<?php
// The commands of a dataset's own snapshot schedule, run right before and right after its snapshots, such as docker stop and docker start:
// 'before' and 'after' on its record, a line each, as root.

// The most seconds a command may take, and an After during an array stop: with timeout's 5 to kill it, within zfsmJobsStop's grace.
define('ZFSM_SCHEDULE_COMMAND_WAIT', 300);
define('ZFSM_SCHEDULE_COMMAND_STOP', 8);
// What bash does ahead of the line: lets go of what the run holds open, as a program the line leaves running would keep the run's lock, and
// sets root's own PATH, which a run started by cron or a page lacks. timeout ends all the line started, also when this run is killed.
define('ZFSM_SCHEDULE_COMMAND_SHELL', 'for fd in /proc/self/fd/*; do fd=${fd##*/}; [ "$fd" -gt 2 ] && eval "exec $fd>&-"; done; '
	.'export HOME=/root PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin; cd /root 2>/dev/null || cd /; exec timeout -k 5 "$1" bash -c "$2"');

// $job with the commands Save got ($lines: before, after); an empty one is none, as each is with no repeat.
function zfsmScheduleCommandsSet($job, $lines) {
	if (!zfsmScheduleRepeats($job['every'])) return $job;
	return $job + array_filter(array('before' => trim($lines['before'] ?? ''), 'after' => trim($lines['after'] ?? '')), 'strlen');
}

function zfsmScheduleCommandsOf($job) {
	return array_intersect_key($job, array('before' => 0, 'after' => 0));
}

// Commands only on a dataset's own snapshot schedule that repeats, each as zfsmScheduleCommandsSet saves it: trimmed and not empty.
function zfsmScheduleCommandsValid($job) {
	$lines = zfsmScheduleCommandsOf($job);
	if ($lines === array()) return true;
	if (!zfsmScheduleSnapshotsOnly($job) || $job['dataset'] === '' || !zfsmScheduleRepeats($job['every'])) return false;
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

// $take (zfsmScheduleSnapshotTake's) between $job's commands: a Before that fails doesn't stop it, and After runs whatever they did. array(what $take
// gave, null when an array stop came before it; for each command that failed, a sentence, and what it printed, for the notification alone).
function zfsmScheduleCommandsAround($job, $take) {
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

// Runs $job's command $key: null when it has none or it did its work, else what went wrong and the last it printed ('' for nothing).
function zfsmScheduleCommandWrong($job, $key) {
	if (!isset($job[$key])) return null;
	$began = microtime(true);
	list($code, $why, $printed) = zfsmScheduleCommandRun($job[$key], $key === 'after' ? ZFSM_SCHEDULE_COMMAND_STOP : 0);
	zfsmDebug('Schedule '.$job['id'].': its '.ucfirst($key).' command ended in '.number_format(microtime(true) - $began, 3, '.', '').' s: '.($why !== '' ? $why : 'exit '.$code));
	if ($why === '' && $code === 0) return null;
	$said = 'The '.ucfirst($key).' command '.($why !== '' ? $why : 'failed (exit code '.$code.')');
	return array($said, $printed === '' ? '' : 'The '.ucfirst($key).' command printed: '.$printed);
}

// Runs $line, for $stop seconds at most once the array is stopping: array(its exit code, null when it was not seen; why it was cut short or
// did not start, else ''; the last it printed). Read until it exits, not until its output closes, which a program it leaves running keeps open.
function zfsmScheduleCommandRun($line, $stop) {
	$command = array('/bin/bash', '-c', ZFSM_SCHEDULE_COMMAND_SHELL, 'bash', (string)(ZFSM_SCHEDULE_COMMAND_WAIT + 10), $line);
	$process = @proc_open($command, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes, null, null, array('bypass_shell' => true));
	if (!is_resource($process)) return array(null, 'could not be started', '');
	stream_set_blocking($pipes[1], false);
	$until = microtime(true) + ($GLOBALS['zfsm_command_wait'] ?? ZFSM_SCHEDULE_COMMAND_WAIT);
	$printed = $cut = '';
	$stopping = false;
	do {
		if (zfsmJobStopping() && !$stopping) {
			$stopping = true;
			$until = min($until, microtime(true) + $stop);
		}
		if ($cut === '' && microtime(true) >= $until) {
			$cut = $stopping ? 'was stopped, as '.ZFSM_JOBS_STOP_WHY : 'did not end within '.intdiv(ZFSM_SCHEDULE_COMMAND_WAIT, 60).' minutes and was stopped';
			proc_terminate($process);
		}
		$status = proc_get_status($process);
		$new = (string)stream_get_contents($pipes[1], 65536);
		$printed = substr($printed.$new, -300);
		if ($status['running'] && $new === '') usleep(50000);
	} while ($status['running']);
	fclose($pipes[1]);
	proc_close($process);
	return array($cut !== '' ? null : ($status['signaled'] ? 128 + $status['termsig'] : $status['exitcode']), $cut, zfsmOneLine($printed));
}
