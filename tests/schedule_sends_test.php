<?php
// A copy schedule's Sends (include/ZFSMScheduleSends.php), 'all' and 'newest', through the real store, runs and Keep, with the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/fixtures/schedules_stored.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-sends-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array($work.'/pool', $work.'/docroot/plugins/dynamix/scripts', $root.'/boot/config/plugins/zfs.master', $root.'/usr/local/sbin', $root.'/var/local/emhttp', $root.'/var/log') as $folder) mkdir($folder, 0755, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'CALL_LOG' => 'calls.log', 'NOTIFY_LOG' => 'notify.log', 'NOTIFY_DETAIL_LOG' => 'notify-detail.log') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
$GLOBALS['zfsm_root'] = $root;
// Every run notifies.
file_put_contents($root.'/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\r\nschedule_notify=\"all\"\r\n");

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$job = array('id' => '0a1b2c3d', 'dataset' => 'tank/data', 'dest' => 'backup/data', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$t = 1800000000;
$fresh = function($sends, $more = array(), $marks = array('tank/data@a', 'tank/data@b')) use ($pool, $job) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/enc\tfilesystem", "tank/other\tfilesystem", "disk1\tfilesystem", "disk1/media\tfilesystem", "backup\tfilesystem"));
	$pool('marks', array_map(function($name, $k) { return $name."\t".(11 + $k)."\t".(10 + $k); }, $marks, array_keys($marks)));
	$pool('props', array("tank/enc\tencryption\taes-256-gcm"));
	$pool('holds', array());
	array_map('unlink', glob(zfsmJobDir('schedule').'/*'));
	file_put_contents(zfsmScheduleFile(), json_encode(array($more + zfsmScheduleSendsSet($job, $sends))));
};
$make = function(...$names) { foreach ($names as $name) same(0, runProcess('zfs', array('snapshot', $name))['code'], $name.' made'); };
// By its short name; one this test's runs take by the run's number: 1 for the first.
$short = function($names) use (&$t) { return array_map(function($name) { return preg_replace_callback('/auto-(\d{14})/', function($found) { return '#'.((strtotime($found[1].' UTC') - 1800000000) / 3600); }, $name); }, $names); };
$holds = function($dataset) use ($short) { return $short(array_map(function($mark) { return substr(strrchr($mark['name'], '@'), 1); }, zfsmReplicaMarks($dataset, 'snapshot') ?? array())); };
// One run, an hour after the last: its exit code, what it sent, base>snapshot by short name ('' in full, t: a token's), its Last Run, its notifications and what it took.
$run = function($how = 'zfsmScheduleRun', $id = '0a1b2c3d') use (&$t, &$cfg, $work, $read, $short) {
	foreach (array('calls.log', 'notify.log', 'notify-detail.log') as $name) @unlink($work.'/'.$name);
	@unlink(zfsmLogFile());
	$code = $how($id, $cfg, $t += 3600);
	$sent = array_map(function($call) {
		$words = explode(' ', $call);
		$name = function($word) { return preg_replace('/^.*[@#]/', '', preg_replace('/#zfsm_[0-9a-f]+_/', '#', $word)); };
		if (in_array('-t', $words, true)) return 't:'.$name(end($words));
		return (in_array('-i', $words, true) ? $name($words[array_search('-i', $words, true) + 1]) : '').'>'.$name(end($words));
	}, preg_grep('/^send (?!.* -n )/', $read('calls.log')));
	return array('code' => $code, 'sent' => $short(array_values($sent)), 'last' => zfsmScheduleLast($id)['result'] ?? null, 'told' => $short($read('notify-detail.log')), 'took' => count(preg_grep('/^snapshot /', $read('calls.log'))));
};
$logged = function($pattern) { return preg_match($pattern.'m', (string)@file_get_contents(zfsmLogFile())); };
$cut = function($snapshot) { putenv('ZFSM_TEST_SEND_CUT'.($snapshot === '' ? '' : '='.$snapshot)); };

// The record: only for copies that run, one or under a dataset. An empty Snapshots to keep in the copy keeps all; 'newest' keeps none of its own here.
$under = array('dataset' => '', 'dest' => 'backup/') + $job;
$valid = function($job, $sends) { return zfsmScheduleValid(array('sends' => $sends) + $job); };
same(array(true, true, true, false, false, false, false), array($valid($job, 'all'), $valid($job, 'newest'), $valid($under, 'all'), $valid($job, ''), $valid($job, 'some'), $valid(array('dest' => '') + $job, 'all'),
	$valid(array('dataset' => 'tank/data', 'dest' => '/', 'every' => 'none') + $job, 'all')), 'which schedules may have it');
same(array($job, array('keep' => 3, 'sends' => 'all'), array('keep' => 0, 'sends' => 'newest'), array(null, 0, 2)),
	array(zfsmScheduleSendsSet(array('sends' => 'all') + $job, ''), array_intersect_key(zfsmScheduleSendsSet(array('sends' => 'newest', 'keep' => 3) + $job, 'all'), array('sends' => 1, 'keep' => 1)),
		array_intersect_key(zfsmScheduleSendsSet(array('sends' => 'all', 'keep' => 3) + $job, 'newest'), array('sends' => 1, 'keep' => 1)),
		array_map('zfsmScheduleSendsKeeps', array($job, array('sends' => 'all') + $job, array('sends' => 'all', 'copy_keeps' => 2) + $job))), 'set, and what the copy keeps');

// 'all': a new copy gets each snapshot there, oldest first, then the one the run takes.
$fresh('all', array('keep' => 1));
same(array('code' => 0, 'sent' => array('>a', 'a>b', 'b>#1'), 'last' => 'worked', 'told' => array('normal: Replication of tank/data@#1 to backup/data finished (changes since b). Before it, 2 older snapshot(s) were sent.'), 'took' => 1), $run(), 'the first run');
$made = $run();
same(array(array('#1>#2'), array('normal: Replication of tank/data@#2 to backup/data finished (changes since #1).')), array($made['sent'], $made['told']), 'none between: only its own');
same(array(array('a', 'b', '#2'), array('a', 'b', '#1', '#2')), array($holds('tank/data'), $holds('backup/data')), 'Snapshots to keep counts the source\'s; the copy keeps all');
// Three made between, the last one sent gone from the source: its bookmark is the base.
$make('tank/data@c', 'tank/data@d', 'tank/data@e');
same(0, runProcess('zfs', array('destroy', array_values(preg_grep('/^tank\/data@auto-/', array_column(zfsmReplicaMarks('tank/data', 'snapshot'), 'name')))[0]))['code'], 'the one sent last destroyed');
$made = $run();
same(array(array('#2>c', 'c>d', 'd>e', 'e>#3'), array('a', 'b', '#1', '#2', 'c', 'd', 'e', '#3')), array($made['sent'], $holds('backup/data')), 'each since, from the bookmark');
// Stopped in the second of three: the next run carries it on, then sends the rest, the stopped run's own too.
$make('tank/data@f', 'tank/data@g');
$cut('tank/data@g');
$made = $run();
$cut('');
same(array(1, array('#3>f', 'f>g'), 'problem'), array($made['code'], $made['sent'], $made['last']), 'one cut off half-way');
$make('tank/data@h');
$made = $run();
same(array(0, array('t:g', 'g>#4', '#4>h', 'h>#5'), array('f', 'g', '#4', 'h', '#5'), array('normal: Replication of tank/data@#5 to backup/data finished (changes since h). Before it, 3 older snapshot(s) were sent. It works again after 1 run(s) with a problem.')),
	array($made['code'], $made['sent'], array_slice($holds('backup/data'), -5), $made['told']), 'the next run carries on');
// One a send fails on: the run stops there and takes its own snapshot back.
$make('tank/data@i');
putenv('ZFSM_TEST_SEND_FAIL=1');
$made = $run();
putenv('ZFSM_TEST_SEND_FAIL');
same(array(1, array('#5>i'), false), array($made['code'], $made['sent'], in_array('#6', $holds('tank/data'), true)), 'a send that fails');
// Those Snapshots to keep in the copy would remove at once are not sent.
$make('tank/data@j', 'tank/data@k');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('copy_keeps' => 2, 'sends' => 'all') + $job)));
same(array('#5>k', 'k>#7'), $run()['sent'], 'keep 2 in the copy: the newest two only');
// A name too long for the bookmark: said by its name, and nothing is sent.
$long = str_repeat('l', 255 - strlen('tank/data@'));
$make('tank/data@'.$long);
$made = $run();
same(array(1, array(), 'warning: Replication of tank/data to backup/data not started: The names are too long for the bookmark that keeps the next replication incremental: tank/data@'.$long), array($made['code'], $made['sent'], substr($made['told'][0] ?? '', 0, 160 + strlen($long))),
	'a snapshot whose name is too long is named');
