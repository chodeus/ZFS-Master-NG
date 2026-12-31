<?php
// Skip When Nothing Changed (include/ZFSMScheduleUnchanged.php), through the real store and runs: which pools a timed run of scheduled snapshots leaves out, and what
// it asks to know. The fake zpool and zfs share a small pool (ZFSM_TEST_REPL_DIR) whose writes count only after a sync, by the disk and by the snapshot.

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

$work = sys_get_temp_dir().'/zfsm-unchanged-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array($work.'/pool', $work.'/docroot/plugins/dynamix/scripts', $root.'/boot/config/plugins/zfs.master', $root.'/var/local/emhttp', $root.'/var/log', $root.'/sys/class/block') as $folder) mkdir($folder, 0755, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'CALL_LOG' => 'calls.log', 'NOTIFY_LOG' => 'notify.log', 'NOTIFY_DETAIL_LOG' => 'notify-detail.log', 'SYS_BLOCK' => 'root/sys/class/block') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
$GLOBALS['zfsm_root'] = $root;
// Every run notifies.
file_put_contents($root.'/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\r\nschedule_notify=\"all\"\r\n");

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$every = array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 2);
$on = array('general' => array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => '1', 'skip_unchanged' => '1'));
$cfg = loadConfig($on);
$t = 1800000000;
$write = function($dataset) use ($work) { file_put_contents($work.'/pool/unsynced', $dataset."\n", FILE_APPEND); };
// A server just started: two pools, tank on two disks and disk1 on Unraid's md1p1, which counts nothing: disks.ini says sdc is behind it.
$fresh = function($jobs = null) use ($pool, $root, $every) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/ro\tfilesystem", "tank/vm\tvolume", "disk1\tfilesystem", "disk1/media\tfilesystem"));
	$pool('props', array("tank/ro\treadonly\ton"));
	$pool('disks', array("tank\tsda1\tsda1", "tank\tnvme0n1p1\tnvme0n1p1", "disk1\tmd1p1\tsdc"));
	$pool('load', array('4242'));
	foreach (array('marks', 'holds', 'written', 'unsynced') as $file) $pool($file, array());
	foreach (array('sda1' => 100, 'nvme0n1p1' => 200, 'sdc' => 300, 'md1p1' => 0) as $disk => $sectors) {
		if (!is_dir($root.'/sys/class/block/'.$disk)) mkdir($root.'/sys/class/block/'.$disk);
		file_put_contents($root.'/sys/class/block/'.$disk.'/stat', "     500        0     4000       10       50        0 $sectors       20        0       30       30\n");
	}
	file_put_contents($root.'/var/local/emhttp/disks.ini', "[\"disk1\"]\nname=\"disk1\"\ndevice=\"sdc\"\ndeviceSb=\"md1p1\"\nstatus=\"DISK_OK\"\n[\"cache\"]\nname=\"cache\"\ndevice=\"nvme0n1\"\ndeviceSb=\"nvme0n1p1\"\nstatus=\"DISK_OK\"\n");
	array_map('unlink', glob(zfsmJobDir('schedule').'/*'));
	file_put_contents(zfsmScheduleFile(), json_encode($jobs ?? array($every)));
};
// One run, an hour after the last unless $after says: what it took by pool, its log line, its Last Run and the calls it made; 'code' and 'told', its notifications.
$run = function($after = 3600, $id = '0a1b2c3d', $hand = false) use (&$t, &$cfg, $work, $read) {
	foreach (array('calls.log', 'notify.log', 'notify-detail.log') as $name) @unlink($work.'/'.$name);
	@unlink(zfsmLogFile());
	$t += $after;
	$code = $hand ? zfsmScheduleRunByHand($id, $cfg, $t) : zfsmScheduleRun($id, $cfg, $t);
	$took = array();
	foreach (preg_grep('/^snapshot /', $read('calls.log')) as $call) foreach (preg_grep('/@/', explode(' ', $call)) as $name) $took[explode('/', strstr($name, '@', true))[0]][] = strstr($name, '@', true);
	$lines = preg_grep('/started by Run Now/', explode("\n", trim((string)@file_get_contents(zfsmLogFile()))), PREG_GREP_INVERT);
	return array('code' => $code, 'took' => $took, 'log' => preg_replace('/^.* Schedule [0-9a-f]{8}: /', '', (string)end($lines)), 'last' => zfsmScheduleLast($id)['result'] ?? null,
		'told' => count($read('notify-detail.log')), 'calls' => $read('calls.log'));
};
$pools = function($made) { return implode(' ', array_keys($made['took'])); };
$all = array('tank' => array('tank/data', 'tank/vm'), 'disk1' => array('disk1/media'));
$none = 'Scheduled snapshots not taken: no dataset it covers changed since its last ones';

