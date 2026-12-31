<?php
// Array checks (include/ZFSMArray.php): no scheduled run starts while the array isn't started, a copy on an array disk waits out a
// parity check, and an array stop ends the runs (zfsmJobsStop); through the real runs, the fake zfs's pool and var.ini under zfsm_root.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
// An array stop's SIGUSR1 as it lands during a send (zfsmJobStopping), when a test arms it: at the send's first progress, or as it ends.
function publish($channel, $message) {
	$op = json_decode($message, true)['op'] ?? '';
	if (($GLOBALS['zfsm_stop_mid_send'] ?? false) && $op === 'replicate_progress') $GLOBALS['zfsm_stopping'] = true;
	if (($GLOBALS['zfsm_stop_after_send'] ?? false) && $op === 'replicate_stop') $GLOBALS['zfsm_stopping'] = true;
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-array-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
// Through a link: /proc names a lock by its real path (zfsmJobHolders).
mkdir($work.'/run-real', 0700);
symlink($work.'/run-real', $work.'/run');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/run/state');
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
$datasets = function() use ($read) { return array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets')); };
$snapshots = function($zdataset) use ($read) { return array_values(array_map(function($line) { return explode("\t", $line)[0]; }, preg_grep('~^'.preg_quote($zdataset, '~').'@~', $read('pool/marks')))); };
$calls = function($verb) use ($read) { return array_values(preg_grep('/^'.$verb.' /', $read('calls.log'))); };
$logged = function($pattern) { return preg_match($pattern.'m', (string)@file_get_contents(zfsmLogFile())); };
// var.ini as Unraid writes it: the array started, no check running; $set changes or adds keys, null leaves one out.
$var = function($set = array()) use ($root) {
	$all = array_filter($set + array('mdState' => 'STARTED', 'fsState' => 'Started', 'startMode' => 'Normal', 'mdResync' => '0', 'mdResyncPos' => '0', 'mdResyncAction' => 'check P Q'), 'is_string');
	file_put_contents($root.'/var/local/emhttp/var.ini', implode('', array_map(function($key, $value) { return $key.'="'.$value."\"\n"; }, array_keys($all), $all)));
};
$cfg = array('snap_prefix' => 'repl-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$name = function($now) use ($cfg) { return zfsmNewSnapshotName($cfg, $now); };
$job = function($id, $dataset, $dest, $every = 'hourly') {
	return array('id' => $id, 'dataset' => $dataset, 'dest' => $dest, 'server' => '', 'every' => $every, 'minute' => $every === 'start' ? 0 : 15, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
};
$save = function(...$jobs) { file_put_contents(zfsmScheduleFile(), json_encode($jobs)); };
$failed = function($id, $failures) {
	@mkdir(dirname(zfsmScheduleStateFile($id)), 0700, true);
	file_put_contents(zfsmScheduleStateFile($id), json_encode(array('failures' => $failures, 'told' => true)));
};
// disk1 and disk2: ZFS array disks, as Unraid names their pools; cache and backup: pools.
$fresh = function() use ($pool) {
	$pool('datasets', array("cache\tfilesystem", "cache/data\tfilesystem", "cache/other\tfilesystem", "disk1\tfilesystem", "disk1/data\tfilesystem",
		"disk1/data/kid\tfilesystem", "disk2\tfilesystem", "backup\tfilesystem", "backup/replicas\tfilesystem"));
	$pool('marks', array());
	$pool('props', array());
	$pool('holds', array());
};
$fresh();

// What var.ini says, as a run reads it.
$why = array(
	'no var.ini' => array(null, false, ''),
	'no fsState' => array(array('mdState' => 'STARTED'), false, ''),
	'Started' => array(array('fsState' => 'Started'), false, ''),
	'Stopped' => array(array('fsState' => 'Stopped'), false, 'is stopped'),
	'Starting' => array(array('fsState' => 'Starting'), false, 'is starting'),
	'Copying' => array(array('fsState' => 'Copying'), false, 'is starting'),
	'Stopping' => array(array('fsState' => 'Stopping'), false, 'is stopping'),
	'Formatting' => array(array('fsState' => 'Formatting'), false, ''),
	'Clearing' => array(array('fsState' => 'Clearing'), false, ''),
	'Maintenance' => array(array('fsState' => 'Started', 'startMode' => 'Maintenance'), false, 'is in Maintenance mode'),
	'Starting, for a start run' => array(array('fsState' => 'Starting'), true, ''),
	'Starting in Maintenance, for a start run' => array(array('fsState' => 'Starting', 'startMode' => 'Maintenance'), true, 'is in Maintenance mode'),
	'Stopped, for a start run' => array(array('fsState' => 'Stopped'), true, 'is stopped'),
	'Stopping, for a start run' => array(array('fsState' => 'Stopping'), true, 'is stopping'),
);
foreach ($why as $what => $case) same($case[2], zfsmArrayWhyNot($case[0], $case[1]), 'why not: '.$what);
$checks = array(
	'none' => array(array('mdResync' => '0', 'mdResyncAction' => 'check P Q'), ''),
	'paused' => array(array('mdResync' => '0', 'mdResyncPos' => '1200', 'mdResyncAction' => 'check P Q'), ''),
	'Parity-Check, two parity disks' => array(array('mdResync' => '976762552', 'mdResyncAction' => 'check P Q'), 'Parity-Check'),
	'Parity-Check' => array(array('mdResync' => '976762552', 'mdResyncAction' => 'check P'), 'Parity-Check'),
	'Read-Check' => array(array('mdResync' => '976762552', 'mdResyncAction' => 'check'), 'Read-Check'),
	'Parity-Sync' => array(array('mdResync' => '976762552', 'mdResyncAction' => 'recon P'), 'Parity-Sync'),
	'Data-Rebuild' => array(array('mdResync' => '976762552', 'mdResyncAction' => 'recon D5'), 'Data-Rebuild'),
	'Disk-Clear' => array(array('mdResync' => '976762552', 'mdResyncAction' => 'clear'), 'Disk-Clear'),
	'one Unraid has no name for' => array(array('mdResync' => '976762552', 'mdResyncAction' => ''), 'parity operation'),
	'no var.ini' => array(null, ''),
);
foreach ($checks as $what => $case) same($case[1], zfsmArrayCheck($case[0]), 'the check: '.$what);
same(array(true, true, false, false, false), array_map('zfsmArrayDisk', array('disk1/data', 'disk12', 'disks/data', 'cache/disk1', 'disk1x/data')), 'an array disk by its pool\'s name');
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'check P'));
same(array('Parity-Check', 'Parity-Check', '', 'Parity-Check', ''),
	array(zfsmArrayHold('disk1/data', 'backup/data', ''), zfsmArrayHold('cache/data', 'disk2/data', ''), zfsmArrayHold('cache/data', 'backup/data', ''),
		zfsmArrayHold('disk1/data', 'disk2/data', 'nas'), zfsmArrayHold('cache/data', 'disk2/data', 'nas')),
	'a check holds a copy that reads an array disk, or writes one here; nas\'s disk2 is not this server\'s');
$var(array('mdResync' => '0', 'mdResyncPos' => '1200', 'mdResyncAction' => 'check P'));
same('', zfsmArrayHold('disk1/data', 'disk2/data', ''), 'a paused check holds none');

// The array not started: every kind of run is left, logged, not notified and not a problem, and asks zfs nothing.
$kinds = array(
	'a copy' => $job('aa000001', 'cache/data', 'backup/cdata'),
	'a dataset\'s snapshots' => $job('aa000002', 'cache/data', ''),
	'Snapshot Every Dataset' => $job('aa000003', '', ''),
	'Replicate Every Dataset' => $job('aa000004', '', 'backup/'),
);
$save(...array_values($kinds));
$t = 1800000000;
$states = array('Stopped' => 'is stopped', 'Starting' => 'is starting', 'Copying' => 'is starting', 'Stopping' => 'is stopping', 'Maintenance' => 'is in Maintenance mode');
foreach ($states as $state => $said) {
	$var($state === 'Maintenance' ? array('startMode' => 'Maintenance') : array('fsState' => $state));
	foreach ($kinds as $kind => $one) {
		$reset();
		same(0, zfsmScheduleRun($one['id'], $cfg, $t += 600), $kind.', '.$state.': exit code');
		same(array(0, array(), array()), array(zfsmScheduleFailures($one['id']), $read('notify-detail.log'), $read('calls.log')), $kind.', '.$state.': no problem, no notification, zfs not asked');
		same(1, $logged('/ notice \[\d+\] Schedule '.$one['id'].' not started: the array '.$said.'$/'), $kind.', '.$state.': logged');
	}
}
// Stopped as Unraid leaves it, every pool exported: the run is left before zfs is asked, so no copy says its dataset is gone.
$pool('datasets', array());
$var(array('mdState' => 'STOPPED', 'fsState' => 'Stopped'));
$reset();
same(array(0, 0, array()), array(zfsmScheduleRun('aa000001', $cfg, $t += 600), zfsmScheduleFailures('aa000001'), $read('notify-detail.log')), 'a copy with its pool exported: no problem');
$fresh();

// Started, or var.ini unread or without fsState: each runs as before.
foreach (array('started' => array(), 'var.ini unread' => null, 'no fsState' => array('fsState' => null)) as $what => $set) {
	if ($set === null) unlink($root.'/var/local/emhttp/var.ini');
	else $var($set);
	foreach ($kinds as $kind => $one) {
		$reset();
		same(0, zfsmScheduleRun($one['id'], $cfg, $t += 600), $kind.', '.$what.': runs');
		same(true, count($calls('snapshot')) > 0, $kind.', '.$what.': takes its snapshots');
	}
	same(true, in_array('backup/cdata', $datasets(), true) && in_array('backup/cache/data', $datasets(), true), $what.': the copies are made');
	$fresh();
}

// When the array starts: its run goes while fsState still says Starting; a timed one doesn't.
$save($job('bb000001', 'cache/data', 'backup/start', 'start'), $job('bb000002', 'cache/other', 'backup/timed'));
$var(array('fsState' => 'Starting'));
$reset();
same(array(0, 0), array(zfsmScheduleRun('bb000001', $cfg, $t += 600), zfsmScheduleRun('bb000002', $cfg, $t += 600)), 'both runs end well');
same(array(true, false), array(in_array('backup/start', $datasets(), true), in_array('backup/timed', $datasets(), true)), 'only the start run copies');
same(1, $logged('/ notice \[\d+\] Schedule bb000002 not started: the array is starting$/'), 'the timed one says why');
$var(array('fsState' => 'Starting', 'startMode' => 'Maintenance'));
$reset();
same(array(0, array()), array(zfsmScheduleRun('bb000001', $cfg, $t += 600), $calls('snapshot')), 'a start run in Maintenance mode is left');
$fresh();

// Run Now: refused at once in Settings; one whose array stopped since it was clicked says so in its notification.
$save($kinds['a copy']);
foreach (array('Stopped' => 'is stopped', 'Maintenance' => 'is in Maintenance mode') as $state => $said) {
	$var($state === 'Maintenance' ? array('startMode' => 'Maintenance') : array('fsState' => $state));
	$reset();
	same(array('said' => '', 'why' => 'Not started: the array '.$said), zfsmScheduleRunNow('aa000001', $cfg, $t += 600), 'Run Now, '.$state);
	same(array(), $read('calls.log'), 'Run Now, '.$state.': nothing started');
}
$var(array('fsState' => 'Stopped'));
$reset();
same(0, zfsmScheduleRunByHand('aa000001', $cfg, $t += 600), 'Run Now\'s run with the array stopped');
same(array(array('normal: Schedule aa000001 not started: the array is stopped'), 0), array($read('notify-detail.log'), zfsmScheduleFailures('aa000001')), 'notified, not a problem');

// A check running: a copy that reads an array disk, or writes one here, takes its snapshot and sends nothing; the next run after it
// sends the newest. A problem in a row before stays counted.
$save($job('cc000001', 'disk1/data', 'backup/d1data'), $job('cc000002', 'cache/data', 'disk2/cdata'), $job('cc000003', 'cache/other', 'backup/other'));
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'check P'));
$failed('cc000001', 1);
$reset();
$held = $t += 600;
same(0, zfsmScheduleRun('cc000001', $cfg, $held), 'a copy from an array disk during a Parity-Check');
same(array(1, array(), array(), array('disk1/data@'.$name($held)), false), array(zfsmScheduleFailures('cc000001'), $read('notify-detail.log'), $calls('send'), $snapshots('disk1/data'),
	in_array('backup/d1data', $datasets(), true)), 'its snapshot taken, nothing sent or notified, its problem still counted');