// An encrypted dataset's go raw, each of them; a clone's start at its origin, which the copy of its origin has.
$fresh('all', array('dataset' => 'tank/enc', 'dest' => 'backup/enc'), array('tank/enc@a', 'tank/enc@b'));
same(array(array('>a', 'a>b', 'b>#9'), 3), array($run()['sent'], count(preg_grep('/^send -P -v -w (?!-n)/', $read('calls.log')))), 'raw, each of them');
$fresh('all');
$run();
same(0, runProcess('zfs', array('clone', 'tank/data@a', 'tank/clone'))['code'], 'a clone made');
$make('tank/clone@x', 'tank/clone@y');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/clone', 'dest' => 'backup/clone', 'sends' => 'all') + $job)));
same(array(array('a>x', 'x>y', 'y>#11'), 1), array($run()['sent'], count(preg_grep('/^receive .*origin=backup\/data@a /', $read('calls.log')))), 'a clone\'s, as a clone of the copy of its origin');

// A warning part-way is told with the last step, and the count once.
$fresh('all');
putenv('ZFSM_TEST_BOOKMARK_FAIL=tank/data@b');
$made = $run();
putenv('ZFSM_TEST_BOOKMARK_FAIL');
same(array(0, 1, 1), array($made['code'], count($made['told']), preg_match('/^warning: Replication of tank\/data@b to backup\/data finished \(changes since a\)\. The bookmark for the next run could not be made: [^@]* to send only the changes\.'
	.' Replication of tank\/data@#12 to backup\/data finished \(changes since b\)\. Before it, 2 older snapshot\(s\) were sent\.$/', $made['told'][0])), 'a bookmark that fails part-way');

