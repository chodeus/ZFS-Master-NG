<?php
// A script's start of a schedule (scripts/schedule.php call, zfsmScheduleCall): its refusals, logged and told as problems, the run it
// starts through the real script, told as Schedule Notifications says, and two calls back to back; on the fake zfs's pool.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/fixtures/schedule_rows.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

// The script reads the real paths, as this test does: schedules and settings on the tmpfs the runner mounts on /boot/config, and a
// notify script put in ZFSM_TEST_DOCROOT.
zfsmTestScratch('/boot/config');
$docroot = getenv('ZFSM_TEST_DOCROOT');
same(false, file_exists($docroot.'/plugins/dynamix'), 'no notify script in ZFSM_TEST_DOCROOT before this test puts its own');
mkdir($docroot.'/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $docroot.'/plugins/dynamix/scripts/notify');
chmod($docroot.'/plugins/dynamix/scripts/notify', 0755);
@mkdir('/boot/config/plugins/zfs.master', 0700, true);
$work = sys_get_temp_dir().'/zfsm-call-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
$settings = '/boot/config/plugins/zfs.master/zfs.master.cfg';
register_shutdown_function(function() use ($work, $docroot, $settings) {
	exec('rm -rf '.escapeshellarg($work).' '.escapeshellarg($docroot.'/plugins/dynamix'));
	@unlink(zfsmScheduleFile());
	@unlink($settings);
});
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
$GLOBALS['docroot'] = $docroot;
$GLOBALS['zfsm_php'] = PHP_BINARY;

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$names = function($dataset) { return array_column(zfsmReplicaMarks($dataset, 'snapshot') ?? array(), 'name'); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'calls.log') as $name) @unlink($work.'/'.$name); };
$until = function($done) { for ($waited = 0; $waited < 200 && !$done(); $waited++) usleep(50000); return $done(); };
// Whether $id's run that started at $since or later has ended: a run says it started before it takes the lock, then marks the lock with its
// start (zfsmScheduleLockedRun), so a free lock with no such mark is one not taken yet.
$ended = function($id, $since) use ($until) {
	$file = zfsmScheduleLockFile($id);
	return $until(function() use ($file, $since) { clearstatcache(); return (int)@filemtime($file) >= $since && !zfsmJobRunning($file); });
};
// What this test logged from $from on: the log is shared with the tests before it and the runs it starts.
$logged = function($from) { return array_slice(explode("\n", (string)@file_get_contents(zfsmLogFile(), false, null, $from)), 0, -1); };
$mark = function() { clearstatcache(); return (int)@filesize(zfsmLogFile()); };
// The real script, as another script runs it; only the PHP its run starts with is this test's (zfsmStartJob's /usr/bin/php is not in the runner).
file_put_contents($work.'/php.php', '<?php $GLOBALS["zfsm_php"] = '.var_export(PHP_BINARY, true).';');
$script = function(...$args) use ($docroot, $work) {
	$command = escapeshellarg(PHP_BINARY).' -n -d auto_prepend_file='.escapeshellarg($work.'/php.php').' '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php');
	exec($command.' '.implode(' ', array_map('escapeshellarg', $args)).' 2>'.escapeshellarg($work.'/stderr'), $out, $code);
	return array($code, $out, file($work.'/stderr', FILE_IGNORE_NEW_LINES));
};

$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/other\tfilesystem", "backup\tfilesystem"));
$pool('marks', array("tank/data@a\t11\t10"));
$pool('props', array());
$pool('holds', array());
// As the run's own settings (tests/fixtures/unraid/Helpers.php).
$cfg = array('snap_prefix' => '', 'snap_pattern' => 'Y-m-d-His', 'snap_utc' => 0);
$copy = array('id' => '0c0c0c0c', 'dataset' => 'tank/data', 'dest' => 'backup/data', 'server' => '', 'every' => 'called', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$snaps = array('id' => '0e0e0e0e', 'dest' => '') + $copy;
$none = array('id' => '0d0d0d0d', 'dataset' => 'tank/other', 'dest' => '', 'every' => 'none') + $copy;
$hourly = array('id' => '0f0f0f0f', 'dataset' => 'tank/other', 'dest' => 'backup/other', 'every' => 'hourly', 'minute' => 30) + $copy;
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $none, $hourly)));
same(array('0c0c0c0c', '0d0d0d0d', '0f0f0f0f'), array_keys(zfsmScheduleRead()['valid'] ?? array()), 'a copy a script starts, tank/other\'s snapshots set to None, and its copy every hour');
same(0, zfsmRunReplicate('tank/data', 'a', 'backup/data'), 'the copy, made once by hand');

