<?php
// Schedule Notifications (zfsmScheduleNotifyLevel): what scheduled runs notify at each level, through the real runs on the fake zfs's
// pool (ZFSM_TEST_REPL_DIR) and Unraid's notify faked, with the level in zfs.master.cfg under zfsm_root as Settings saves it.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
function publish($channel, $message) {}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-notify-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
mkdir($work.'/docroot/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
mkdir($root.'/boot/config/plugins/zfs.master', 0700, true);
mkdir($root.'/var/local/emhttp', 0700, true);
mkdir($root.'/var/log', 0700, true);

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'calls.log') as $name) @unlink($work.'/'.$name); };
$logged = function($pattern) { return preg_match($pattern.'m', (string)@file_get_contents(zfsmLogFile())); };
// The level as Settings saves it; null: no settings file, as before the first Apply.
$level = function($saved) use ($root) {
	$file = $root.'/boot/config/plugins/zfs.master/zfs.master.cfg';
	if ($saved === null) @unlink($file);
	else file_put_contents($file, "[general]\r\nrefresh_interval=\"30\"\r\nschedule_notify=\"$saved\"\r\n");
};
$fresh = function() use ($pool) {
	$pool('datasets', array("cache\tfilesystem", "cache/data\tfilesystem", "backup\tfilesystem"));
	foreach (array('marks', 'props', 'holds') as $file) $pool($file, array());
	@unlink(zfsmScheduleStateFile('cc000001'));
};
$cfg = array('snap_prefix' => 'repl-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$job = array('id' => 'cc000001', 'dataset' => 'cache/data', 'dest' => 'backup/cdata', 'server' => '', 'every' => 'hourly', 'minute' => 15, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$gone = array('id' => 'cc000002', 'dataset' => 'gone/data', 'dest' => '') + $job;
$jobs = json_encode(array($job, $gone, array('id' => 'cc000003', 'dest' => 'backup/deep/cdata', 'remake' => true) + $job));
file_put_contents(zfsmScheduleFile(), $jobs);
$t = 1800000000;
$run = function($id = 'cc000001') use (&$t, $cfg, $read, $reset) {
	$reset();
	zfsmScheduleRun($id, $cfg, $t += 3600);
	return $read('notify-detail.log');
};
// Each notification as its importance, and the ending a level changes.
$later = '. Later problems of its runs are logged in /var/log/zfs.master.log, not notified, until a run works again; Run Now still notifies.';
$told = function($lines) use ($later) {
	return array_map(function($line) use ($later) {
		$kind = explode(':', $line, 2)[0];
		if (substr($line, -strlen($later)) === $later) return $kind.', later ones only logged';
		return preg_match('/ It works again after (\d+) run\(s\) with a problem\.$/', $line, $found) ? $kind.', works again after '.$found[1] : $kind;
	}, $lines);
};

// A copy's runs: its first copy (made no dataset to hold it, so no news), one with only changes, two that fail to send, and one that works again.
$streak = function($saved) use ($fresh, $level, $run, $told) {
	$fresh();
	@unlink(zfsmLogFile());
	$level($saved);
	$seen = array('first copy' => $told($run()), 'changes' => $told($run()));
	putenv('ZFSM_TEST_SEND_FAIL=1');
	$seen += array('problem' => $told($run()), 'next problem' => $told($run()));
	putenv('ZFSM_TEST_SEND_FAIL=0');
	$seen['counted'] = zfsmScheduleFailures('cc000001');
	return $seen + array('works again' => $told($run()), 'count after' => zfsmScheduleFailures('cc000001'));
};
$problems = array('first copy' => array(), 'changes' => array(), 'problem' => array('warning, later ones only logged'), 'next problem' => array(),
	'counted' => 2, 'works again' => array('normal, works again after 2'), 'count after' => 0);
same($problems, $streak(null), 'no settings file: Problems');
same($problems, $streak('problems'), 'Problems: the first problem, and the run that works again');
same(array('first copy' => array('normal'), 'changes' => array('normal'), 'problem' => array('warning'), 'next problem' => array('warning'), 'counted' => 2,
	'works again' => array('normal, works again after 2'), 'count after' => 0), $streak('all'), 'Every run: each result, and no problem says later ones are only logged');
same(array('first copy' => array(), 'changes' => array(), 'problem' => array(), 'next problem' => array(), 'counted' => 2, 'works again' => array(), 'count after' => 0),
	$streak('none'), 'Off: nothing, while the problems are counted and the count is cleared');
same(array(1, 1), array($logged('/ Schedule cc000001: 1 run\(s\) in a row with a problem$/'), $logged('/ Schedule cc000001: 2 run\(s\) in a row with a problem$/')),
	'Off: each problem is logged with its count');
// A first copy that made backup/deep to hold it (its schedule makes its copy again if it is gone): news, notified unless Off.
foreach (array('problems' => array('normal'), 'all' => array('normal'), 'none' => array()) as $saved => $expected) {
	$fresh();
	$level($saved);
	same($expected, $told($run('cc000003')), $saved.': a copy that made a dataset to hold it');
}

// Turned to Problems in a row of problems none of whose notifications said later ones are only logged: the next one says it.
foreach (array('Off' => array('none', false), 'Every run' => array('all', false), 'Run Now at Off' => array('none', true)) as $what => list($saved, $hand)) {
	$fresh();
	$level('all');
	$run();
	$level($saved);
	putenv('ZFSM_TEST_SEND_FAIL=1');
	if ($hand) zfsmScheduleRunByHand('cc000001', $cfg, $t += 3600);
	else $run();
	$level('problems');
	same(array(array('warning, later ones only logged'), array(), 3), array($told($run()), $told($run()), zfsmScheduleFailures('cc000001')),
		$what.', then Problems: the next problem says later ones are only logged, the one after is only logged, and all three are counted');
	putenv('ZFSM_TEST_SEND_FAIL=0');
}

// A row already told whose count can't be written now (a folder where the atomic write's temp file goes): Problems still notifies it.
$fresh();
$level('problems');
$run();
file_put_contents(zfsmScheduleStateFile('cc000001'), '{"failures":1,"told":true}'."\n");
mkdir(zfsmScheduleStateFile('cc000001').'.tmp'.getmypid());
putenv('ZFSM_TEST_SEND_FAIL=1');
$seen = $told($run());
putenv('ZFSM_TEST_SEND_FAIL=0');
rmdir(zfsmScheduleStateFile('cc000001').'.tmp'.getmypid());
same(array(array('warning'), 1), array($seen, zfsmScheduleFailures('cc000001')), 'Problems, a told row whose count cannot be written: the problem is notified');

// A run that did not start (the array stopped), and one with nothing to do (its pool not imported): notified at Every run only.
$fresh();
$level('problems');
$run();
$stopped = 'normal: Schedule cc000001 not started: the array is stopped';
$nothing = 'normal: Scheduled snapshots of gone/data not taken: its pool is not imported.';
foreach (array('problems' => array(array(), array()), 'all' => array(array($stopped), array($nothing)), 'none' => array(array(), array())) as $saved => $expected) {
	$level($saved);
	file_put_contents($root.'/var/local/emhttp/var.ini', "mdState=\"STOPPED\"\nfsState=\"Stopped\"\n");
	$seen = array($run());
	unlink($root.'/var/local/emhttp/var.ini');
	$seen[] = $run('cc000002');
	same($expected, $seen, $saved.': a run that did not start, and one with nothing to do');
}
same(array(0, 0), array(zfsmScheduleFailures('cc000001'), zfsmScheduleFailures('cc000002')), 'neither is a problem');

// When the array starts with schedules.json unread: notified unless Off; logged at each level.
file_put_contents(zfsmScheduleFile(), '{');
foreach (array('problems' => 1, 'all' => 1, 'none' => 0) as $saved => $count) {
	$level($saved);
	$reset();
	@unlink(zfsmLogFile());
	same(array(1, $count, $count, 1), array(zfsmScheduleStartRuns(), count(preg_grep('/^warning: Schedules not read when the array started, so no run for When the array starts started: /', $read('notify-detail.log'))),
		count($read('notify-detail.log')), $logged('/ Schedules not read when the array started, so no run for When the array starts started: /')), $saved.': schedules.json unread when the array starts, and no other notification');
}
file_put_contents(zfsmScheduleFile(), $jobs);

// Run Now notifies each result at Off too.
$fresh();
$level('none');
$reset();
zfsmScheduleRunByHand('cc000001', $cfg, $t += 3600);
same(array('normal'), $told($read('notify-detail.log')), 'Run Now at Off: its copy');
putenv('ZFSM_TEST_SEND_FAIL=1');
$reset();
zfsmScheduleRunByHand('cc000001', $cfg, $t += 3600);
putenv('ZFSM_TEST_SEND_FAIL=0');
same(array(array('warning'), 1), array($told($read('notify-detail.log')), zfsmScheduleFailures('cc000001')), 'Run Now at Off: its problem, counted');

// Settings' Last Run through the real runs: when each run started and how it ended, a run going now, and none since the server started.
require_once __DIR__.'/fixtures/schedule_rows.php';
$fresh();
$level('problems');
$last = function() use ($cfg) { return zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), 'cache/data')[0][4] ?? null; };
@unlink(zfsmScheduleLastFile('cc000001'));
same('Not since the server started', $last(), 'Last Run before any run');
// Runs in a year before this one, so each says its year.
$at = 1700000000;
$ran = function($hand = false) use (&$at, $cfg, $reset) {
	$reset();
	$at += 3600;
	return $hand ? zfsmScheduleRunByHand('cc000001', $cfg, $at) : zfsmScheduleRun('cc000001', $cfg, $at);
};
same(0, $ran(), 'a run that works');
same(date('D j M Y H:i', $at).' | worked', $last(), 'Last Run: when it started, and that it worked');
putenv('ZFSM_TEST_SEND_FAIL=1');
same(1, $ran(true), 'Run Now with a problem');
putenv('ZFSM_TEST_SEND_FAIL=0');
same(date('D j M Y H:i', $at).' | had a problem', $last(), 'Last Run: from the time Run Now started it, and that it had a problem');
file_put_contents($root.'/var/local/emhttp/var.ini', "mdState=\"STOPPED\"\nfsState=\"Stopped\"\n");
$ran();
unlink($root.'/var/local/emhttp/var.ini');
same(date('D j M Y H:i', $at).' | skipped', $last(), 'Last Run of one that did not start, as the array is stopped');
$GLOBALS['zfsm_stopping'] = true;
$ran();
unset($GLOBALS['zfsm_stopping']);
same(date('D j M Y H:i', $at).' | stopped by an array stop', $last(), 'Last Run of one an array stop ended');
// A run going now: since its lock's time, which its start sets (zfsmScheduleLockedRun).
$lock = zfsmScheduleLockFile('cc000001');
touch($lock, $at + 600);
$holder = proc_open(array(PHP_BINARY, '-r', '$f = fopen($argv[1], "c"); flock($f, LOCK_EX); echo "held\n"; sleep(5);', $lock), array(1 => array('pipe', 'w')), $pipes);
same("held\n", fgets($pipes[1]), 'a run holds the schedule\'s lock');
same('Running since '.date('D j M Y H:i', $at + 600), $last(), 'Last Run while it goes');
proc_terminate($holder);
proc_close($holder);
// A record no version writes, such as a result that is a list, reads as none.
file_put_contents(zfsmScheduleLastFile('cc000001'), '{"at":1700000000,"result":["worked"]}');
same('Not since the server started', $last(), 'Last Run of a record it can\'t read');
// One that can't be kept (a folder where the atomic write's temp file goes) is logged.
@unlink(zfsmLogFile());
mkdir(zfsmScheduleLastFile('cc000001').'.tmp'.getmypid());
$ran();
rmdir(zfsmScheduleLastFile('cc000001').'.tmp'.getmypid());
same(1, $logged('/ Schedule cc000001: Last Run in Settings could not be updated, so it may show an older run$/'), 'a Last Run that could not be kept is logged');
// After a restart, a script's call refused before any run's lock makes the folder (zfsmJobLock) is the first to write there.
array_map('unlink', glob(zfsmJobDir('schedule').'/*'));
rmdir(zfsmJobDir('schedule'));
file_put_contents($root.'/var/local/emhttp/var.ini', "mdState=\"STOPPED\"\nfsState=\"Stopped\"\n");
$before = time();
same(1, zfsmScheduleCall('cc000001', $cfg, $before)[0], 'a script\'s call while the array is stopped, the folder not there yet');
unlink($root.'/var/local/emhttp/var.ini');
$kept = zfsmScheduleLast('cc000001');
same(array('problem', true), array($kept['result'] ?? null, ($kept['at'] ?? 0) >= $before && $kept['at'] <= time()), 'its Last Run: had a problem, when it was refused');

echo "schedule notify tests passed\n";