// Off, as saved by nobody: every run takes every pool, asks zpool nothing and keeps no record.
$fresh();
$cfg = loadConfig(array('general' => array_diff_key($on['general'], array('skip_unchanged' => 1))));
same(0, $cfg['skip_unchanged'], 'the setting is off by default');
foreach (array('first', 'second') as $which) {
	$made = $run();
	same(array($all, array(), false), array($made['took'], array_values(preg_grep('/^zpool |written@/', $made['calls'])), file_exists(zfsmUnchangedFile('0a1b2c3d'))), "off, the $which run");
}

// On, and nothing written: the first run takes every pool, the second asks zfs what was written since, the third only counts what the disks wrote.
$cfg = loadConfig($on);
$fresh();
$made = $run();
same(array(0, $all, 'Scheduled snapshots of 3 of 3 dataset(s) taken', 'worked', 1), array($made['code'], $made['took'], $made['log'], $made['last'], $made['told']), 'on, the first run');
$first = zfsmNewSnapshotName($cfg, $t);
$made = $run();
same(array(0, array(), $none, 'unchanged', 1), array($made['code'], $made['took'], $made['log'], $made['last'], $made['told']), 'the second leaves out both, told as every run is');
same(array('normal: '.$none.'.'), $read('notify-detail.log'), 'in its log line\'s words');
same(array('zpool sync tank', 'zpool status -LP tank', 'zpool get -H -p -o value load_guid tank', 'zpool sync disk1', 'zpool status -LP disk1', 'zpool get -H -p -o value load_guid disk1'), array_values(preg_grep('/^zpool /', $made['calls'])), 'it syncs each pool before it counts');
same(array("get -H -p -o value written@$first tank/data tank/vm", "get -H -p -o value written@$first disk1/media"), array_values(preg_grep('/^get /', $made['calls'])), 'and asks what was written since this schedule\'s last snapshots');
$quiet = array('zpool sync tank', 'zpool status -LP tank', 'zpool get -H -p -o value load_guid tank', 'zpool sync disk1', 'zpool status -LP disk1', 'zpool get -H -p -o value load_guid disk1', 'zpool list -H -o name');
$made = $run();
same(array($none, $quiet), array($made['log'], $made['calls']), 'the third asks zfs nothing, so no disk is read');
same(preg_match('/ \| nothing changed$/', zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), 'Every dataset')[0][4] ?? ''), 1, 'Last Run in Settings');