same(1, $logged('/ notice \[\d+\] Replication of disk1\/data to backup\/d1data: snapshot taken, not sent while a Parity-Check runs; the first run after the check sends the changes$/'), 'logged');
// Settings' Last Run of schedule $id: when its last run started, and how it ended in words.
$lastRun = function($id) { $last = zfsmScheduleLast($id); return $last === null ? null : array($last['at'], ZFSM_SCHEDULE_LAST_SAID[$last['result']]); };
same(array($held, 'held by an array check'), $lastRun('cc000001'), 'Last Run says the check held it');
// A script's call with --wait of such a copy, through the real script, which reads this test's root and pool (root.php).
file_put_contents($work.'/root.php', '<?php $GLOBALS["zfsm_root"] = '.var_export($root, true).'; $GLOBALS["zfsm_php"] = '.var_export($work.'/php-root', true).';');
file_put_contents($work.'/php-root', "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -n -d '.escapeshellarg('auto_prepend_file='.$work.'/root.php')." \"\$@\"\n");
chmod($work.'/php-root', 0755);
$waited = function($id) use ($work) {
	exec(escapeshellarg($work.'/php-root').' -q '.escapeshellarg(getenv('ZFSM_TEST_DOCROOT').'/plugins/zfs.master/scripts/schedule.php').' call '.$id.' --wait 2>&1', $said, $code);
	return array($code, $said);
};
$undone = array(1, array('Ended, but not all of it was done: /var/log/zfs.master.log says why'));
$save($job('cc000001', 'disk1/data', 'backup/d1data'), $job('cc000002', 'cache/data', 'disk2/cdata'), $job('cc000003', 'cache/other', 'backup/other'),
	$job('cc000004', 'disk1/data', 'backup/d1called', 'called'));