// 'newest': none there is a problem; else only the newest goes, and no run takes one.
$fresh('newest', array(), array());
$made = $run();
same(array(1, array(), 'problem', 0, 1), array($made['code'], $made['sent'], $made['last'], $made['took'], $logged('/ Replication of tank\/data to backup\/data not started: The dataset has no snapshot to send$/')), 'no snapshot to send');
$make('tank/data@a', 'tank/data@b');
$made = $run();
same(array(0, array('>b'), 'worked', 0, array('b')), array($made['code'], $made['sent'], $made['last'], $made['took'], $holds('backup/data')), 'the newest, in full');
$made = $run();
same(array('code' => 0, 'sent' => array(), 'last' => 'unchanged', 'told' => array('normal: Replication of tank/data to backup/data not started: backup/data already holds tank/data@b'), 'took' => 0), $made, 'the copy holds it: no problem');
same('no newer snapshot to send', zfsmScheduleLastLines(zfsmTestStored()[0], $t)[1], 'and Settings says so, not that nothing changed');
same(0, $run('zfsmScheduleRunByScript')['code'], 'nor for a script that calls it');
$make('tank/data@c', 'tank/data@d');
same(array('b>d'), $run()['sent'], 'the newest of two made since');
// The newest gone from the source: the copy still holds one newer than any there.
same(0, runProcess('zfs', array('destroy', 'tank/data@d'))['code'], 'd destroyed');
$made = $run();
same(array(0, 'unchanged', array('normal: Replication of tank/data to backup/data not started: backup/data already holds tank/data@d')), array($made['code'], $made['last'], $made['told']), 'a copy newer than the source');
// After a problem a run with nothing to send says it works again.
$make('tank/data@e');
putenv('ZFSM_TEST_SEND_FAIL=1');
same('problem', $run()['last'], 'one that fails');
putenv('ZFSM_TEST_SEND_FAIL');
same(0, runProcess('zfs', array('destroy', 'tank/data@e'))['code'], 'e destroyed');
same(array(array('normal: Replication of tank/data to backup/data not started: backup/data already holds tank/data@d. It works again after 1 run(s) with a problem.'), 0), array($run()['told'], zfsmScheduleFailures('0a1b2c3d')), 'works again');
// A stopped one is carried on, then the newest goes.
$make('tank/data@f');
$cut('tank/data@f');
same(1, $run()['code'], 'one cut off');
$cut('');
$make('tank/data@g');
same(array('t:f', 'f>g'), $run()['sent'], 'carried on, then the newest');
$make('tank/data@h');
$cut('tank/data@h');
$run();
$cut('');
$made = $run();
same(array(0, array('t:h'), 'worked'), array($made['code'], $made['sent'], $made['last']), 'carried on, and that was the newest');
// A prefix ZFS refuses is nothing to one that takes none.
$cfg['snap_prefix'] = 'no/';
$make('tank/data@i');
same(array(0, array('h>i')), array_slice(array_values($run()), 0, 2), 'a prefix ZFS refuses');
$cfg['snap_prefix'] = 'auto-';
// Held by a check on the array: nothing was taken, and the log says so.
$fresh('newest', array('dataset' => 'disk1/media', 'dest' => 'backup/media'), array('disk1/media@a'));
$ini = $root.'/var/local/emhttp/var.ini';
file_put_contents($ini, "fsState=\"Started\"\nmdResync=\"976762552\"\nmdResyncAction=\"check P\"\n");
$made = $run();
unlink($ini);
same(array(0, array(), 'held', 1, 1, array('>a')), array($made['code'], $made['sent'], $made['last'], count($made['told']), $logged('/ Replication of disk1\/media to backup\/media: not sent while a Parity-Check runs; the first run after the check sends the changes$/'), $run()['sent']), 'one a check holds');

// Copies under a dataset, 'newest': one that has it is left out and not counted; all of them, and nothing changed.
$both = array('tank/data@a', 'tank/other@a', 'tank/enc@a', 'disk1/media@a');
$cfg['snap_prefix'] = 'no/';
$fresh('newest', array('dataset' => '', 'dest' => 'backup/'), $both);
$made = $run();
$cfg['snap_prefix'] = 'auto-';
same(array(0, array('>a', '>a', '>a', '>a'), 'worked', 0), array($made['code'], $made['sent'], $made['last'], $made['took']), 'the first run copies each');
$make('tank/other@b');
$made = $run();
same(array(0, array('a>b'), 'worked', 1), array($made['code'], $made['sent'], $made['last'],
	$logged('/: Scheduled copies under backup: 1 of 1 dataset\(s\) copied\. Left out, as each copy already holds the newest snapshot of its dataset \(disk1\/media, tank\/data, tank\/enc\)$/')), 'one with a newer one');
$made = $run();
same(array(0, array(), 'unchanged', 1), array($made['code'], $made['sent'], $made['last'], $logged('/: Scheduled copies not made: each copy already holds the newest snapshot of its dataset$/')), 'none with one');
$fresh('all', array('dataset' => '', 'dest' => 'backup/'), $both);
$run();
$make('tank/data@b');
$made = $run();
same(array(0, array('#31>#32', '#31>b', 'b>#32', '#31>#32', '#31>#32'), 'worked'), array($made['code'], $made['sent'], $made['last']), '\'all\' under a dataset sends each');

// A name the copy has already, of a snapshot since destroyed on the source: left out, told once, and the rest go. Its own run's too, with a warning of a send.
$fresh('all');
$run();
foreach (array('a', 'b') as $name) same(0, runProcess('zfs', array('destroy', 'tank/data@'.$name))['code'], $name.' destroyed');
$make('tank/data@a', 'tank/data@c', 'tank/data@b', 'tank/data@d');
$made = $run();
same(array(0, 'problem', array('#33>c', 'c>d', 'd>#34'), array('a', 'b', '#33', 'c', 'd', '#34'), 1, array('warning: Replication of tank/data to backup/data leaves out, as the copy already holds another snapshot by the name of each (tank/data@a, tank/data@b).'
	.' Replication of tank/data@#34 to backup/data finished (changes since d). Before it, 2 older snapshot(s) were sent.')), array($made['code'], $made['last'], $made['sent'], $holds('backup/data'), $logged('/ leaves out, .* \(tank\/data@a, tank\/data@b\)$/'), $made['told']), 'names the copy has');
