<?php
// Background jobs (scripts/rewrite.php, scripts/replicate.php): one per dataset at a time, each in a session of its own.

// One lock file per dataset and job, named by the dataset's guid: the lock follows a renamed dataset, and a long name can't make the file name too long.
// The file stays after a run, so two runs never lock different files for one dataset; a crashed run's lock goes with its process.
function zfsmJobLockFile($zdataset, $job) {
	return zfsmJobGuidLock(getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'guid'), $job);
}

// zfsmJobLockFile of the dataset zfs gave $guid; null when that is no guid.
function zfsmJobGuidLock($guid, $job) {
	return is_string($guid) && preg_match('/^[0-9]+$/D', $guid) ? zfsmJobDir($job).'/'.$guid.'.lock' : null;
}

// The folder of a job's locks. Tests set it in the environment, so the background script they start uses it too.
function zfsmJobDir($job) {
	$test_dir = getenv('ZFSM_TEST_JOB_DIR');
	return $test_dir ? rtrim($test_dir, '/').'/'.$job : '/var/run/zfs.master.'.$job;
}

function zfsmJobRunning($lock_file) {
	$handle = @fopen($lock_file, 'r');
	if ($handle === false) return false;
	$free = flock($handle, LOCK_SH | LOCK_NB);
	if ($free) flock($handle, LOCK_UN);
	fclose($handle);
	return !$free;
}

// The lock for this run: false when another run holds it, null when it can't be opened. Commands the run starts hold it too,
// so a dataset stays locked while its zfs runs, unless $children is false: then one left behind can't hold it.
function zfsmJobLock($lock_file, $children = true) {
	if (!is_dir(dirname($lock_file))) @mkdir(dirname($lock_file), 0700, true);
	$lock = @fopen($lock_file, $children ? 'c' : 'ce');
	if ($lock === false) return null;
	if (flock($lock, LOCK_EX | LOCK_NB)) return $lock;
	fclose($lock);
	return false;
}

function zfsmJobUnlock($lock) {
	flock($lock, LOCK_UN);
	fclose($lock);
}

// Starts scripts/<script> in a session of its own, so the job outlives the page that asked for it.
// Returns 'started' once it said so (it holds its lock by then, zfsmJobStarted), 'running' when another run holds the lock,
// or 'failed' with the first of what it printed.
function zfsmStartJob($script, $args, $lock_file) {
	$path = ($GLOBALS['docroot'] ?? '/usr/local/emhttp').'/plugins/zfs.master/scripts/'.$script;
	$php = $GLOBALS['zfsm_php'] ?? '/usr/bin/php';
	$launch = runProcess('setsid', array_merge(array('-f', $php, '-q', $path), $args));
	if (in_array('started', preg_split('/\R/', (string)($launch['output'] ?? '')), true)) return array('started', '');
	if ($lock_file !== null && zfsmJobRunning($lock_file)) return array('running', '');
	return array('failed', substr(zfsmOneLine($launch['output'] ?? ''), 0, 300));
}

// The job's side of zfsmStartJob: say "started", then let go of the pipe so the page is answered at once.
function zfsmJobStarted() {
	fwrite(STDOUT, "started\n");
	fflush(STDOUT);
	fclose(STDIN);
	fclose(STDOUT);
	fclose(STDERR);
	// Reopened on /dev/null they take fds 0-2 again, so nothing opened later is written to as stdout or stderr.
	$GLOBALS['zfsm_stdio'] = array(fopen('/dev/null', 'r'), fopen('/dev/null', 'w'), fopen('/dev/null', 'w'));
}

// The runs an array stop ends (zfsmJobsStop), as /proc/<pid>/cmdline names their scripts; Rewrite and Convert finish as they would.
define('ZFSM_JOBS_STOPPED', '~/plugins/zfs\.master/scripts/(schedule\.php\x00(run|now)|replicate\.php|replica-serve\.php)\x00~');
// Why a scheduled run or Replicate logs that it stopped (zfsmJobsStop).
define('ZFSM_JOBS_STOP_WHY', 'the array is stopping');
// zfsmJobsStop's grace, and the 5 seconds after it, fit event/stopping's 30.
define('ZFSM_JOBS_STOP_GRACE', 20);