$reset();
$before = count($snapshots('disk1/data'));
same(array($undone, 1, array(), false), array($waited('cc000004'), count($snapshots('disk1/data')) - $before, $calls('send'), in_array('backup/d1called', $datasets(), true)),
	'a call with --wait of a copy the check holds: not all of it done, exit 1; its snapshot taken, nothing sent');
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'check'));
$reset();
same(array(0, array(), array()), array(zfsmScheduleRun('cc000002', $cfg, $t += 600), $calls('send'), $read('notify-detail.log')), 'a copy to an array disk here during a Read-Check: held');
same(1, $logged('/ Replication of cache\/data to disk2\/cdata: snapshot taken, not sent while a Read-Check runs; /'), 'named as Unraid names it');
$reset();
same(array(0, true), array(zfsmScheduleRun('cc000003', $cfg, $t += 600), in_array('backup/other', $datasets(), true)), 'a copy on no array disk goes on');
same(array($t, 'worked'), $lastRun('cc000003'), 'Last Run: it worked, the holds of runs before it in this process left out');
$reset();
same(0, zfsmScheduleRunByHand('cc000002', $cfg, $t += 600), 'Run Now during the check');
same(array('normal: Replication of cache/data to disk2/cdata: snapshot taken, not sent while a Read-Check runs; the first run after the check sends the changes'), $read('notify-detail.log'), 'Run Now notifies the hold');
$reset();
same(array(0, true), array(zfsmRunReplicate('disk1/data', $name($t += 600), 'backup/hand', null, true), in_array('backup/hand', $datasets(), true)), 'Replicate by hand is not held');
// Paused: the next run sends its own snapshot, the newest; the held one stays here.
$var(array('mdResync' => '0', 'mdResyncPos' => '1200', 'mdResyncAction' => 'check P'));
$reset();
$next = $t += 600;
same(0, zfsmScheduleRun('cc000001', $cfg, $next), 'the next run, the check paused');
same(array(array('backup/d1data@'.$name($next)), true), array($snapshots('backup/d1data'), in_array('disk1/data@'.$name($held), $snapshots('disk1/data'), true)), 'the copy has the newest; the held snapshot stays');
same(array(0, 1), array(zfsmScheduleFailures('cc000001'), preg_match('/^normal: .* It works again after 1 run\(s\) with a problem\.$/', $read('notify-detail.log')[0] ?? '')), 'and works again');
$fresh();

// Replicate Every Dataset during a check: those on an array disk take their snapshots and wait, a child of one whose copy isn't
// there yet too; the run is no problem.
$save($job('dd000001', '', 'backup/'));
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'recon D1'));
$reset();
$n = $t += 600;
same(0, zfsmScheduleRun('dd000001', $cfg, $n), 'copies under backup during a Data-Rebuild');
same(array(array('backup/cache', 'backup/cache/data', 'backup/cache/other'), array('disk1/data@'.$name($n)), array('disk1/data/kid@'.$name($n))),
	array(array_values(preg_grep('~^backup/(?!replicas)~', $datasets())), $snapshots('disk1/data'), $snapshots('disk1/data/kid')), 'cache\'s copied; disk1\'s snapshots taken, no level made for them');
same(array(0, array()), array(zfsmScheduleFailures('dd000001'), $read('notify-detail.log')), 'no problem, nothing notified');
same(array($n, 'worked, some held by an array check'), $lastRun('dd000001'), 'Last Run: it worked, and the check held some');
same(1, $logged('/ Schedule dd000001: Scheduled copies under backup: 2 of 4 dataset\(s\) copied\. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes \(disk1\/data, disk1\/data\/kid\)$/'), 'its line says which wait');
same(1, $logged('/ Replication of disk1\/data\/kid to backup\/disk1\/data\/kid: snapshot taken, not sent while a Data-Rebuild runs; /'), 'each one logged');
// The same copies started by a script's call with --wait: cache's sent, disk1's held, so not all of it done.
$save($job('dd000001', '', 'backup/', 'called'));
$reset();
$had = array(count($snapshots('backup/cache/data')), count($snapshots('backup/cache/other')));
same(array($undone, array($had[0] + 1, $had[1] + 1), array()), array($waited('dd000001'), array(count($snapshots('backup/cache/data')), count($snapshots('backup/cache/other'))),
	array_values(preg_grep('~^backup/disk1~', $datasets()))), 'a call with --wait of copies under a dataset, some held: not all of it done, exit 1; the rest sent');
putenv('ZFSM_TEST_SEND_FAIL=1');
same(1, zfsmScheduleRunByScript('dd000001', $cfg, $t += 600), 'one with a problem besides the held: the problem, as cron\'s');
same(array('warning: 0 of 4 datasets copied to backup. Waiting for a parity operation to end: 2. Not copied: cache/data and 1 more. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'),
	$read('notify-detail.log'), 'the held are counted, not named as not copied');
putenv('ZFSM_TEST_SEND_FAIL');
// A run its notifier tells as skipped, here snapshots of a pool not imported: not all of it done, as a call that waits reads it.
$save($job('dd000006', 'gone/data', '', 'called'), $job('cc000003', 'cache/other', 'backup/other', 'called'));
$reset();
same(array(ZFSM_SCHEDULE_CALL_UNDONE, 1), array(zfsmScheduleRunByScript('dd000006', $cfg, $t += 600),
	$logged('/ Schedule dd000006: Scheduled snapshots of gone\/data not taken: its pool is not imported$/')), 'a script\'s run told as skipped, its pool not imported');