// Settings: Script Line in the row of the one a script starts, beside Run Now; none in the others.
$html = zfsmSchedulesHtml($cfg);
same(array(array(array('Copy', 'tank/data', 'backup/data', 'when a script starts it', 'Not since the server started', 'all', '[Run Now] [Script Line] [Change Keep] [Remove]')),
	array(array('No snapshots', 'tank/other and below', '', '', '', '', '[Remove]')), array(array('Copy', 'tank/other', 'backup/other', 'every hour at :30', 'Not since the server started', 'all', '[Run Now] [Change Keep] [Remove]'))),
	array(zfsmTestScheduleRowsOf($html, 'tank/data'), zfsmTestScheduleRowsOf($html, 'tank/other and below'), zfsmTestScheduleRowsOf($html, 'tank/other')), 'Script Line only in the row a script starts: '.$html);
same(1, substr_count($html, '<input type="button" value="Script Line" data-dataset="tank/data" data-what="The copy to backup/data, when a script starts it"'
	.' data-line="/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php call 0c0c0c0c" onclick="zfsmScheduleLineDialog(this)">'), 'its dialog\'s words and the line');

// Refused through the script: why on stderr, exit 1 (Appdata Backup reads 2 as a skip), logged, and told: one of a schedule as a problem
// of its runs, counted (the first in a row told at Problems), one with no such schedule each time unless Schedule Notifications is Off.
$reset();
$from = $mark();
$gone = 'Not started: no such schedule; it may have been removed. Settings, Schedules shows each Script Line';
same(array(array(1, array(), array($gone)), array(1, array(), array($gone))), array($script('call', 'abcdef01'), $script('call', '../x')), 'a removed schedule, and an id that is none');
same(array(array('warning: ZFS Schedule', 'warning: ZFS Schedule'), array('warning: A script asked for a run of schedule abcdef01, but it did not start: '.substr($gone, 13),
	'warning: A script asked for a run of a schedule, but it did not start: '.substr($gone, 13))), array($read('notify.log'), $read('notify-detail.log')), 'each told');
same(2, count(preg_grep('/ error \[\d+\] (?:Schedule abcdef01|A schedule) not started by a script: no such schedule; it may have been removed\. Settings, Schedules shows each Script Line$/', $logged($from))),
	'each logged: '.implode(' | ', $logged($from)));
$reset();
$held = zfsmJobLock(zfsmScheduleLockFile('0c0c0c0c'));
// Started an hour ago: a run named in this second would be refused by its name first (zfsmScheduleNameTaker).
touch(zfsmScheduleLockFile('0c0c0c0c'), time() - 3600);
$going = array(1, array(), array('Not started: a run of this schedule is still going'));
same(array($going, $going), array($script('call', '0c0c0c0c'), $script('call', '0c0c0c0c')), 'twice while a run of it goes');
zfsmJobUnlock($held);
$problem = 'warning: A script asked for a run of the copy to backup/data, but it did not start: a run of this schedule is still going';
same(array(array($problem.'. Later problems of its runs are logged in /var/log/zfs.master.log, not notified, until a run works again; Run Now still notifies.'), 2),
	array($read('notify-detail.log'), zfsmScheduleFailures('0c0c0c0c')), 'both count as problems of its runs, the first told');
