<?php
// Background jobs (scripts/rewrite.php, scripts/replicate.php): one per dataset at a time, each in a session of its own.
require_once __DIR__.'/ZFSMJobsStop.php';

// One lock file per dataset and job, named by the dataset's guid: the lock follows a renamed dataset, and a long name can't make the file name too long.
// The file stays after a run, so two runs never lock different files for one dataset; a crashed run's lock goes with its process.
function zfsmJobLockFile($zdataset, $job) {
	return zfsmJobGuidLock(getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'guid'), $job);
}

// zfsmJobLockFile of the dataset zfs gave $guid; null when that is no guid.
function zfsmJobGuidLock($guid, $job) {
	return is_string($guid) && preg_match('/^[0-9]+$/D', $guid) ? zfsmJobDir($job).'/'.$guid.'.lock' : null;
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
// so a dataset stays locked while its zfs runs, unless $children is false: then one left behind can't hold it. $how LOCK_SH: beside others that share it.
function zfsmJobLock($lock_file, $children = true, $how = LOCK_EX) {
	if (!is_dir(dirname($lock_file))) @mkdir(dirname($lock_file), 0700, true);
	$lock = @fopen($lock_file, $children ? 'c' : 'ce');
	if ($lock === false) return null;
	if (flock($lock, $how | LOCK_NB)) return $lock;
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
	$launch = runProcess('setsid', array_merge(array('-f'), zfsmJobCommand($script, $args)));
	if (zfsmJobSaidStarted($launch)) return array('started', '');
	if ($lock_file !== null && zfsmJobRunning($lock_file)) return array('running', '');
	return array('failed', zfsmJobPrinted($launch));
}

// Runs scripts/<script> as zfsmStartJob starts it, in a session of its own, so it outlives a caller that is stopped, and waits for its
// end (setsid -w): array(whether it said it started, its exit code, the first of what it printed).
function zfsmRunJob($script, $args) {
	$run = runProcess('setsid', array_merge(array('-w'), zfsmJobCommand($script, $args)));
	return array(zfsmJobSaidStarted($run), $run['code'], zfsmJobPrinted($run));
}

// PHP and its arguments to run scripts/<script> with $args.
function zfsmJobCommand($script, $args) {
	$path = ($GLOBALS['docroot'] ?? '/usr/local/emhttp').'/plugins/zfs.master/scripts/'.$script;
	return array_merge(array($GLOBALS['zfsm_php'] ?? '/usr/bin/php', '-q', $path), $args);
}

function zfsmJobSaidStarted($launch) {
	return in_array('started', preg_split('/\R/', (string)($launch['output'] ?? '')), true);
}

function zfsmJobPrinted($launch) {
	return substr(zfsmOneLine($launch['output'] ?? ''), 0, 300);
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

// Why a scheduled run or Replicate logs that it stopped (zfsmJobsStop).
define('ZFSM_JOBS_STOP_WHY', 'the array is stopping');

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
	if (zfsmArrayStopping()) $GLOBALS['zfsm_stopping'] = true;
	return zfsmJobStopping();
}

// Each result this run told, by type (zfsmScheduleNotifier), and 'skipped' for each copy a check held, as a run that copied others is
// told 'normal': a call that waits reads from them whether the run did all of its work (zfsmScheduleRunByScript). null clears them.
function zfsmJobTold($type) {
	$GLOBALS['zfsm_told'] = $type === null ? array() : array_merge($GLOBALS['zfsm_told'] ?? array(), array($type));
}

function zfsmJobToldTypes() {
	return $GLOBALS['zfsm_told'] ?? array();
}
