<?php
// scripts/schedule.php stop loads this and ZFSMLog.php before it waits for an update to install (include/ZFSMInstallLock.php): they
// load nothing else and call only PHP and each other, so no file they need can be one being replaced.

// The folder of a job's locks. Tests set it in the environment, so the background script they start uses it too.
function zfsmJobDir($job) {
	$test_dir = getenv('ZFSM_TEST_JOB_DIR');
	return $test_dir ? rtrim($test_dir, '/').'/'.$job : '/var/run/zfs.master.'.$job;
}

// The runs an array stop ends (zfsmJobsStop), as /proc/<pid>/cmdline names their scripts. Convert and Rollback run in their page: zfsmJobHolders.
define('ZFSM_JOBS_STOPPED', '~/plugins/zfs\.master/scripts/(schedule\.php\x00(run|now|called)|replicate\.php|replica-serve\.php|rewrite\.php)\x00~');

// Unraid's stopping event (event/stopping): each run and its commands get SIGUSR1 (zfsmJobStoppable), and what is left of them after
// $grace seconds is killed, logged. 0, or 1 when one was killed.
function zfsmJobsStop($grace = 20) {
	// SIGUSR1 and SIGKILL as Linux numbers them: pcntl, which names them, may not be loaded here.
	$left = zfsmJobHolders();
	foreach ($left as $pid) posix_kill($pid, 10);
	$left = zfsmJobsLeft($left, $grace);
	if ($left === array()) return 0;
	foreach ($left as $pid) posix_kill($pid, 9);
	// Unraid releases the pools next: what was killed gets time to go first.
	zfsmLog(zfsmJobsKilledSaid(count($left), count(array_intersect($left, zfsmJobsLeft($left, 5))), $grace));
	return 1;
}

// zfsmJobsStop's line for $killed processes, $still of them not gone 5 seconds later (a zfs stuck on a disk outlives SIGKILL).
function zfsmJobsKilledSaid($killed, $still, $grace) {
	$said = 'Array stop: '.$killed.' process(es) of ZFS Master NG runs had not ended after '.$grace.' seconds, so they were killed';
	return $still === 0 ? $said : $said.'; '.$still.($still === 1 ? ' was' : ' were').' still ending 5 seconds later and may keep a pool from being released';
}

// What is left of $pids (zfsmJobHolders) after up to $seconds.
function zfsmJobsLeft($pids, $seconds) {
	for ($until = microtime(true) + $seconds; ($pids = zfsmJobHolders($pids)) !== array() && microtime(true) < $until; ) usleep(200000);
	return $pids;
}

// The processes of the runs ZFSM_JOBS_STOPPED names that hold a job lock (zfsmJobDir), and the commands below them that hold it too (zfsmJobLock; ssh
// closes it); $known stay among them once their script has ended. A page that holds a lock is not one, but the commands it runs for Convert or Rollback are.
function zfsmJobHolders($known = array()) {
	// /proc names a file by its real path, so a link on the way (such as /var/run to /run) is followed here too.
	$base = zfsmJobDir('');
	$dir = dirname($base.'-');
	$prefix = (realpath($dir) ?: $dir).substr($base, strlen($dir));
	$parents = $converting = array();
	foreach (glob('/proc/[0-9]*/fd/*', GLOB_NOSORT) ?: array() as $fd) {
		$file = (string)@readlink($fd);
		$pid = (int)explode('/', $fd)[2];
		if (isset($parents[$pid]) || substr($file, -5) !== '.lock' || strpos($file, $prefix) !== 0) continue;
		// stat's fourth field, after the name in parentheses, which may hold any character.
		$stat = (string)@file_get_contents('/proc/'.$pid.'/stat');
		$parents[$pid] = (int)(explode(' ', (string)substr($stat, (int)strrpos($stat, ')') + 2))[1] ?? 0);
		if (strpos($file, $prefix.'convert/') === 0) $converting[$pid] = true;
	}
	$ours = array();
	foreach ($parents as $pid => $parent) {
		if (in_array($pid, $known, true) || isset($converting[$pid], $parents[$parent]) || preg_match(ZFSM_JOBS_STOPPED, (string)@file_get_contents('/proc/'.$pid.'/cmdline'))) $ours[$pid] = true;
	}
	for ($more = true; $more; ) {
		$more = false;
		foreach ($parents as $pid => $parent) if (!isset($ours[$pid]) && isset($ours[$parent])) $ours[$pid] = $more = true;
	}
	return array_keys($ours);
}