same(1, substr_count(zfsmSchedulesHtml($cfg), '2 run(s) in a row with a problem: /var/log/zfs.master.log says why'), 'and its row in Settings says so');
$reset();
same(array(1, array(), array('Not started: this schedule is None now')), $script('call', '0d0d0d0d'), 'a None one');
same(array('warning: A script asked for a run of the snapshot schedule of tank/other, but it did not start: this schedule is None now.'
	.' Later problems of its runs are logged in /var/log/zfs.master.log, not notified, until a run works again; Run Now still notifies.'), $read('notify-detail.log'), 'told as a problem of it');
// Off: logged and counted, told none, though no schedule counts one with no such id.
file_put_contents($settings, "[general]\r\nschedule_notify=\"none\"\r\n");
$reset();
$from = $mark();
same(array(array(1, array(), array($gone)), array(1, 'Not started: this schedule is None now')), array($script('call', 'abcdef01'), zfsmScheduleCall('0d0d0d0d', $cfg, time())), 'with Schedule Notifications Off');
same(array(array(), 2, 2), array($read('notify.log'), count(preg_grep('/ not started by a script: /', $logged($from))), zfsmScheduleFailures('0d0d0d0d')), 'nothing told; both logged, and the None one counted');
unlink($settings);
// A pattern with no seconds: no call starts it, nor shows the copy's runs a name another run takes; Save refuses it (schedule_test).
same(array(1, 'Not started: Snapshots Pattern has no seconds, so this run could take the snapshot name a scheduled run needs: add the seconds (s) to Snapshots Pattern'),
	zfsmScheduleCall('0c0c0c0c', array('snap_pattern' => 'Y-m-d-Hi') + $cfg, time()), 'Snapshots Pattern with no seconds');
same(1, substr_count(zfsmSchedulesHtml(array('snap_pattern' => 'Y-m-d-Hi') + $cfg), 'A script starts this schedule only when Snapshots Pattern has seconds, so that run fails: add the time to Snapshots Pattern'),
	'Settings says it on that row');
usleep(300000);
same(array(), array_values(preg_grep('/^(?:send|snapshot) /', $read('calls.log'))), 'none of them took a snapshot or sent one');
$usage = 'Usage: schedule.php run <schedule id> | schedule.php now <schedule id> <time> | schedule.php call <schedule id> [--wait] | schedule.php called <schedule id> <time> | schedule.php start | schedule.php stop | schedule.php heal';
same(array(array(2, array(), array($usage)), array(2, array(), array($usage)), array(2, array(), array($usage))), array($script('call'), $script('call', '0c0c0c0c', 'x'), $script('called', '0c0c0c0c')),
	'call with no id or more than one, and called with no time, are refused as usage');

// Started through the script: said on stdout, run as cron runs it, and told as Schedule Notifications says (Problems: after the 3 above, works again).
$reset();
$from = $mark();
$before = count($names('backup/data'));
$started = array(0, array('Started: /var/log/zfs.master.log has its result, and Schedule Notifications in Settings says which are notified'), array());
$since = time();
same($started, $script('call', '0c0c0c0c'), 'a call starts it');
same(true, $ended('0c0c0c0c', $since) && $until(function() use ($read) { return $read('notify-detail.log') !== array(); }), 'its run ends');
same(array(1, 1), array(count($names('backup/data')) - $before, preg_match('/^normal: Replication of tank\/data@\S+ to backup\/data finished \(changes since a\)\. It works again after 3 run\(s\) with a problem\.$/D',
	implode("\n", $read('notify-detail.log')))), 'it sent the copy a new snapshot and said it works again: '.implode(' | ', $read('notify-detail.log')));
same(1, count(preg_grep('/ notice \[\d+\] Schedule 0c0c0c0c: started by a script$/', $logged($from))), 'the log says a script started it');
$reset();
$since = time();
same($started, $script('call', '0c0c0c0c'), 'a call again');
same(true, $ended('0c0c0c0c', $since), 'its run ends');
usleep(300000);
same(array(array(), 0, $before + 2), array($read('notify.log'), zfsmScheduleFailures('0c0c0c0c'), count($names('backup/data'))), 'a run that works is not told at Problems, as cron\'s');