// Unraid's stopping event (event/stopping, scripts/schedule.php stop): each run and its commands get SIGUSR1 (zfsmJobStoppable), and
// what is left of them after $grace seconds is killed, logged. 0, or 1 when one was killed.
function zfsmJobsStop($grace = ZFSM_JOBS_STOP_GRACE) {
	// SIGUSR1 and SIGKILL as Linux numbers them: pcntl, which names them, may not be loaded here.
	$left = zfsmJobHolders();
	foreach ($left as $pid) posix_kill($pid, 10);
	$left = zfsmJobsLeft($left, $grace);
	if ($left === array()) return 0;
	foreach ($left as $pid) posix_kill($pid, 9);
	// Unraid releases the pools next: what was killed gets time to go first.
	$still = array_intersect($left, zfsmJobsLeft($left, 5));
	zfsmLog(zfsmJobsKilledSaid(count($left), count($still), $grace));
	return 1;
}

// zfsmJobsStop's grace for a stop that began at $began (microtime(true)) and has waited since, as for an update to install.
function zfsmJobsStopGrace($began) {
	return max(0, ZFSM_JOBS_STOP_GRACE - max(0, (int)(microtime(true) - $began)));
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

// The processes of the runs ZFSM_JOBS_STOPPED names that hold a job lock (zfsmJobDir), and the commands below them that hold it too
// (zfsmJobLock; ssh closes it); $known stay among them once their script has ended. A page that holds a lock is not one of them.
function zfsmJobHolders($known = array()) {
	// /proc names a file by its real path, so a link on the way (such as /var/run to /run) is followed here too.
	$base = zfsmJobDir('');
	$dir = dirname($base.'-');
	$prefix = (realpath($dir) ?: $dir).substr($base, strlen($dir));
	$parents = array();
	foreach (glob('/proc/[0-9]*/fd/*', GLOB_NOSORT) ?: array() as $fd) {
		$file = (string)@readlink($fd);
		$pid = (int)explode('/', $fd)[2];
		if (isset($parents[$pid]) || substr($file, -5) !== '.lock' || strpos($file, $prefix) !== 0) continue;
		// stat's fourth field, after the name in parentheses, which may hold any character.
		$stat = (string)@file_get_contents('/proc/'.$pid.'/stat');
		$parents[$pid] = (int)(explode(' ', (string)substr($stat, (int)strrpos($stat, ')') + 2))[1] ?? 0);
	}
	$ours = array();
	foreach ($parents as $pid => $parent) {
		if (in_array($pid, $known, true) || preg_match(ZFSM_JOBS_STOPPED, (string)@file_get_contents('/proc/'.$pid.'/cmdline'))) $ours[$pid] = true;
	}
	for ($more = true; $more; ) {
		$more = false;
		foreach ($parents as $pid => $parent) if (!isset($ours[$pid]) && isset($ours[$parent])) $ours[$pid] = $more = true;
	}
	return array_keys($ours);
}

// For a run zfsmJobsStop ends: SIGUSR1 sets zfsmJobStopping in place of ending PHP, so the run's finally blocks still run. Without
// pcntl it ends PHP at once.
function zfsmJobStoppable() {
	if (!function_exists('pcntl_async_signals')) return;
	pcntl_async_signals(true);
	pcntl_signal(SIGUSR1, function() { $GLOBALS['zfsm_stopping'] = true; });
}

// Whether zfsmJobsStop has asked this run to end (zfsmJobStoppable).
function zfsmJobStopping() {
	return ($GLOBALS['zfsm_stopping'] ?? false) === true;
}

// For a run that has just taken its lock: whether to give it back unused, as an array stop asked it to end, or the array is stopping
// already and zfsmJobsStop may have looked before the lock was taken. zfsmJobStopping says so from then on.
function zfsmJobStopNow() {
	if (zfsmArrayWhyNot(zfsmArrayVar()) === ZFSM_ARRAY_NOT['Stopping']) $GLOBALS['zfsm_stopping'] = true;
	return zfsmJobStopping();
}