same(array(0, array('#34>#35'), 'worked'), array_slice(array_values($run()), 0, 3), 'and the next run has nothing to say of them');
// Nor is a name one that Make Permanent's rollback destroys on the copy first: the dataset back at a, with another b.
$fresh('all');
$run();
foreach (zfsmReplicaMarks('tank/data') as $mark) if ($mark['name'] !== 'tank/data@a') same(0, runProcess('zfs', array('destroy', $mark['name']))['code'], $mark['name'].' destroyed');
same(0, runProcess('zfs', array('bookmark', 'tank/data@a', zfsmReplicaRollName('tank/data', 'backup/data')))['code'], 'Make Permanent\'s mark');
$make('tank/data@b');
$made = $run();
same(array(0, 'worked', array('a>b', 'b>#37'), array('a', 'b', '#37')), array($made['code'], $made['last'], $made['sent'], $holds('backup/data')), 'the new b goes');
// The newest has a name the copy holds of another: said, and a newer one goes.
$fresh('newest');
$run();
same(0, runProcess('zfs', array('destroy', 'tank/data@b'))['code'], 'b destroyed');
$make('tank/data@b');
$made = $run();
same(array(1, array(), array('warning: Replication of tank/data to backup/data not started: backup/data already holds another snapshot by the name of tank/data@b; rename or destroy one of the two')), array($made['code'], $made['sent'], $made['told']), 'the newest has a name the copy has');

// Copies under a dataset, 'newest': one with no snapshot is a problem, and those below it are copied all the same, now and in the next run.
$nested = array('dataset' => 'tank', 'dest' => 'backup/');
$fresh('newest', $nested, array('tank/data@a', 'tank/data/kid@a', 'tank/other@a', 'tank/enc@a'));
file_put_contents($work.'/pool/datasets', "tank/data/kid\tfilesystem\n", FILE_APPEND);
$made = $run();
same(array(1, 'problem', array('a'), array('a'), 1), array($made['code'], $made['last'], $holds('backup/tank/data'), $holds('backup/tank/data/kid'), $logged('/: Scheduled copies under backup: 4 of 5 dataset\(s\) copied\. Replication of tank to backup\/tank not started: The dataset has no snapshot to send$/')),
	'the ones below one with none');
$make('tank/data/kid@b');
same(array(1, array('a>b')), array_slice(array_values($run()), 0, 2), 'and what is new in them after that');
$make('tank@a');
same(array(0, 'worked', array('a')), array($run()['code'], zfsmScheduleLast('0a1b2c3d')['result'], $holds('backup/tank')), 'and its own copy takes the holder\'s place once it has one');
// No holder where zfs would refuse that copy over it later, the dataset or its copy's place encrypted: those below wait, and the run says so.
foreach (array('tank' => array('tank', 'tank/data'), 'backup' => array('backup')) as $encrypted => $all) {
	$fresh('newest', $nested, array('tank/data@a'));
	foreach ($all as $name) file_put_contents($work.'/pool/props', $name."\tencryption\taes-256-gcm\n", FILE_APPEND);
	$made = $run();
	same(array(1, array(), 1), array($made['code'], $made['sent'], $logged('/ Not copied yet, because the copy of the dataset above each is missing \(tank\/data, tank\/enc, tank\/other\)\. Replication of tank to backup\/tank not started: The dataset has no snapshot to send$/')), $encrypted.' encrypted: no holder');
	$make('tank@a');
	$made = $run();
	same(array(array('a'), array('a')), array($holds('backup/tank'), $holds('backup/tank/data')), $encrypted.' encrypted: both go once it has one');
}
// A dataset whose names have room for its snapshot's, but not for one Snapshots Pattern would give.
$deep = 'tank/'.str_repeat('d', 40);
$fresh('newest', array('dataset' => $deep, 'dest' => 'backup/'), array($deep.'@a'));
file_put_contents($work.'/pool/datasets', $deep."\tfilesystem\n", FILE_APPEND);
$cfg['snap_prefix'] = str_repeat('p', 100);
same(array(0, array('>a'), 'worked'), array_slice(array_values($run()), 0, 3), 'the name a new one would have is nothing to it');
$cfg['snap_prefix'] = 'auto-';

// Schedule in Replicate: the first run goes as each after it, and a copy that has the newest already is scheduled all the same.
$add = function($sends, $dest, $keep, $snapshot = '') use (&$cfg, $work, $read) {
	@unlink($work.'/calls.log');
	$GLOBALS['docroot'] = getenv('ZFSM_TEST_DOCROOT');
	$GLOBALS['zfsm_php'] = PHP_BINARY;
	$answer = zfsmScheduleAdd('tank/data', $snapshot, $dest, '', 'hourly', '', '', $keep, $cfg, null, array('sends' => $sends));
	for ($waited = 0; $waited < 100 && zfsmJobRunning(zfsmJobLockFile('tank/data', 'replicate')); $waited++) usleep(50000);
	$GLOBALS['docroot'] = $work.'/docroot';
	return array_merge($answer['succeeded'], $answer['failed']);
};
$saved = function() { return array_map(function($job) { return array($job['dest'], $job['sends'] ?? '', $job['keep']); }, zfsmTestStored()); };
$fresh('');
file_put_contents(zfsmScheduleFile(), '[]');
same(1, preg_match('/^Replication to backup\/data started; a notification says when it is done\. It runs again every hour at :\d\d/', $add('all', 'backup/data', 3)['tank/data']), '\'all\' scheduled');
same(array(array(array('backup/data', 'all', 3)), 3), array($saved(), count($holds('backup/data'))), 'saved, and its first run sent the two there before its own');
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/two'), 'another copy, made by hand of b');
$make('tank/data@c');
same(array(true, array('backup/two', 'newest', 0), array('b', 'c')), array(strpos($add('newest', 'backup/two', 5, 'c')['tank/data'], 'Replication to backup/two started') === 0, $saved()[1], $holds('backup/two')), '\'newest\' scheduled with c shown sends it, keeps none of its own');
file_put_contents(zfsmScheduleFile(), '[]');
$cfg['snap_prefix'] = 'no/';
same(array('Nothing was scheduled: '.zfsmNewSnapshotNameWhy('no/'), array()), array($add('all', 'backup/two', 0)['tank/data'], $saved()), 'a prefix ZFS refuses: \'all\' is not scheduled');
same(array(1, array(array('backup/two', 'newest', 0)), array()), array(preg_match('/^Nothing was sent, as backup\/two already holds tank\/data@c\. It runs every hour at :\d\d/', $add('newest', 'backup/two', 0)['tank/data']), $saved(), preg_grep('/^(send|snapshot) (?!.* -n )/', $read('calls.log'))),
	'a copy that has the newest is scheduled');