file_put_contents($root.'/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\r\nschedule_notify=\"problems\"\r\n");
$made = $run();
same(array('unchanged', 0), array($made['last'], $made['told']), 'told only when every run is');
file_put_contents($root.'/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\r\nschedule_notify=\"all\"\r\n");

// A write to one pool: its snapshots alone, in memory until the run syncs it; the other isn't listed.
$write('tank/data');
$made = $run();
same(array(array('tank' => $all['tank']), 'Scheduled snapshots of 2 of 2 dataset(s) taken. Left out, as no dataset it covers there changed since its last ones (disk1)', 'worked', 1), array($made['took'], $made['log'], $made['last'], $made['told']), 'a write to tank');
same(array(), preg_grep('/^(list|get) .*disk1/', $made['calls']), 'disk1 is not read');
same('', $pools($run()), 'nothing since');
// A write to a dataset it doesn't take: the disks wrote, zfs says nothing it covers did.
$write('tank/ro');
$made = $run();
same(array($none, 1), array($made['log'], count(preg_grep('/^get /', $made['calls']))), 'a write to a dataset it does not cover');
same(array(), array_merge(array_diff($calls = $run()['calls'], $quiet), array_diff($quiet, $calls)), 'and its count is kept, so the next asks zfs nothing');
// Another schedule's snapshots of the same datasets hide no write.
$write('disk1/media');
same(array(0, 0), array(runProcess('zpool', array('sync', 'disk1'))['code'], runProcess('zfs', array('snapshot', 'disk1/media@other', 'disk1@other'))['code']), 'another snapshot of disk1');
same('disk1', $pools($run()), 'a write before another snapshot of it');

// What makes a run take a pool though nothing was written to it.
$settled = function($jobs = null) use ($fresh, $run) { $fresh($jobs); $run(); $run(); same(array('', 'unchanged'), array(implode(' ', array_keys(($made = $run())['took'])), $made['last']), 'settled'); };
$settled();
same('tank disk1', $pools($run(3600, '0a1b2c3d', true)), 'Run Now');
same('', $pools($run()), 'whose snapshots count as the last');
$t += 3600;
same(array(0, 'worked'), array(zfsmScheduleRunByScript('0a1b2c3d', $cfg, $t), zfsmScheduleLast('0a1b2c3d')['result']), 'a script\'s run');
same('tank disk1', $pools($run(-7200)), 'a clock set back to before the last ones');
$settled();
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 3) + $every)));
same('tank disk1', $pools($run()), 'a schedule changed');
$settled();
$cfg['snap_prefix'] = 'other-';
same('tank disk1', $pools($run()), 'a setting changed');
$cfg = loadConfig($on);
$settled();
file_put_contents(zfsmScheduleStateFile('0a1b2c3d'), '{"failures":1,"told":true}');
$made = $run();
same(array('tank disk1', 0), array($pools($made), zfsmScheduleFailures('0a1b2c3d')), 'a run with a problem before it, which this one ends');
$settled();
$pool('marks', array_values(preg_grep('~^disk1/media@~', file($work.'/pool/marks', FILE_IGNORE_NEW_LINES), PREG_GREP_INVERT)));
file_put_contents($root.'/sys/class/block/sdc/stat', "1 1 1 1 1 1 999 1 1 1 1\n");
same('disk1', $pools($run()), 'the last snapshot of one dataset removed');
$settled();
$pool('datasets', array_merge(file($work.'/pool/datasets', FILE_IGNORE_NEW_LINES), array("disk1/new\tfilesystem")));
file_put_contents($root.'/sys/class/block/sdc/stat', "1 1 1 1 1 1 999 1 1 1 1\n");
same(array('disk1' => array('disk1/media', 'disk1/new')), $run()['took'], 'a new dataset');

// Not left out when its last ones would be over seven days old at the next run, or over Max Days when fewer; each pool by its own last ones.
$day = function($days, $every = array()) use (&$t, $fresh, $run, $pools) {
	// Monday 03:00:02 in UTC, as cron starts a run some seconds late.
	$fresh(array($every + array('every' => 'days', 'minute' => 0, 'hour' => 3) + $GLOBALS['every']));
	$t = 1800241202 - 86400;
	$run(86400);
	return array_map(function($after) use ($run, $pools) { return $pools($run($after * 86400)); }, $days);
};
date_default_timezone_set('UTC');
foreach (array(30 => 7, 7 => 7, 2 => 2, 1 => 1) as $days => $most) {
	$cfg = loadConfig(array('general' => array('snap_max_days_alert' => (string)$days) + $on['general']));
	same(array_merge($most > 1 ? array_fill(0, $most - 1, '') : array(), array('tank disk1')), $day(array_fill(0, $most, 1)), "daily, Max Days $days: taken again when $most days old");
}
$monday_thursday = array('days' => array(1, 4));
$cfg = loadConfig($on);
same(array('', 'tank disk1'), $day(array(3, 4), $monday_thursday), 'on Monday and Thursday: Thursday left out, as the last ones are seven days old on Monday');
$cfg = loadConfig(array('general' => array('snap_max_days_alert' => '5') + $on['general']));
same(array('tank disk1', 'tank disk1'), $day(array(3, 4), $monday_thursday), 'and with Max Days 5, taken on Thursday, as they would be older than that on Monday');
$cfg = loadConfig($on);
$fresh();
$run();
$write('tank/vm');
same('tank', $pools($run(3 * 86400)), 'tank taken again after three days');
same('disk1', $pools($run(4 * 86400)), 'seven days after the first run, disk1 alone');