// Two of tank/data, a copy and snapshots, started back to back from the start of a second: the second call comes in the next second, so
// the two runs take two snapshot names and both work.
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $snaps, $none, $hourly)));
$reset();
$until(function() { return microtime(true) - time() < 0.2; });
$now = time();
same(array(0, ZFSM_SCHEDULE_BY['called']['said']), zfsmScheduleCall('0c0c0c0c', $cfg, $now), 'the copy started');
same(true, microtime(true) >= $now + 1, 'that call returned in the next second');
$then = time();
same(array(0, ZFSM_SCHEDULE_BY['called']['said']), zfsmScheduleCall('0e0e0e0e', $cfg, $then), 'the snapshots started');
same(true, $ended('0c0c0c0c', $now) && $ended('0e0e0e0e', $then), 'both runs end');
usleep(300000);
$taken = array_values(array_map(function($line) { return substr($line, strrpos($line, '@') + 1); }, preg_grep('/^snapshot .*tank\/data@/', $read('calls.log'))));
sort($taken);
same(array(array(date('Y-m-d-His', $now), date('Y-m-d-His', $then)), 2, array(), 0, 0),
	array($taken, count(array_unique($taken)), $read('notify.log'), zfsmScheduleFailures('0c0c0c0c'), zfsmScheduleFailures('0e0e0e0e')),
	'two snapshots, two names, each from its call\'s second, nothing told, no problem: '.implode(' | ', $read('calls.log')));

// A run of the snapshots still going, named in this second: the call waits ZFSM_SCHEDULE_AGAIN seconds, tries once more and starts, and
// nothing is told.
$reset();
$held = zfsmJobLock(zfsmScheduleLockFile('0e0e0e0e'));
$now = time();
touch(zfsmScheduleLockFile('0e0e0e0e'), $now);
same(array(0, ZFSM_SCHEDULE_BY['called']['said']), zfsmScheduleCall('0c0c0c0c', $cfg, $now), 'a call that meets a name in use started');
same(true, time() >= $now + ZFSM_SCHEDULE_AGAIN, 'after the wait');
zfsmJobUnlock($held);
same(true, $ended('0c0c0c0c', $now + ZFSM_SCHEDULE_AGAIN), 'its run ends');
usleep(300000);
$taken = array_values(array_map(function($line) { return substr($line, strrpos($line, '@') + 1); }, preg_grep('/^snapshot .*tank\/data@/', $read('calls.log'))));
same(array(1, true, array(), 0), array(count($taken), ($taken[0] ?? '') >= date('Y-m-d-His', $now + ZFSM_SCHEDULE_AGAIN), $read('notify.log'), zfsmScheduleFailures('0c0c0c0c')),
	'one snapshot, named after the wait, nothing told, no problem: '.implode(' | ', $taken));

// With --wait: the call returns once its run has ended, the copy sent by then, with the run's result; refused as without it.
$reset();
$from = $mark();
$before = count($names('backup/data'));
// Its copy waits 2 s for another run of tank/data: past the call's own 1-second hold, so a call that did not wait returns first.
$replicating = zfsmJobLockFile('tank/data', 'replicate');
exec('flock '.escapeshellarg($replicating).' sleep 2 > /dev/null 2>&1 &');
same(true, $until(function() use ($replicating) { return zfsmJobRunning($replicating); }), 'tank/data\'s copy lock held for 2 s');
same(array(0, array('Ended: /var/log/zfs.master.log has its result, and Schedule Notifications in Settings says which are notified'), array()), $script('call', '0c0c0c0c', '--wait'),
	'a call with --wait');
same(array(1, false, false), array(count($names('backup/data')) - $before, zfsmJobRunning(zfsmScheduleLockFile('0c0c0c0c')), zfsmJobRunning($replicating)),
	'its run ended with the copy sent before it returned, after the other run of tank/data');