// Settings' Edit of a repeat: Sends is saved in place. One set to take none may share its time; with a new snapshot it is checked for a clash and a refused prefix again.
$change = function($id, $sends) use (&$cfg) {
	$job = array_column(zfsmTestStored(), null, 'id')[$id];
	return zfsmScheduleRepeatChange($id, zfsmScheduleWhen($job), 'days', '04:30', '1', 0, null, $cfg, $sends)['why'];
};
$clash = array('every' => 'days', 'minute' => 30, 'hour' => 4, 'days' => array(1)) + $job;
file_put_contents(zfsmScheduleFile(), json_encode(array($clash, array('id' => '0b0b0b0b', 'dest' => 'backup/two', 'sends' => 'newest') + $clash)));
same(array('', 'newest'), array($change('0b0b0b0b', 'newest'), zfsmTestStored()[1]['sends'] ?? null), 'still the newest: its time clashes with nothing');
$taken = $change('0b0b0b0b', 'all');
same(array(1, 'newest'), array(preg_match('/^Nothing was saved: .*backup\/data/', $taken), zfsmTestStored()[1]['sends'] ?? null), 'one that takes snapshots again at the time of another: '.$taken);
file_put_contents(zfsmScheduleFile(), json_encode(array(array('sends' => 'newest') + $clash)));
$cfg['snap_prefix'] = 'no/';
same('Nothing was saved: '.zfsmNewSnapshotNameWhy('no/'), $change('0a1b2c3d', ''), 'or with a prefix ZFS refuses');
$cfg['snap_prefix'] = 'auto-';
same(array('', false), array($change('0a1b2c3d', ''), isset(zfsmTestStored()[0]['sends'])), 'a new snapshot saved');
// Every hour, the newest may start in another's minute: Edit to a choice that takes snapshots gives it a free one.
$hourly = array('id' => '0b0b0b0b', 'dest' => 'backup/two', 'sends' => 'newest') + $job;
file_put_contents(zfsmScheduleFile(), json_encode(array($job, $hourly)));
$answer = zfsmScheduleRepeatChange('0b0b0b0b', zfsmScheduleWhen($hourly), 'hourly', '', '', 0, null, $cfg, 'all')['why'];
same(array('', 'all', true), array($answer, zfsmTestStored()[1]['sends'] ?? null, zfsmTestStored()[1]['minute'] !== 30), 'a minute of its own when it takes snapshots again');
same('Nothing was saved: under Snapshots to keep in the copy, give all to keep every snapshot, or '.zfsmKeepFix('keep all'), zfsmScheduleRepeatChange('0b0b0b0b', zfsmScheduleWhen(zfsmTestStored()[1]), 'hourly', '', '', 0, -1, $cfg, 'all')['why'],
	'with Sends, nothing in the copy\'s Keep keeps all');
// Commands are for snapshots: the newest saves none.
same(array(array('before' => 'x'), array()), array_map(function($sends) use ($job) { return zfsmScheduleCommandsOf(zfsmScheduleCommandsSet(array('sends' => $sends) + $job, array('before' => 'x', 'after' => ''))); }, array('all', 'newest')), 'commands with each');

// A dataset with Sanoid's or Syncoid's snapshots: 'newest' takes none for Syncoid to copy, so it sends the newest, theirs too; the others leave it out until taken over.
$daily = 'autosnap_2026-12-01_00:00:00_daily';
$theirs = array('tank/data@a', 'tank/data@'.$daily);
$skips = 'tank/data has Sanoid or Syncoid snapshots. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot';
foreach (array('', 'all') as $sends) {
	$fresh($sends, array(), $theirs);
	$made = $run();
	same(array(1, array(), 0, array('warning: Replication of tank/data to backup/data not started: '.$skips.'. Take it over in its Schedules, or remove its schedule in Settings.')), array($made['code'], $made['sent'], $made['took'], $made['told']), 'a repeat with Sends "'.$sends.'" skips it');
}
$fresh('newest', array(), $theirs);
$made = $run();
same(array(0, array('>'.$daily), 'worked', 0, array($daily), array('a', $daily)), array($made['code'], $made['sent'], $made['last'], $made['took'], $holds('backup/data'), $holds('tank/data')), 'a repeat of the newest sends theirs');
$make('tank/data@syncoid_nas_2026-12-02:00:00:00-GMT08:00');
same(array($daily.'>syncoid_nas_2026-12-02:00:00:00-GMT08:00'), $run()['sent'], 'and the changes to the next');
// Also under a dataset, whether taken over and theirs again, their times not read, or their names not read; what else leaves one out still does.
$under_backup = array('dataset' => '', 'dest' => 'backup/');
$states = array('theirs' => array(array(), ''), 'again' => array(array("tank/data\tzfs.master:takeover\t1700000000", 'tank/data@'.$daily."\tcreation\t1700000060"), ''),
	'times unread' => array(array("tank/data\tzfs.master:takeover\t1700000000"), 'ZFSM_TEST_SINCE_FAIL'), 'names unread' => array(array(), 'ZFSM_TEST_NAMES_FAIL'));