// What can't be told: no sync, no list of the pools, or no answer from zfs when it is asked, and the pool is taken; no count, and zfs is asked each time.
foreach (array('POOL_CALL_FAIL=sync tank' => 'tank', 'POOL_CALL_FAIL=list name' => 'tank disk1', 'WRITTEN_FAIL=1' => '') as $fault => $expected) {
	$settled();
	putenv('ZFSM_TEST_'.$fault);
	same($expected, $pools($run()), "$fault, the disks' counts the same");
	putenv('ZFSM_TEST_'.explode('=', $fault)[0]);
}
$fresh();
$run();
putenv('ZFSM_TEST_WRITTEN_FAIL=1');
same('tank disk1', $pools($run()), 'no answer from zfs, and no count kept yet');
putenv('ZFSM_TEST_WRITTEN_FAIL');
foreach (array('status' => function() { putenv('ZFSM_TEST_POOL_CALL_FAIL=status disk1'); }, 'load_guid' => function() { putenv('ZFSM_TEST_POOL_CALL_FAIL=get disk1'); }, 'disks.ini' => function() use ($root) { unlink($root.'/var/local/emhttp/disks.ini'); }) as $what => $break) {
	$fresh();
	$run();
	$break();
	$run();
	$made = $run();
	same(array($none, 1), array($made['log'], count(preg_grep('/^get .* disk1/', $made['calls']))), "no count of disk1's disk, for want of $what: zfs says each time");
	putenv('ZFSM_TEST_POOL_CALL_FAIL');
}

// A pool on a file has no disk to count.
$fresh();
$pool('disks', array("tank\tsda1\tsda1", "disk1\t/mnt/disk1.img\tsdc"));
$run();
$run();
$write('disk1/media');
same('disk1', $pools($run()), 'a write to a pool on a file');

// A disk Unraid disabled: what is written to its pool goes to parity, and the disk's own count stays.
$fresh();
$run();
$run();
$ini = $root.'/var/local/emhttp/disks.ini';
file_put_contents($ini, preg_replace('/DISK_OK/', 'DISK_DSBL', file_get_contents($ini), 1));
$pool('disks', array("tank\tsda1\tsda1", "disk1\tmd1p1\tmd1p1"));
foreach (array('first', 'second') as $which) {
	$write('disk1/media');
	same('disk1', $pools($run()), "a write to a disabled disk's pool, the $which");
}

// Its pool imported again, and written until an encrypted disk's count, from none again, is what it was.
$fresh();
$run();
$run();
$pool('load', array('4343'));
foreach (array('sda1' => 92, 'nvme0n1p1' => 192) as $disk => $sectors) file_put_contents($root.'/sys/class/block/'.$disk.'/stat', "5 0 40 1 5 0 $sectors 2 0 3 3\n");
$write('tank/data');
same('tank', $pools($run()), 'a write since the pool was imported again');

// A spare not in use, never written to since the server started: the disks in use still tell.
$fresh();
mkdir($root.'/sys/class/block/sdz1');
file_put_contents($root.'/sys/class/block/sdz1/stat', "5 0 40 1 0 0 0 0 0 1 1\n");
$pool('spares', array("tank\tsdz1"));
$run();
$run();
same($quiet, $run()['calls'], 'a pool with a spare');
unlink($work.'/pool/spares');