same(0, zfsmScheduleRunByScript('cc000003', $cfg, $t += 600), 'and one that did it all, as cron\'s');
// Into an array disk: all of them wait; a run that only waited clears no problem.
$save($job('dd000002', '', 'disk2/'));
$failed('dd000002', 1);
$reset();
same(array(0, 1, array()), array(zfsmScheduleRun('dd000002', $cfg, $t += 600), zfsmScheduleFailures('dd000002'), $read('notify-detail.log')), 'copies into disk2: held, the problem still counted');
same(array($t, 'held by an array check'), $lastRun('dd000002'), 'Last Run: the check held them all');
same(1, $logged('/ Schedule dd000002: Scheduled copies under disk2: 0 of 5 dataset\(s\) copied\. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes \(backup\/replicas, cache\/data, cache\/other, and 2 more\)$/'), 'all of them, backup\'s too');
same(array(), array_values(preg_grep('~^disk2/~', $datasets())), 'nothing made in disk2');
// Paused: each is copied.
$save($job('dd000001', '', 'backup/'));
$var(array('mdResync' => '0', 'mdResyncPos' => '1200', 'mdResyncAction' => 'recon D1'));
$reset();
same(0, zfsmScheduleRun('dd000001', $cfg, $t += 600), 'the next run, paused');
same(1, $logged('/ Schedule dd000001: Scheduled copies under backup: 4 of 4 dataset\(s\) copied$/'), 'copies all four');
$fresh();
// A copy sent whose bookmark could not be made, told as a problem: a call with --wait says so, though the copy is there.
$save($job('cc000005', 'cache/other', 'backup/marked', 'called'));
putenv('ZFSM_TEST_BOOKMARK_FAIL=1');
same(array(array(1, array('Ended with a problem: /var/log/zfs.master.log says why')), 1, 1), array($waited('cc000005'), count($snapshots('backup/marked')),
	$logged('/ Replication of cache\/other@\S+ to backup\/marked finished \(in full\)\. The bookmark for the next run could not be made: /')), 'a call with --wait of a copy whose bookmark could not be made: a problem, exit 1; the copy there');
putenv('ZFSM_TEST_BOOKMARK_FAIL');
$fresh();
// The check ends as disk1/data's snapshot is taken: that copy keeps the answer its run read, and its child waits with it.
$save($job('dd000003', '', 'backup/'));
$var(array('fsState' => 'Started'));
rename($root.'/var/local/emhttp/var.ini', $root.'/var/local/emhttp/var.ini.next');
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'recon D1'));
putenv('ZFSM_TEST_SNAP_RACE=disk1/data');
putenv('ZFSM_TEST_SNAP_RACE_INI='.$root.'/var/local/emhttp/var.ini');
$reset();
same(array(0, 0, array(), false), array(zfsmScheduleRun('dd000003', $cfg, $t += 600), zfsmScheduleFailures('dd000003'), $read('notify-detail.log'),
	is_file($root.'/var/local/emhttp/var.ini.next')), 'a check that ends during the run: no problem, and it ended');
same(1, $logged('/ Schedule dd000003: Scheduled copies under backup: 2 of 4 dataset\(s\) copied\. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes \(disk1\/data, disk1\/data\/kid\)$/'), 'both of disk1\'s held');
same(array(), array_values(preg_grep('~^send .* disk1/~', $read('calls.log'))), 'none of disk1\'s sent');
putenv('ZFSM_TEST_SNAP_RACE');
putenv('ZFSM_TEST_SNAP_RACE_INI');
$fresh();
// A check that starts as disk1/data's snapshot is taken: its run asks again, so that copy waits, and its child with it.
$save($job('dd000004', '', 'backup/'));
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'recon D1'));
rename($root.'/var/local/emhttp/var.ini', $root.'/var/local/emhttp/var.ini.next');
$var();
putenv('ZFSM_TEST_SNAP_RACE=disk1/data');
putenv('ZFSM_TEST_SNAP_RACE_INI='.$root.'/var/local/emhttp/var.ini');
$reset();
same(array(0, false), array(zfsmScheduleRun('dd000004', $cfg, $t += 600), is_file($root.'/var/local/emhttp/var.ini.next')), 'a check that starts during the run');
same(1, $logged('/ Schedule dd000004: Scheduled copies under backup: 2 of 4 dataset\(s\) copied\. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes \(disk1\/data, disk1\/data\/kid\)$/'), 'both of disk1\'s held');
same(array(), array_values(preg_grep('~^send .* disk1/~', $read('calls.log'))), 'none of disk1\'s sent');
putenv('ZFSM_TEST_SNAP_RACE');
putenv('ZFSM_TEST_SNAP_RACE_INI');
$var();
$fresh();
// One that starts at disk1/data's snapshot and ends at cache/data's: the run's hold still holds disk1/data/kid, copied after both.
$save($job('dd000005', '', 'backup/'));
$ini = $root.'/var/local/emhttp/var.ini';
$var();
rename($ini, $ini.'.later');
$var(array('mdResync' => '976762552', 'mdResyncAction' => 'recon D1'));
rename($ini, $ini.'.next');
$var();
putenv('ZFSM_TEST_SNAP_RACE=disk1/data|cache/data');
putenv('ZFSM_TEST_SNAP_RACE_INI='.$ini);
$reset();
$valid = zfsmScheduleRead()['valid'];
$n = $name($t += 600);
$each = zfsmScheduleCopiesEach(zfsmReplicaTargetOpen(''), $valid['dd000005'], $valid, $cfg, array('disk1/data', 'cache/data', 'disk1/data/kid'), zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT), $n, 0);
same(array(array('cache/data' => true), array(array(), array(), array('disk1/data', 'disk1/data/kid'), array(), array(), array()), array(false, false)), array(array_column($each[0], 1, 0), array_slice($each, 1), array(is_file($ini.'.next'), is_file($ini.'.later'))), 'a check that starts and ends between two copies: cache/data copied, both of disk1\'s held');
same(array(), array_values(preg_grep('~^send .* disk1/~', $read('calls.log'))), 'none of disk1\'s sent');
putenv('ZFSM_TEST_SNAP_RACE');
putenv('ZFSM_TEST_SNAP_RACE_INI');
$var();
$fresh();