foreach ($states as $state => list($props, $fail)) {
	foreach (array('newest' => array($daily), 'all' => array()) as $sends => $copied) {
		$fresh($sends, $under_backup, $theirs);
		if ($props) file_put_contents($work.'/pool/props', implode("\n", $props)."\n", FILE_APPEND);
		if ($fail !== '') putenv($fail.'=1');
		$run();
		putenv($fail === '' ? 'ZFSM_TEST_SINCE_FAIL' : $fail);
		same($copied, $holds('backup/tank/data'), $state.': '.$sends);
	}
}
foreach (array("tank/data\treadonly\ton" => 'is Read Only', "tank/data\tmountpoint\tlegacy" => 'is mounted legacy') as $prop => $why) {
	$fresh('newest', array(), $theirs);
	file_put_contents($work.'/pool/props', $prop."\n", FILE_APPEND);
	$made = $run();
	same(array(1, array(), array('warning: Replication of tank/data to backup/data not started: tank/data '.$why.'. Scheduled snapshots and copies skip it. Remove its schedule in Settings.')), array($made['code'], $made['sent'], $made['told']), 'the newest too skips one that '.$why);
}
// Its own copies under a dataset, with one below it: neither waits for Take Over.
$fresh('newest', array('dest' => 'backup/'), array_merge($theirs, array('tank/data/kid@a')));
file_put_contents($work.'/pool/datasets', "tank/data/kid\tfilesystem\n", FILE_APPEND);
$made = $run();
same(array(0, 'worked', array($daily), array('a')), array($made['code'], $made['last'], $holds('backup/tank/data'), $holds('backup/tank/data/kid')), 'its own copies, and that of one below it');
// When its copy fails, the one below it waits for that, not for Take Over, which 'all' names.
$fails = function($sends) use ($fresh, $theirs, $work, $run, $read) {
	$fresh($sends, array('dest' => 'backup/'), array_merge($theirs, array('tank/data/kid@a')));
	file_put_contents($work.'/pool/datasets', "tank/data/kid\tfilesystem\n", FILE_APPEND);
	putenv('ZFSM_TEST_SEND_FAIL=1');
	$run();
	putenv('ZFSM_TEST_SEND_FAIL');
	$log = (string)file_get_contents(zfsmLogFile());
	return array(preg_match('/Not copied yet, because the copy of the dataset above each is missing \(tank\/data\/kid\)/', $log), preg_match('/Take Over/', $log));
};
same(array(array(1, 0), array(1, 1)), array($fails('newest'), $fails('all')), 'one below a copy that failed');
// Whether a copy is due at a level, its names unread: known for the newest, not for the others.
putenv('ZFSM_TEST_NAMES_FAIL=1');
$to = function($sends) use ($job, $cfg) { return zfsmScheduleCopiesTo('backup/', 'backup/tank/data', array('0a1b2c3d' => zfsmScheduleSendsSet(array('dest' => 'backup/') + $job, $sends)), $cfg); };
same(array(array('tank/data'), null, null), array($to('newest'), $to('all'), $to('')), 'a copy due there');
putenv('ZFSM_TEST_NAMES_FAIL');

// Where Syncoid's own copy already is: its snapshots there aren't ours for Copy Keeps to delete, so runs leave it as it is until Take Over, whether it is behind, up to date or its names go unread.
$syncoid = function($name) { return 'syncoid_nas_2026-12-'.$name.':00:00:00-GMT08:00'; };
$months = array('autosnap_2026-01-01_00:00:00_monthly', 'autosnap_2026-02-01_00:00:00_monthly');
$beside = function($copy, $props = array(), $more = array('copy_keeps' => 1), $dest = 'backup/data') use ($fresh, $pool, $read, $syncoid) {
	$fresh('newest', $more, array('tank/data@'.$syncoid('01'), 'tank/data@'.$syncoid('02')));
	$pool('datasets', array_merge($read('pool/datasets'), $dest === 'backup/data' ? array() : array(dirname($dest)."\tfilesystem"), array($dest."\tfilesystem")));
	$pool('marks', array_merge($read('pool/marks'), array_map(function($name) use ($dest, $syncoid) {
		return $dest.'@'.$name."\t".(array($syncoid('01') => 11, $syncoid('02') => 12)[$name] ?? crc32($name) + 100)."\t".(array($syncoid('01') => 5, $syncoid('02') => 6)[$name] ?? 2);
	}, $copy)));
	$pool('props', array_merge($read('pool/props'), $props));
};
$behind = array_merge($months, array($syncoid('01')));
$current = array_merge($behind, array($syncoid('02')));
$not = function($where) { return $where.' was not made here, so it may be a backup Syncoid made. To add to it, open the Schedules of tank/data and press Take Over; to leave it as it is, have this copy go to another place'; };
foreach (array('behind' => array($behind, ''), 'up to date' => array($current, ''), 'its names unread' => array($behind, 'ZFSM_TEST_NAMES_FAIL')) as $what => list($copy, $fail)) {
	$beside($copy);
	if ($fail !== '') putenv($fail.'=1');
	$made = $run();
	if ($fail !== '') putenv($fail);
	same(array(1, array(), 'problem', $copy, array('warning: Replication of tank/data to backup/data not started: '.($fail === '' ? $not('backup/data') : 'The snapshots of tank/data could not be read, so it may be left to Sanoid or Syncoid'))),
		array($made['code'], $made['sent'], $made['last'], $holds('backup/data'), $made['told']), 'Syncoid\'s own copy, '.$what);
}
$beside($behind, array(), array('copy_keeps' => 1) + $under_backup, 'backup/tank/data');
$run();
same(array($behind, 1), array($holds('backup/tank/data'), $logged('~backup/tank/data was not made here, so it may be a backup Syncoid made~')), 'also under a dataset');
$plan = function() use ($cfg) { return zfsmReplicatePreview('tank/data', '', 'backup/data', $cfg, '', false, array('sends' => 'newest')); };
$beside($behind);
same(array(false, array('fact' => 'backup/data may be a backup Syncoid made', 'impact' => 'Copies of the newest snapshot leave it as it is until tank/data is taken over', 'guide' => 'sanoid-or-syncoid-snapshots')),
	array($plan()['can_proceed'], $plan()['refusal'] ?? null), 'as Replicate shows it');