// Snapshots To Keep lowered: a run removes 50 of a dataset's at most, so the pool is left out only once the rest are gone too.
$fresh(array(array('dataset' => 'tank/data') + $every));
$old = array_map(function($k) { return 'tank/data@old'.$k; }, range(1, 2 * ZFSM_KEEP_PER_RUN));
$pool('marks', array_map(function($name, $k) { return $name."\t".(9000 + $k)."\t".(10 + $k); }, $old, array_keys($old)));
$pool('props', array_merge(array("tank/ro\treadonly\ton"), array_map(function($name) { return $name."\t".ZFSM_KEEP_TAG."\t".ZFSM_KEEP_SNAPSHOTS; }, $old)));
$removed = array_map(function() use ($run) { $made = $run(); return array(count(preg_grep('~^destroy tank/data@old~', $made['calls'])), $made['last']); }, range(1, 3));
same(array(array(ZFSM_KEEP_PER_RUN, 'worked'), array(ZFSM_KEEP_PER_RUN, 'worked'), array(0, 'unchanged')), $removed, 'a Keep with more to remove than one run does');

// A run with a problem leaves out nothing next time; one that could not read every dataset takes what it could.
$fresh();
$run();
putenv('ZFSM_TEST_COVER_FAIL=disk1/media');
$made = $run();
same(array('tank', 'problem'), array($pools($made), $made['last']), 'disk1\'s one dataset could not be read: tank is taken, though nothing changed');
putenv('ZFSM_TEST_COVER_FAIL');
same('tank disk1', $pools($run()), 'the run after it');
$settled();
$write('disk1/media');
putenv('ZFSM_TEST_COVER_FAIL=disk1/media');
$made = $run();
same(array(array(), 'problem', 1), array($made['took'], $made['last'], $made['code']), 'disk1\'s one dataset could not be read, and nothing changed on tank: told as a problem');
putenv('ZFSM_TEST_COVER_FAIL');

// A dataset no run can take, with one below it unchanged: its problem is told, not hidden.
$fresh(array(array('dataset' => 'tank/data') + $every));
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/sub\tfilesystem"));
$run();
$pool('props', array("tank/data\treadonly\ton", "tank/data/sub\treadonly\toff"));
$made = $run();
same(array(array('tank' => array('tank/data/sub')), 'problem', 1), array($made['took'], $made['last'], $made['code']), 'its dataset now Read Only');

// A schedule with commands: every run runs them, as Before may write what it covers, such as a database's dump.
$own = array('dataset' => 'tank/data', 'before' => 'echo before >> '.$work.'/calls.log', 'after' => 'echo after >> '.$work.'/calls.log') + $every;
$fresh(array($own));
foreach (array('first', 'second', 'third') as $which) {
	$made = $run();
	same(array(array('before', 'after'), array('tank' => array('tank/data'))), array(array_values(preg_grep('/^(before|after)$/', $made['calls'])), $made['took']), "with commands, the $which run");
}

// A dataset's own schedule: its pool alone, and its name in the log.
$fresh(array(array('dataset' => 'tank/data') + $every));
$run();
same('Scheduled snapshots of tank/data not taken: no dataset it covers changed since its last ones', $run()['log'], 'its own, left out');
same(array('zpool sync tank', 'zpool status -LP tank', 'zpool get -H -p -o value load_guid tank'), $run()['calls'], 'then only its pool is asked');
$write('disk1/media');
same(array('zpool sync tank', 'zpool status -LP tank', 'zpool get -H -p -o value load_guid tank'), $run()['calls'], 'a write to another pool is not its');
$write('tank');
$made = $run();
same(array(array(), 1), array($made['took'], count(preg_grep('/^get /', $made['calls']))), 'one above it is not either');
$write('tank/data');
same(array('tank' => array('tank/data')), $run()['took'], 'a write to it');

// An array stop during a run: the pools it left are taken by the next, and the one it took is not taken again.
$fresh();
$pool('unsynced', array());
$saved = json_encode(array('as' => zfsmUnchangedAs($every, zfsmScheduleRead()['valid'], $cfg), 'pools' => zfsmUnchangedDid($all, array_merge(...array_values($all)), $t, '@auto-cut')));
file_put_contents(zfsmUnchangedFile('0a1b2c3d'), $saved);
same(0, runProcess('zfs', array('snapshot', 'tank/data@auto-cut', 'tank/vm@auto-cut'))['code'], 'the snapshots it took');
same('disk1', $pools($run()), 'after an array stop, the pool it did not reach');