same(1, count(preg_grep('/ notice \[\d+\] Schedule 0c0c0c0c: started by a script$/', $logged($from))), 'the log says a script started it');
$datasets = file_get_contents($work.'/pool/datasets');
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/other\tfilesystem"));
same(array(1, array(), array('Ended with a problem: /var/log/zfs.master.log says why')), $script('call', '0c0c0c0c', '--wait'), 'a run with a problem, its pool to send to gone');
file_put_contents($work.'/pool/datasets', $datasets);
same(array(1, array(), array('Not started: this schedule is None now')), $script('call', '0d0d0d0d', '--wait'), 'a None one with --wait');
same(array(array(2, array(), array($usage)), array(2, array(), array($usage))), array($script('call', '0c0c0c0c', '--wait', 'x'), $script('call', '0c0c0c0c', '--now')),
	'more after --wait, or another word in its place, is usage');
// A run of the snapshots still going, named in this second (held by another process, as the waited run may wait for it): --wait waits
// ZFSM_SCHEDULE_AGAIN seconds and tries once more, as without it, and returns once that run has ended.
$lock = zfsmScheduleLockFile('0e0e0e0e');
exec('flock '.escapeshellarg($lock).' sleep '.(ZFSM_SCHEDULE_AGAIN + 2).' > /dev/null 2>&1 &');
same(true, $until(function() use ($lock) { return zfsmJobRunning($lock); }), 'the snapshots\' lock held');
$now = time();
touch($lock, $now);
$before = count($names('backup/data'));
same(array(0, 'Ended: /var/log/zfs.master.log has its result, and Schedule Notifications in Settings says which are notified'), zfsmScheduleCall('0c0c0c0c', $cfg, $now, true),
	'a call with --wait that meets a name in use');
same(array(true, 1, false), array(time() >= $now + ZFSM_SCHEDULE_AGAIN, count($names('backup/data')) - $before, zfsmJobRunning(zfsmScheduleLockFile('0c0c0c0c'))),
	'its run after the wait, ended with the copy sent');
$ended('0e0e0e0e', $now);
// A run with --wait outlives a caller stopped mid-run, as by User Scripts' Abort or a dropped SSH session: it has a session of its own.
$replicating = zfsmJobLockFile('tank/data', 'replicate');
exec('flock '.escapeshellarg($replicating).' sleep 3 > /dev/null 2>&1 &');
same(true, $until(function() use ($replicating) { return zfsmJobRunning($replicating); }), 'tank/data\'s copy lock held');
$before = count($names('backup/data'));
$from = $mark();
$caller = proc_open(array('setsid', PHP_BINARY, '-n', '-d', 'auto_prepend_file='.$work.'/php.php', $docroot.'/plugins/zfs.master/scripts/schedule.php', 'call', '0c0c0c0c', '--wait'),
	array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
$group = proc_get_status($caller)['pid'];
same(true, $until(function() { return zfsmJobRunning(zfsmScheduleLockFile('0c0c0c0c')); }), 'its run waits for that lock');
posix_kill(-$group, 15);
proc_close($caller);
for ($waited = 0; $waited < 30 && zfsmJobRunning(zfsmScheduleLockFile('0c0c0c0c')); $waited++) sleep(1);
same(array(1, 0), array(count($names('backup/data')) - $before, zfsmScheduleFailures('0c0c0c0c')), 'its copy sent after its caller was stopped, and it worked: '.implode(' | ', $logged($from)));
// A run that could not be started is told as a call refused, with what it printed.
$GLOBALS['zfsm_php'] = $work.'/no-php';
$from = $mark();
$failed = zfsmScheduleFailures('0c0c0c0c');
list($code, $said) = zfsmScheduleCall('0c0c0c0c', $cfg, time(), true);
$GLOBALS['zfsm_php'] = PHP_BINARY;
same(array(1, 'Not started: schedule.php could not be started (setsid: failed to execute '.$work.'/no-php: No such file or directory)', 1, $failed + 1),
	array($code, $said, count(preg_grep('/ Schedule 0c0c0c0c not started by a script: schedule\.php could not be started /', $logged($from))), zfsmScheduleFailures('0c0c0c0c')),
	'a run that could not be started: logged and counted as a problem of its runs');

echo "schedule call tests passed\n";