file_put_contents(zfsmScheduleFile(), '[]');
same(array('Nothing was scheduled: '.$not('backup/data'), array(), $behind), array($add('newest', 'backup/data', 0)['tank/data'], $saved(), $holds('backup/data')), 'and does not schedule it');
// Taken over: the run adds to it and Copy Keeps counts its snapshots, also when Sanoid took more since. Not when the copy got a newer one after Take Over, as from Syncoid run again, or that can't be read.
$taken = function($at) use ($syncoid) { return array("tank/data\tzfs.master:takeover\t".$at, 'tank/data@'.$syncoid('01')."\tcreation\t1700000000", 'tank/data@'.$syncoid('02')."\tcreation\t1700000060"); };
foreach (array('all of theirs' => 1700000060, 'and theirs again' => 1700000030, 'in the second its newest was taken' => 1700000000) as $what => $at) {
	$beside($behind, $taken($at));
	$made = $run();
	same(array(0, array($syncoid('01').'>'.$syncoid('02')), 'worked', array($syncoid('02'))), array($made['code'], $made['sent'], $made['last'], $holds('backup/data')), 'taken over, '.$what);
}
foreach (array('its newest came after' => array(1699999999, ''), 'when its newest was taken unread' => array(1700000030, 'tank/data@'.$syncoid('01'))) as $what => list($at, $fail)) {
	$beside($behind, $taken($at));
	putenv('ZFSM_TEST_SNAP_GET_FAIL='.$fail);
	$made = $run();
	putenv('ZFSM_TEST_SNAP_GET_FAIL');
	same(array(1, array(), $behind), array($made['code'], $made['sent'], $holds('backup/data')), 'taken over, '.$what);
}
// By the bookmark Syncoid left, once Sanoid pruned the snapshot.
$beside($behind, array("tank/data\tzfs.master:takeover\t1700000030", 'tank/data#'.$syncoid('01')."\tcreation\t1700000000", 'tank/data@'.$syncoid('02')."\tcreation\t1700000060"), array());
$pool('marks', preg_replace('/^tank\/data@(?='.preg_quote($syncoid('01'), '/').')/', 'tank/data#', $read('pool/marks')));
same(array(array($syncoid('01').'>'.$syncoid('02')), $current), array($run()['sent'], $holds('backup/data')), 'taken over, its newest a bookmark here');
// One with a snapshot of its own since: refused then too, nothing destroyed.
$beside(array($syncoid('01'), 'own'), $taken(1700000060));
$made = $run();
same(array(1, array(), 'problem', array($syncoid('01'), 'own'), 1), array($made['code'], $made['sent'], $made['last'], $holds('backup/data'), $logged('/ not on this dataset, so backup\/data can.t be updated without destroying it/')), 'one with a snapshot of its own since');
// A first run that stopped part-way left a copy with no snapshot and no bookmark: the next carries on.
$fresh('newest', array(), $theirs);
$cut('tank/data@'.$daily);
$made = $run();
$cut('');
same(array(1, array(), array('t:'.$daily), array($daily)), array($made['code'], $holds('backup/data'), $run()['sent'], $holds('backup/data')), 'a first run that stopped');

// A copy made here whose bookmark failed: the run's hold stays and says so, so the next adds to it, Copy Keeps counts and the hold goes. A hold for another copy says nothing.
$holding = function() use ($read) { return array_values(array_filter($read('pool/holds'))); };
$unmarked = function() use ($fresh, $theirs, $run, $make, $syncoid) {
	$fresh('newest', array('copy_keeps' => 1), $theirs);
	putenv('ZFSM_TEST_BOOKMARK_FAIL=1');
	$made = $run();
	putenv('ZFSM_TEST_BOOKMARK_FAIL');
	$make('tank/data@'.$syncoid('09'));
	return $made;
};
$ours = 'zfsm-resume-'.zfsmKeepTag('', 'backup/data');
same(array(0, array('>'.$daily), array('tank/data@'.$daily."\t".$ours)), array_merge(array_values(array_intersect_key($unmarked(), array('code' => 1, 'sent' => 1))), array($holding())), 'a bookmark that fails: the hold stays');
$made = $run();
same(array(0, array($daily.'>'.$syncoid('09')), array($syncoid('09')), array()), array($made['code'], $made['sent'], $holds('backup/data'), $holding()), 'the next adds to it');
// Runs that fail before anything arrives take off only the hold of what they sent, until one lands.
$unmarked();
putenv('ZFSM_TEST_SEND_FAIL=1');
same(array(1, 1, array('tank/data@'.$daily."\t".$ours)), array($run()['code'], $run()['code'], $holding()), 'a send that fails after it');
putenv('ZFSM_TEST_SEND_FAIL');
same(array(array($daily.'>'.$syncoid('09')), array()), array($run()['sent'], $holding()), 'and the run that lands');
$fresh('newest', array(), $theirs);
$run();
$make('tank/data@'.$syncoid('09'));
putenv('ZFSM_TEST_SEND_FAIL=1');
same(array(1, array()), array($run()['code'], $holding()), 'with its bookmark none stays');
putenv('ZFSM_TEST_SEND_FAIL');
$unmarked();
$pool('holds', array('tank/data@'.$daily."\tzfsm-resume-".zfsmKeepTag('', 'usb/data')));
same(array(1, array($daily)), array($run()['code'], $holds('backup/data')), 'held for another copy');
$unmarked();
putenv('ZFSM_TEST_HOLDS_READ_FAIL=1');
$made = $run();
putenv('ZFSM_TEST_HOLDS_READ_FAIL');
same(array(1, array(), 1), array($made['code'], $made['sent'], preg_match('/ not started: The holds of tank\/data@\S+ could not be read, so whether backup\/data was made here is not known: .*permission denied/', $made['told'][0])), 'its holds unread');