// Off again: the record is gone, so turned on it starts anew.
$cfg = loadConfig(array('general' => array('skip_unchanged' => '0') + $on['general']));
$run();
same(false, file_exists(zfsmUnchangedFile('0a1b2c3d')), 'off, a run forgets the record');

// Copies, by the same rule. Under a dataset, backup/ of a pool of its own: with nothing written, no zfs call at all, not to the copies' pool either.
$cfg = loadConfig($on);
$copies = array('dest' => 'backup/', 'keep' => 0) + $every;
$holds = function($jobs) use ($fresh, $pool, $root, $work) {
	$fresh($jobs);
	$pool('datasets', array_merge(file($work.'/pool/datasets', FILE_IGNORE_NEW_LINES), array("backup\tfilesystem")));
	$pool('disks', array_merge(file($work.'/pool/disks', FILE_IGNORE_NEW_LINES), array("backup\tsdd1\tsdd1")));
	if (!is_dir($root.'/sys/class/block/sdd1')) mkdir($root.'/sys/class/block/sdd1');
	file_put_contents($root.'/sys/class/block/sdd1/stat', "     500        0     4000       10       50        0 900       20        0       30       30\n");
};
$zfs = function($made) { return array_values(preg_grep('/^zpool /', $made['calls'], PREG_GREP_INVERT)); };
// The copies a run received: one a check of the array holds has its snapshot taken all the same.
$landed = function($made) { return array_values(preg_replace('/^receive .* /', '', preg_grep('/^receive /', $made['calls']))); };
$none = 'Scheduled copies not made: no dataset it covers changed since its last ones';
$holds(array($copies));
$made = $run();
same(array(0, array_reverse($all), 'Scheduled copies under backup: 3 of 3 dataset(s) copied', 'worked'), array($made['code'], $made['took'], $made['log'], $made['last']), 'copies, the first run');
$first = zfsmNewSnapshotName($cfg, $t);
$write('backup/tank/data');
$made = $run();
same(array(0, array(), $none, 'unchanged', 1), array($made['code'], $made['took'], $made['log'], $made['last'], $made['told']), 'the second leaves out both pools');
same(array("get -H -p -o value written@$first tank/data tank/vm", "get -H -p -o value written@$first disk1/media"), array_values(preg_grep('/written/', $made['calls'])), 'as zfs says neither changed');
$made = $run();
same(array('unchanged', array()), array($made['last'], $zfs($made)), 'the third asks zfs nothing');
$write('disk1/media');
$made = $run();
same(array(array('disk1' => $all['disk1']), 'worked', array()), array($made['took'], $made['last'], array_values(preg_grep('~^(list|get) .*tank~', $made['calls']))), 'a write to disk1: its copy alone, and tank is not read');
same('Scheduled copies under backup: 1 of 1 dataset(s) copied. Left out, as no dataset it covers there changed since its last ones (tank)', $made['log'], 'as its line says');
same('', $pools($run()), 'nothing since');
$pool('load', array('4343'));
same('disk1 tank', $pools($run()), 'the copies\' pool connected again: it may be another of that name');
same('', $pools($run()), 'nothing since');
// A dataset renamed at a shell keeps its snapshots, but there is no copy of the new name.
$run();
foreach (array('datasets', 'marks') as $file) $pool($file, preg_replace('~^tank/vm\b~', 'tank/vm2', file($work.'/pool/'.$file, FILE_IGNORE_NEW_LINES)));
$write('tank/ro');
same(array(array('tank' => array('tank/data', 'tank/vm2')), 'worked'), array(($made = $run())['took'], $made['last']), 'a dataset renamed since');
same('', $pools($run()), 'nothing since');
// One destroyed, and another renamed to its name: the copy there is still the old one's, which the run says.
$run();
foreach (array('datasets', 'marks') as $file) $pool($file, preg_replace('~^tank/vm2\b~', 'tank/data', preg_grep('~^tank/data\b~', file($work.'/pool/'.$file, FILE_IGNORE_NEW_LINES), PREG_GREP_INVERT)));
$write('tank/ro');
same(array(array('tank' => array('tank/data')), 'problem'), array(($made = $run())['took'], $made['last']), 'one renamed to the name of one destroyed: '.$made['log']);
// A check of the array holds disk1's copy: the first run after it makes it, though nothing changed.
$ini = $root.'/var/local/emhttp/var.ini';
$check = function($on) use ($ini) { file_put_contents($ini, "fsState=\"Started\"\nmdResync=\"".($on ? 976762552 : 0)."\"\nmdResyncAction=\"check P\"\n"); };
$holds(array($copies));
$check(true);
$held = $run();
$check(false);
$made = $run();
same(array(array('backup/tank/data', 'backup/tank/vm'), array('backup/disk1/media')), array($landed($held), $landed($made)), 'one a Parity-Check held');
unlink($ini);
// One that could not be made: the next run makes every one it can.
putenv('ZFSM_TEST_SEND_FAIL=1');
$write('tank/data');
same('problem', $run()['last'], 'a copy that fails');
putenv('ZFSM_TEST_SEND_FAIL');
same('disk1 tank', $pools($run()), 'the run after it');