// This server receiving: while its array is not started it refuses each request, after the sender's key is checked.
$serve = function($request, $area = 'backup/replicas/tower') use ($work) {
	$io = array(fopen('/dev/null', 'r'), fopen($work.'/out', 'w'), fopen($work.'/err', 'w'));
	$code = zfsmServeReplica($request, $area, $io);
	foreach ($io as $handle) fclose($handle);
	return array($code, file_get_contents($work.'/out'), file_get_contents($work.'/err'));
};
$var(array('fsState' => 'Stopped'));
$reset();
same(array(1, '', "The array on the receiving server is stopped\n"), $serve('zfsm-replica 1 hello'), 'hello, the array stopped');
same(array(1, '', "The array on the receiving server is stopped\n"), $serve('zfsm-replica 1 exists '.bin2hex('backup/replicas/tower/data')), 'any request');
same(array(1, '', "This server does not accept replicas from this key\n"), $serve('zfsm-replica 1 hello', null), 'a key it doesn\'t accept learns nothing of the array');
same(array(), $read('calls.log'), 'zfs not asked');
same(1, $logged('/ error \[\d+\] Replication request from an unknown address refused: The array on the receiving server is stopped /'), 'logged as an error');
$var(array('fsState' => 'Stopping'));
same(array(1, '', "The array on the receiving server is stopping\n"), $serve('zfsm-replica 1 hello'), 'stopping');
$var(array('startMode' => 'Maintenance'));
same(array(1, '', "The array on the receiving server is in Maintenance mode\n"), $serve('zfsm-replica 1 hello'), 'in Maintenance mode');
$var();
same(array(0, "zfsm-replica 1\narea backup/replicas/tower\n", ''), $serve('zfsm-replica 1 hello'), 'started: hello answers');

// An array stop, as a run sees it once zfsmJobsStop asked it to end (zfsmJobStopping, set here as its SIGUSR1 sets it): it ends, logs
// why as a notice, and notifies and counts nothing.
$stop = function($on) { $GLOBALS['zfsm_stopping'] = $on; };
$save($job('ee000001', 'cache/data', 'backup/edata'), $job('ee000002', 'cache/data', ''), $job('ee000003', '', 'backup/'), $job('ee000004', 'cache/other', 'backup/eother'));
$failed('ee000001', 2);
$reset();
putenv('ZFSM_TEST_SEND_HANG=1');
$GLOBALS['zfsm_stop_mid_send'] = true;
$at = $t += 600;
$begin = time();
same(array(1, true), array(zfsmScheduleRun('ee000001', $cfg, $at), time() - $begin < 10), 'a copy an array stop ends mid-send, at once');
putenv('ZFSM_TEST_SEND_HANG');
$GLOBALS['zfsm_stop_mid_send'] = false;
$stop(false);
same(array(2, array()), array(zfsmScheduleFailures('ee000001'), $read('notify-detail.log')), 'not notified, its problems in a row as they were');
same(array($at, 'stopped by an array stop'), $lastRun('ee000001'), 'Last Run: the array stop ended it');
same(1, $logged('/ notice \[\d+\] Replication of cache\/data@'.$name($at).' to backup\/edata \(in full\) stopped: the array is stopping\. The next run carries on from where it stopped\.$/'), 'logged as a notice');
// The next run carries on from the token; a stop as that pass lands begins no second pass, and the snapshot it took goes.
$reset();
$GLOBALS['zfsm_stop_after_send'] = true;
$next = $t += 600;
same(1, zfsmScheduleRun('ee000001', $cfg, $next), 'the next run, stopped as its first pass lands');
$GLOBALS['zfsm_stop_after_send'] = false;
$stop(false);
same(array(array('send -P -v -t tok:cache/data@'.$name($at)), array(), array(), 2, array()), array(array_values(preg_grep('/ -n /', $calls('send'), PREG_GREP_INVERT)), array_values(preg_grep('/@'.$name($next).'\b/', array_merge($calls('send'), $calls('hold')))), preg_grep('/@'.$name($next).'$/', $snapshots('cache/data')), zfsmScheduleFailures('ee000001'), $read('notify-detail.log')), 'carries on from where the stopped one stopped, then plans, holds and sends nothing more: the snapshot it took is gone, nothing counted or notified');
same(1, $logged('/ notice \[\d+\] Replication of cache\/data to backup\/edata not started: the array is stopping$/'), 'the second pass logged why');
// A run that takes its lock once the array is stopping (zfsmJobStopNow), as zfsmJobsStop may have looked before it: it gives it back.
$reset();
$var(array('fsState' => 'Stopping'));
$valid = zfsmScheduleRead()['valid'];
same(array(0, array(), array(), true, false), array(zfsmScheduleSnapshotRun($valid['ee000002'], $valid, $cfg, $t += 600, zfsmScheduleNotifier('ee000002')), $calls('snapshot'), $read('notify-detail.log'), zfsmJobStopping(), zfsmJobRunning(zfsmScheduleLockFile('ee000002'))), 'a snapshot run that takes its lock while the array is stopping takes none, notifies nothing, frees its lock');
same(1, $logged('/ notice \[\d+\] Schedule ee000002: Scheduled snapshots not taken: the array is stopping$/'), 'the snapshot run logged why');
$stop(false);
$reset();
same(array(1, array(), array(), array(), true, false), array(zfsmRunReplicate('cache/data', 'late', 'backup/late', null, true), $calls('snapshot'), $calls('send'), $read('notify-detail.log'), zfsmJobStopping(), zfsmJobRunning(zfsmJobLockFile('cache/data', 'replicate'))), 'Replicate by hand that takes its lock while the array is stopping takes no snapshot, sends and notifies nothing, frees its lock');
same(1, $logged('/ notice \[\d+\] Replication of cache\/data to backup\/late not started: the array is stopping$/'), 'Replicate by hand logged why');
$var();
// One asked to end after it took its lock stops before each pool (here the part of the run under its lock).
same(array('Scheduled snapshots of 0 of 1 dataset(s) (cache/data and below) taken. Stopped: the array is stopping. The next run takes the rest', false), array_slice(zfsmScheduleSnapshotsTaken($valid['ee000002'], $valid, $cfg, $t += 600, ZFSM_SCHEDULE_COVER_WAIT), 0, 2), 'a snapshot run an array stop ends takes none');
same(array(), $calls('snapshot'), 'not one');
$stop(false);
$reset();
putenv('ZFSM_TEST_SEND_HANG=1');
$GLOBALS['zfsm_stop_mid_send'] = true;
$sent = function() use ($calls) { return array_values(array_map(function($line) { return preg_replace('/^.* (\S+)@\S+$/', '$1', $line); }, preg_grep('/ -n /', $calls('send'), PREG_GREP_INVERT))); };
same(array(0, array('cache/data'), array()), array(zfsmScheduleRun('ee000003', $cfg, $t += 600), $sent(), $read('notify-detail.log')), 'a Replicate Every Dataset run an array stop ends mid-send sends none after it, notifies nothing');
putenv('ZFSM_TEST_SEND_HANG');
$GLOBALS['zfsm_stop_mid_send'] = false;
same(1, $logged('/ notice \[\d+\] Schedule ee000003: Scheduled copies under backup: 0 of 4 dataset\(s\) copied\. Replication of cache\/data@\S+ to backup\/cache\/data stopped: the array is stopping\. The next run carries on from where it stopped; cache\/other and the datasets after it were not copied: the array is stopping$/'), 'the copies run logged why');
// A copy that waits for another copy of its dataset stops waiting; one whose lock came free as the stop landed gives it back.
$copy = function() { return zfsmRunReplicate('cache/other', 'wait', 'backup/eother', null, true, '', array('notify' => zfsmScheduleNotifier('ee000004'), 'wait' => 3)); };
$other = zfsmJobLock(zfsmJobLockFile('cache/other', 'replicate'));
$reset();
$stop(true);
$begin = time();
same(array(1, array(), 0, array()), array($copy(), $calls('snapshot'), zfsmScheduleFailures('ee000004'), $read('notify-detail.log')), 'a copy waiting for another stops waiting, its snapshot not taken, nothing counted or notified');
same(true, time() - $begin < 2, 'at once');
same(1, $logged('/ notice \[\d+\] Replication of cache\/other to backup\/eother not started: the array is stopping$/'), 'the copy that waited logged why');
zfsmJobUnlock($other);
$reset();
same(array(1, array(), array(), false), array($copy(), $calls('snapshot'), $calls('send'), zfsmJobRunning(zfsmJobLockFile('cache/other', 'replicate'))), 'a copy whose lock is free once the stop landed takes no snapshot, sends nothing, frees its lock');
$stop(false);
// A receive here that an array stop ends: its SIGUSR1 lands as the sender's stream is read.
class ZfsmStopMidStream {
	public $context;
	private $file;
	public function stream_open($path, $mode, $options, &$opened) { return ($this->file = fopen(substr($path, strlen('zfsmstop://')), 'r')) !== false; }
	public function stream_read($count) { $GLOBALS['zfsm_stopping'] = true; return fread($this->file, $count); }
	public function stream_eof() { return feof($this->file); }
	public function stream_stat() { return fstat($this->file); }
}
stream_wrapper_register('zfsmstop', 'ZfsmStopMidStream');
$serve('zfsm-replica 1 hello');
runProcess('zfs', array('snapshot', 'cache/data@sent'));
exec(escapeshellarg(zfsmCommandPath('zfs')).' send cache/data@sent > '.escapeshellarg($work.'/stream').' 2>/dev/null');
putenv('ZFSM_TEST_RECV_FAIL=1');
$receive = function($stream, $with = '') use ($work) {
	$io = array(fopen($stream, 'r'), fopen($work.'/out', 'w'), fopen($work.'/err', 'w'));
	$code = zfsmServeReplica('zfsm-replica 1 receive '.bin2hex('backup/replicas/tower/data').$with, 'backup/replicas/tower', $io);
	foreach ($io as $handle) fclose($handle);
	return array($code, file_get_contents($work.'/err'));
};
same(1, $receive('zfsmstop://'.$work.'/stream')[0], 'a receive here an array stop ends');
// A clone's copy sent whole (zfsmReplicaCloneTwin) has nothing kept for the next run.
foreach (array(array('clone', 'cache/data@sent', 'cache/twin'), array('snapshot', 'cache/twin@k')) as $args) same(0, runProcess('zfs', $args)['code'], 'zfs '.implode(' ', $args));
exec(escapeshellarg(zfsmCommandPath('zfs')).' send -i cache/data@sent cache/twin@k > '.escapeshellarg($work.'/cloned').' 2>/dev/null');
$GLOBALS['zfsm_stopping'] = false;
same(1, $receive('zfsmstop://'.$work.'/cloned', ' '.bin2hex('backup/replicas/tower/other@sent').' whole')[0], 'and one of a clone sent whole');
same(1, $logged('/ notice \[\d+\] Replication from an unknown address into backup\/replicas\/tower\/data stopped: the array here is stopping\. The next run of the sender starts again\.$/'), 'which says it starts again');
putenv('ZFSM_TEST_RECV_FAIL');
same(1, $logged('/ notice \[\d+\] Replication from an unknown address into backup\/replicas\/tower\/data stopped: the array here is stopping\. The next run of the sender carries on\.$/'), 'the receive logged why');
// One that takes its slot once the stop began gives it back (zfsmJobStopNow).
$reset();
same(array(array(1, "The array on the receiving server is stopping\n"), array(), false), array($receive($work.'/stream'), $calls('receive'), zfsmJobRunning(substr(zfsmJobLockFile('backup/replicas/tower', 'replica-serve'), 0, -strlen('.lock')).'.0.lock')), 'a receive that takes its slot after the stop began is refused, its slot free');
$log = (string)file_get_contents(zfsmLogFile());
same(array(2, 0), array(preg_match_all('/ notice \[\d+\] Replication request from an unknown address refused: The array on the receiving server is stopping /', $log), preg_match_all('/ error \[\d+\] .* is stopping /', $log)), 'both refusals during a stop, before and after the slot, are notices');
$stop(false);
$fresh();