// Schedule in Replicate and Settings' Edit take it with 'newest' alone: Edit to a choice that takes snapshots is refused as a new one is.
$fresh('newest', array(), $theirs);
file_put_contents(zfsmScheduleFile(), '[]');
same(array('Nothing was scheduled: '.$skips, array()), array($add('all', 'backup/two', 0)['tank/data'], $saved()), 'not with all');
same(array(true, array(array('backup/two', 'newest', 0)), array($daily)), array(strpos($add('newest', 'backup/two', 0)['tank/data'], 'Replication to backup/two started') === 0, $saved(), $holds('backup/two')), 'with the newest');
$id = zfsmTestStored()[0]['id'];
same(array('Nothing was saved: '.$skips, 'Nothing was saved: '.$skips, '', 'newest'), array($change($id, 'all'), $change($id, ''), $change($id, 'newest'), zfsmTestStored()[0]['sends'] ?? null), 'Edit');
// What a refusal says of when a run next copies it is by its own Sends, asked in either order.
$GLOBALS['zfsm_skipped'] = array();
$until = function($sends) use ($job) { return zfsmScheduleSkippedUntil(zfsmScheduleSendsSet($job, $sends), 'tank/data')['until']; };
$lifted = 'tank/data no longer has Sanoid or Syncoid snapshots (or is taken over)';
same(array($lifted, '', $lifted), array($until('all'), $until('newest'), $until('')), 'two schedules of one dataset');

// Schedules' Save says what still skips it, and that newest copies new there send all again beside Syncoid's. $jobs: what is saved before.
$waits = function($snapshots, $sends, $props = '', $jobs = array()) use (&$cfg, $theirs, $fresh, $work) {
	$fresh('', array(), $theirs);
	file_put_contents($work.'/pool/props', $props, FILE_APPEND);
	file_put_contents(zfsmScheduleFile(), json_encode($jobs));
	$part = function($every, $under = '', $sends = '') { return array('every' => $every, 'time' => '', 'days' => '', 'keep' => 0, 'note' => '', 'copy_keeps' => null, 'under' => $under, 'server' => '', 'sends' => $sends); };
	$answer = zfsmScheduleDialogSave('tank/data', $part($snapshots), $sends === null ? $part('default') : $part('hourly', 'backup', $sends), $cfg);
	return array($answer['saved'], preg_match('/(?:\(tank\/data and below\) under backup|: no scheduled copies)[^.]*\.? ?(.*)$/D', $answer['said'], $found) ? $found[1] : $answer['said'].$answer['why'], preg_match('/a copy of each of (\d+) dataset/', $answer['said'], $found) ? $found[1] : '');
};
$press = 'pen its Schedules again and press Take Over';
$until = function($what) { return $what.' skip tank/data until you take it over. '; };
$first = 'If you stopped Syncoid and it made a backup of tank/data, o'.$press.' before the first run, or that run may send everything again';
same(array(array(true, $until('Runs').'O'.$press, '0'), array(true, $until('Runs').'O'.$press, '0'), array(true, $until('Scheduled snapshots').$first, '1'), array(true, $first, '1')),
	array($waits('default', 'all'), $waits('hourly', ''), $waits('hourly', 'newest'), $waits('default', 'newest')), 'Save');
$under = array('id' => '0b0b0b0b', 'every' => 'hourly', 'minute' => 7) + zfsmScheduleSendsSet(array('dest' => 'backup/') + $job, 'newest');
$folder = array('id' => '0c0c0c0c') + zfsmScheduleFolderRecord('tank/data', 'hourly', '/mnt/user/copies', '', '', 'versions', 0);
same(array($until('Scheduled snapshots').'O'.$press, $first, $first, $until('Folder copies').$first, $until('Scheduled snapshots and folder copies').$first),
	array_map(function($of) { return $of[1]; }, array($waits('hourly', 'newest', '', array($under)), $waits('default', 'newest', '', array(array_diff_key($under, array('sends' => 0)))), $waits('default', 'newest', '', array(array('dest' => 'usb/') + $under)),
		$waits('default', 'newest', '', array($folder)), $waits('hourly', 'newest', '', array($folder)))),
	'Save beside copies that went there already, that took a snapshot, that went elsewhere, and beside folder copies');
// Beside repeats set in Replicate: one of the newest copies it, another skips it.
$own = array('id' => '0d0d0d0d', 'minute' => 9) + $job;
$repeats = array(zfsmScheduleSendsSet($own, 'newest'), $own);
same(array($until('Scheduled snapshots').'O'.$press, $until('Scheduled snapshots and copies that take a snapshot').'O'.$press, $until('Runs').'O'.$press, $until('Copies that take a snapshot').$first),
	array_map(function($of) { return $of[1]; }, array($waits('hourly', null, '', array($repeats[0])), $waits('hourly', 'all', '', array($repeats[0])), $waits('hourly', null, '', array($repeats[1])), $waits('default', 'newest', '', array($repeats[1])))),
	'Save beside a repeat');
foreach (array('ZFSM_TEST_NAMES_FAIL' => '', 'ZFSM_TEST_SINCE_FAIL' => "tank/data\tzfs.master:takeover\t1700000000\n") as $fail => $props) {
	putenv($fail.'=1');
	same(array(false, true), array($waits('default', 'all', $props)[0], $waits('default', 'newest', $props)[0]), 'Save with '.$fail);
	putenv($fail);
}

echo "schedule sends tests passed\n";