// A dataset's own copy.
$own = array('dataset' => 'tank/data', 'dest' => 'backup/own') + $copies;
$none = 'Replication of tank/data to backup/own not started: the dataset did not change since its last copy';
$holds(array($own));
$made = $run();
same(array(0, array('tank' => array('tank/data')), 'worked'), array($made['code'], $made['took'], $made['last']), 'its own, the first run');
$first = zfsmNewSnapshotName($cfg, $t);
$made = $run();
same(array(0, array(), $none, 'unchanged', 1), array($made['code'], $made['took'], $made['log'], $made['last'], $made['told']), 'the second does not start');
same(array("get -H -p -o value written@$first tank/data"), array_values(preg_grep('/written/', $made['calls'])), 'as zfs says it did not change');
$made = $run();
same(array('unchanged', array()), array($made['last'], $zfs($made)), 'the third asks zfs nothing');
$write('tank/vm');
same(array(array(), 'unchanged'), array(($made = $run())['took'], $made['last']), 'a write to another dataset of its pool');
$write('tank/data');
same(array('tank' => array('tank/data')), $run()['took'], 'a write to it');
same('unchanged', $run()['last'], 'nothing since');
$pool('load', array('4343'));
same('tank', $pools($run()), 'its copy\'s pool connected again');
same('tank', $pools($run(3600, '0a1b2c3d', true)), 'Run Now');
// Its Keep goes on in the next runs, as a schedule of snapshots does.
$holds(array(array('keep' => 2) + $own));
$pool('marks', array_map(function($name, $k) { return $name."\t".(9000 + $k)."\t".(10 + $k); }, $old, array_keys($old)));
$pool('props', array_merge(array("tank/ro\treadonly\ton"), array_map(function($name) { return $name."\t".ZFSM_KEEP_TAG."\t".zfsmKeepTag('', 'backup/own'); }, $old)));
$removed = array_map(function() use ($run) { $made = $run(); return array(count(preg_grep('~^destroy tank/data@old~', $made['calls'])), $made['last']); }, range(1, 3));
same(array(array(ZFSM_KEEP_PER_RUN, 'worked'), array(ZFSM_KEEP_PER_RUN, 'worked'), array(0, 'unchanged')), $removed, 'a copy\'s Keep with more to remove than one run does');
// One a Parity-Check held.
$holds(array(array('dataset' => 'disk1/media') + $own));
$check(true);
$held = $run();
$check(false);
same(array(array(), array('backup/own')), array($landed($held), $landed($run())), 'its own, held');
unlink($ini);
// Sends' 'newest': no record, as each run asks the copy what it holds.
$holds(array(array('sends' => 'newest') + $own));
$pool('marks', array("tank/data@a\t9100\t10"));
same(array('worked', array('backup/own'), false), array(($made = $run())['last'], $landed($made), file_exists(zfsmUnchangedFile('0a1b2c3d'))), 'the newest');
file_put_contents($work.'/pool/marks', "tank/data@b\t9200\t9200\n", FILE_APPEND);
same(array('worked', array('backup/own')), array(($made = $run())['last'], $landed($made)), 'a newer one with no write that a disk counts');

echo "schedule unchanged tests passed\n";