// zfsmJobsStop itself, through the scripts in sessions of their own, with pcntl as Unraid's PHP has it (ZFSM_TEST_PCNTL).
$scripts = array(
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php', 'run', '0a1b2c3d'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php', 'now', '0a1b2c3d', '1800000000'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php', 'called', '0a1b2c3d', '1800000000'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/replicate.php', 'tank/data', 'b', 'backup/data'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/replica-serve.php', 'nas'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php', 'stop'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php', 'heal'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php', 'call', '0a1b2c3d'),
	array('/usr/bin/php', '-q', '/usr/local/emhttp/plugins/zfs.master/scripts/rewrite.php', 'tank/data'),
	array('php-fpm: pool www'),
);
same(array(1, 1, 1, 1, 1, 0, 0, 0, 1, 0), array_map(function($words) { return preg_match(ZFSM_JOBS_STOPPED, implode("\0", $words)."\0"); }, $scripts), 'the runs an array stop ends, by their command line');
same(array(0, 0), array(zfsmJobsStop(1), $logged('/ Array stop: /')), 'none running: nothing to do');
// Only a zfs stuck on a disk outlives SIGKILL, so its line is checked here alone.
same('Array stop: 2 process(es) of ZFS Master NG runs had not ended after 20 seconds, so they were killed; 1 was still ending 5 seconds later and may keep a pool from being released', zfsmJobsKilledSaid(2, 1, 20), 'one the kill has not ended yet is told');
same('Array stop: 3 process(es) of ZFS Master NG runs had not ended after 20 seconds, so they were killed; 2 were still ending 5 seconds later and may keep a pool from being released', zfsmJobsKilledSaid(3, 2, 20), 'two of them');
$pcntl = getenv('ZFSM_TEST_PCNTL');
$docroot = getenv('ZFSM_TEST_DOCROOT');
if ($pcntl) {
	file_put_contents($work.'/php', "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -n -d '.escapeshellarg('extension='.$pcntl)." \"\$@\"\n");
	chmod($work.'/php', 0755);
	$GLOBALS['zfsm_php'] = $work.'/php';
	$GLOBALS['docroot'] = $docroot;
	// The script notifies through its own docroot's notify.
	@mkdir($docroot.'/plugins/dynamix/scripts', 0755, true);
	copy(__DIR__.'/fixtures/unraid/notify', $docroot.'/plugins/dynamix/scripts/notify');
	chmod($docroot.'/plugins/dynamix/scripts/notify', 0755);
	register_shutdown_function(function() use ($docroot) { exec('rm -rf '.escapeshellarg($docroot.'/plugins/dynamix')); });
	$sending = function($zdest) use ($read) { for ($i = 0; $i < 200 && !preg_grep('/^receive .* '.preg_quote($zdest, '/').'$/', $read('calls.log')); $i++) usleep(50000); usleep(300000); };
	$job_log = function() { return (string)@file_get_contents('/var/log/zfs.master.log'); };
	// A scheduled run, and Unraid's stop, through the scripts.
	$save($job('ee000005', 'cache/data', 'backup/sched'));
	@mkdir('/boot/config/plugins/zfs.master', 0700, true);
	copy(zfsmScheduleFile(), '/boot/config/plugins/zfs.master/schedules.json');
	register_shutdown_function(function() { @unlink('/boot/config/plugins/zfs.master/schedules.json'); });
	$reset();
	putenv('ZFSM_TEST_SEND_HANG=1');
	zfsmStartJob('schedule.php', array('run', 'ee000005'), null);
	$sending('backup/sched');
	exec(escapeshellarg($work.'/php').' -q '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php').' stop', $out, $code);
	same(array(0, false, array()), array($code, zfsmJobRunning(zfsmJobLockFile('cache/data', 'replicate')), $read('notify-detail.log')), 'schedule.php stop ends a scheduled run, nothing notified');
	same(1, preg_match('/ notice \[\d+\] Replication of cache\/data@\S+ to backup\/sched \(in full\) stopped: the array is stopping\. The next run carries on from where it stopped\.$/m', $job_log()), 'the scheduled run logged why');
	// A script's call with --wait whose run the stop ends: said and exited as ended early, not as done. The caller's PHP starts the run.
	$save($job('ee000007', 'cache/data', 'backup/called', 'called'));
	copy(zfsmScheduleFile(), '/boot/config/plugins/zfs.master/schedules.json');
	file_put_contents($work.'/php.php', '<?php $GLOBALS["zfsm_php"] = '.var_export($work.'/php', true).';');
	// Each call names its snapshot from its second: a second of its own, past the run before's snapshot of cache/data.
	$next_second = function() { for ($at = time(); time() <= $at; ) usleep(50000); };
	$reset();
	$next_second();
	$caller = proc_open(array($work.'/php', '-d', 'auto_prepend_file='.$work.'/php.php', '-q', $docroot.'/plugins/zfs.master/scripts/schedule.php', 'call', 'ee000007', '--wait'),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$sending('backup/called');
	same(1, count(preg_grep('/^receive .* backup\/called$/', $read('calls.log'))), 'its copy is sending when the array stops');
	exec(escapeshellarg($work.'/php').' -q '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php').' stop', $out, $code);
	$said = array(stream_get_contents($pipes[1]), stream_get_contents($pipes[2]));
	same(array(0, 1, '', "Ended early, as the array is stopping: /var/log/zfs.master.log says what it did\n"), array_merge(array($code, proc_close($caller)), $said),
		'a call with --wait whose copy the stop ends exits 1 and says so');
	same(array(1, array()), array(preg_match('/ notice \[\d+\] Replication of cache\/data@\S+ to backup\/called \(in full\) stopped: the array is stopping\./m', $job_log()),
		$read('notify-detail.log')), 'its run logged why, nothing notified');
	// A Snapshots run the stop ends returns 0 as cron's (zfsmScheduleSnapshotTell): the call still says it ended early.
	$save($job('ee000008', 'cache/data', '', 'called'));
	copy(zfsmScheduleFile(), '/boot/config/plugins/zfs.master/schedules.json');
	$reset();
	putenv('ZFSM_TEST_SNAP_HANG=cache/data');
	$next_second();
	$caller = proc_open(array($work.'/php', '-d', 'auto_prepend_file='.$work.'/php.php', '-q', $docroot.'/plugins/zfs.master/scripts/schedule.php', 'call', 'ee000008', '--wait'),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	for ($i = 0; $i < 200 && !preg_grep('/^snapshot .* cache\/data@\S+$/', $read('calls.log')); $i++) usleep(50000);
	same(1, count(preg_grep('/^snapshot .* cache\/data@\S+$/', $read('calls.log'))), 'its snapshot is being taken when the array stops');
	exec(escapeshellarg($work.'/php').' -q '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php').' stop', $out, $code);
	putenv('ZFSM_TEST_SNAP_HANG');
	$said = array(stream_get_contents($pipes[1]), stream_get_contents($pipes[2]));
	same(array(0, 1, '', "Ended early, as the array is stopping: /var/log/zfs.master.log says what it did\n", array()),
		array_merge(array($code, proc_close($caller)), $said, array($read('notify-detail.log'))), 'a call with --wait whose snapshots the stop ends exits 1 and says so, nothing notified');
	// A default snapshot run the stop reaches in its first pool: what that pool took and could not take is still logged.
	$was = array_map(function($file) use ($read) { return $read('pool/'.$file); }, array('datasets' => 'datasets', 'marks' => 'marks', 'props' => 'props', 'holds' => 'holds'));
	$fresh();
	$reset();
	$save($job('ee000006', '', ''));
	copy(zfsmScheduleFile(), '/boot/config/plugins/zfs.master/schedules.json');
	putenv('ZFSM_TEST_SNAP_FAIL=cache/other');
	putenv('ZFSM_TEST_SNAP_HANG=cache/data');
	zfsmStartJob('schedule.php', array('run', 'ee000006'), null);
	for ($i = 0; $i < 200 && !preg_grep('/^snapshot .* cache\/data@\S+$/', $read('calls.log')); $i++) usleep(50000);
	exec(escapeshellarg($work.'/php').' -q '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php').' stop', $out, $code);
	putenv('ZFSM_TEST_SNAP_HANG');
	putenv('ZFSM_TEST_SNAP_FAIL');
	$took = array_values(array_map(function($line) { return explode('@', explode("\t", $line)[0])[0]; }, preg_grep('/@/', $read('pool/marks'))));
	same(array(0, array(), array('cache/data')), array($code, $read('notify-detail.log'), $took), 'a snapshot run the stop reaches in its first pool takes no pool after it, notifies nothing');
	same(1, preg_match('/ notice \[\d+\] Schedule ee000006: Scheduled snapshots of 1 of 5 dataset\(s\) taken\. Could not take cache\/other@\S+ \(cannot create snapshot .cache\/other@\S+.: out of space\)\. Stopped: the array is stopping\. The next run takes the rest$/m', $job_log()), 'and logs what that pool took and could not take');
	foreach ($was as $file => $lines) $pool($file, $lines);
	runProcess('zfs', array('snapshot', 'cache/data@s'));
	runProcess('zfs', array('snapshot', 'cache/other@s'));
	$reset();
	putenv('ZFSM_TEST_SEND_HANG=1');
	same(array('cache/data' => 'Replication to backup/hand started; a notification says when it is done'), zfsmStartReplicate('cache/data', 's', 'backup/hand', $cfg)['succeeded'], 'Replicate by hand, its send going on');
	$sending('backup/hand');
	$begin = microtime(true);
	same(0, zfsmJobsStop(10), 'an array stop ends it');
	same(array(true, false, array()), array(microtime(true) - $begin < 5, zfsmJobRunning(zfsmJobLockFile('cache/data', 'replicate')), $read('notify-detail.log')), 'in seconds, its lock free, nothing notified');
	same(1, preg_match('/ notice \[\d+\] Replication of cache\/data@s to backup\/hand \(in full\) stopped: the array is stopping\. Replicate it again to carry on from where it stopped\.$/m', $job_log()), 'it logged why, for a run by hand');
	same(1, count(preg_grep('/^backup\/hand\treceive_resume_token\ttok:cache\/data@s$/', $read('pool/props'))), 'and its copy can carry on');
	// Rewrite, which no run carries on: its notification says to start it again.
	mkdir($work.'/data');
	putenv('ZFSM_TEST_REWRITE_LOG='.$work.'/rewrite.log');
	putenv('ZFSM_TEST_REWRITE_PAUSE=30');
	$props = $read('pool/props');
	$pool('props', array_merge($props, array("cache/data\tmounted\tyes", "cache/data\tmountpoint\t".$work.'/data')));
	$reset();
	same(array('cache/data' => 'Rewrite started; a notification says when it is done'), zfsmStartRewrite('cache/data', false)['succeeded'], 'a rewrite');
	for ($i = 0; $i < 200 && $read('rewrite.log') === array(); $i++) usleep(50000);
	usleep(300000);
	$begin = microtime(true);
	same(array(0, true), array(zfsmJobsStop(10), microtime(true) - $begin < 5), 'an array stop ends it, in seconds');
	for ($i = 0; $i < 100 && $read('notify-detail.log') === array(); $i++) usleep(50000);
	same(array(false, array('warning: Rewrite of cache/data stopped: the array is stopping. Start it again once the array is up: it begins with the first file')),
		array(zfsmJobRunning(zfsmJobLockFile('cache/data', 'rewrite')), $read('notify-detail.log')), 'its lock free, and told');
	same(1, preg_match('/ notice \[\d+\] Rewrite of cache\/data stopped: the array is stopping\./m', $job_log()), 'and logged');
	// Its zfs started after the stop looked, so only the run got the signal: it ends zfs itself.
	$reset();
	unlink($work.'/rewrite.log');
	$run = proc_open(array($work.'/php', '-d', 'auto_prepend_file='.$work.'/php.php', '-q', $docroot.'/plugins/zfs.master/scripts/rewrite.php', 'cache/data'), array(1 => array('file', '/dev/null', 'w')), $pipes);
	for ($i = 0; $i < 200 && $read('rewrite.log') === array(); $i++) usleep(50000);
	usleep(300000);
	$begin = microtime(true);
	proc_terminate($run, 10);
	same(array(1, true, 1), array(proc_close($run), microtime(true) - $begin < 5, count(preg_grep('/^warning: Rewrite of cache\/data stopped: /', $read('notify-detail.log')))), 'a rewrite whose zfs the stop missed ends too, and is told');
	putenv('ZFSM_TEST_REWRITE_PAUSE');
	$pool('props', $props);
	// A run that does not end, here a PHP without pcntl, which SIGUSR1 ends at once: what it started is killed.
	file_put_contents($work.'/php-plain', "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY)." -n \"\$@\"\n");
	chmod($work.'/php-plain', 0755);
	$GLOBALS['zfsm_php'] = $work.'/php-plain';
	putenv('ZFSM_TEST_SEND_HANG=stubborn');
	zfsmStartReplicate('cache/other', 's', 'backup/stubborn', $cfg);
	$sending('backup/stubborn');
	// As event/stopping runs it, while an update installs: the plg's flock, held all through, however long the update takes.
	$installing = proc_open(array('flock', '/var/run/zfs.master.install.lock', 'cat'), array(0 => array('pipe', 'r')), $update);
	$probe = fopen('/var/run/zfs.master.install.lock', 'c');
	for ($i = 0; $i < 100 && flock($probe, LOCK_SH | LOCK_NB); $i++) {
		flock($probe, LOCK_UN);
		usleep(50000);
	}
	fclose($probe);
	// Done within 25 seconds, it killed the run: the stubborn send ends by itself only at 30 (tests/fixtures/bin/zfs).
	$begin = microtime(true);
	exec('timeout 30 '.escapeshellarg($work.'/php').' -q '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php').' stop', $out, $code);
	$during = array($code, microtime(true) - $begin < 25, proc_get_status($installing)['running'], zfsmJobRunning(zfsmJobLockFile('cache/other', 'replicate')), zfsmJobHolders());
	$logged_then = preg_match('/ Array stop: [0-9]+ process\(es\) of ZFS Master NG runs had not ended after 20 seconds, so they were killed$/m', $job_log());
	fclose($update[0]);
	proc_close($installing);
	putenv('ZFSM_TEST_SEND_HANG');
	same(array(array(1, true, true, false, array()), 1), array($during, $logged_then), 'a run that does not end in time is killed with its commands and logged, the stop done while an update still holds its lock');
	// A page that holds a dataset's lock for a moment is no run of ours.
	$page = proc_open(array(PHP_BINARY, '-n', '-r', '$lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); sleep(30);', zfsmJobLockFile('cache/data', 'replicate')), array(), $pipes);
	for ($i = 0; $i < 100 && !zfsmJobRunning(zfsmJobLockFile('cache/data', 'replicate')); $i++) usleep(50000);
	same(array(0, true), array(zfsmJobsStop(1), proc_get_status($page)['running']), 'a page holding a lock is left alone');
	proc_terminate($page, 9);
	proc_close($page);
	$GLOBALS['docroot'] = $work.'/docroot';
}
if (!$pcntl) echo "array checks: the array stop's run cases were not run (no ZFSM_TEST_PCNTL)\n";

echo "array checks tests passed\n";
